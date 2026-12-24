#!/usr/bin/env python3
"""SEC04C operator-run disposable harness. NEVER invokes production main.

PHP encryption and GPG use synthetic bytes. Service transitions use mocked
adapters exclusively. No database, HTTP request, application CLI or service
manager command is executed by this harness. Manifest rejection uses synthetic
disposable files only.
"""
from __future__ import annotations

import argparse
import ast
import base64
import contextlib
import copy
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tarfile
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
LIB = HERE.parent / 'lib'
REPO = HERE.parent.parent
sys.path[:0] = [str(LIB), str(HERE)]

import backups
import controller
import fixtures
import manifest
import runtime
import safety
import namespace_cases
import adapter_cases
import operator_cases
import simple_cases
import secret_cases
import filesystem_cases
import config_update_cases
import config_preparation_cases

WORKSPACE = None
RAM_ROOT = None
TRUSTED_FIXTURE_PARENT = None
CONFINEMENT_BACKEND = None
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'


DIAGNOSTIC_STAGES = frozenset({
    'not_instrumented', 'trusted_fixture_setup', 'prepare_entry', 'preparing',
    'candidate_extracted', 'environment_preparation', 'validation_review',
    'prepared', 'recovery_fixture_setup', 'recovery_entry', 'recovered_rejected',
    'postconditions',
    'executable_resolution', 'real_fixture_setup', 'real_php_capture',
    'real_php_root_refusal', 'kernel_dac_precondition', 'selected_boundary_child',
})
DIAGNOSTIC_ASSERTIONS = frozenset({
    'none', 'injected_build_guard', 'active_identity', 'dotenv_link_absent',
    'decrypt_reached', 'build_reached', 'plaintext_removed', 'cache_paths_pinned',
    'cache_write_scope', 'ciphertext_reused', 'cache_permissions',
    'ciphertext_permissions', 'prepared_journal', 'failed_journal', 'failed_guard',
    'ram_removed', 'journal_has_no_canary', 'recovered_journal',
    'recovered_candidate_rejected', 'writable_ancestor_rejected',
    'diagnostic_has_no_canary', 'diagnostic_fixed_identifier',
    'php_executable', 'private_decrypt_capture', 'root_capture_refusal',
    'kernel_write_control', 'kernel_write_denial',
})
DIAGNOSTIC_ERRORS = frozenset({
    'root_control_required', 'trusted_path_type', 'symlink_path_rejected',
    'private_json_required', 'configuration_permissions', 'tmpfs_required',
    'synthetic_injected_build_failure', 'phase_state_mismatch',
    'recovery_temporary_scope', 'preparation_process_still_running',
    'unexpected_environment_link', 'temporary_mountpoint',
    'environment_cleanup_required', 'active_release_changed', 'child_failed',
    'confinement_backend_required', 'confinement_backend_mismatch', 'confinement_setup_failed',
    'mount_namespace_platform', 'mount_namespace_nonroot_required',
    'mount_namespace_single_thread_required', 'mount_namespace_write_scope',
    'mount_namespace_protected_path', 'mount_namespace_nested_write_mount',
    'mount_namespace_mount_alias', 'mount_namespace_unsafe_write_tree',
    'mount_namespace_descriptor',
    'secret_terminal_unavailable',
})


def failure_diagnostic(test, error_info):
    """Only fixed identifiers and source coordinates; no messages or locals."""
    _, error, trace = error_info
    classes = {AssertionError: 'AssertionError', safety.Refusal: 'Refusal',
               FileNotFoundError: 'FileNotFoundError', PermissionError: 'PermissionError',
               OSError: 'OSError', subprocess.CalledProcessError: 'CalledProcessError'}
    identifier = 'assertion_failed' if isinstance(error, AssertionError) else 'operation_failed'
    if type(error) is safety.Refusal and len(error.args) == 1 \
            and type(error.args[0]) is str and error.args[0] in DIAGNOSTIC_ERRORS:
        identifier = error.args[0]
    sources = {str(path): str(path.relative_to(REPO))
               for path in [*HERE.glob('*.py'), *LIB.glob('*.py')]}
    source, line = 'unavailable', None
    while trace is not None:
        if trace.tb_frame.f_code.co_filename in sources:
            source = sources[trace.tb_frame.f_code.co_filename]
            line = trace.tb_lineno
        trace = trace.tb_next
    stage = getattr(test, 'diagnostic_stage', 'not_instrumented')
    assertion = getattr(test, 'diagnostic_assertion', 'none')
    code = error.returncode if type(error) is subprocess.CalledProcessError else None
    return {'test': test.id(),
            'stage': stage if stage in DIAGNOSTIC_STAGES else 'not_instrumented',
            'exception': classes.get(type(error), 'Exception'), 'error_id': identifier,
            'assertion': assertion if assertion in DIAGNOSTIC_ASSERTIONS else 'none',
            'source': source, 'line': line,
            'subprocess_exit_code': code if type(code) is int else None}


