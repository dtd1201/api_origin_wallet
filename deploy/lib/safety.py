"""Shared SEC04 deployment primitives. No operational work occurs on import.

All subprocess output is private unless a caller explicitly parses a bounded,
non-secret machine response. Never include caught exception text in diagnostics.
"""
from __future__ import annotations

import contextlib
import ctypes
import datetime as dt
import fcntl
import getpass
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import pwd
import platform
import re
import resource
import shutil
import signal
import stat
import subprocess
import tarfile
import tempfile
import time
import warnings


class Refusal(Exception):
    pass


def failure_code(error):
    if isinstance(error, Refusal) and re.fullmatch(r'[a-z][a-z0-9_]{2,80}', str(error)):
        return str(error)
    return 'operation_failed'


def require(condition, name):
    if not condition:
        raise Refusal(name)


def digest(path):
    result = hashlib.sha256()
    with open_regular(path, "rb") as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            result.update(block)
    return result.hexdigest()


def open_regular(path, mode="rb"):
    flags = os.O_RDONLY if mode == "rb" else os.O_WRONLY | os.O_CREAT | os.O_EXCL
    fd = os.open(path, flags | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600)
    try:
        require(stat.S_ISREG(os.fstat(fd).st_mode), "regular_file_required")
        return os.fdopen(fd, mode)
    except BaseException:
        os.close(fd)
        raise


def canonical(path, exists=True):
    p = Path(path)
    require(p.is_absolute() and str(p) == str(PurePosixPath(str(p))), "absolute_path_required")
    require(".." not in p.parts and "\n" not in str(p), "unsafe_path")
    require(p.resolve(strict=exists) == p, "symlink_path_rejected")
    return p


def trusted(path, directory=False):
    p = canonical(path)
    for part in (p, *p.parents):
        s = part.lstat()
        require(s.st_uid == 0 and not s.st_mode & 0o022, "root_control_required")
    require(p.is_dir() if directory else p.is_file(), "trusted_path_type")
    return p


def read_json(path, root_control=False):
    if root_control:
        trusted(path)
        require(Path(path).stat().st_mode & 0o077 == 0, "private_json_required")
    with open_regular(path) as stream:
        return json.load(stream, object_pairs_hook=unique_object)


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, "duplicate_json_key")
        result[key] = value
    return result


def write_json(path, data, replace=False):
    path = Path(path)
    fd, name = tempfile.mkstemp(prefix=".state-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as stream:
            json.dump(data, stream, sort_keys=True, indent=2)
            stream.write("\n")
            stream.flush()
            os.fsync(stream.fileno())
        if replace:
            require(not path.is_symlink(), "state_symlink")
            os.replace(name, path)
        else:
            os.link(name, path, follow_symlinks=False)
        sync_directory(path.parent)
    finally:
        Path(name).unlink(missing_ok=True)


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def clean_environment(extra=None):
    # No inherited DB/provider secrets, PHP configuration, cache paths, GPG agent,
    # Composer configuration or shell startup files enter a child process.
    result = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LANG": "C.UTF-8",
              "HOME": "/nonexistent", "COMPOSER_ALLOW_SUPERUSER": "0"}
    result.update(extra or {})
    return result


def restrict_filesystem_writes(roots):
    """Linux Landlock ABI >=3; writes only, with no network isolation claim.

    Called in the child before exec. Existing private stdout/stderr descriptors
    remain usable. Unsupported kernels fail closed, without a silent fallback.
    """
    require(platform.machine() in {'x86_64', 'aarch64'}, 'landlock_architecture')
    libc = ctypes.CDLL(None, use_errno=True)
    libc.syscall.restype = ctypes.c_long
    require(libc.syscall(444, 0, 0, 1) >= 3, 'landlock_abi3_required')
    handled = (1 << 1) | sum(1 << bit for bit in range(4, 15))

    class Ruleset(ctypes.Structure):
        _fields_ = [('handled_access_fs', ctypes.c_uint64)]

    class PathRule(ctypes.Structure):
        _pack_ = 1
        _fields_ = [('allowed_access', ctypes.c_uint64), ('parent_fd', ctypes.c_int32)]

    rule = Ruleset(handled)
    ruleset_fd = libc.syscall(444, ctypes.byref(rule), ctypes.sizeof(rule), 0)
    require(ruleset_fd >= 0, 'landlock_ruleset')
    try:
        for root in roots:
            fd = os.open(root, os.O_PATH | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC)
            try:
                entry = PathRule(handled, fd)
                require(libc.syscall(445, ruleset_fd, 1, ctypes.byref(entry), 0) == 0, 'landlock_path_rule')
            finally:
                os.close(fd)
        require(libc.prctl(38, 1, 0, 0, 0) == 0, 'landlock_no_new_privileges')
        require(libc.syscall(446, ruleset_fd, 0) == 0, 'landlock_restriction')
    finally:
        os.close(ruleset_fd)


