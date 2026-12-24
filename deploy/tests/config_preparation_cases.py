"""SEC06B privileged disposable preparation cases.

Application/cache/DB orchestration uses named synthetic runners. The separate
real helper case exercises actual PHP, Laravel encryption and selected Runner.
"""
from __future__ import annotations

import base64
import contextlib
import copy
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import unittest
from unittest.mock import patch

import config_update_cases as cases
import runtime
import safety
import simple_cases
import simple_workflow as simple


class ConfigRunner(simple_cases.SyntheticRunner):
    def __init__(self, backend):
        super().__init__(backend)
        self.updated = b'APP_ENV=production\nAPP_KEY=synthetic-existing-key\nPOPULATION=true\n'

    def run(self, argv, **kwargs):
        words = [str(v) for v in argv]
        helper = next((Path(v).name for v in words if v.endswith('.php')), None)
        if helper in {'update_dotenv.php', 'encrypted_environment.php'}:
            self.calls.append((words, kwargs))
            if kwargs['uid'] == 0 or kwargs['write_roots'] != [] or not kwargs['capture']:
                raise AssertionError('private_nonroot_config_capture')
            if helper == 'update_dotenv.php':
                if self.fail == 'update': raise safety.Refusal('synthetic_update_failure')
                return self.updated
            index = next(i for i, v in enumerate(words) if v.endswith('.php'))
            operation, source = words[index + 1], words[index + 3]
            if operation == 'encrypt-verified':
                if self.fail == 'encrypt': raise safety.Refusal('synthetic_encrypt_failure')
                return b'SYNTHETIC_REVISED_CIPHERTEXT'
            if Path(source).name == 'candidate-ciphertext':
                return b'synthetic-roundtrip-mismatch' if self.fail == 'roundtrip' else self.updated
            if self.fail == 'decrypt': raise safety.Refusal('synthetic_decrypt_failure')
            return b'APP_ENV=production\nAPP_KEY=synthetic-existing-key\nSYNTHETIC=' + simple_cases.CANARY + b'\n'
        return super().run(argv, **kwargs)


