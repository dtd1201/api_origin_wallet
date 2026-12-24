"""Linux x86_64 child-only write boundary. No work occurs on import.

Setup runs as root in Runner's single-threaded fork child, before application
code and before dropping all privileges. Every unsupported condition refuses;
there is no command-line mount utility or alternative backend fallback.
"""
from __future__ import annotations

import ctypes
import errno
import fcntl
import os
from pathlib import Path, PurePosixPath
import platform
import pwd
import re
import stat

from safety import Refusal, canonical, require, trusted


CLONE_NEWNS = 0x00020000
MS_BIND, MS_REC, MS_PRIVATE = 4096, 16384, 1 << 18
RDONLY, NOSUID, NODEV, NOEXEC = 1, 2, 4, 8
AT_RECURSIVE = 0x8000
MASK_TYPES = frozenset({'proc', 'sysfs', 'devtmpfs', 'devpts', 'cgroup', 'cgroup2',
                        'debugfs', 'tracefs', 'securityfs', 'configfs', 'efivarfs',
                        'bpf', 'mqueue', 'fusectl', 'pstore'})
WRITE_TYPES = frozenset({'ext4', 'xfs', 'btrfs', 'tmpfs', 'overlay'})
DEVICES = {'null': (1, 3), 'zero': (1, 5), 'random': (1, 8), 'urandom': (1, 9)}


def libc():
    lib = ctypes.CDLL(None, use_errno=True)
    lib.syscall.restype = ctypes.c_long
    lib.mount.argtypes = [ctypes.c_char_p, ctypes.c_char_p, ctypes.c_char_p,
                          ctypes.c_ulong, ctypes.c_char_p]
    return lib


def mount(lib, source, target, kind, flags, data=None):
    encode = lambda value: os.fsencode(value) if value is not None else None
    require(lib.mount(encode(source), encode(target), encode(kind), flags, encode(data)) == 0,
            'mount_namespace_mount_failed')


def attributes(lib, path, *, recursive=False, set_flags=0, clear_flags=0):
    class Attr(ctypes.Structure):
        _fields_ = [('attr_set', ctypes.c_uint64), ('attr_clr', ctypes.c_uint64),
                    ('propagation', ctypes.c_uint64), ('userns_fd', ctypes.c_uint64)]
    attr = Attr(set_flags, clear_flags, 0, 0)
    # mount_setattr is present since Linux 5.12. Per-mount attributes only;
    # never use a superblock remount that could affect the host namespace.
    require(lib.syscall(442, -100, os.fsencode(path), AT_RECURSIVE if recursive else 0,
                        ctypes.byref(attr), ctypes.sizeof(attr)) == 0,
            'mount_namespace_attributes_failed')


def mounts(fd=None):
    if fd is None:
        with open('/proc/self/mountinfo', 'rb') as stream:
            contents = stream.read()
    else:
        os.lseek(fd, 0, os.SEEK_SET)
        blocks = []
        while True:
            block = os.read(fd, 65536)
            if not block:
                break
            blocks.append(block)
        contents = b''.join(blocks)
    decode = lambda value: re.sub(r'\\([0-7]{3})', lambda match: chr(int(match[1], 8)), value)
    result = []
    for line in contents.decode().splitlines():
        left, right = line.split(' - ', 1)
        fields, filesystem = left.split(), right.split()
        result.append({'id': int(fields[0]), 'device': fields[2], 'root': decode(fields[3]),
                       'path': Path(decode(fields[4])), 'options': set(fields[5].split(',')),
                       'propagation': fields[6:], 'type': filesystem[0]})
    require(bool(result), 'mount_namespace_mountinfo_required')
    return result


def private_mounts(table):
    require(all(not any(flag.startswith(('shared:', 'master:', 'propagate_from:'))
                        for flag in entry['propagation']) for entry in table),
            'mount_namespace_propagation')


def validate_tree(root, uid):
    def scan_failed(error):
        raise Refusal('mount_namespace_write_tree_scan_failed') from None

    for here, directories, files in os.walk(root, followlinks=False, onerror=scan_failed):
        for path in [Path(here), *(Path(here) / name for name in directories + files)]:
            info = path.lstat()
            require(not stat.S_ISLNK(info.st_mode)
                    and (stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode))
                    and (not stat.S_ISREG(info.st_mode) or info.st_nlink == 1)
                    and info.st_uid in {0, uid} and not info.st_mode & 0o022,
                    'mount_namespace_unsafe_write_tree')


def overlapping(left, right):
    return left == right or left in right.parents or right in left.parents


def covering_mount(path, table):
    candidates = [entry for entry in table
                  if entry['path'] == path or entry['path'] in path.parents]
    require(bool(candidates), 'mount_namespace_mount_alias')
    depth = max(len(entry['path'].parts) for entry in candidates)
    selected = [entry for entry in candidates if len(entry['path'].parts) == depth]
    require(len(selected) == 1, 'mount_namespace_mount_alias')  # No stacked/ambiguous view.
    return selected[0]