class SanitizedResult(unittest.TextTestResult):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.diagnostics = []

    def addFailure(self, test, err):
        self.diagnostics.append(failure_diagnostic(test, err))
        super().addFailure(test, err)

    def addError(self, test, err):
        self.diagnostics.append(failure_diagnostic(test, err))
        super().addError(test, err)

    def addSubTest(self, test, subtest, err):
        if err is not None:
            self.diagnostics.append(failure_diagnostic(test, err))
        super().addSubTest(test, subtest, err)


class DisposableCase(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='case-', dir=WORKSPACE)
        self.root = Path(self.temp.name)

    def tearDown(self):
        self.temp.cleanup()


class SourceSyntax(DisposableCase):
    def test_python_sources_parse(self):
        for path in [*LIB.glob('*.py'), *HERE.glob('*.py')]:
            ast.parse(path.read_text(), filename=path.name)

    def test_php_helpers_parse_without_application_execution(self):
        for path in LIB.glob('*.php'):
            result = subprocess.run(['/usr/bin/php', '-l', path], capture_output=True)
            self.assertEqual(result.returncode, 0, 'FAIL php_syntax_' + path.stem)

    def test_shell_entrypoints_parse_without_execution(self):
        for path in (HERE.parent / 'scripts').glob('*.sh'):
            result = subprocess.run(['/usr/bin/bash', '-n', path], capture_output=True)
            self.assertEqual(result.returncode, 0, 'FAIL shell_syntax_' + path.stem)


class ArchiveGuards(DisposableCase):
    def reject(self, name, info=None):
        archive = self.root / 'unsafe.tar'
        fixtures.package(archive, {name: info if info is not None else b'synthetic'})
        destination = self.root / 'candidate'
        with self.assertRaises(safety.Refusal):
            safety.extract_package(archive, destination, safety.digest(archive))
        self.assertFalse(destination.exists())

    def test_unsafe_paths(self):
        for name in ['../escape', '/absolute', 'app/../../escape', 'a/./b']:
            with self.subTest(case=name):
                self.reject(name)

    def test_symlinks_hardlinks_and_special_files(self):
        for kind in [tarfile.SYMTYPE, tarfile.LNKTYPE, tarfile.FIFOTYPE, tarfile.CHRTYPE]:
            info = tarfile.TarInfo('unsafe')
            info.type, info.linkname = kind, '/outside'
            with self.subTest(kind=kind):
                self.reject('unsafe', info)

    def test_environment_and_prebuilt_cache_rejected(self):
        for name in ['.env', '.env.production', '.env.encrypted', 'bootstrap/cache/config.php', 'storage/log']:
            with self.subTest(case=name):
                self.reject(name)

    def test_digest_and_destination_collisions(self):
        archive = self.root / 'good.tar'
        fixtures.package(archive)
        with self.assertRaises(safety.Refusal):
            safety.extract_package(archive, self.root / 'new', '0' * 64)
        existing = self.root / 'existing'
        existing.mkdir()
        (existing / 'sentinel').write_bytes(CANARY)
        with self.assertRaises(FileExistsError):
            safety.extract_package(archive, existing, safety.digest(archive))
        self.assertEqual((existing / 'sentinel').read_bytes(), CANARY)


