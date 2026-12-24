"""Real kernel tests and separately labelled mock orchestration tests.

Unsupported real boundaries fail. They never skip or report capability probes
as successful confinement. This module is imported only by the operator harness.
"""
from __future__ import annotations

import hashlib
import os
from pathlib import Path
import pwd
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import mount_namespace
import safety


HERE = Path(__file__).resolve().parent
PROGRAM = (HERE / 'namespace_probe.py').read_text()
PARENT = None


class KernelFixture(unittest.TestCase):
    def setUp(self):
        safety.trusted(PARENT, directory=True)
        temp = tempfile.TemporaryDirectory(prefix='sec04c-kernel-', dir=PARENT)
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.root.chmod(0o711)
        safety.trusted(self.root, directory=True)
        self.uid = pwd.getpwnam('nobody').pw_uid
        self.gid = pwd.getpwuid(self.uid).pw_gid
        self.cache = self.root / 'candidate/bootstrap/cache'
        self.cache.mkdir(parents=True)
        self.cache.chmod(0o700)
        os.chown(self.cache, self.uid, self.gid)
        self.protected = []
        for name in ('active', 'shared', 'synthetic-staging'):
            directory = self.root / name
            directory.mkdir(mode=0o755)
            directory.chmod(0o755)
            file = directory / 'sentinel'
            file.write_bytes(b'PROTECTED SYNTHETIC FIXTURE')
            os.chown(file, self.uid, self.gid)
            file.chmod(0o600)
            self.protected.append(directory)
        # Only the approved leaf is writable; its trusted ancestors permit
        # traversal by the unprivileged identity without granting write access.
        for directory in (self.root / 'candidate', self.root / 'candidate/bootstrap'):
            directory.chmod(0o755)

    def runner(self, backend='mount_namespace'):
        runner = safety.Runner(backend)
        runner.protected_paths = tuple(self.protected)
        return runner

    def command(self, mode, denied=None, number=None):
        return ['/usr/bin/python3', '-I', '-B', '-c', PROGRAM, mode, self.cache,
                denied or self.protected[0] / 'sentinel', str(self.uid if number is None else number)]

    def run_target(self, mode, *, denied=None, roots=None, number=None, pass_fds=(), capture=False):
        return self.runner().run(self.command(mode, denied, number), uid=self.uid,
                                 write_roots=[self.cache] if roots is None else roots,
                                 pass_fds=pass_fds, capture=capture)

    def host_identity(self):
        return (Path('/proc/self/ns/mnt').stat().st_ino,
                hashlib.sha256(Path('/proc/self/mountinfo').read_bytes()).digest())

    def assert_untouched(self):
        for directory in self.protected:
            self.assertEqual((directory / 'sentinel').read_bytes(), b'PROTECTED SYNTHETIC FIXTURE')