def filesystem_root(value):
    # mountinfo roots are filesystem-relative coordinates, not host paths to
    # resolve through symlinks or compare by string prefix.
    require(type(value) is str, 'mount_namespace_mount_alias')
    root = PurePosixPath(value)
    require(root.anchor == '/' and str(root) == value and '..' not in root.parts
            and not any(ord(char) < 32 for char in value), 'mount_namespace_mount_alias')
    return root


def validate_mount_aliases(root, covering, protected, table):
    require(covering['root'] == '/' and covering['type'] in WRITE_TYPES
            and 'rw' in covering['options'], 'mount_namespace_mount_alias')
    views = [entry for entry in table if entry['device'] == covering['device']]
    if len(views) == 1:
        return  # Original unique-device policy, unchanged for every filesystem.
    require(covering['type'] == 'tmpfs', 'mount_namespace_mount_alias')
    writable = filesystem_root(covering['root']) / root.relative_to(covering['path'])
    excluded = [writable]
    for path in protected:
        mounted = covering_mount(path, table)
        if mounted['device'] == covering['device']:
            mapped = filesystem_root(mounted['root']) / path.relative_to(mounted['path'])
            require(not overlapping(writable, mapped), 'mount_namespace_mount_alias')
            excluded.append(mapped)
    for entry in views:
        require(entry['type'] == 'tmpfs'
                and sum(other['path'] == entry['path'] for other in table) == 1,
                'mount_namespace_mount_alias')
        if entry is covering:
            continue
        subtree = filesystem_root(entry['root'])
        require(not any(overlapping(subtree, path) for path in excluded)
                and not any(overlapping(entry['path'], path) for path in protected),
                'mount_namespace_mount_alias')


def validate_roots(roots, uid, protected, table):
    require(len(roots) <= 2 and len(set(roots)) == len(roots), 'mount_namespace_write_scope')
    protected = [canonical(path, exists=False) for path in protected]
    broad = {Path(path) for path in ('/', '/tmp', '/run', '/dev/shm', '/var', '/var/www',
                                     '/var/www/origin_wallet_releases', '/home')}
    for root in roots:
        canonical(root)
        require(root.is_dir() and root not in broad
                and not any(root == Path(path) or Path(path) in root.parents
                            for path in ('/proc', '/sys', '/dev', '/etc', '/usr', '/boot')),
                'mount_namespace_write_scope')
        trusted(root.parent, directory=True)
        require(not any(root == other or root in other.parents or other in root.parents
                        for other in protected), 'mount_namespace_protected_path')
        require(not any(root in other.parents or other in root.parents
                        for other in roots if other != root), 'mount_namespace_write_scope')
        # Refuse mounted roots/subtrees, including read-only bind mounts. Each
        # approved root will get its own nonrecursive bind mount after this gate.
        require(not any(entry['path'] == root or root in entry['path'].parents for entry in table),
                'mount_namespace_nested_write_mount')
        covering = covering_mount(root, table)
        # Only disjoint tmpfs subtrees may share this device. The later
        # nonrecursive self-bind alone becomes writable; every other mount view
        # stays recursively read-only, with the full table verified afterward.
        validate_mount_aliases(root, covering, protected, table)
        validate_tree(root, uid)


def validate_descriptors(pass_fds):
    require(len(set(pass_fds)) == len(pass_fds), 'mount_namespace_descriptor')
    for fd in pass_fds:
        require(type(fd) is int and fd >= 3, 'mount_namespace_descriptor')
        info = os.fstat(fd)
        require(stat.S_ISFIFO(info.st_mode) and info.st_uid == os.geteuid()
                and not info.st_mode & 0o077
                and fcntl.fcntl(fd, fcntl.F_GETFL) & os.O_ACCMODE == os.O_RDONLY,
                'mount_namespace_descriptor')


class CapHeader(ctypes.Structure):
    _fields_ = [('version', ctypes.c_uint32), ('pid', ctypes.c_int)]


class CapData(ctypes.Structure):
    _fields_ = [('effective', ctypes.c_uint32), ('permitted', ctypes.c_uint32),
                ('inheritable', ctypes.c_uint32)]


def zero_capabilities(lib):
    header, data = CapHeader(0x20080522, 0), (CapData * 2)()
    require(lib.capget(ctypes.byref(header), data) == 0
            and all(not value for word in data
                    for value in (word.effective, word.permitted, word.inheritable)),
            'mount_namespace_capabilities')