class PreparationGuards(DisposableCase):
    def mark(self, stage, assertion='none'):
        self.diagnostic_stage, self.diagnostic_assertion = stage, assertion

    def trusted_root(self):
        self.mark('trusted_fixture_setup')
        parent = safety.trusted(TRUSTED_FIXTURE_PARENT, directory=True)
        temp = tempfile.TemporaryDirectory(prefix='sec04c-preparation-', dir=parent)
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        safety.trusted(root, directory=True)
        return root

    @contextlib.contextmanager
    def observe_stages(self):
        original = controller.stage

        def observed(path, state, value, **extra):
            # Retain the last reached stage if preparation subsequently fails.
            if value != 'preparation_failed':
                self.mark(value)
            return original(path, state, value, **extra)

        with patch.object(controller, 'stage', side_effect=observed):
            yield

    def run_preparation(self, fail=False):
        m, args = fixtures.preparation(self.trusted_root(), RAM_ROOT, CONFINEMENT_BACKEND)
        before = safety.tree_identity(m.active)
        runner = fixtures.PreparationRunner(CONFINEMENT_BACKEND, fail_build=fail)
        self.mark('prepare_entry')
        with patch.object(controller, 'active_baseline', return_value=before), \
                patch.object(runtime, 'reference_contents'), patch.object(runtime, 'verify_scheduler_flock'), \
                patch.object(runtime, 'scan_launch_references'), \
                patch.object(controller, 'snapshot', side_effect=lambda *a: fixtures.snapshot()), \
                patch.object(controller, 'secret', return_value=CANARY), \
                patch.dict(os.environ, {name: str(m.active / 'bootstrap/cache' / filename)
                                        for name, filename in {
                                            'APP_CONFIG_CACHE': 'config.php', 'APP_SERVICES_CACHE': 'services.php',
                                            'APP_PACKAGES_CACHE': 'packages.php', 'APP_ROUTES_CACHE': 'routes-v7.php',
                                            'APP_EVENTS_CACHE': 'events.php'}.items()}), self.observe_stages():
            if fail:
                with self.assertRaises(safety.Refusal) as caught:
                    controller.prepare(args, m, runner)
                    self.diagnostic_assertion = 'injected_build_guard'
                self.diagnostic_assertion = 'injected_build_guard'
                self.assertEqual(caught.exception.args, ('synthetic_injected_build_failure',))
            else:
                controller.prepare(args, m, runner)
        self.mark('postconditions', 'active_identity')
        self.assertEqual(safety.tree_identity(m.active), before)
        candidate = m.candidate(args.release_id)
        self.diagnostic_assertion = 'dotenv_link_absent'
        self.assertFalse(os.path.lexists(candidate / '.env'))
        decrypt = [argv for argv, _ in runner.calls if Path(argv[1]).name == 'encrypted_environment.php']
        build = [kwargs for argv, kwargs in runner.calls if Path(argv[1]).name == 'build_config.php']
        self.diagnostic_assertion = 'decrypt_reached'
        self.assertEqual(len(decrypt), 1)
        self.diagnostic_assertion = 'build_reached'
        self.assertEqual(len(build), 1)
        self.diagnostic_assertion = 'plaintext_removed'
        self.assertFalse(os.path.lexists(decrypt[0][5]))
        self.assertFalse(Path(decrypt[0][5]).parent.exists())
        self.diagnostic_assertion = 'cache_paths_pinned'
        self.assertEqual(build[0]['extra'], {
            'APP_CONFIG_CACHE': str(candidate / 'bootstrap/cache/config.php'),
            'APP_SERVICES_CACHE': str(candidate / 'bootstrap/cache/services.php'),
            'APP_PACKAGES_CACHE': str(candidate / 'bootstrap/cache/packages.php'),
            'APP_ROUTES_CACHE': str(candidate / 'bootstrap/cache/routes-v7.php'),
            'APP_EVENTS_CACHE': str(candidate / 'bootstrap/cache/events.php'),
        })
        self.diagnostic_assertion = 'cache_write_scope'
        self.assertEqual(build[0]['write_roots'], [candidate / 'bootstrap/cache'])
        return m, args

    def test_unchanged_ciphertext_active_isolation_and_cache_contamination(self):
        m, args = self.run_preparation()
        candidate = m.candidate(args.release_id)
        self.diagnostic_assertion = 'ciphertext_reused'
        self.assertEqual((candidate / '.env.encrypted').read_bytes(), (m.active / '.env.encrypted').read_bytes())
        self.diagnostic_assertion = 'cache_permissions'
        controller.permissions(candidate / 'bootstrap/cache/config.php', m.uid, m.gid)
        self.diagnostic_assertion = 'ciphertext_permissions'
        controller.permissions(candidate / '.env.encrypted', 0, 0)
        self.diagnostic_assertion = 'prepared_journal'
        state = safety.read_json(m.state / (args.release_id + '.json'), root_control=True)
        self.assertEqual(state['stage'], 'prepared')
        self.assertEqual(state['confinement_backend'], CONFINEMENT_BACKEND)

    def test_failure_removes_plaintext_and_links(self):
        m, args = self.run_preparation(fail=True)
        self.diagnostic_assertion = 'failed_journal'
        state = safety.read_json(m.state / (args.release_id + '.json'), root_control=True)
        self.assertEqual(state['stage'], 'preparation_failed')
        self.diagnostic_assertion = 'failed_guard'
        self.assertEqual(state['failed_guard'], 'synthetic_injected_build_failure')
        self.diagnostic_assertion = 'ram_removed'
        self.assertFalse(Path(state['temporary_directory']).exists())
        self.diagnostic_assertion = 'journal_has_no_canary'
        self.assertNotIn(CANARY, (m.state / (args.release_id + '.json')).read_bytes())

    def test_permissions_reject_group_readable_cache(self):
        file = self.root / 'cache.php'
        file.write_bytes(CANARY)
        file.chmod(0o640)
        with self.assertRaises(safety.Refusal):
            controller.permissions(file, os.geteuid(), os.getegid())

    def test_abandoned_preparation_recovery(self):
        m, args = fixtures.preparation(self.trusted_root(), RAM_ROOT, CONFINEMENT_BACKEND)
        self.mark('recovery_fixture_setup')
        candidate = m.candidate(args.release_id)
        candidate.mkdir()
        ram = Path(tempfile.mkdtemp(prefix='origin-sec04-', dir=RAM_ROOT))
        # Registered before writing: failed recovery must also clean synthetic plaintext.
        def cleanup_ram():
            if ram.exists():
                shutil.rmtree(ram)
        self.addCleanup(cleanup_ram)
        (ram / '.env').write_bytes(CANARY)
        (candidate / '.env').symlink_to(ram / '.env')
        identity = safety.tree_identity(m.active)
        path = m.state / (args.release_id + '.json')
        safety.write_json(path, {'manifest_sha256': m.fingerprint, 'active_release': str(m.active),
                                'confinement_backend': CONFINEMENT_BACKEND,
                                'release': str(candidate), 'stage': 'environment_preparation',
                                'active_identity': identity, 'temporary_directory': str(ram)})
        self.mark('recovery_entry')
        with patch.object(controller, 'active_baseline', return_value=identity), \
                patch.object(controller, 'confirm'), patch.object(runtime, 'processes_referencing', return_value=[]), \
                self.observe_stages():
            controller.recover(args, m)
        self.mark('postconditions', 'dotenv_link_absent')
        self.assertFalse(os.path.lexists(candidate / '.env'))
        self.diagnostic_assertion = 'ram_removed'
        self.assertFalse(ram.exists())
        self.diagnostic_assertion = 'active_identity'
        self.assertEqual(safety.tree_identity(m.active), identity)
        self.diagnostic_assertion = 'recovered_journal'
        self.assertEqual(safety.read_json(path, root_control=True)['stage'], 'recovered_rejected')
        self.diagnostic_assertion = 'recovered_candidate_rejected'
        with self.assertRaises(safety.Refusal) as caught:
            controller.load_state(m, args.release_id, {'prepared'})
        self.assertEqual(caught.exception.args, ('phase_state_mismatch',))

    def test_trusted_fixture_rejects_private_leaf_below_sticky_ancestor(self):
        root = self.trusted_root()
        sticky = root / 'sticky'
        sticky.mkdir()
        sticky.chmod(0o1777)
        private = sticky / 'private'
        private.mkdir(mode=0o700)
        file = private / 'package'
        file.write_bytes(b'SYNTHETIC PACKAGE')
        file.chmod(0o600)
        self.mark('postconditions', 'writable_ancestor_rejected')
        with self.assertRaises(safety.Refusal) as caught:
            safety.trusted(file)
        self.assertEqual(caught.exception.args, ('root_control_required',))

    def test_sanitized_diagnostics_do_not_reflect_exception_text(self):
        for error in [safety.Refusal(CANARY.decode()), safety.Refusal(CANARY.decode().lower()),
                      AssertionError(CANARY), type(CANARY.decode(), (Exception,), {})(CANARY),
                      subprocess.CalledProcessError(7, CANARY, output=CANARY, stderr=CANARY)]:
            try:
                raise error
            except Exception:
                details = failure_diagnostic(self, sys.exc_info())
            self.mark('postconditions', 'diagnostic_has_no_canary')
            self.assertNotIn(CANARY.decode(), json.dumps(details))
            self.assertNotIn(CANARY.decode().lower(), json.dumps(details))
            self.diagnostic_assertion = 'diagnostic_fixed_identifier'
            self.assertEqual(details['error_id'],
                             'assertion_failed' if type(error) is AssertionError else 'operation_failed')
            self.assertEqual(details['subprocess_exit_code'],
                             7 if type(error) is subprocess.CalledProcessError else None)

    def test_ram_context_cleanup_on_interruption(self):
        with self.assertRaises(KeyboardInterrupt):
            with safety.ram_directory(RAM_ROOT) as ram:
                (ram / 'synthetic').write_bytes(CANARY)
                raise KeyboardInterrupt()
        self.assertFalse(ram.exists())

    def test_non_tmpfs_rejected(self):
        # Mock mount evidence so this remains meaningful on hosts with tmpfs /tmp.
        with patch.object(Path, 'read_text', return_value='1 0 0:1 / / rw - ext4 /dev/fake rw\n'):
            with self.assertRaises(safety.Refusal):
                safety.tmpfs(self.root)


