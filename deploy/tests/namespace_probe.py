"""Synthetic unprivileged target program, passed as Python -c source by tests.

No application bootstrap, services, database, external network or real secrets.
Errors exit nonzero without printing exception messages or argument values.
"""
import ctypes
import errno
import os
from pathlib import Path
import pwd
import subprocess
import sys


def main():
    mode, cache_name, denied_name, number = sys.argv[1:5]
    cache, denied = Path(cache_name), Path(denied_name)
    lib = ctypes.CDLL(None, use_errno=True)
    lib.syscall.restype = ctypes.c_long

    def readonly(path):
        try:
            with open(path, 'wb') as stream:
                stream.write(b'MUST_BE_DENIED')
        except OSError as error:
            assert error.errno == errno.EROFS
        else:
            raise AssertionError()

    def privileges():
        assert os.getresuid() == (int(number),) * 3
        assert os.getresgid() == (pwd.getpwuid(int(number)).pw_gid,) * 3 and os.getgid() > 0
        assert os.getgroups() == []
        assert lib.prctl(39, 0, 0, 0, 0) == 1
        assert lib.prctl(21, 0, 0, 0, 0) == 2
        assert lib.prctl(27, 0, 0, 0, 0) == 227

        class Header(ctypes.Structure):
            _fields_ = [('version', ctypes.c_uint32), ('pid', ctypes.c_int)]

        class Data(ctypes.Structure):
            _fields_ = [('effective', ctypes.c_uint32), ('permitted', ctypes.c_uint32),
                        ('inheritable', ctypes.c_uint32)]

        header, data = Header(0x20080522, 0), (Data * 2)()
        assert lib.capget(ctypes.byref(header), data) == 0
        assert all(value == 0 for word in data for value in
                   (word.effective, word.permitted, word.inheritable))
        for capability in range(64):
            ctypes.set_errno(0)
            bound = lib.prctl(23, capability, 0, 0, 0)
            if bound == -1:
                assert ctypes.get_errno() == errno.EINVAL
                break
            assert bound == 0
            assert lib.prctl(47, 1, capability, 0, 0) == 0
        else:
            raise AssertionError()

    if mode == 'ready':
        privileges()
    elif mode == 'write':
        (cache / 'target-executed').write_bytes(b'SYNTHETIC CACHE')
    elif mode == 'composer':
        Path('target-executed').write_bytes(b'SYNTHETIC DEPENDENCIES')
        (denied / 'composer-temporary').write_bytes(b'SYNTHETIC COMPOSER HOME')
        readonly(Path(sys.argv[5]))
    elif mode == 'deny':
        readonly(denied)
    elif mode == 'disjoint_subtree':
        privileges()
        (cache / 'target-executed').write_bytes(b'SYNTHETIC CACHE')
        readonly(denied)
        for name in sys.argv[5:]:
            readonly(Path(name))
    elif mode == 'readonly':
        readonly(denied)
        readonly(cache / 'target-executed')
    elif mode == 'symlink':
        (cache / 'escape').symlink_to(denied)
        readonly(cache / 'escape')
    elif mode == 'descriptor_closed':
        try:
            os.write(int(number), b'MUST_BE_DENIED')
        except OSError as error:
            assert error.errno == errno.EBADF
        else:
            raise AssertionError()
    elif mode == 'privileges':
        privileges()
        for operation in [lambda: os.setuid(0), lambda: os.setgid(0), lambda: os.setgroups([0])]:
            try:
                operation()
            except PermissionError:
                pass
            else:
                raise AssertionError()
    elif mode == 'escape':
        # Even unshare(0), which ordinarily needs no privilege, must be filtered.
        for operation in [lambda: lib.unshare(0), lambda: lib.unshare(0x10000000),
                          lambda: lib.syscall(308, -1, 0),
                          lambda: lib.mount(None, b'/', None, 32, None),
                          lambda: lib.syscall(442, -100, b'/', 0, 0, 0),
                          lambda: lib.syscall(438, -1, -1, 0),
                          lambda: lib.syscall(425, 0, 0),
                          lambda: lib.syscall(16, 0, 0, 0),
                          lambda: lib.syscall(41, 1, 1, 0)]:
            ctypes.set_errno(0)
            assert operation() == -1 and ctypes.get_errno() == errno.EPERM
        ctypes.set_errno(0)
        assert lib.syscall(435, 0, 0) == -1 and ctypes.get_errno() == errno.ENOSYS
    elif mode == 'descendant':
        program = ('import errno,pathlib,sys; p=pathlib.Path(sys.argv[1]); '
                   'q=pathlib.Path(sys.argv[2]); q.write_bytes(b"SYNTHETIC CHILD"); '
                   '\ntry:\n p.write_bytes(b"MUST_BE_DENIED")'
                   '\nexcept OSError as e:\n assert e.errno == errno.EROFS'
                   '\nelse:\n raise AssertionError()')
        result = subprocess.run(['/usr/bin/python3', '-I', '-B', '-c', program,
                                 denied, cache / 'descendant-executed'],
                                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                                stderr=subprocess.DEVNULL, close_fds=True)
        assert result.returncode == 0
    elif mode == 'virtual':
        assert list(Path('/proc').iterdir()) == []
        assert list(Path('/sys').iterdir()) == []
        assert {path.name for path in Path('/dev').iterdir()} == {'null', 'zero', 'random', 'urandom'}
        with open('/dev/null', 'wb') as stream:
            stream.write(b'SYNTHETIC')
    elif mode == 'masked_alias':
        assert list(denied.iterdir()) == []
    elif mode == 'secret':
        synthetic = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'
        assert os.read(int(number), 4096).rstrip(b'\n') == synthetic
        os.write(1, synthetic)
        os.write(2, synthetic)
    else:
        raise AssertionError()
    return 0


try:
    outcome = main()
except BaseException:
    outcome = 1
sys.exit(outcome)