class ConfigPreparation(simple_cases.SimpleCases):
    def setUp(self):
        super().setUp()
        self.data['configuration_updates'] = cases.POLICY
        self.rewrite()
        self.old, self.new, self.changes = cases.snapshots()
        self.update = cases.contract(self.changes)
        self.update.update(active_identity=self.data['bootstrap_review']['active_identity'],
                           package_sha256=self.args.sha256)
        self.update_path = self.root / 'config-update.json'
        safety.write_json(self.update_path, self.update)
        self.args.mode = 'SOURCE_AND_CONFIG'
        self.args.config_update = str(self.update_path)
        self.runner = ConfigRunner(simple_cases.BACKEND)
        self.runner.snapshots = [self.old, self.new]

    def assert_clean(self):
        record = self.state_record()
        self.assertIsNone(record['temporary'])
        self.assertFalse(Path(record['temporary_intent']).exists())
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        self.assertNotIn(simple_cases.CANARY, simple.journal_path(self.args.operation_id).read_bytes())
        return record

    def test_config_prepare_and_validate_with_exact_receipt(self):
        original = safety.tree_identity(self.active)
        self.prepare()
        record = self.assert_clean()
        self.assertEqual(record['mode'], 'SOURCE_AND_CONFIG')
        self.assertTrue(record['encrypted_roundtrip_verified'])
        self.assertEqual(record['config_update']['sha256'], safety.digest(self.update_path))
        self.assertNotEqual((self.candidate / '.env.encrypted').read_bytes(), (self.active / '.env.encrypted').read_bytes())
        self.assertEqual(safety.tree_identity(self.active), original)
        with simple.Tree(self.candidate, self.s) as candidate:
            simple.candidate_cache(self.s, candidate, record['ciphertext_sha256'])
        self.secret.reset_mock()
        self.update_path.unlink()  # The receipt suffices; validation never reopens private values.
        simple.validate(self.s, self.runner, self.args.operation_id)
        self.secret.assert_not_called()
        record = self.assert_clean()
        self.assertEqual(record['stage'], 'prepared_only')
        self.assertFalse(record['environment_key_required_at_boot'])
        self.assertFalse(record['post_migration_runtime_validated'])
        self.assertEqual(safety.tree_identity(self.active), original)

    def test_config_source_only_legacy_arguments_and_ciphertext(self):
        del self.args.mode, self.args.config_update
        del self.data['configuration_updates']; self.rewrite()
        self.runner = simple_cases.SyntheticRunner(simple_cases.BACKEND)
        self.prepare()
        record = self.assert_clean()
        self.assertEqual(record['mode'], 'SOURCE_ONLY')
        self.assertIsNone(record['config_update'])
        self.assertEqual(record['ciphertext_sha256'], record['active_ciphertext_sha256'])
        self.assertEqual((self.candidate / '.env.encrypted').read_bytes(), (self.active / '.env.encrypted').read_bytes())
        # An operation prepared by the previous SEC06 source has no mode fields.
        del record['mode'], record['config_update'], record['active_ciphertext_sha256']
        safety.write_json(simple.journal_path(self.args.operation_id), record, replace=True)
        simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.assert_clean()['stage'], 'prepared_only')

    def test_config_invalid_private_input_rejected_before_secret_or_candidate(self):
        self.update['active_identity'] = '0' * 64
        safety.write_json(self.update_path, self.update, replace=True)
        with self.assertRaises(safety.Refusal): self.prepare()
        self.secret.assert_not_called()
        self.assertFalse(self.candidate.exists())
        self.assertFalse(simple.journal_path(self.args.operation_id).exists())

    def test_config_update_file_duplicate_and_permissions_rejected(self):
        self.update_path.write_bytes(b'{"schema":1,"schema":2}')
        with self.assertRaises(safety.Refusal): self.prepare()
        self.secret.assert_not_called()
        safety.write_json(self.update_path, self.update, replace=True)
        self.update_path.chmod(0o640)
        with self.assertRaises(safety.Refusal): self.prepare()
        self.secret.assert_not_called()

    def test_config_missing_mode_or_update_rejected(self):
        for mode, path in [('SOURCE_ONLY', str(self.update_path)), ('SOURCE_AND_CONFIG', None), ('INVALID', None)]:
            self.args.mode, self.args.config_update = mode, path
            with self.subTest(mode=mode), self.assertRaises(safety.Refusal): self.prepare()
        self.secret.assert_not_called()

    def failed_preparation(self, guard):
        original = safety.tree_identity(self.active)
        self.runner.fail = guard
        with self.assertRaises(safety.Refusal): self.prepare()
        self.assertEqual(self.assert_clean()['stage'], 'rejected')
        self.assertEqual(safety.tree_identity(self.active), original)

    def test_config_invalid_key_cleans_ram(self): self.failed_preparation('decrypt')
    def test_config_transform_failure_cleans_ram(self): self.failed_preparation('update')
    def test_config_encryption_failure_cleans_ram(self): self.failed_preparation('encrypt')
    def test_config_roundtrip_failure_cleans_ram(self): self.failed_preparation('roundtrip')
    def test_config_build_failure_cleans_plaintext_and_link(self): self.failed_preparation('build')

    def test_config_candidate_ciphertext_tampering_blocks_validation(self):
        self.prepare()
        (self.candidate / '.env.encrypted').write_bytes(b'SYNTHETIC_TAMPER')
        self.secret.reset_mock()
        with self.assertRaises(safety.Refusal): simple.validate(self.s, self.runner, self.args.operation_id)
        self.secret.assert_not_called()
        self.assertEqual(self.assert_clean()['stage'], 'rejected')

    def test_config_active_ciphertext_drift_blocks_publication(self):
        def drift(root):
            (self.active / '.env.encrypted').write_bytes(b'SYNTHETIC_ACTIVE_DRIFT')
        self.runner.on_build = drift
        with self.assertRaises(safety.Refusal): self.prepare()
        self.assertEqual(self.assert_clean()['stage'], 'rejected')

    def test_config_unreviewed_v2_change_rejects_and_cleans_validation(self):
        self.prepare()
        old, new = cases.configurations()
        new['nium_standard_usd_swift']['authorization']['schema_version'] = 99
        a, b, _ = cases.snapshots(old, new)
        self.runner.snapshots = [a, b]
        with self.assertRaises(safety.Refusal): simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.assert_clean()['stage'], 'rejected')

    def test_config_fresh_process_validation_without_key_synthetic_snapshots(self):
        self.prepare()
        self.update_path.unlink()
        names = ('RELEASES', 'STORAGE', 'WEB_PARENT', 'STATE', 'BACKUP_DIR', 'RAM_ROOT',
                 'DEPLOY_USER', 'COORDINATION_ROOT', 'NGINX_SITE', 'NGINX_PREFIX',
                 'REFERENCE_PREFIXES', 'WRAPPER', 'WORKER', 'POOLS')
        constants = {k: getattr(simple, k) for k in names}
        constants = {k: str(v) if isinstance(v, Path) else v for k, v in constants.items()}
        program = 'import sys; sys.path[:0]=sys.argv[1:3]; from config_preparation_cases import validate_fixture; validate_fixture()'
        payload = {'constants': constants, 'settings': str(self.settings_path),
                   'operation': self.args.operation_id, 'snapshots': [self.old, self.new],
                   'backend': simple_cases.BACKEND}
        result = subprocess.run(['/usr/bin/python3', '-I', '-B', '-c', program, str(cases.LIB), str(cases.HERE)],
            input=json.dumps(payload).encode(), capture_output=True, env=safety.clean_environment(), timeout=30)
        self.assertTrue(result.returncode == 0 and result.stdout == b'PASS simple_prepared_only\n' and not result.stderr,
                        'fresh_synthetic_validation')
        self.assertEqual(self.assert_clean()['stage'], 'prepared_only')

    def test_config_real_selected_helper_pipeline(self):
        # Real PHP + installed Laravel library, no application bootstrap. Every
        # plaintext fixture resides under the existing checked tmpfs test root.
        settings, encrypted_helper = self.real_php_fixture()
        installed = encrypted_helper.parent
        helper = installed / 'update_dotenv.php'
        helper.write_bytes((simple.LIB / helper.name).read_bytes()); helper.chmod(0o644)
        self.stack.enter_context(patch.object(simple, 'LIB', installed))
        app = self.root / 'real-config-app'
        import shutil
        app.mkdir(mode=0o755)
        app.chmod(0o755)
        vendor = app / 'vendor'
        shutil.copytree(cases.REPO / 'vendor', vendor)
        vendor.chmod(0o755)
        self.assertTrue((vendor / 'autoload.php').is_file())
        inputs = self.root / 'real-inputs'; inputs.mkdir(mode=0o700)
        os.chown(inputs, self.uid, self.gid)
        plain = b'APP_ENV=production\nAPP_KEY=synthetic-existing-key\nSYNTHETIC=' + simple_cases.CANARY + b'\n'
        for name, data in [('plain', plain), ('updates', json.dumps(self.update['updates']).encode())]:
            file = inputs / name; file.write_bytes(data); file.chmod(0o600); os.chown(file, self.uid, self.gid)
        runner = safety.Runner(simple_cases.BACKEND, protected_paths=(self.active, self.shared, self.releases))
        revised = simple.php(settings, runner, 'update_dotenv.php', [app, inputs / 'plain', inputs / 'updates'],
                             cwd=app, capture=True)
        self.assertIn(simple_cases.CANARY, revised)
        updated = inputs / 'updated'; updated.write_bytes(revised); updated.chmod(0o600); os.chown(updated, self.uid, self.gid)
        key = b'base64:' + base64.b64encode(b'S' * 32)
        with safety.secret_pipe(key) as fd:
            ciphertext = simple.php(settings, runner, 'encrypted_environment.php',
                ['encrypt-verified', app, updated, '-', fd, 'AES-256-CBC'], cwd=app, capture=True, pass_fds=(fd,))
        self.assertNotIn(simple_cases.CANARY, ciphertext)
        encrypted = inputs / 'encrypted'; encrypted.write_bytes(ciphertext); encrypted.chmod(0o600); os.chown(encrypted, self.uid, self.gid)
        with safety.secret_pipe(key) as fd:
            recovered = simple.php(settings, runner, 'encrypted_environment.php',
                ['decrypt-capture', app, encrypted, '-', fd, 'AES-256-CBC'], cwd=app, capture=True, pass_fds=(fd,))
        self.assertTrue(recovered == revised, 'real_encrypted_capture_roundtrip')
        with safety.secret_pipe(b'base64:' + base64.b64encode(b'W' * 32)) as fd:
            with self.assertRaises(safety.Refusal):
                simple.php(settings, runner, 'encrypted_environment.php',
                    ['decrypt-capture', app, encrypted, '-', fd, 'AES-256-CBC'], cwd=app, capture=True, pass_fds=(fd,))

    def test_config_real_dotenv_patch_diagnostics_and_capture_guards(self):
        # Same trusted tmpfs, actual PHP executable, library copy and selected
        # Runner as the existing helper pipeline. No encryption is invoked here.
        import shutil
        settings, encrypted_helper = self.real_php_fixture()
        helper = encrypted_helper.parent / 'update_dotenv.php'
        helper.write_bytes((simple.LIB / helper.name).read_bytes())
        helper.chmod(0o644)
        self.stack.enter_context(patch.object(simple, 'LIB', helper.parent))
        app = self.root / 'dotenv-diagnostic-app'
        app.mkdir(mode=0o755); app.chmod(0o755)
        vendor = app / 'vendor'
        shutil.copytree(cases.REPO / 'vendor', vendor)
        vendor.chmod(0o755)
        inputs = self.root / 'dotenv-diagnostic-inputs'
        inputs.mkdir(mode=0o700); os.chown(inputs, self.uid, self.gid)
        plain, updates = inputs / 'synthetic-dotenv.txt', inputs / 'synthetic-updates.json'
        for file in (plain, updates):
            file.touch(mode=0o600); os.chown(file, self.uid, self.gid)
        runner = safety.Runner(simple_cases.BACKEND, protected_paths=(self.active, self.shared, self.releases))
        original = safety.tree_identity(self.active)

        def write_fixture(text, values):
            plain.write_bytes(text)
            updates.write_bytes(json.dumps(values).encode())

        write_fixture(b'DUP=first\nDUP=second\nTARGET=old\n', {'TARGET': 'new'})
        revised = simple.php(settings, runner, 'update_dotenv.php', [app, plain, updates], cwd=app, capture=True)
        self.assertTrue(revised == b'DUP=first\nDUP=second\nTARGET="new"\n', 'real_duplicate_preservation')

        for text, values, expected in [
            (b'A=first\nA=second\n', {'A': 'new'}, 'dotenv_duplicate_variable'),
            (b'A=old\n', {'A': 'bad\nvalue'}, 'dotenv_invalid_literal'),
            (b'BASE=old\nOTHER="${BASE}/tail"\n', {'BASE': 'new'}, 'dotenv_unrelated_value_changed'),
            (b'A="unterminated\n', {'A': 'new'}, 'dotenv_parser_alignment'),
            (b'A=bad\x00value\n', {'A': 'new'}, 'dotenv_invalid_input'),
            (b'_SEC06_UPDATE_EOF_=collision\n', {'NEW': 'new'}, 'dotenv_duplicate_variable'),
            (b'bad key=' + simple_cases.CANARY + b'\n', {'A': 'new'}, 'dotenv_unclassified'),
        ]:
            with self.subTest(code=expected):
                write_fixture(text, values)
                before = plain.read_bytes(), updates.read_bytes()
                with self.assertRaises(safety.Refusal) as caught:
                    simple.php(settings, runner, 'update_dotenv.php', [app, plain, updates], cwd=app, capture=True)
                self.assertEqual(caught.exception.args, (expected,))
                self.assertEqual(simple.safe_error(caught.exception), expected)
                self.assertNotIn(simple_cases.CANARY.decode(), repr(caught.exception))
                self.assertTrue(before == (plain.read_bytes(), updates.read_bytes()), 'readonly_dotenv_inputs')

        write_fixture(b'A=old\n', {'A': 'new'})
        argv = [settings.php, '-d', 'display_errors=0', '-d', 'log_errors=0', helper, app, plain, updates]
        # Root helper refusal remains independent of simple.php's UID guard.
        with self.assertRaises(safety.Refusal) as caught:
            safety.Runner(simple_cases.BACKEND).run(argv, capture=True)
        self.assertEqual(caught.exception.args, ('dotenv_invalid_runtime_user',))

        # Actual invalid descriptors; no mocked fstat, ownership or permissions.
        # These direct subprocesses test PHP guards, not filesystem confinement.
        for kind in ('permissions', 'owner', 'linked_file'):
            with self.subTest(descriptor=kind):
                if kind == 'linked_file':
                    descriptor = os.open(inputs / 'linked-capture', os.O_RDWR | os.O_CREAT | os.O_EXCL, 0o600)
                else:
                    descriptor = os.memfd_create('sec06-test-capture', os.MFD_CLOEXEC)
                    os.fchmod(descriptor, 0o640 if kind == 'permissions' else 0o600)
                    if kind == 'owner': os.fchown(descriptor, self.uid, self.gid)
                with os.fdopen(descriptor, 'w+b') as output:
                    result = subprocess.run([str(v) for v in argv], user=self.uid, group=self.gid,
                        extra_groups=[], cwd=app, env=safety.clean_environment(), stdin=subprocess.DEVNULL,
                        stdout=output, stderr=subprocess.PIPE, timeout=15)
                    output.seek(0)
                    self.assertTrue(result.returncode == 1 and output.read() == b'' and result.stderr == b'',
                                    'invalid_capture_refused_without_output')

        for source, target in ((plain, inputs / 'dotenv-link'), (updates, inputs / 'updates-link')):
            target.symlink_to(source)
            arguments = [app, target if source == plain else plain, target if source == updates else updates]
            with self.subTest(link=target.name), self.assertRaises(safety.Refusal) as caught:
                simple.php(settings, runner, 'update_dotenv.php', arguments, cwd=app, capture=True)
            self.assertEqual(caught.exception.args, ('dotenv_invalid_capture_descriptor',))
        self.assertEqual(safety.tree_identity(self.active), original)