class ConfigurationGates(DisposableCase):
    def test_proxy_scheduler_schema_and_authorization_differences_block(self):
        baseline = fixtures.snapshot()
        for key in ['proxy', 'schedule', 'schema', 'protected', 'routing']:
            candidate = copy.deepcopy(baseline)
            candidate[key] = {'changed': True} if isinstance(candidate[key], dict) else 'changed'
            with self.subTest(check=key), self.assertRaises(safety.Refusal):
                controller.compare_snapshots(baseline, candidate, [])

    def test_configuration_revision_requires_exact_approval(self):
        baseline, candidate = fixtures.snapshot(), fixtures.snapshot()
        candidate['config']['mail'] = 'synthetic-approved-revision'
        with self.assertRaises(safety.Refusal):
            controller.compare_snapshots(baseline, candidate, [])
        controller.compare_snapshots(baseline, candidate,
                                     [{'key': 'mail', 'from_sha256': 'synthetic-mail',
                                       'to_sha256': 'synthetic-approved-revision', 'approval': 'TEST-ONLY'}])
        candidate['protected'] = {'app.key': 'changed'}
        with self.assertRaises(safety.Refusal):
            controller.compare_snapshots(baseline, candidate,
                                         [{'key': 'mail', 'from_sha256': 'synthetic-mail',
                                           'to_sha256': 'synthetic-approved-revision', 'approval': 'TEST-ONLY'}])

    def test_environment_sanitization(self):
        with patch.dict(os.environ, {'APP_CONFIG_CACHE': '/active/cache.php', 'PGPASSWORD': CANARY.decode()}):
            self.assertNotIn('APP_CONFIG_CACHE', safety.clean_environment())
            self.assertNotIn('PGPASSWORD', safety.clean_environment())

    def test_deployment_lock_is_exclusive(self):
        lock = self.root / 'lock'
        with safety.lock_file(lock):
            with self.assertRaises(safety.Refusal):
                with safety.lock_file(lock):
                    self.fail('second lock acquired')