def confinement_backend(value):
    require(type(value) is str and value in {'landlock', 'mount_namespace'}, 'confinement_backend_required')
    return value


class Runner:
    def __init__(self, backend, *, protected_paths=()):
        self.backend = confinement_backend(backend)
        self.protected_paths = tuple(protected_paths)

    def run(self, argv, *, uid=None, cwd=None, extra=None, timeout=120,
            capture=False, pass_fds=(), write_roots=None):
        kwargs = {}
        if write_roots is not None:
            if self.backend == 'landlock':
                kwargs['preexec_fn'] = lambda: restrict_filesystem_writes(write_roots)
            else:
                # Setup needs root; it drops IDs/groups/capabilities itself only
                # after the private boundary is complete and verified.
                from mount_namespace import prepare
                kwargs['preexec_fn'] = prepare(write_roots, uid, pass_fds,
                                               self.protected_paths, cwd=cwd)
        if uid is not None and not (write_roots is not None and self.backend == 'mount_namespace'):
            account = pwd.getpwuid(uid)
            kwargs.update(user=uid, group=account.pw_gid, extra_groups=[])
        with contextlib.ExitStack() as streams:
            # Validate the actual descriptor, then reuse it for every null sink.
            # A misplaced regular file or symlink named /dev/null must never
            # become an inherited writable path outside the approved roots.
            null_fd = os.open(os.devnull, os.O_RDWR | os.O_NOFOLLOW | os.O_CLOEXEC)
            streams.callback(os.close, null_fd)
            null_info = os.fstat(null_fd)
            require(stat.S_ISCHR(null_info.st_mode) and null_info.st_uid == 0
                    and null_info.st_rdev == os.makedev(1, 3), 'protected_null_device_required')
            output_fd = os.memfd_create('sec04-output', os.MFD_CLOEXEC) if capture else os.dup(null_fd)
            output = streams.enter_context(os.fdopen(output_fd, 'w+b'))
            if capture:
                os.fchmod(output_fd, 0o600)
            try:
                proc = subprocess.Popen([str(a) for a in argv], cwd=cwd,
                                        env=clean_environment(extra), stdin=null_fd,
                                        stdout=output, stderr=null_fd, close_fds=True,
                                        start_new_session=True, pass_fds=pass_fds, **kwargs)
            except subprocess.SubprocessError:
                # preexec failure never executes the target; do not retry it or
                # expose Python's internal exception/diagnostic buffers.
                raise Refusal('confinement_setup_failed') from None
            try:
                code = proc.wait(timeout=timeout)
            except BaseException:
                os.killpg(proc.pid, signal.SIGKILL)
                proc.wait()
                raise Refusal("child_interrupted_or_timed_out") from None
            if code != 0 and capture and len(argv) >= 6:
                if str(argv[5]).endswith('/update_dotenv.php'):
                    allowed = ('dotenv_invalid_input', 'dotenv_parser_alignment', 'dotenv_duplicate_variable', 'dotenv_invalid_literal', 'dotenv_updated_value_mismatch', 'dotenv_unrelated_value_changed', 'dotenv_invalid_runtime_user', 'dotenv_invalid_capture_descriptor', 'dotenv_capture_write_failed', 'dotenv_unclassified')
                    if output.tell() <= 128:
                        output.seek(0)
                        marker = output.read(128)
                        for diagnostic in allowed:
                            expected = (
                                "SEC06_DIAGNOSTIC:" + diagnostic + "\n"
                            ).encode("ascii")
                            if marker == expected:
                                raise Refusal(diagnostic) from None
            require(code == 0, "child_failed")
            if capture:
                require(output.tell() <= 4 * 1024 * 1024, "child_output_limit")
                output.seek(0)
                return output.read()
        return b""