def validate_fixture():
    """Fresh-process synthetic boot, real pinned files; intentionally no key input."""
    data = json.load(sys.stdin)
    path_names = {'RELEASES', 'STORAGE', 'WEB_PARENT', 'STATE', 'BACKUP_DIR', 'RAM_ROOT',
                  'COORDINATION_ROOT', 'NGINX_SITE'}
    with contextlib.ExitStack() as stack:
        for name, value in data['constants'].items():
            converted = Path(value) if name in path_names else tuple(value) if name == 'REFERENCE_PREFIXES' else value
            stack.enter_context(patch.object(simple, name, converted))
        original = safety.trusted
        def trusted(path, **kwargs):
            p = Path(path)
            return p if p.parent == simple.LIB or p == Path('/usr/bin/php8.3') else original(p, **kwargs)
        stack.enter_context(patch.object(simple, 'trusted', side_effect=trusted))
        stack.enter_context(patch.object(simple, 'native_tools'))
        stack.enter_context(patch.object(runtime, 'processes_referencing', return_value=[]))
        stack.enter_context(patch.object(simple.resources, 'input_secret', side_effect=AssertionError('unexpected_key_request')))
        runner = simple_cases.SyntheticRunner(data['backend']); runner.snapshots = data['snapshots']
        simple.validate(simple.load_settings(data['settings']), runner, data['operation'])


def suite(parent, backend):
    simple_cases.PARENT, simple_cases.BACKEND = parent, backend
    # Inherited SEC06 tests remain registered exactly once by simple_cases.
    names = [name for name in unittest.defaultTestLoader.getTestCaseNames(ConfigPreparation)
             if name.startswith('test_config_')]
    return unittest.TestSuite(ConfigPreparation(name) for name in names)