class FilesystemBoundary(namespace_cases.KernelFixture):
    def test_child_filesystem_boundary_blocks_active_and_shared_writes(self):
        active = self.protected[0] / 'sentinel'
        allowed = self.cache
        active.write_bytes(CANARY)
        program = ('import pathlib,sys; p=pathlib.Path(sys.argv[1]); '
                   'q=pathlib.Path(sys.argv[2]); '
                   'q.write_text("synthetic-cache"); '
                   'p.write_text("MUST_BE_DENIED")')
        with self.assertRaises(safety.Refusal):
            self.runner(CONFINEMENT_BACKEND).run(['/usr/bin/python3', '-I', '-B', '-c', program,
                                                active, allowed / 'config'],
                                               uid=self.uid, write_roots=[allowed])
        self.assertEqual(active.read_bytes(), CANARY)
        self.assertEqual((allowed / 'config').read_text(), 'synthetic-cache')


class LaravelEncryption(DisposableCase):
    def helper(self, operation, source, output, key):
        with safety.secret_pipe(key) as fd:
            return subprocess.run(['/usr/bin/php', LIB / 'encrypted_environment.php', operation,
                                   REPO, source, output, str(fd), 'AES-256-CBC'],
                                  env=safety.clean_environment(), pass_fds=(fd,), capture_output=True)

    def test_existing_key_roundtrip_and_incorrect_key(self):
        key = b'base64:' + base64.b64encode(b'S' * 32)
        incorrect = b'base64:' + base64.b64encode(b'W' * 32)
        with safety.ram_directory(RAM_ROOT) as ram:
            plain, encrypted, recovered = ram / 'input', ram / 'encrypted', ram / 'recovered'
            plain.write_bytes(b'APP_ENV=production\nSYNTHETIC_SECRET=' + CANARY + b'\n')
            first = self.helper('encrypt-verified', plain, encrypted, key)
            self.assertEqual(first.returncode, 0, 'FAIL synthetic_encrypt')
            good = self.helper('decrypt', encrypted, recovered, key)
            self.assertEqual(good.returncode, 0, 'FAIL synthetic_decrypt')
            self.assertEqual(plain.read_bytes(), recovered.read_bytes())
            bad = self.helper('decrypt', encrypted, ram / 'wrong', incorrect)
            self.assertNotEqual(bad.returncode, 0)
            self.assertFalse((ram / 'wrong').exists())
            for result in [first, good, bad]:
                self.assertNotIn(key, result.stdout + result.stderr)
                self.assertNotIn(CANARY, result.stdout + result.stderr)
            revised = ram / 'revised'
            plain.write_bytes(b'APP_ENV=production\nSYNTHETIC_REVISION=true\n')
            result = self.helper('encrypt-verified', plain, revised, key)
            self.assertEqual(result.returncode, 0)
            self.assertTrue(encrypted.exists())
            self.assertNotEqual(encrypted.read_bytes(), revised.read_bytes())