def syscall_filter(lib):
    """No namespace/mount, process-FD, asynchronous-I/O or local IPC escape.

    x86_64 only; reject x32/other ABIs. Ordinary fork/clone descendants remain
    supported; clone3 returns ENOSYS so libc can use checked clone instead.
    TCP/IP stays available for the existing read-only database validation.
    """
    class Filter(ctypes.Structure):
        _fields_ = [('code', ctypes.c_ushort), ('jt', ctypes.c_ubyte),
                    ('jf', ctypes.c_ubyte), ('k', ctypes.c_uint32)]

    class Program(ctypes.Structure):
        _fields_ = [('len', ctypes.c_ushort), ('filter', ctypes.POINTER(Filter))]

    deny = 0x00050000 | errno.EPERM
    rules = [(0x20, 0, 0, 4), (0x15, 1, 0, 0xC000003E), (0x06, 0, 0, 0x80000000),
             (0x20, 0, 0, 0), (0x45, 0, 1, 0x40000000), (0x06, 0, 0, 0x80000000),
             (0x15, 0, 1, 435), (0x06, 0, 0, 0x00050000 | errno.ENOSYS),
             # clone: reject every namespace flag, preserve ordinary descendants.
             (0x15, 0, 4, 56), (0x20, 0, 0, 16),
             (0x45, 0, 1, 0x7E020080), (0x06, 0, 0, deny), (0x20, 0, 0, 0),
             # socket: AF_INET and AF_INET6 only; no host-local IPC brokers.
             (0x15, 0, 5, 41), (0x20, 0, 0, 16), (0x15, 2, 0, 2),
             (0x15, 1, 0, 10), (0x06, 0, 0, deny), (0x20, 0, 0, 0)]
    blocked = {
        16,  # ioctl: no device/filesystem control interface through read-only FDs
        53,  # socketpair (no inherited sockets either)
        101, 103, 154, 155, 161, 165, 166, 167, 168, 169, 172, 173,
        175, 176, 246, 248, 249, 250, 272, 298, 303, 304, 308,
        310, 311, 313, 320, 321, 323,  # process, kernel and handle interfaces
        425, 426, 427, 428, 429, 430, 431, 432, 433, 438, 442,
        29, 30, 31, 64, 65, 66, 67, 68, 69, 70, 71,  # System V IPC
    }
    for number in sorted(blocked):
        rules.extend([(0x15, 0, 1, number), (0x06, 0, 0, deny)])
    rules.append((0x06, 0, 0, 0x7FFF0000))
    filters = (Filter * len(rules))(*(Filter(*rule) for rule in rules))
    program = Program(len(rules), filters)
    require(lib.prctl(22, 2, ctypes.byref(program), 0, 0) == 0
            and lib.prctl(21, 0, 0, 0, 0) == 2, 'mount_namespace_seccomp')


def drop_privileges(lib, uid, gid, last_cap):
    require(lib.prctl(47, 4, 0, 0, 0) == 0, 'mount_namespace_capabilities')  # clear ambient
    require(lib.prctl(8, 0, 0, 0, 0) == 0, 'mount_namespace_capabilities')  # no keepcaps
    # Lock NOROOT, KEEP_CAPS=off and NO_CAP_AMBIENT_RAISE.
    require(lib.prctl(28, 227, 0, 0, 0) == 0, 'mount_namespace_securebits')
    for capability in range(last_cap + 1):
        require(lib.prctl(24, capability, 0, 0, 0) == 0, 'mount_namespace_capabilities')
    os.setgroups([])
    os.setresgid(gid, gid, gid)
    os.setresuid(uid, uid, uid)
    header, data = CapHeader(0x20080522, 0), (CapData * 2)()
    require(lib.capset(ctypes.byref(header), data) == 0, 'mount_namespace_capabilities')
    require(lib.prctl(38, 1, 0, 0, 0) == 0 and lib.prctl(39, 0, 0, 0, 0) == 1,
            'mount_namespace_no_new_privileges')
    require(lib.prctl(4, 0, 0, 0, 0) == 0, 'mount_namespace_privileges')
    syscall_filter(lib)
    require(os.getresuid() == (uid, uid, uid) and os.getresgid() == (gid, gid, gid)
            and os.getgroups() == [] and lib.prctl(27, 0, 0, 0, 0) == 227,
            'mount_namespace_privileges')
    zero_capabilities(lib)
    for capability in range(last_cap + 1):
        require(lib.prctl(23, capability, 0, 0, 0) == 0
                and lib.prctl(47, 1, capability, 0, 0) == 0, 'mount_namespace_capabilities')
    ctypes.set_errno(0)
    require(lib.unshare(0) == -1 and ctypes.get_errno() == errno.EPERM,
            'mount_namespace_seccomp')


