"""SEC06 disposable sources. Synthetic app/DB orchestration; named real FD,
PHP capture and selected-kernel checks. Never boots the actual application.
"""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import pwd
import shutil
import stat
import tarfile
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch

import backups
import fixtures
import runtime
import safety
import simple_workflow as simple

PARENT = None
BACKEND = None
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'


class SyntheticRunner:
    def __init__(self, backend):
        self.backend, self.calls, self.fail = backend, [], None
        self.snapshots = [fixtures.snapshot(), fixtures.snapshot()]
        self.on_build = None

    def run(self, argv, **kwargs):
        words = [str(v) for v in argv]
        self.calls.append((words, kwargs))
        if words == ['/usr/bin/crontab', '-u', 'root', '-l']:
            return b'* * * * * /synthetic/production-scheduler\n'
        helper = next((Path(v).name for v in words if v.endswith('.php')), None)
        index = next(i for i, v in enumerate(words) if v.endswith('.php'))
        if kwargs.get('uid', 0) == 0:
            raise AssertionError('root_php_refused')
        if helper == 'encrypted_environment.php':
            if words[index + 1] != 'decrypt-capture' or kwargs['write_roots'] != []:
                raise AssertionError('unexpected_decryption_contract')
            if self.fail == 'decrypt':
                raise safety.Refusal('synthetic_decrypt_failure')
            return b'APP_ENV=production\nAPP_KEY=synthetic-existing-key\nSYNTHETIC=' + CANARY + b'\n'
        if helper == 'build_config.php':
            spec = safety.read_json(words[index + 2])
            root = Path(spec['workspace'])
            if self.fail == 'build':
                raise safety.Refusal('synthetic_build_failure')
            for name in simple.REQUIRED_CACHES:
                file = root / 'cache' / name
                file.write_bytes(b'<?php return []; // synthetic cache\n')
                file.chmod(0o600)
                account = pwd.getpwuid(kwargs['uid'])
                os.chown(file, account.pw_uid, account.pw_gid)
            if self.on_build:
                self.on_build(root)
            return b''
        if helper == 'validate_release.php':
            if self.fail == 'validate':
                raise safety.Refusal('synthetic_validation_failure')
            return json.dumps(self.snapshots.pop(0)).encode()
        raise AssertionError('unexpected_helper')