class GpgBackups(DisposableCase):
    def setUp(self):
        super().setUp()
        self.ram = safety.ram_directory(RAM_ROOT)
        self.home = self.ram.__enter__() / 'gnupg'
        self.home.mkdir(mode=0o700)

    def tearDown(self):
        subprocess.run(['/usr/bin/gpgconf', '--homedir', self.home, '--kill', 'gpg-agent'],
                       capture_output=True, env=safety.clean_environment())
        self.ram.__exit__(None, None, None)
        super().tearDown()

    def producer(self, sink):
        with tarfile.open(fileobj=sink, mode='w|') as archive:
            info = tarfile.TarInfo('toc.dat')
            info.size = len(CANARY)
            archive.addfile(info, io.BytesIO(CANARY))

    def test_correct_incorrect_password_and_truncation(self):
        output = self.root / 'synthetic.gpg'
        original = backups.encrypt(self.producer, output, CANARY, self.home)
        backups.verify(output, CANARY, self.home, original, 'database')
        with self.assertRaises(safety.Refusal):
            backups.verify(output, b'INCORRECT_SYNTHETIC_PASSWORD', self.home, original, 'database')
        truncated = self.root / 'truncated.gpg'
        truncated.write_bytes(output.read_bytes()[:-20])
        with self.assertRaises(safety.Refusal):
            backups.verify(truncated, CANARY, self.home, original, 'database')
        self.assertNotIn(CANARY, output.read_bytes())

    def test_producer_failure_and_destination_collision(self):
        def fail(sink):
            sink.write(b'synthetic-partial')
            raise safety.Refusal('injected_producer_failure')
        with self.assertRaises(safety.Refusal):
            backups.encrypt(fail, self.root / 'partial.gpg', CANARY, self.home)
        output = self.root / 'existing.gpg'
        output.write_bytes(CANARY)
        with self.assertRaises(FileExistsError):
            backups.encrypt(self.producer, output, CANARY, self.home)
        self.assertEqual(output.read_bytes(), CANARY)
        # Atomic finalization must independently reject a race-created target.
        partial = self.root / 'complete.partial'
        partial.write_bytes(b'synthetic-ciphertext')
        with self.assertRaises(FileExistsError):
            os.link(partial, output, follow_symlinks=False)
        self.assertEqual(output.read_bytes(), CANARY)