def verify_mounts(table, roots, device_id):
    private_mounts(table)
    writable, device_mounts = [], 0
    for entry in table:
        require('nosuid' in entry['options'], 'mount_namespace_verification')
        safe_devices = entry['path'] == Path('/dev') and entry['device'] == device_id
        require('nodev' in entry['options'] or safe_devices, 'mount_namespace_verification')
        if 'ro' not in entry['options']:
            require('rw' in entry['options'] and entry['path'] in roots,
                    'mount_namespace_verification')
            writable.append(entry['path'])
        if safe_devices:
            device_mounts += 1
            require({'ro', 'nosuid', 'noexec'} <= entry['options'] and entry['type'] == 'tmpfs',
                    'mount_namespace_verification')
    require(sorted(writable) == sorted(roots) and device_mounts == 1,
            'mount_namespace_verification')


def prepare(roots, uid, pass_fds, protected, *, cwd=None):
    """Parent preflight only; returns the root child setup, never a fallback."""
    require(platform.machine() == 'x86_64' and os.geteuid() == 0,
            'mount_namespace_platform')
    require(type(uid) is int and uid > 0, 'mount_namespace_nonroot_required')
    gid = pwd.getpwuid(uid).pw_gid
    require(gid > 0, 'mount_namespace_nonroot_required')
    require(len(list(Path('/proc/self/task').iterdir())) == 1,
            'mount_namespace_single_thread_required')
    roots = tuple(Path(path) for path in roots)
    working_directory = canonical(cwd if cwd is not None else os.getcwd())
    require(working_directory.is_dir(), 'mount_namespace_working_directory')
    validate_descriptors(pass_fds)
    validate_roots(roots, uid, protected, mounts())
    namespace = Path('/proc/self/ns/mnt').stat().st_ino
    identities = {root: (root.stat().st_dev, root.stat().st_ino) for root in roots}
    last_cap = int(Path('/proc/sys/kernel/cap_last_cap').read_text())
    require(0 <= last_cap <= 63, 'mount_namespace_capabilities')

    def enter():
        lib = libc()
        require(lib.unshare(CLONE_NEWNS) == 0, 'mount_namespace_unshare')
        require(Path('/proc/self/ns/mnt').stat().st_ino != namespace, 'mount_namespace_identity')
        mount(lib, None, '/', None, MS_PRIVATE | MS_REC)
        table = mounts()
        private_mounts(table)
        validate_roots(roots, uid, protected, table)
        info_fd = os.open('/proc/self/mountinfo', os.O_RDONLY | os.O_CLOEXEC)
        try:
            # Mask all aliases of dangerous virtual filesystems, not merely
            # their conventional locations. A mounted file is not supportable.
            masks = {Path('/proc'), Path('/sys'), Path('/dev')}
            masks.update(entry['path'] for entry in table if entry['type'] in MASK_TYPES)
            covered = []
            for path in sorted(masks, key=lambda value: len(value.parts)):
                if any(parent in path.parents for parent in covered):
                    continue
                canonical(path)
                trusted(path.parent, directory=True)
                require(path.lstat().st_uid == 0 and not path.lstat().st_mode & 0o022,
                        'mount_namespace_virtual_mount')
                require(path.is_dir() and path not in roots
                        and not any(path in root.parents for root in roots),
                        'mount_namespace_virtual_mount')
                mount(lib, 'sec04-private', path, 'tmpfs', NOSUID | NOEXEC | NODEV,
                      'mode=0755,size=65536,nr_inodes=16')
                covered.append(path)
                if path == Path('/dev'):
                    for name, numbers in DEVICES.items():
                        node = path / name
                        os.mknod(node, stat.S_IFCHR | 0o600, os.makedev(*numbers))
                        node.chmod(0o666)
                        require(node.stat().st_rdev == os.makedev(*numbers),
                                'mount_namespace_devices')
            device = Path('/dev').stat().st_dev
            device_id = str(os.major(device)) + ':' + str(os.minor(device))
            for root in roots:
                mount(lib, root, root, None, MS_BIND)
            attributes(lib, '/', recursive=True, set_flags=RDONLY | NOSUID | NODEV)
            for root in roots:
                attributes(lib, root, set_flags=NOSUID | NODEV, clear_flags=RDONLY)
                require((root.stat().st_dev, root.stat().st_ino) == identities[root],
                        'mount_namespace_write_identity')
                validate_tree(root, uid)
            attributes(lib, '/dev', set_flags=RDONLY | NOSUID | NOEXEC, clear_flags=NODEV)
            verify_mounts(mounts(info_fd), roots, device_id)
            require(all(not list(path.iterdir()) for path in covered if path != Path('/dev')),
                    'mount_namespace_virtual_mount')
            # Popen changes cwd before preexec. Re-resolve it after self-bind
            # mounts so relative Composer writes use the approved writable view,
            # rather than the covered, now read-only original mount.
            os.chdir(working_directory)
            drop_privileges(lib, uid, gid, last_cap)
            verify_mounts(mounts(info_fd), roots, device_id)
        finally:
            os.close(info_fd)

    return enter