@contextlib.contextmanager
def lock_file(path, existing=False):
    flags = os.O_RDWR | os.O_NOFOLLOW | os.O_CLOEXEC
    if not existing:
        flags |= os.O_CREAT
    fd = os.open(path, flags, 0o600)
    try:
        s = os.fstat(fd)
        require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1, "lock_file_type")
        if existing:
            parent = Path(path).parent.stat()
            require(s.st_uid == 0 and not s.st_mode & 0o007 and parent.st_uid == 0
                    and (not parent.st_mode & 0o022 or parent.st_mode & stat.S_ISVTX),
                    "stable_existing_scheduler_lock_required")
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Refusal("lock_busy") from None
        current = os.stat(path, follow_symlinks=False)
        require((current.st_dev, current.st_ino) == (s.st_dev, s.st_ino), "lock_identity_changed")
        yield fd
    finally:
        os.close(fd)


def tmpfs(path):
    path = canonical(path)
    best = (0, "")
    for line in Path("/proc/self/mountinfo").read_text().splitlines():
        left, right = line.split(" - ", 1)
        mount = left.split()[4]
        mount = re.sub(r"\\([0-7]{3})", lambda m: chr(int(m[1], 8)), mount)
        p = Path(mount)
        if path == p or p in path.parents:
            if len(str(p)) > best[0]:
                best = (len(str(p)), right.split()[0])
    require(best[1] == "tmpfs", "tmpfs_required")
    return path


@contextlib.contextmanager
def ram_directory(parent, uid=None):
    parent = tmpfs(parent)
    path = Path(tempfile.mkdtemp(prefix="origin-sec04-", dir=parent))
    os.chmod(path, 0o700)
    if uid is not None:
        os.chown(path, uid, pwd.getpwuid(uid).pw_gid)
    try:
        yield path
    finally:
        shutil.rmtree(path)


def secret(prompt, fd=None):
    if fd is not None:
        s = os.fstat(fd)
        require((stat.S_ISFIFO(s.st_mode) or stat.S_ISSOCK(s.st_mode))
                and s.st_uid == os.geteuid() and s.st_mode & 0o077 == 0, "protected_pipe_required")
        with os.fdopen(os.dup(fd), "rb") as stream:
            value = stream.readline(4097).rstrip(b"\r\n")
    else:
        try:
            # A buffered r+ stream requires seeking, which terminals do not
            # support. getpass owns the terminal read/echo-restoration logic.
            # Opening the prompt stream first also requires a controlling tty.
            with open("/dev/tty", "w") as tty, warnings.catch_warnings():
                warnings.simplefilter("error", getpass.GetPassWarning)
                value = getpass.getpass(prompt, stream=tty).encode()
        except (OSError, getpass.GetPassWarning):
            # Never permit getpass's visible-input fallback or expose OS text.
            raise Refusal("secret_terminal_unavailable") from None
    require(0 < len(value) <= 4096 and b"\n" not in value and b"\x00" not in value,
            "secret_input_invalid")
    return value


@contextlib.contextmanager
def secret_pipe(value):
    require(0 < len(value) <= 4095, 'secret_pipe_size')
    read_fd, write_fd = os.pipe2(os.O_CLOEXEC)
    try:
        os.write(write_fd, value + b"\n")
        os.close(write_fd)
        write_fd = -1
        yield read_fd
    finally:
        os.close(read_fd)
        if write_fd >= 0:
            os.close(write_fd)


def approval_token(value):
    require(bool(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.:-]{2,100}", value or "")),
            "approval_reference_required")
    return value


def confirm(message, expected):
    with open("/dev/tty", "r+") as tty:
        tty.write(message + "\nType " + expected + ": ")
        tty.flush()
        require(tty.readline().rstrip("\n") == expected, "operator_confirmation_required")


def relative_file(value):
    p = PurePosixPath(value)
    require(bool(value) and bool(p.parts) and value not in {'.', '..'}
            and not p.is_absolute() and ".." not in p.parts
            and str(p) == value and not any(ord(c) < 32 for c in value), "unsafe_relative_path")
    return p