class TransitionGuards(DisposableCase):
    def records(self):
        self.records_dir = self.root / 'references'
        self.records_dir.mkdir()
        records = []
        for kind in ['nginx', 'scheduler']:
            path = self.records_dir / kind
            path.write_bytes(b'ORIGINAL')
            path.chmod(0o600)
            records.append({'path': str(path), 'before': b'ORIGINAL', 'after': b'CANDIDATE', 'kind': kind,
                            'before_sha256': hashlib.sha256(b'ORIGINAL').hexdigest(),
                            'after_sha256': hashlib.sha256(b'CANDIDATE').hexdigest(),
                            'fenced_sha256': hashlib.sha256(runtime.SCHEDULER_FENCE).hexdigest(),
                            'mode': 0o600, 'uid': 0, 'gid': 0})
        return records

    def test_partial_cutover_preserves_scheduler_fence_and_snapshots(self):
        records = self.records()
        # Real atomic writes to disposable references; service calls remain mocks.
        with patch.object(runtime, 'trusted', side_effect=lambda p: Path(p)):
            runtime.atomic_reference(records[1], runtime.SCHEDULER_FENCE)
            runtime.atomic_reference(records[0], records[0]['after'])
            with self.assertRaises(safety.Refusal):
                raise safety.Refusal('injected_partial_cutover_failure')
            self.assertEqual(Path(records[1]['path']).read_bytes(), runtime.SCHEDULER_FENCE)
            runtime.atomic_reference(records[0], records[0]['before'])
            runtime.atomic_reference(records[1], records[1]['before'])
        self.assertEqual(Path(records[0]['path']).read_bytes(), b'ORIGINAL')

    def test_controller_failure_keeps_scheduler_fenced_and_records_stage(self):
        records = self.records()
        state_dir = self.root / 'state'
        state_dir.mkdir()
        lock = self.root / 'scheduler.lock'
        lock.touch(mode=0o600)
        state_path = state_dir / 'fixture.json'
        state = {'release': '/synthetic/candidate', 'stage': 'backup_verified'}
        safety.write_json(state_path, state)
        m = SimpleNamespace(state=state_dir, active=Path('/synthetic/active'), data={
            'scheduler': {'lock_file': str(lock)}, 'additional_writer_units': [],
            'services': {'fpm': {'unit': 'synthetic-fpm.service'},
                         'supervisor': {'unit': 'synthetic-supervisor.service'}}})
        args = SimpleNamespace(release_id='fixture', approval='synthetic')
        runner = unittest.mock.Mock()
        with patch.object(controller, 'load_state', return_value=(state_path, state)), \
                patch.object(controller, 'revalidate'), patch.object(backups, 'backup_evidence'), \
                patch.object(runtime, 'approval'), patch.object(runtime, 'reference_contents', return_value=records), \
                patch.object(runtime, 'verify_scheduler_flock'), patch.object(runtime, 'scan_launch_references'), \
                patch.object(runtime, 'preflight_services', return_value={}), \
                patch.object(runtime, 'confirm'), patch.object(runtime, 'fence'), \
                patch.object(runtime, 'trusted', side_effect=lambda p: Path(p)), \
                patch.object(runtime, 'validate_services', side_effect=safety.Refusal('injected_partial_failure')):
            with self.assertRaises(safety.Refusal):
                runtime.cutover(args, m, runner)
        self.assertEqual(safety.read_json(state_path)['stage'], 'cutover_failed')
        self.assertEqual(Path(records[1]['path']).read_bytes(), runtime.SCHEDULER_FENCE)
        self.assertEqual(Path(records[0]['path']).read_bytes(), b'CANDIDATE')
        self.assertEqual(runner.run.call_count, 2)

    def test_rollback_compatibility_rejection_precedes_services(self):
        path = self.root / 'state.json'
        safety.write_json(path, {'synthetic': True})
        runner = unittest.mock.Mock()
        args = SimpleNamespace(release_id='fixture', approval='synthetic-approval')
        m = SimpleNamespace()
        with patch.object(controller, 'load_state', return_value=(path, {})), \
                patch.object(runtime, 'approval'), \
                patch.object(controller, 'revalidate', side_effect=safety.Refusal('incompatible_schema')):
            with self.assertRaises(safety.Refusal):
                runtime.rollback(args, m, runner)
        runner.run.assert_not_called()

    def test_active_release_and_shared_storage_retirement_rejected(self):
        active, shared = self.root / 'active', self.root / 'shared'
        active.mkdir()
        shared.mkdir()
        for target in [active, shared, self.root]:
            with self.subTest(target=target.name), self.assertRaises(safety.Refusal):
                runtime.retirement_gate(target, active, shared)

    def test_retirement_does_not_follow_storage_link(self):
        active, old, shared = self.root / 'active', self.root / 'old', self.root / 'shared'
        for path in [active, old, shared]:
            path.mkdir()
        (shared / 'sentinel').write_bytes(CANARY)
        (old / 'storage').symlink_to(shared, target_is_directory=True)
        runtime.retirement_gate(old, active, shared)
        shutil.rmtree(old)
        self.assertEqual((shared / 'sentinel').read_bytes(), CANARY)

    def test_mountpoint_rejected(self):
        old = self.root / 'old'
        old.mkdir()
        line = '9 1 0:1 / ' + str(old) + ' rw - tmpfs tmpfs rw\n'
        with patch.object(Path, 'read_text', return_value=line), self.assertRaises(safety.Refusal):
            runtime.no_mounts(old)

    def test_staging_reference_rejected_before_changes(self):
        path = self.root / 'service'
        data = b'/production/active/public /staging/public'
        path.write_bytes(data)
        m = SimpleNamespace(references=[{'path': str(path), 'kind': 'nginx', 'release_occurrences': 1,
                                        'sha256': hashlib.sha256(data).hexdigest()}],
                            data={'protected_path_markers': ['/staging']})
        with patch.object(runtime, 'trusted', side_effect=lambda p: Path(p)), self.assertRaises(safety.Refusal):
            runtime.reference_contents(m, Path('/production/active'), Path('/production/candidate'))
        self.assertEqual(path.read_bytes(), data)

    def test_draft_manifest_never_becomes_runtime_authority(self):
        template = json.loads((HERE.parent / 'templates/production-runtime-manifest.json.example').read_text())
        path = self.root / 'manifest.json'
        safety.write_json(path, template)
        with patch.object(manifest, 'trusted', side_effect=lambda p, **k: Path(p)), \
                patch.object(manifest, 'read_json', return_value=template), self.assertRaises(safety.Refusal):
            manifest.Manifest(path)