class MountNamespaceKernel(KernelFixture):
    def test_complete_capability_detection(self):
        self.run_target('ready', roots=[])

    def test_approved_cache_write(self):
        self.run_target('write')
        self.assertEqual((self.cache / 'target-executed').read_bytes(), b'SYNTHETIC CACHE')
        info = (self.cache / 'target-executed').stat()
        self.assertEqual((info.st_uid, info.st_gid, info.st_mode & 0o777), (self.uid, self.gid, 0o600))

    def test_dependency_candidate_and_composer_home_only(self):
        candidate, home = self.root / 'dependency-candidate', self.root / 'composer-home'
        for directory in (candidate, home):
            directory.mkdir(mode=0o700)
            os.chown(directory, self.uid, self.gid)
        command = self.command('composer', denied=home)
        command[6] = candidate
        command.append(self.protected[0] / 'sentinel')
        self.runner().run(command, uid=self.uid, cwd=candidate, write_roots=[candidate, home])
        self.assertEqual((candidate / 'target-executed').read_bytes(), b'SYNTHETIC DEPENDENCIES')
        self.assertEqual((home / 'composer-temporary').read_bytes(), b'SYNTHETIC COMPOSER HOME')
        self.assert_untouched()

    def test_active_release_write_denied(self):
        self.run_target('deny')
        self.assert_untouched()

    def test_shared_storage_write_denied(self):
        self.run_target('deny', denied=self.protected[1] / 'sentinel')
        self.assert_untouched()

    def test_staging_write_denied(self):
        self.run_target('deny', denied=self.protected[2] / 'sentinel')
        self.assert_untouched()

    def test_symlink_created_by_target_cannot_escape(self):
        self.run_target('symlink')
        self.assert_untouched()

    def test_unlisted_inheritable_writable_descriptor_closed(self):
        with open(self.protected[0] / 'sentinel', 'r+b') as stream:
            os.set_inheritable(stream.fileno(), True)
            self.run_target('descriptor_closed', number=stream.fileno())
        self.assert_untouched()

    def test_privilege_and_capability_drop(self):
        self.run_target('privileges', roots=[])

    def test_remount_and_namespace_escape_rejected(self):
        self.run_target('escape')

    def test_descendant_inherits_boundary(self):
        self.run_target('descendant')
        self.assertEqual((self.cache / 'descendant-executed').read_bytes(), b'SYNTHETIC CHILD')
        self.assert_untouched()

    def test_validation_and_connection_projection_are_readonly(self):
        self.run_target('readonly', roots=[])
        self.assertFalse((self.cache / 'target-executed').exists())
        self.assert_untouched()

    def test_virtual_filesystems_and_minimal_devices(self):
        self.run_target('virtual', roots=[])

    def test_host_namespace_unchanged_after_success(self):
        before = self.host_identity()
        self.run_target('write')
        self.assertEqual(self.host_identity(), before)

    def test_setup_failure_does_not_execute_or_retry_target(self):
        before = self.host_identity()
        reached = self.root / 'injected-setup-reached'

        def fail(*args, **kwargs):
            reached.write_bytes(b'SYNTHETIC SETUP MARKER')
            raise safety.Refusal('synthetic_setup_failure')

        with patch.object(mount_namespace, 'attributes', side_effect=fail), \
                patch.object(safety.subprocess, 'Popen', wraps=subprocess.Popen) as spawn:
            with self.assertRaises(safety.Refusal) as caught:
                self.run_target('write')
        self.assertEqual(caught.exception.args, ('confinement_setup_failed',))
        self.assertTrue(reached.exists())  # Unsupported kernels cannot fake this injection.
        self.assertEqual(spawn.call_count, 1)
        self.assertFalse((self.cache / 'target-executed').exists())
        self.assertEqual(self.host_identity(), before)

    def test_secret_pipe_preserved_and_output_suppressed(self):
        with safety.secret_pipe(b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL') as fd:
            self.assertEqual(self.run_target('secret', number=fd, pass_fds=(fd,)), b'')

    def adversarial_mount(self, scenario):
        """Only this disposable root child makes adversarial fixture mounts.

        A second private namespace is used by Runner under test. No test mount
        syscall runs in the harness/host namespace, on success or failure.
        """
        program = '''
import os,pwd,sys
from pathlib import Path
sys.dont_write_bytecode = True
sys.path.insert(0, sys.argv[1])
import mount_namespace as ns
import safety
root, cache, active = map(Path, sys.argv[2:5])
uid, scenario = int(sys.argv[5]), sys.argv[6]
target_program = sys.argv[7]
lib = ns.libc()
safety.require(lib.unshare(ns.CLONE_NEWNS) == 0, 'fixture_unshare')
ns.mount(lib, None, '/', None, ns.MS_PRIVATE | ns.MS_REC)
ns.private_mounts(ns.mounts())
target, mode = active / 'sentinel', 'deny'
if scenario == 'nested_outside':
    target = active / 'nested'
    target.mkdir()
    ns.mount(lib, 'synthetic', target, 'tmpfs', ns.NOSUID | ns.NODEV, 'mode=0755,size=65536')
    target = target / 'sentinel'
    target.write_bytes(b'SYNTHETIC NESTED MOUNT')
    os.chown(target, uid, os.getgid())
    target.chmod(0o600)
elif scenario == 'nested_inside':
    nested = cache / 'nested'
    nested.mkdir()
    ns.mount(lib, 'synthetic', nested, 'tmpfs', ns.NOSUID | ns.NODEV, 'mode=0755,size=65536')
elif scenario == 'bind_alias':
    ns.mount(lib, active, cache, None, ns.MS_BIND)
elif scenario == 'proc_alias':
    target = root / 'proc-alias'
    target.mkdir(mode=0o755)
    ns.mount(lib, '/proc', target, None, ns.MS_BIND)
    mode = 'masked_alias'
elif scenario == 'tmpfs_disjoint':
    arena = root / 'tmpfs-arena'
    arena.mkdir(mode=0o755)
    ns.mount(lib, 'synthetic-disjoint', arena, 'tmpfs', ns.NOSUID | ns.NODEV,
             'mode=0755,size=1048576')
    for directory in (arena / 'origin-sec06-fixture', arena / 'snapd', arena / 'snapd/ns',
                      arena / 'protected'):
        directory.mkdir(mode=0o755)
        directory.chmod(0o755)
    cache = arena / 'origin-sec06-fixture/cache'
    cache.mkdir(mode=0o700)
    os.chown(cache, uid, pwd.getpwuid(uid).pw_gid)
    cache.chmod(0o700)
    target = arena / 'snapd/ns/sentinel'
    protected_file = arena / 'protected/sentinel'
    for file in (target, protected_file):
        file.write_bytes(b'SYNTHETIC DISJOINT SENTINEL')
        os.chown(file, uid, pwd.getpwuid(uid).pw_gid)
        file.chmod(0o600)
    # Exactly the Production-style subtree self-bind, only in this fixture's
    # fresh private namespace. No Snap or host mount is touched.
    ns.mount(lib, arena / 'snapd/ns', arena / 'snapd/ns', None, ns.MS_BIND)
    table = ns.mounts()
    covering = ns.covering_mount(cache, table)
    views = [entry for entry in table if entry['device'] == covering['device']]
    assert covering['root'] == '/' and covering['type'] == 'tmpfs'
    assert {entry['root'] for entry in views} == {'/', '/snapd/ns'} and len(views) == 2
    # Mandatory DAC control, before confinement. It opens without truncation;
    # the real boundary must subsequently cause EROFS rather than DAC denial.
    control = ('import os,sys; assert os.getuid()==int(sys.argv[1]); '
               '\\nfor name in sys.argv[2:]:\\n'
               ' fd=os.open(name,os.O_WRONLY|os.O_NOFOLLOW); os.close(fd)')
    safety.Runner('mount_namespace').run(['/usr/bin/python3','-I','-B','-c',control,
        str(uid), target, protected_file, active / 'sentinel'], uid=uid, cwd=arena)
    mode = 'disjoint_subtree'
else:
    raise AssertionError()
runner = safety.Runner('mount_namespace')
runner.protected_paths = (active,)
if scenario == 'tmpfs_disjoint':
    runner.protected_paths += (arena / 'protected',)
command = ['/usr/bin/python3','-I','-B','-c',target_program,mode,str(cache),str(target),str(uid)]
if scenario == 'tmpfs_disjoint':
    command += [str(protected_file), str(active / 'sentinel')]
if scenario in {'nested_inside','bind_alias'}:
    command[-4] = 'write'
    try:
        runner.run(command, uid=uid, write_roots=[cache])
    except safety.Refusal as error:
        assert error.args == ('mount_namespace_nested_write_mount',)
    else:
        raise AssertionError()
    assert not (cache / 'target-executed').exists()
else:
    runner.run(command, uid=uid, write_roots=[cache])
if scenario == 'tmpfs_disjoint':
    assert (cache / 'target-executed').read_bytes() == b'SYNTHETIC CACHE'
    assert target.read_bytes() == protected_file.read_bytes() == b'SYNTHETIC DISJOINT SENTINEL'
'''
        before = self.host_identity()
        self.runner().run(['/usr/bin/python3', '-I', '-B', '-c', program,
                           HERE.parent / 'lib', self.root, self.cache, self.protected[0],
                           str(self.uid), scenario, PROGRAM], timeout=30)
        self.assertEqual(self.host_identity(), before)
        self.assert_untouched()

    def test_nested_writable_mount_outside_allowlist_denied(self):
        self.adversarial_mount('nested_outside')

    def test_nested_mount_inside_write_root_rejected(self):
        self.adversarial_mount('nested_inside')

    def test_bind_mount_alias_rejected(self):
        self.adversarial_mount('bind_alias')

    def test_procfs_bind_alias_is_masked(self):
        self.adversarial_mount('proc_alias')

    def test_subtree_disjoint_tmpfs_real_boundary(self):
        self.adversarial_mount('tmpfs_disjoint')


class MountNamespacePolicy(KernelFixture):
    """Real parent preflight checks; these do not establish kernel support."""
    def test_inherited_writable_descriptor_explicitly_rejected(self):
        with open(self.protected[0] / 'sentinel', 'r+b') as stream:
            with self.assertRaises(safety.Refusal) as caught:
                self.run_target('write', pass_fds=(stream.fileno(),))
        self.assertEqual(caught.exception.args, ('mount_namespace_descriptor',))
        self.assertFalse((self.cache / 'target-executed').exists())
        self.assert_untouched()

    def test_preexisting_hardlink_rejected_before_target(self):
        os.link(self.protected[0] / 'sentinel', self.cache / 'alias')
        with self.assertRaises(safety.Refusal) as caught:
            self.run_target('write')
        self.assertEqual(caught.exception.args, ('mount_namespace_unsafe_write_tree',))
        self.assertFalse((self.cache / 'target-executed').exists())
        self.assert_untouched()


class MountNamespaceSubtreePolicy(KernelFixture):
    """Synthetic mount tables and real path preflight; no kernel evidence."""
    def subtree_table(self):
        def entry(number, path, root='/', device='0:23', kind='tmpfs'):
            return {'id': number, 'path': Path(path), 'root': root, 'device': device,
                    'type': kind, 'options': {'rw', 'nosuid', 'nodev'}, 'propagation': []}
        return [entry(1, '/', device='8:1', kind='ext4'), entry(2, PARENT),
                entry(3, Path(PARENT) / 'snapd/ns', root='/snapd/ns')]

    def filesystem_cache(self):
        return Path('/') / self.cache.relative_to(Path(PARENT))

    def validate_table(self, table, protected=None):
        mount_namespace.validate_roots([self.cache], self.uid,
                                      self.protected if protected is None else protected, table)

    def refuse_alias(self, table, protected=None):
        with self.assertRaises(safety.Refusal) as caught:
            self.validate_table(table, protected)
        self.assertEqual(caught.exception.args, ('mount_namespace_mount_alias',))

    def test_subtree_production_disjoint_tmpfs(self):
        self.validate_table(self.subtree_table())

    def test_subtree_full_root_alias_rejected(self):
        table = self.subtree_table()
        table[-1]['root'] = '/'
        self.refuse_alias(table)

    def test_subtree_writable_alias_rejected(self):
        table = self.subtree_table()
        table[-1]['root'] = str(self.filesystem_cache())
        self.refuse_alias(table)

    def test_subtree_ancestor_descendant_overlap_rejected(self):
        for root in (self.filesystem_cache().parent, self.filesystem_cache() / 'child'):
            with self.subTest(root=str(root)):
                table = self.subtree_table()
                table[-1]['root'] = str(root)
                self.refuse_alias(table)

    def test_subtree_protected_alias_rejected(self):
        protected = self.protected[0]
        mapped = Path('/') / protected.relative_to(Path(PARENT))
        for root in (mapped, mapped.parent, mapped / 'child'):
            with self.subTest(root=str(root)):
                table = self.subtree_table()
                table[-1]['root'] = str(root)
                self.refuse_alias(table)
        # A mount nested inside a protected tree must not disappear from that
        # tree's scope merely because its filesystem root is disjoint from cache.
        table = self.subtree_table()
        table[-1]['path'] = protected / 'nested'
        self.refuse_alias(table)
        # Also resolve a protected path reached through the alias itself.
        table = self.subtree_table()
        table[-1]['path'] = self.root / 'protected-alias-view'
        self.refuse_alias(table, [table[-1]['path'] / 'protected-child'])

    def test_subtree_nested_mount_rejected(self):
        for path in (self.cache, self.cache / 'nested'):
            with self.subTest(path=str(path)):
                table = self.subtree_table()
                table[-1]['path'] = path
                with self.assertRaises(safety.Refusal) as caught:
                    self.validate_table(table)
                self.assertEqual(caught.exception.args, ('mount_namespace_nested_write_mount',))

    def test_subtree_component_prefix_is_disjoint(self):
        table = self.subtree_table()
        table[-1]['root'] = str(self.filesystem_cache()) + '-neighbor'
        self.validate_table(table)

    def test_subtree_unsupported_or_ambiguous_rejected(self):
        for kind in ('ext4', 'xfs', 'btrfs', 'overlay'):
            with self.subTest(kind=kind):
                table = self.subtree_table()
                table[1]['type'] = table[-1]['type'] = kind
                self.refuse_alias(table)
        for root in ('snapd/ns', '//snapd/ns', '/snapd/../ns', '/snapd/./ns'):
            with self.subTest(root=root):
                table = self.subtree_table()
                table[-1]['root'] = root
                self.refuse_alias(table)
        table = self.subtree_table()
        table[-1]['type'] = 'ext4'
        self.refuse_alias(table)
        table = self.subtree_table()
        table[1]['root'] = '/subdirectory'
        self.refuse_alias(table)
        for index in (1, 2):
            with self.subTest(stacked=index):
                table = self.subtree_table()
                table.append({**table[index], 'id': 4, 'device': '0:99'})
                self.refuse_alias(table)


class BackendOrchestration(unittest.TestCase):
    """Mocks and policy checks only; never counted as real kernel evidence."""
    def test_selection_is_explicit_and_allowlisted(self):
        for backend in ('landlock', 'mount_namespace'):
            self.assertEqual(safety.Runner(backend).backend, backend)
        for backend in (None, '', 'auto', 'unrestricted'):
            with self.assertRaises(safety.Refusal):
                safety.Runner(backend)
        with self.assertRaises(TypeError):
            safety.Runner()

    def test_mount_preflight_failure_never_falls_back(self):
        with patch.object(mount_namespace, 'prepare', side_effect=safety.Refusal('synthetic_setup_failure')), \
                patch.object(safety, 'restrict_filesystem_writes') as landlock, \
                patch.object(safety.subprocess, 'Popen') as spawn:
            with self.assertRaises(safety.Refusal) as caught:
                safety.Runner('mount_namespace').run(['/usr/bin/true'], uid=65534, write_roots=[])
        self.assertEqual(caught.exception.args, ('synthetic_setup_failure',))
        spawn.assert_not_called()
        landlock.assert_not_called()

    def test_landlock_failure_never_falls_back(self):
        with patch.object(safety.subprocess, 'Popen', side_effect=subprocess.SubprocessError()), \
                patch.object(mount_namespace, 'prepare') as namespace:
            with self.assertRaises(safety.Refusal) as caught:
                safety.Runner('landlock').run(['/usr/bin/true'], write_roots=[])
        self.assertEqual(caught.exception.args, ('confinement_setup_failed',))
        namespace.assert_not_called()


def suite(parent, backend):
    global PARENT
    PARENT = parent
    tests = unittest.TestSuite()
    tests.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(BackendOrchestration))
    if backend == 'mount_namespace':
        tests.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(MountNamespacePolicy))
        tests.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(MountNamespaceSubtreePolicy))
        tests.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(MountNamespaceKernel))
    return tests