class SimpleCases(unittest.TestCase):
    def setUp(self):
        self.diagnostic_stage = 'trusted_fixture_setup'
        safety.trusted(PARENT, directory=True)
        directory = tempfile.TemporaryDirectory(prefix='sec06-simple-', dir=PARENT)
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.root.chmod(0o711)
        safety.tmpfs(self.root)
        self.stack = contextlib.ExitStack()
        self.addCleanup(self.stack.close)
        self.uid, self.gid = pwd.getpwnam('www-data').pw_uid, pwd.getpwnam('www-data').pw_gid
        deploy = pwd.getpwnam('nobody')
        self.web = self.root / 'web'
        self.releases = self.web / 'releases'
        self.active = self.releases / 'active-fixture'
        self.shared = self.web / 'shared'
        self.state, self.dest, self.ram = (self.root / n for n in ('state', 'backups', 'ram'))
        self.refs = self.root / 'references'
        for path in (self.active / 'bootstrap/cache', self.active / 'vendor', self.active / 'public',
                     self.shared / 'app/public', self.state, self.dest, self.ram, self.refs):
            path.mkdir(mode=0o700, parents=True, exist_ok=True)
        self.ram.chmod(0o755)
        self.web.chmod(0o775)
        os.chown(self.web, deploy.pw_uid, self.gid)
        for path in (self.releases, self.active):
            path.chmod(0o755)
        os.chown(self.active, deploy.pw_uid, deploy.pw_gid)
        for name, content in {'artisan': b'<?php // synthetic\n', 'vendor/autoload.php': b'<?php // inert\n',
                              '.env.encrypted': b'SYNTHETIC_EXISTING_CIPHERTEXT',
                              'bootstrap/cache/config.php': b'<?php return [];\n',
                              'bootstrap/cache/services.php': b'<?php return [];\n',
                              'bootstrap/cache/packages.php': b'<?php return [];\n'}.items():
            path = self.active / name
            path.write_bytes(content)
            path.chmod(0o600)
        os.chown(self.active / 'bootstrap/cache/config.php', self.uid, self.gid)
        (self.active / 'storage').symlink_to(self.shared)
        for name in ('wrapper', 'pool-one', 'pool-two', 'worker', 'site'):
            path = self.refs / name
            path.write_text(str(self.active) + '\n')
            path.chmod(0o600)
        alias = self.refs / 'site-enabled'
        alias.symlink_to(self.refs / 'site')
        self.lock = self.root / 'deployment.lock'
        self.lock.touch(mode=0o600)
        self.package = self.root / 'package.tar'
        fixtures.package(self.package, {
            'artisan': b'<?php // synthetic\n', 'composer.lock': b'{"packages": []}',
            'vendor/composer/installed.json': b'{"packages": [], "dev": false, "dev-package-names": []}',
            'vendor/autoload.php': b'<?php // inert\n',
            'vendor/composer/platform_check.php': b'<?php // inert\n',
            'bootstrap/app.php': b'<?php // inert\n', 'public/index.php': b'<?php // inert\n'})
        changes = {'RELEASES': self.releases, 'STORAGE': self.shared, 'WEB_PARENT': self.web,
                   'STATE': self.state, 'BACKUP_DIR': self.dest, 'RAM_ROOT': self.ram,
                   'DEPLOY_USER': 'nobody', 'COORDINATION_ROOT': self.root,
                   'NGINX_SITE': alias, 'NGINX_PREFIX': str(self.refs) + '/',
                   'REFERENCE_PREFIXES': (str(self.refs) + '/',), 'WRAPPER': str(self.refs / 'wrapper'),
                   'WORKER': str(self.refs / 'worker'),
                   'POOLS': {str(self.refs / n): '/synthetic/socket' for n in ('pool-one', 'pool-two')}}
        for name, value in changes.items():
            self.stack.enter_context(patch.object(simple, name, value))
        # Only installed tooling trust is mocked. Data-path/private JSON checks
        # use real no-follow, owner, mode, digest and tmpfs checks.
        def trusted(path, **kwargs):
            p = Path(path)
            if p.parent == simple.LIB or p == Path('/usr/bin/php8.3'):
                return p
            return safety.trusted(p, **kwargs)
        self.stack.enter_context(patch.object(simple, 'trusted', side_effect=trusted))
        self.stack.enter_context(patch.object(simple, 'native_tools'))
        self.scanner = self.stack.enter_context(patch.object(runtime, 'processes_referencing', return_value=[]))
        self.data = {'schema': 'sec06.simple.v1', 'enabled': True,
            'release_root': str(self.releases), 'active_release': str(self.active),
            'shared_storage': str(self.shared), 'php_binary': '/usr/bin/php8.3',
            'environment_cipher': 'AES-256-CBC', 'runtime_user': 'www-data', 'deploy_user': 'nobody',
            'confinement_backend': BACKEND, 'ram_root': str(self.ram), 'state_dir': str(self.state),
            'coordination_lock': str(self.lock), 'backup_dir': str(self.dest),
            'references': [str(self.refs / n) for n in ('wrapper', 'pool-one', 'pool-two', 'worker', 'site')],
            'nginx_target': str(self.refs / 'site'), 'runtime_environment': {},
            'required_config': ['app.key'], 'http_routes': [{'method': 'GET', 'uri': '/synthetic'}],
            'bootstrap_review': {'reviewed': True, 'active_identity': safety.tree_identity(self.active),
                                 'packages': [safety.digest(self.package)]},
            'database_validation_authorized': True,
            'database': {'host': '127.0.0.1', 'port': '5432', 'dbname': 'origin_wallet',
                         'user': 'origin_wallet_user', 'sslmode': 'require'},
            'database_policy_reviewed': True}
        self.settings_path = self.root / 'settings.json'
        self.rewrite()
        self.runner = SyntheticRunner(BACKEND)
        self.args = argparse.Namespace(operation_id='synthetic-operation', release_id='candidate-fixture',
            package=str(self.package), sha256=safety.digest(self.package), key_fd=None,
            password_fd=None, database_password_fd=None, kind=None, output=None)
        self.secret = self.stack.enter_context(patch.object(simple.resources, 'input_secret', return_value=CANARY))

    def rewrite(self):
        safety.write_json(self.settings_path, self.data, replace=self.settings_path.exists())
        self.s = simple.load_settings(self.settings_path)

    @property
    def candidate(self):
        return self.releases / self.args.release_id

    def prepare(self):
        simple.prepare(self.s, self.runner, self.args)

    def state_record(self):
        return safety.read_json(simple.journal_path(self.args.operation_id))

    def backup_args(self, kind):
        return argparse.Namespace(operation_id='synthetic-backup', kind=kind,
            output=str(self.dest / (kind + '.tar.gpg')), password_fd=None, database_password_fd=None)

    def backup_mock(self):
        def encrypted(producer, output, password, home, timeout=1800, *, on_open=None):
            with safety.open_regular(output, 'wb') as stream:
                on_open(os.fstat(stream.fileno()))
                original = io.BytesIO()
                producer(original)
                value = original.getvalue()
                stream.write(b'SYNTHETIC_CIPHERTEXT')
            return {'sha256': hashlib.sha256(value).hexdigest(), 'bytes': len(value)}
        self.encryption = self.stack.enter_context(patch.object(backups, 'encrypt', side_effect=encrypted))
        self.verification = self.stack.enter_context(patch.object(backups, 'verify', side_effect=
            lambda path, password, home, expected, kind: {**expected, 'members': 3}))
        self.stack.enter_context(patch.object(backups.subprocess, 'run'))

    def real_php_fixture(self):
        # Use the same installed CLI as the existing real PHP regressions.
        # The synthetic settings' 8.3 path is not an installed-host assertion.
        self.diagnostic_stage = 'executable_resolution'
        self.diagnostic_assertion = 'php_executable'
        executable = Path('/usr/bin/php').resolve(strict=True)
        self.assertTrue(executable.is_file() and os.access(executable, os.X_OK))
        self.diagnostic_stage = 'real_fixture_setup'
        installed = self.root / 'installed'
        installed.mkdir(mode=0o755)
        # The harness uses umask 077: mkdir(mode=0755) alone leaves 0700.
        installed.chmod(0o755)
        helper = installed / 'encrypted_environment.php'
        helper.write_bytes((simple.LIB / helper.name).read_bytes())
        helper.chmod(0o644)
        # Transport-only fixture input to the real launcher, not production
        # settings authority. Production PHP version/path validation is unchanged.
        settings = SimpleNamespace(php=executable, uid=self.uid, backend=BACKEND, data=self.s.data)
        return settings, helper

    def production_cache_fixture(self):
        cache = self.active / 'bootstrap/cache'
        os.chown(cache, self.uid, self.gid)
        cache.chmod(0o775)
        self.data['bootstrap_review']['active_identity'] = safety.tree_identity(self.active)
        self.rewrite()
        return cache

    def test_production_cache_active_topology_accepted(self):
        cache = self.production_cache_fixture()
        original = safety.tree_identity(self.active)
        with simple.Tree(self.active, self.s) as tree:
            entries = {name: info for name, info, _ in tree.inventory()}
            info = entries['bootstrap/cache']
            self.assertTrue(stat.S_ISDIR(info.st_mode))
            self.assertEqual((info.st_uid, info.st_gid, stat.S_IMODE(info.st_mode)),
                             (self.uid, self.gid, 0o775))
            self.assertEqual(simple.active_state(self.s, tree), original)
            with tree.file('bootstrap/cache/config.php') as stream:
                self.assertEqual(stream.read(), b'<?php return [];\n')
            # The compatibility path authorizes reads, never active writes.
            with self.assertRaises(safety.Refusal):
                tree.put('bootstrap/cache/forbidden', b'WRITE')
        self.assertFalse((cache / 'forbidden').exists())
        self.assertEqual(safety.tree_identity(self.active), original)

    def test_production_cache_source_backup(self):
        self.production_cache_fixture()
        original = safety.tree_identity(self.active)
        # Exercise actual descriptor reads and tar metadata before mocked GPG.
        payload = io.BytesIO()
        with simple.Tree(self.active, self.s) as tree:
            simple.source_producer(tree, {'references': []})(payload)
        payload.seek(0)
        with tarfile.open(fileobj=payload, mode='r:') as archive:
            cache = archive.getmember('release/bootstrap/cache')
            self.assertTrue(cache.isdir())
            self.assertEqual((cache.uid, cache.gid, cache.mode), (self.uid, self.gid, 0o775))
            self.assertEqual(archive.getmember('release/bootstrap/cache/config.php').mode, 0o600)
            self.assertEqual(archive.getmember('release/.env.encrypted').mode, 0o600)
            self.assertNotIn('release/.env', archive.getnames())
        self.backup_mock()
        args = self.backup_args('release')
        simple.backup(self.s, self.runner, args)
        record = safety.read_json(simple.journal_path(args.operation_id))
        self.assertEqual(record['stage'], 'verified')
        self.assertTrue(Path(args.output).is_file())
        self.assertIsNone(record['temporary'])
        self.assertEqual(safety.tree_identity(self.active), original)

    def test_production_cache_other_writable_directories_rejected(self):
        cache = self.production_cache_fixture()
        nested = cache / 'nested'
        nested.mkdir(mode=0o700)
        for path in (self.active / 'bootstrap', self.active / 'vendor', nested):
            with self.subTest(path=path.relative_to(self.active).as_posix()):
                before = stat.S_IMODE(path.stat().st_mode)
                try:
                    path.chmod(0o775)
                    with simple.Tree(self.active, self.s) as tree, self.assertRaises(safety.Refusal):
                        tree.inventory()
                finally:
                    path.chmod(before)

    def test_production_cache_writable_files_rejected(self):
        cache = self.production_cache_fixture()
        for name in ('config.php', 'services.php', 'packages.php'):
            with self.subTest(name=name):
                path = cache / name
                try:
                    path.chmod(0o660)
                    with simple.Tree(self.active, self.s) as tree, self.assertRaises(safety.Refusal):
                        tree.inventory()
                finally:
                    path.chmod(0o600)

    def test_production_cache_wrong_metadata_rejected(self):
        cache = self.production_cache_fixture()
        for uid, gid, mode in ((0, self.gid, 0o775), (self.s.deploy_uid, self.gid, 0o775),
                               (self.uid, 0, 0o775), (self.uid, self.gid, 0o777),
                               (self.uid, self.gid, 0o776), (self.uid, self.gid, 0o2775)):
            with self.subTest(uid=uid, gid=gid, mode=mode):
                try:
                    os.chown(cache, uid, gid)
                    cache.chmod(mode)
                    with simple.Tree(self.active, self.s) as tree:
                        with self.assertRaises(safety.Refusal):
                            tree.inventory()
                        with self.assertRaises(safety.Refusal):
                            with tree.file('bootstrap/cache/config.php'):
                                pass
                finally:
                    os.chown(cache, self.uid, self.gid)
                    cache.chmod(0o775)

    def test_production_cache_symlink_substitution_rejected(self):
        cache = self.production_cache_fixture()
        with simple.Tree(self.active, self.s) as tree:
            cache.rename(cache.with_name('original-cache'))
            cache.symlink_to('original-cache')
            with self.assertRaises(safety.Refusal):
                tree.inventory()
            with self.assertRaises((safety.Refusal, OSError)):
                with tree.file('bootstrap/cache/config.php'):
                    pass

    def test_production_cache_candidate_restrictions_preserved(self):
        self.production_cache_fixture()
        self.prepare()
        cache = self.candidate / 'bootstrap/cache'
        self.assertEqual(stat.S_IMODE(cache.stat().st_mode), 0o750)
        os.chown(cache, self.uid, self.gid)
        cache.chmod(0o775)
        with simple.Tree(self.candidate, self.s) as tree:
            with self.assertRaises(safety.Refusal):
                tree.inventory()
            with self.assertRaises(safety.Refusal):
                with tree.file('bootstrap/cache/config.php'):
                    pass
            with self.assertRaises(safety.Refusal):
                with tree.directory('bootstrap/cache', create=True):
                    pass
        with self.assertRaises(safety.Refusal):
            simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'rejected')

    def test_production_cache_preparation_and_validation(self):
        self.production_cache_fixture()
        original = safety.tree_identity(self.active)
        self.prepare()
        simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'prepared_only')
        self.assertIsNone(self.state_record()['temporary'])
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        self.assertEqual(safety.tree_identity(self.active), original)

    def test_settings_private_duplicate_and_unknown_fields(self):
        self.settings_path.chmod(0o640)
        with self.assertRaises(safety.Refusal):
            simple.load_settings(self.settings_path)
        self.settings_path.chmod(0o600)
        self.settings_path.write_text('{"schema":1,"schema":2}')
        with self.assertRaises(safety.Refusal):
            simple.load_settings(self.settings_path)
        self.data['command'] = '/synthetic/arbitrary-command'
        with self.assertRaises(safety.Refusal):
            self.rewrite()

    def test_disabled_settings_refused(self):
        self.data['enabled'] = False
        with self.assertRaises(safety.Refusal):
            self.rewrite()

    def test_bootstrap_review_required_before_secret_and_build(self):
        self.data['bootstrap_review']['reviewed'] = False
        self.rewrite()
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.secret.assert_not_called()
        self.assertFalse(self.candidate.exists())
        self.assertEqual(self.runner.calls, [])

    def test_package_review_and_database_boot_authority_required(self):
        for field in ('package', 'database'):
            with self.subTest(field=field):
                if field == 'package':
                    self.data['bootstrap_review']['packages'] = []
                else:
                    self.data['bootstrap_review']['packages'] = [self.args.sha256]
                    self.data['database_validation_authorized'] = False
                self.rewrite()
                with self.assertRaises(safety.Refusal):
                    self.prepare()
        self.secret.assert_not_called()

    def test_nonroot_ram_build_and_ciphertext_reuse(self):
        original = safety.tree_identity(self.active)
        self.prepare()
        self.assertEqual((self.candidate / '.env.encrypted').read_bytes(),
                         (self.active / '.env.encrypted').read_bytes())
        self.assertEqual(safety.tree_identity(self.active), original)
        record = self.state_record()
        self.assertEqual(record['stage'], 'built_unvalidated')
        self.assertIsNone(record['temporary'])
        self.assertFalse(Path(record['temporary_intent']).exists())
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        for words, kwargs in self.runner.calls:
            if any(v.endswith('.php') for v in words):
                self.assertEqual(kwargs['uid'], self.uid)
                if any(Path(v).name == 'build_config.php' for v in words):
                    cache = Path(record['temporary_intent']) / 'cache'
                    self.assertEqual(kwargs['extra'], simple.cache_paths(cache))
                    self.assertEqual(kwargs['write_roots'], [cache])
                else:
                    self.assertEqual(kwargs['write_roots'], [])
        self.assertNotIn(CANARY, simple.journal_path(self.args.operation_id).read_bytes())

    def test_persistent_validation_without_key_or_ram_dependency(self):
        self.prepare()
        self.secret.reset_mock()
        simple.validate(self.s, self.runner, self.args.operation_id)
        self.secret.assert_not_called()
        record = self.state_record()
        self.assertEqual(record['stage'], 'prepared_only')
        self.assertTrue(record['persistent_cache_validated'])
        self.assertFalse(record['environment_key_required_at_boot'])
        self.assertFalse(record['runtime_transition_authorized'])
        self.assertFalse(record['financial_drain_verified'])
        self.assertIsNone(record['temporary'])
        calls = [(w, k) for w, k in self.runner.calls if any(Path(v).name == 'validate_release.php' for v in w)]
        self.assertEqual(len(calls), 2)
        for (_, kwargs), release in zip(calls, (self.active, self.candidate)):
            self.assertEqual(kwargs['extra'], simple.controller.cache_paths(release))
            self.assertEqual(kwargs['write_roots'], [])

    def test_app_key_change_rejects_validation(self):
        self.prepare()
        self.runner.snapshots[1]['protected']['app.key'] = 'changed-synthetic-key'
        with self.assertRaises(safety.Refusal):
            simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'rejected')

    def test_decrypt_failure_removes_ram_resources(self):
        self.runner.fail = 'decrypt'
        with self.assertRaises(safety.Refusal):
            self.prepare()
        record = self.state_record()
        self.assertEqual(record['stage'], 'rejected')
        self.assertIsNone(record['temporary'])
        self.assertFalse(Path(record['temporary_intent']).exists())

    def test_build_failure_removes_plaintext_and_link(self):
        self.runner.fail = 'build'
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertIsNone(self.state_record()['temporary'])
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        self.assertFalse(Path(self.state_record()['temporary_intent']).exists())

    def test_cache_path_leak_rejected_before_publication(self):
        self.runner.on_build = lambda root: (root / 'cache/config.php').write_bytes(str(root).encode())
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertEqual(self.state_record()['stage'], 'rejected')
        self.assertFalse((self.candidate / 'bootstrap/cache/config.php').exists())

    def test_cache_symlink_refused_and_cleanup_requires_investigation(self):
        def substitute(root):
            path = root / 'cache/config.php'
            path.unlink()
            path.symlink_to(self.active / 'bootstrap/cache/config.php')
        self.runner.on_build = substitute
        original = (self.active / 'bootstrap/cache/config.php').read_bytes()
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertEqual(self.state_record()['stage'], 'cleanup_failed')
        self.assertEqual((self.active / 'bootstrap/cache/config.php').read_bytes(), original)

    def test_candidate_collision_never_overwrites(self):
        self.candidate.mkdir()
        (self.candidate / 'sentinel').write_bytes(b'PRESERVE')
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertEqual((self.candidate / 'sentinel').read_bytes(), b'PRESERVE')
        self.secret.assert_not_called()

    def test_no_follow_ancestor_substitution_before_write(self):
        with simple.Tree(self.active, self.s) as tree:
            self.releases.rename(self.web / 'original-releases')
            replacement = self.web / 'replacement'
            replacement.mkdir()
            self.releases.symlink_to(replacement)
            with self.assertRaises((safety.Refusal, OSError)):
                tree.put('forbidden', b'WRITE')
        self.assertFalse((replacement / 'forbidden').exists())
        self.assertFalse((self.web / 'original-releases/active-fixture/forbidden').exists())

    def test_replaced_directory_inode_refused(self):
        with simple.Tree(self.active, self.s) as tree:
            self.active.rename(self.releases / 'original-active')
            self.active.mkdir()
            with self.assertRaises(safety.Refusal):
                tree.put('forbidden', b'WRITE')
        self.assertFalse((self.active / 'forbidden').exists())

    def test_live_candidate_refused_before_key(self):
        self.scanner.return_value = [424242]
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.secret.assert_not_called()

    def test_candidate_promotion_blocks_validation(self):
        self.prepare()
        (self.refs / 'wrapper').write_text(str(self.candidate))
        with self.assertRaises(safety.Refusal):
            simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'rejected')

    def test_bound_recovery_rejects_candidate_and_preserves_unrelated_file(self):
        self.prepare()
        record = self.state_record()
        with simple.Tree(self.candidate, self.s) as tree:
            root = simple.allocate(self.s, record)
            simple.ram_put(self.s, root, '.env', CANARY)
            record['temporary']['link'] = tree.link('.env', root / 'inputs/.env')
            simple.save(self.s, record, 'building')
        other = self.ram / 'unrelated'
        other.write_bytes(b'PRESERVE')
        with patch.object(safety, 'confirm'):
            simple.recover(self.s, self.runner, self.args.operation_id)
        self.assertFalse(root.exists())
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        self.assertEqual(other.read_bytes(), b'PRESERVE')
        self.assertEqual(self.state_record()['stage'], 'recovered_rejected')
        # Simulate cleanup completing before its journal update, or RAM loss.
        # The stale exact record must allow rejection without prefix deletion.
        simple.save(self.s, record, 'building')
        with patch.object(safety, 'confirm'):
            simple.recover(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'recovered_rejected')
        self.assertEqual(other.read_bytes(), b'PRESERVE')
        # Simulate reboot removing tmpfs while the persistent dotenv link stays.
        record = self.state_record()
        with simple.Tree(self.candidate, self.s) as tree:
            root = simple.allocate(self.s, record)
            simple.ram_put(self.s, root, '.env', CANARY)
            record['temporary']['link'] = tree.link('.env', root / 'inputs/.env')
            simple.save(self.s, record, 'building')
        (root / 'inputs/.env').unlink()
        (root / 'inputs').rmdir()
        (root / 'cache').rmdir()
        root.rmdir()
        self.assertTrue(os.path.lexists(self.candidate / '.env'))
        self.assertFalse((self.candidate / '.env').exists())
        with patch.object(safety, 'confirm'):
            simple.recover(self.s, self.runner, self.args.operation_id)
        self.assertFalse(os.path.lexists(self.candidate / '.env'))
        self.assertIsNone(self.state_record()['temporary'])
        self.assertEqual(self.state_record()['stage'], 'recovered_rejected')
        self.assertEqual(other.read_bytes(), b'PRESERVE')

    def test_cleanup_inode_mismatch_preserves_link_and_plaintext(self):
        self.prepare()
        record = self.state_record()
        with simple.Tree(self.candidate, self.s) as tree:
            root = simple.allocate(self.s, record)
            simple.ram_put(self.s, root, '.env', CANARY)
            record['temporary']['link'] = tree.link('.env', root / 'inputs/.env')
            record['temporary']['children']['cache']['inode'] += 1
            with self.assertRaises(safety.Refusal):
                simple.cleanup(self.s, record, self.runner, tree)
        self.assertEqual((root / 'inputs/.env').read_bytes(), CANARY)
        self.assertTrue((self.candidate / '.env').is_symlink())

    def test_validation_failure_cleans_owned_spec_and_ram(self):
        self.prepare()
        self.runner.fail = 'validate'
        with self.assertRaises(safety.Refusal):
            simple.validate(self.s, self.runner, self.args.operation_id)
        self.assertEqual(self.state_record()['stage'], 'rejected')
        self.assertFalse(Path(self.state_record()['temporary_intent']).exists())

    def test_ssl_modes_never_allow_cleartext_or_unknown_policy(self):
        for mode in ('disable', 'allow', 'prefer', 'unknown'):
            with self.subTest(mode=mode), self.assertRaises(safety.Refusal):
                simple.database_profile({**self.data['database'], 'sslmode': mode}, True)
        with self.assertRaises(safety.Refusal):
            simple.database_profile(self.data['database'], False)
        profile = simple.database_profile(self.data['database'], True)
        self.assertEqual(profile['connection']['sslmode'], 'require')
        self.assertEqual(profile['tls_files'], {})  # No invented CA requirement.

    def test_exact_local_database_target_required(self):
        for name, value in (('host', '192.0.2.1'), ('host', 'localhost'), ('port', '6432'),
                            ('dbname', 'staging'), ('user', 'postgres')):
            with self.subTest(name=name, value=value), self.assertRaises(safety.Refusal):
                simple.database_profile({**self.data['database'], name: value}, True)

    def test_unknown_database_transport_rejected_before_password(self):
        self.data['database_policy_reviewed'] = False
        self.rewrite()
        with self.assertRaises(safety.Refusal):
            simple.backup(self.s, self.runner, self.backup_args('database'))
        self.secret.assert_not_called()

    def test_independent_encrypted_source_backup(self):
        self.backup_mock()
        args = self.backup_args('release')
        simple.backup(self.s, self.runner, args)
        record = safety.read_json(simple.journal_path(args.operation_id))
        self.assertEqual(record['stage'], 'verified')
        self.assertFalse(record['reference_inventory_complete'])
        self.assertFalse(record['atomic_source_snapshot'])
        self.assertFalse(record['runtime_transition_authorized'])
        self.assertNotIn('candidate', record)
        self.assertIsNone(record['temporary'])
        self.assertFalse(self.candidate.exists())

    def test_independent_database_uses_native_profile_without_php(self):
        self.backup_mock()
        def produce(sink):
            sink.write(b'SYNTHETIC_DATABASE_STREAM')
        with patch.object(backups, 'profile_database_producer', return_value=(produce, ())) as native:
            simple.backup(self.s, self.runner, self.backup_args('database'))
        self.assertEqual(native.call_args.args[0], self.data['database'])
        self.assertFalse(any(any(v.endswith('.php') for v in words) for words, _ in self.runner.calls))

    def test_backup_verification_failure_removes_owned_partial(self):
        self.backup_mock()
        self.verification.side_effect = safety.Refusal('synthetic_wrong_password_or_truncated_stream')
        args = self.backup_args('release')
        with self.assertRaises(safety.Refusal):
            simple.backup(self.s, self.runner, args)
        record = safety.read_json(simple.journal_path(args.operation_id))
        self.assertEqual(record['stage'], 'failed')
        self.assertFalse(Path(args.output).exists())
        self.assertFalse(Path(record['partial']).exists())
        self.assertIsNone(record['temporary'])

    def test_backup_producer_failure_removes_owned_partial(self):
        self.backup_mock()
        def produce(sink):
            raise safety.Refusal('synthetic_producer_failure')
        with patch.object(simple, 'source_producer', return_value=produce):
            with self.assertRaises(safety.Refusal):
                simple.backup(self.s, self.runner, self.backup_args('release'))
        self.assertFalse(any(self.dest.glob('*.partial')))

    def test_backup_output_collision_preserved(self):
        self.backup_mock()
        args = self.backup_args('release')
        Path(args.output).write_bytes(b'PRESERVE')
        with self.assertRaises(safety.Refusal):
            simple.backup(self.s, self.runner, args)
        self.assertEqual(Path(args.output).read_bytes(), b'PRESERVE')
        self.encryption.assert_not_called()

    def test_backup_orphan_publication_is_not_accepted(self):
        self.backup_mock()
        args = self.backup_args('release')
        original = simple.save
        def fail_result(s, record, stage, **kwargs):
            if stage == 'verified':
                raise OSError('synthetic_result_failure')
            return original(s, record, stage, **kwargs)
        with patch.object(simple, 'save', side_effect=fail_result):
            with self.assertRaises(OSError):
                simple.backup(self.s, self.runner, args)
        self.assertTrue(Path(args.output).exists())
        self.assertEqual(safety.read_json(simple.journal_path(args.operation_id))['stage'], 'orphan_published')
        with self.assertRaises(safety.Refusal):
            simple.backup(self.s, self.runner, args)

    def test_fixed_diagnostics_and_unused_descriptor_cleanup(self):
        self.assertEqual(simple.safe_error(safety.Refusal(CANARY.decode().lower())), 'operation_failed')
        with safety.secret_pipe(CANARY) as original:
            descriptor = os.dup(original)
            with patch.object(simple, 'harden_process'), \
                    patch.object(simple, 'load_settings', side_effect=ValueError(CANARY)), \
                    contextlib.redirect_stderr(io.StringIO()) as output:
                self.assertEqual(simple.main(['prepare', '--settings', '/not-read', '--operation-id', 'test-case',
                    '--release-id', 'new-release', '--package', '/not-read', '--sha256', 'a' * 64,
                    '--key-fd', str(descriptor)]), 1)
            self.assertEqual(output.getvalue(), 'FAIL operation_failed\n')
            with self.assertRaises(OSError):
                os.fstat(descriptor)

    def test_real_php_nonroot_private_decrypt_capture(self):
        # Synthetic classes exercise transport/UID/output only; existing Laravel
        # encryption regressions retain real format/key compatibility coverage.
        settings, helper = self.real_php_fixture()
        vendor = self.root / 'capture-app/vendor'
        vendor.mkdir(parents=True)
        vendor.parent.chmod(0o755)
        vendor.chmod(0o755)
        (vendor / 'autoload.php').write_text('''<?php
namespace Illuminate\\Encryption;
class Encrypter {
    public function __construct($key, $cipher) {}
    public static function appearsEncrypted($value) { return true; }
    public function decrypt($value) { return "APP_KEY=synthetic-existing-key\\n"; }
}
namespace Dotenv;
class Dotenv { public static function parse($value) { return []; } }
''')
        (vendor / 'autoload.php').chmod(0o644)
        ciphertext = self.root / 'capture-ciphertext'
        ciphertext.write_bytes(b'SYNTHETIC')
        ciphertext.chmod(0o644)
        runner = safety.Runner(BACKEND)
        self.diagnostic_stage = 'real_php_capture'
        self.diagnostic_assertion = 'private_decrypt_capture'
        with safety.secret_pipe(CANARY) as descriptor, patch.object(simple, 'LIB', helper.parent):
            captured = simple.php(settings, runner, 'encrypted_environment.php',
                ['decrypt-capture', vendor.parent, ciphertext, '-', descriptor, 'AES-256-CBC'],
                cwd=vendor.parent, capture=True, pass_fds=(descriptor,))
        self.diagnostic_stage = 'postconditions'
        self.assertEqual(captured, b'APP_KEY=synthetic-existing-key\n')

    def test_real_php_capture_refuses_root_before_vendor(self):
        settings, helper = self.real_php_fixture()
        self.diagnostic_stage = 'real_php_root_refusal'
        self.diagnostic_assertion = 'root_capture_refusal'
        with safety.secret_pipe(CANARY) as descriptor:
            with self.assertRaises(safety.Refusal) as caught:
                safety.Runner(BACKEND).run([settings.php, '-d', 'display_errors=0', '-d', 'log_errors=0',
                    helper, 'decrypt-capture', '/not-a-vendor-root',
                    '/not-read', '-', descriptor, 'AES-256-CBC'], capture=True, pass_fds=(descriptor,))
        self.diagnostic_stage = 'postconditions'
        self.assertEqual(caught.exception.args, ('child_failed',))

    def test_real_selected_boundary_blocks_active_and_shared_writes(self):
        self.diagnostic_stage = 'real_fixture_setup'
        record = simple.new_record(self.s, 'kernel-fixture', 'preparation')
        simple.save(self.s, record, 'preparing', first=True)
        root = simple.allocate(self.s, record)
        # DAC permits both writes. Only the selected kernel boundary should deny.
        self.shared.chmod(0o755)
        active = self.root / 'active-runtime-cache'
        shared = self.shared / 'sentinel'
        for path in (active, shared):
            path.write_bytes(b'UNCHANGED')
            path.chmod(0o600)
            os.chown(path, self.uid, self.gid)
        # Mandatory control before confinement, using the very same runtime
        # identity/paths. No retry/fallback: failure aborts this test. O_WRONLY
        # without O_TRUNC proves actual write access without changing contents.
        self.diagnostic_stage = 'kernel_dac_precondition'
        self.diagnostic_assertion = 'kernel_write_control'
        control = ('import os,sys; '
                   'assert os.getresuid()==(int(sys.argv[1]),)*3; '
                   'assert os.getresgid()==(int(sys.argv[2]),)*3; '
                   'assert os.getgroups()==[]; '
                   '\nfor name in sys.argv[3:]:\n'
                   ' fd=os.open(name,os.O_WRONLY|os.O_NOFOLLOW); os.close(fd)')
        runner = safety.Runner(BACKEND)
        runner.run(['/usr/bin/python3', '-I', '-B', '-c', control,
                    self.uid, self.gid, active, shared], uid=self.uid, cwd=self.root)
        program = ('import errno,os,pathlib,sys; denied=0; '
                   'expected=errno.EROFS if sys.argv[4]=="mount_namespace" else errno.EACCES; '
                   'assert os.getresuid()==(int(sys.argv[5]),)*3; '
                   'assert os.getresgid()==(int(sys.argv[6]),)*3; '
                   'assert os.getgroups()==[]; '
                   '\nfor name in sys.argv[1:3]:\n'
                   ' try: pathlib.Path(name).write_bytes(b"BAD")\n'
                   ' except OSError as error:\n'
                   '  assert error.errno==expected; denied+=1\n'
                   'pathlib.Path(sys.argv[3]).write_bytes(b"ALLOWED"); '
                   'sys.exit(0 if denied==2 else 1)')
        self.diagnostic_stage = 'selected_boundary_child'
        self.diagnostic_assertion = 'kernel_write_denial'
        runner.run(['/usr/bin/python3', '-I', '-B', '-c', program,
            active, shared, root / 'cache/config.php', BACKEND, self.uid, self.gid],
            uid=self.uid, cwd=self.root, write_roots=[root / 'cache'])
        self.diagnostic_stage = 'postconditions'
        self.assertEqual(active.read_bytes(), b'UNCHANGED')
        self.assertEqual(shared.read_bytes(), b'UNCHANGED')
        self.assertEqual((root / 'cache/config.php').read_bytes(), b'ALLOWED')


def suite(parent, backend):
    global PARENT, BACKEND
    PARENT, BACKEND = parent, backend
    return unittest.defaultTestLoader.loadTestsFromTestCase(SimpleCases)