def archive_members(archive, *, package=True, max_bytes=4 * 1024**3):
    """Validate all headers before extraction. Never use extractall()."""
    members, seen, total = [], {}, 0
    for member in archive:
        name = member.name.rstrip("/") if member.isdir() else member.name
        p = relative_file(name)
        require(name not in seen and len(seen) < 100000, "archive_duplicate_or_limit")
        seen[name] = member.isdir()
        require(member.isfile() or member.isdir(), "archive_link_or_special_file")
        require(not member.mode & 0o7000 and member.size >= 0, "archive_mode_or_size")
        if package:
            require(not any(part.startswith(".env") for part in p.parts), "archive_environment_file")
            require(p.parts[0] not in {"storage", ".git", "node_modules"}, "archive_forbidden_tree")
            require(not (p.parts[:2] == ("bootstrap", "cache") and member.isfile()
                         and p.name != ".gitignore"), "archive_prebuilt_cache")
            require(not (p.parts[:2] == ("public", "storage")), "archive_public_storage")
        total += member.size
        require(total <= max_bytes, "archive_expansion_limit")
        members.append(member)
    for name in seen:
        for parent in PurePosixPath(name).parents:
            require(str(parent) not in seen or seen[str(parent)], 'archive_parent_not_directory')
    require(bool(members), "archive_empty")
    return members


def extract_package(package, destination, expected_digest):
    require(bool(re.fullmatch(r"[0-9a-f]{64}", expected_digest)), "trusted_digest_required")
    # Hold the same inode through verification and extraction; do not reopen it.
    with open_regular(package) as source:
        h = hashlib.sha256()
        for block in iter(lambda: source.read(1024 * 1024), b""):
            h.update(block)
        require(h.hexdigest() == expected_digest, "package_digest")
        source.seek(0)
        with tarfile.open(fileobj=source, mode="r:*") as archive:
            members = archive_members(archive)
            Path(destination).mkdir(mode=0o750)
            for member in members:
                target = Path(destination) / member.name.rstrip("/")
                target.parent.mkdir(mode=0o750, parents=True, exist_ok=True)
                if member.isdir():
                    target.mkdir(mode=0o750, exist_ok=True)
                else:
                    with archive.extractfile(member) as src, open_regular(target, "wb") as dst:
                        shutil.copyfileobj(src, dst)
                    os.chmod(target, 0o750 if member.mode & 0o111 else 0o640)


def tree_identity(root):
    """Code, ciphertext, cache and links; shared data is never traversed."""
    h = hashlib.sha256()
    for here, dirs, files in os.walk(root, followlinks=False):
        dirs.sort()
        for name in sorted(dirs + files):
            path = Path(here) / name
            rel = path.relative_to(root).as_posix()
            s = path.lstat()
            h.update((rel + "\0" + oct(s.st_mode & 0o7777) + ":" + str(s.st_uid)
                      + ":" + str(s.st_gid) + "\0").encode())
            if stat.S_ISLNK(s.st_mode):
                h.update(os.readlink(path).encode())
            elif stat.S_ISREG(s.st_mode):
                h.update(digest(path).encode())
            else:
                require(stat.S_ISDIR(s.st_mode), "release_special_file")
    return h.hexdigest()


def check_release_links(root, storage):
    root, storage = Path(root), Path(storage)
    for here, dirs, files in os.walk(root, followlinks=False):
        for name in dirs + files:
            p = Path(here) / name
            if p.is_symlink():
                rel = p.relative_to(root).as_posix()
                allowed = {"storage": storage, "public/storage": storage / "app/public"}
                require(rel in allowed and p.resolve() == allowed[rel].resolve(), "release_unexpected_link")


def no_plaintext(root):
    for here, dirs, files in os.walk(root, followlinks=False):
        dirs[:] = [d for d in dirs if not (Path(here) / d).is_symlink()]
        for name in dirs + files:
            if name.startswith(".env"):
                require(name in {".env.encrypted", ".env.previous.encrypted", ".env.example"}
                        and not (Path(here) / name).is_symlink(), "plaintext_environment_present")


def private_copy(source, destination, uid=0, gid=0):
    with open_regular(source) as src, open_regular(destination, "wb") as dst:
        shutil.copyfileobj(src, dst)
        dst.flush()
        os.fsync(dst.fileno())
    os.chown(destination, uid, gid)
    os.chmod(destination, 0o600)


def now():
    return dt.datetime.now(dt.timezone.utc).isoformat()


def harden_process():
    os.umask(0o077)
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, lambda signum, frame: (_ for _ in ()).throw(Refusal("interrupted")))