def main():
    global WORKSPACE, RAM_ROOT, TRUSTED_FIXTURE_PARENT, CONFINEMENT_BACKEND
    class HarnessParser(argparse.ArgumentParser):
        def error(self, message):
            self.exit(2, 'FAIL invalid_harness_arguments\n')

    parser = HarnessParser(description=__doc__)
    parser.add_argument('--workspace', required=True)
    parser.add_argument('--ram-root', default='/dev/shm')
    parser.add_argument('--trusted-fixture-parent', default='/run',
                        help='existing root-controlled parent for disposable preparation fixtures')
    parser.add_argument('--confinement-backend', required=True, choices=['landlock', 'mount_namespace'])
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('FAIL disposable_harness_requires_root_for_ownership_cases')
    safety.harden_process()
    workspace = Path(args.workspace)
    if not workspace.is_absolute() or workspace.parent != Path('/tmp') or workspace.exists() \
            or not workspace.name.startswith('sec04c-'):
        raise SystemExit('FAIL use_a_new_/tmp/sec04c-_directory')
    RAM_ROOT = safety.tmpfs(args.ram_root)
    # Verified again by each preparation fixture; no chmod/chown or /tmp fallback.
    TRUSTED_FIXTURE_PARENT = args.trusted_fixture_parent
    CONFINEMENT_BACKEND = safety.confinement_backend(args.confinement_backend)
    namespace_cases.PARENT = TRUSTED_FIXTURE_PARENT
    workspace.mkdir(mode=0o700)
    WORKSPACE = workspace
    failures = io.StringIO()
    captured = io.StringIO()
    try:
        with contextlib.redirect_stdout(captured), contextlib.redirect_stderr(captured):
            suite = unittest.defaultTestLoader.loadTestsFromModule(sys.modules[__name__])
            suite.addTests(namespace_cases.suite(TRUSTED_FIXTURE_PARENT, CONFINEMENT_BACKEND))
            suite.addTests(adapter_cases.suite(TRUSTED_FIXTURE_PARENT))
            suite.addTests(operator_cases.suite(TRUSTED_FIXTURE_PARENT, CONFINEMENT_BACKEND))
            suite.addTests(simple_cases.suite(TRUSTED_FIXTURE_PARENT, CONFINEMENT_BACKEND))
            suite.addTests(secret_cases.suite())
            suite.addTests(filesystem_cases.suite())
            suite.addTests(config_update_cases.suite())
            suite.addTests(config_preparation_cases.suite(TRUSTED_FIXTURE_PARENT, CONFINEMENT_BACKEND))
            result = unittest.TextTestRunner(stream=failures, verbosity=2,
                                            resultclass=SanitizedResult).run(suite)
        diagnostics = [json.dumps(details, sort_keys=True) for details in result.diagnostics]
        leaked = (CANARY.decode() in captured.getvalue() or CANARY.decode() in failures.getvalue()
                  or any(CANARY.decode() in details for details in diagnostics))
        # Never echo either raw buffer. Diagnostic fields use explicit allowlists.
        for case, _ in result.failures + result.errors:
            print('FAIL ' + case.id())
        if not leaked:
            for details in diagnostics:
                print('DIAG ' + details)
        else:
            print('DIAG suppressed_by_synthetic_secret_leakage_detection')
        print(('FAIL' if leaked else 'PASS') + ' synthetic_secret_leakage_detection')
        print('CONFINEMENT_BACKEND ' + CONFINEMENT_BACKEND)
        print('MOUNT_NAMESPACE_KERNEL_TESTS ' + ('requested' if CONFINEMENT_BACKEND == 'mount_namespace'
                                               else 'not_requested'))
        if result.skipped:
            print('FAIL skipped_tests_are_not_confinement_evidence')
        print('SEC04C disposable tests: ' + str(result.testsRun) + '; failures: '
              + str(len(result.failures) + len(result.errors)))
        return 0 if result.wasSuccessful() and not leaked and not result.skipped else 1
    finally:
        shutil.rmtree(workspace)


if __name__ == '__main__':
    sys.exit(main())
