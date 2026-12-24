"""SEC05 synthetic authority/FS tests. PHP, native backup/service calls are mocks.

No application boot, live database, cron install or service transition occurs.
Real confinement tests remain separately identified in namespace_cases/run.py.
"""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

import backups
import controller
import fixtures
import manifest as legacy
import operation_manifest as authority
import operator_workflow as workflow
import runtime
import safety

PARENT = None
BACKEND = None
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'


class SyntheticRunner:
    def __init__(self, backend, cron, fail=None):
        self.backend, self.cron, self.fail, self.calls = backend, cron, fail, []
        self.validation_results = [fixtures.snapshot(), fixtures.snapshot()]

    def run(self, argv, **kwargs):
        words = [str(v) for v in argv]
        self.calls.append((words, kwargs))
        if words[0] == '/usr/bin/crontab':
            if words != ['/usr/bin/crontab', '-u', 'root', '-l']:
                raise AssertionError('unexpected_crontab_operation')
            return self.cron
        if words[0] == '/usr/bin/python3':
            return b''  # Mocked fixed os.access checker, never app execution.
        for name in ('encrypted_environment.php', 'build_config.php', 'validate_release.php'):
            positions = [index for index, word in enumerate(words) if Path(word).name == name]
            if not positions:
                continue
            index = positions[0]
            if name == 'encrypted_environment.php':
                if words[index + 1] != 'decrypt':
                    raise AssertionError('unexpected_encryption')
                output = Path(words[index + 4])
                output.write_bytes(b'APP_ENV=production\nSYNTHETIC=' + CANARY + b'\n')
                output.chmod(0o600)
                if self.fail == 'decrypt':
                    raise safety.Refusal('synthetic_decrypt_failure')
            elif name == 'build_config.php':
                if self.fail == 'build':
                    raise safety.Refusal('synthetic_build_failure')
                cache = Path(words[index + 1]) / 'bootstrap/cache/config.php'
                cache.write_bytes(b'<?php return []; // synthetic runtime cache\n')
                cache.chmod(0o600)
                uid = kwargs['uid']
                import pwd
                os.chown(cache, uid, pwd.getpwuid(uid).pw_gid)
            else:
                if self.fail == 'validate':
                    raise safety.Refusal('synthetic_validation_failure')
                return json.dumps(self.validation_results.pop(0)).encode()
            return b''
        raise AssertionError('unexpected_executable')


class OperatorCases(unittest.TestCase):
    def setUp(self):
        safety.trusted(PARENT, directory=True)
        temp = tempfile.TemporaryDirectory(prefix='sec05-operator-', dir=PARENT)
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        safety.tmpfs(self.root)
        self.stack = contextlib.ExitStack()
        self.addCleanup(self.stack.close)
        self.scanner = self.stack.enter_context(patch.object(runtime, 'processes_referencing', return_value=[]))
        self.counter = 0

    def fixture(self, kind='preparation'):
        self.counter += 1
        root = self.root / ('fixture-' + str(self.counter))
        root.mkdir(mode=0o700)
        ram = root / 'ram'
        ram.mkdir(mode=0o700)
        path, self.document, changes, cron = fixtures.operator_fixture(root, ram, BACKEND, kind=kind)
        for name, value in changes.items():
            self.stack.enter_context(patch.object(authority, name, value))
        self.stack.enter_context(patch.object(authority, 'tools'))
        self.path, self.cron = path, cron
        self.plan = authority.load(path, 'prepare' if kind == 'preparation' else 'backup')
        self.runner = SyntheticRunner(BACKEND, cron)
        return self.plan

    def rewrite(self):
        safety.write_json(self.path, self.document, replace=True)

    def review_change(self, **changes):
        path = Path(self.document['review']['file'])
        review = safety.read_json(path, root_control=True)
        review.update(changes)
        safety.write_json(path, review, replace=True)
        self.document['review']['sha256'] = safety.digest(path)
        self.rewrite()
        self.plan = authority.load(self.path, 'prepare')

    def prepare(self, fail=None):
        self.runner.fail = fail
        args = argparse.Namespace(dependencies='packaged', key_fd=None)
        with patch.object(workflow, 'secret', return_value=CANARY):
            workflow.prepare(args, self.plan, self.runner)

    def backup_mocks(self):
        def encrypt(producer, output, password, home, timeout=1800, *, on_open=None):
            with safety.open_regular(output, 'wb') as stream:
                if on_open:
                    on_open(os.fstat(stream.fileno()))
                content = io.BytesIO()
                producer(content)
                raw = content.getvalue()
                stream.write(b'SYNTHETIC_CIPHERTEXT')
            return {'sha256': hashlib.sha256(raw).hexdigest(), 'bytes': len(raw)}
        self.encryption = self.stack.enter_context(patch.object(backups, 'encrypt', side_effect=encrypt))
        self.verification = self.stack.enter_context(patch.object(backups, 'verify', side_effect=
            lambda path, password, home, expected, kind: {**expected, 'members': 1}))
        self.stack.enter_context(patch.object(backups.subprocess, 'run'))
        self.stack.enter_context(patch.object(workflow, 'secret', return_value=CANARY))
        self.stack.enter_context(patch.object(controller, 'load_state', side_effect=AssertionError('legacy_state_used')))
        self.stack.enter_context(patch.object(backups, 'backup', side_effect=AssertionError('legacy_backup_used')))

    def cleanup_approval(self):
        path = self.root / 'exact-cleanup.json'
        safety.write_json(path, {'schema': 'sec05.cleanup_approval.v1', 'operation': 'recover',
                                'manifest_sha256': self.plan.fingerprint,
                                'journal_sha256': safety.digest(self.plan.journal),
                                'issued_at': self.document['issued_at'], 'expires_at': self.document['expires_at'],
                                'cleanup_authorized': True})
        return path

    def test_authorities_are_mutually_exclusive(self):
        self.fixture()
        with self.assertRaises(safety.Refusal):
            authority.load(self.path, 'backup')
        self.assertIs(type(self.plan), authority.PreparationPlan)

    def test_legacy_manifest_rejects_sec05_schema(self):
        self.fixture()
        with self.assertRaises(safety.Refusal) as caught:
            legacy.Manifest(self.path)
        self.assertEqual(caught.exception.args, ('verified_manifest_required',))

    def test_unknown_transition_fields_rejected(self):
        self.fixture()
        self.document['services'] = {'supervisor': 'synthetic-shared'}
        self.rewrite()
        with self.assertRaises(safety.Refusal) as caught:
            authority.load(self.path, 'prepare')
        self.assertEqual(caught.exception.args, ('sec05_schema_fields',))

    def test_duplicate_manifest_keys_rejected(self):
        self.fixture()
        self.path.write_bytes(b'{"schema":"one","schema":"two"}')
        with self.assertRaises(safety.Refusal) as caught:
            authority.load(self.path, 'prepare')
        self.assertEqual(caught.exception.args, ('duplicate_json_key',))

    def test_private_manifest_mode_required(self):
        self.fixture()
        self.path.chmod(0o640)
        with self.assertRaises(safety.Refusal) as caught:
            authority.load(self.path, 'prepare')
        self.assertEqual(caught.exception.args, ('sec05_private_document',))

    def test_expired_approval_rejected(self):
        self.fixture()
        self.document.update(issued_at='2000-01-01T00:00:00+00:00', expires_at='2000-01-01T00:30:00+00:00')
        self.rewrite()
        with self.assertRaises(safety.Refusal) as caught:
            authority.load(self.path, 'prepare')
        self.assertEqual(caught.exception.args, ('sec05_fresh_approval_required',))

    def test_dedicated_topology_cannot_bypass_authority(self):
        self.fixture()
        self.document['runtime_topology'] = 'dedicated_services'
        self.rewrite()
        with self.assertRaises(safety.Refusal):
            authority.load(self.path, 'prepare')

    def test_revision_request_refused_before_input_or_mutation(self):
        args = argparse.Namespace(revise_environment='synthetic-request', dependencies='packaged')
        with patch.object(workflow, 'input_secret') as secret:
            with self.assertRaises(safety.Refusal) as caught:
                workflow.prepare(args, None, Mock())
        self.assertEqual(caught.exception.args, ('sec05_configuration_revision_unsupported',))
        secret.assert_not_called()

    def test_composer_request_refused_before_mutation(self):
        with self.assertRaises(safety.Refusal) as caught:
            workflow.prepare(argparse.Namespace(dependencies='composer'), None, Mock())
        self.assertEqual(caught.exception.args, ('sec05_dependency_build_unsupported',))

    def test_manifest_revision_fields_refused(self):
        self.fixture()
        self.document['revision_fd'] = 9
        self.rewrite()
        with self.assertRaises(safety.Refusal) as caught:
            authority.load(self.path, 'prepare')
        self.assertEqual(caught.exception.args, ('sec05_configuration_revision_unsupported',))

    def test_manifest_and_backend_drift_rejected(self):
        self.fixture()
        self.document['confinement_backend'] = 'landlock' if BACKEND == 'mount_namespace' else 'mount_namespace'
        self.rewrite()
        with self.assertRaises(safety.Refusal) as caught:
            self.prepare()
        self.assertEqual(caught.exception.args, ('sec05_manifest_drift',))
        self.assertFalse(self.plan.candidate.exists())

    def test_no_backend_fallback(self):
        self.fixture()
        self.document['confinement_backend'] = 'unrestricted'
        self.rewrite()
        with self.assertRaises(safety.Refusal):
            authority.load(self.path, 'prepare')

    def test_prepare_reuses_ciphertext_without_encryption(self):
        self.fixture()
        before = safety.tree_identity(self.plan.active)
        self.prepare()
        self.assertEqual((self.plan.candidate / '.env.encrypted').read_bytes(),
                         (self.plan.active / '.env.encrypted').read_bytes())
        self.assertEqual(safety.tree_identity(self.plan.active), before)
        crypto = [words for words, _ in self.runner.calls if any(Path(w).name == 'encrypted_environment.php' for w in words)]
        self.assertEqual(len(crypto), 1)
        self.assertIn('decrypt', crypto[0])
        self.assertNotIn('encrypt-verified', crypto[0])
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'built_unvalidated')
        controller.permissions(self.plan.candidate / '.env.encrypted', 0, 0)
        controller.permissions(self.plan.candidate / 'bootstrap/cache/config.php', self.plan.uid, self.plan.gid)

    def test_build_pins_five_cache_paths_and_only_cache_write_root(self):
        self.fixture()
        self.prepare()
        call = [(words, kwargs) for words, kwargs in self.runner.calls
                if any(Path(w).name == 'build_config.php' for w in words)]
        self.assertEqual(len(call), 1)
        self.assertEqual(call[0][1]['extra'], controller.cache_paths(self.plan.candidate))
        self.assertEqual(len(call[0][1]['extra']), 5)
        self.assertEqual(call[0][1]['write_roots'], [self.plan.candidate / 'bootstrap/cache'])

    def test_source_owner_rejection_precedes_key_input(self):
        self.fixture()
        os.chown(self.plan.active / 'vendor/autoload.php', self.plan.uid, self.plan.gid)
        with patch.object(workflow, 'input_secret') as secret:
            with self.assertRaises(safety.Refusal) as caught:
                self.prepare()
        self.assertEqual(caught.exception.args, ('sec05_executable_source_trust',))
        secret.assert_not_called()
        self.assertFalse(self.plan.candidate.exists())

    def test_writable_ancestor_rejected_without_repair(self):
        self.fixture()
        parent = self.plan.active.parent
        parent.chmod(0o775)
        with self.assertRaises(safety.Refusal) as caught:
            self.prepare()
        self.assertEqual(caught.exception.args, ('root_control_required',))
        self.assertEqual(parent.stat().st_mode & 0o777, 0o775)

    def test_acl_checker_failure_blocks_privileged_autoload(self):
        self.fixture()
        original = self.runner.run
        def checked(argv, **kwargs):
            if str(argv[0]) == '/usr/bin/python3':
                raise safety.Refusal('child_failed')
            return original(argv, **kwargs)
        self.runner.run = checked
        with patch.object(workflow, 'input_secret') as secret:
            with self.assertRaises(safety.Refusal):
                self.prepare()
        secret.assert_not_called()

    def test_candidate_collision_preserves_existing_directory(self):
        self.fixture()
        self.plan.candidate.mkdir()
        marker = self.plan.candidate / 'sentinel'
        marker.write_bytes(b'PRESERVE')
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertEqual(marker.read_bytes(), b'PRESERVE')

    def test_decrypt_failure_cleans_tmpfs_and_link(self):
        self.fixture()
        with self.assertRaises(safety.Refusal):
            self.prepare('decrypt')
        state = safety.read_json(self.plan.journal)
        self.assertEqual(state['stage'], 'rejected')
        self.assertIsNone(state['temporary'])
        self.assertFalse(os.path.lexists(self.plan.candidate / '.env'))
        self.assertFalse(Path(state['temporary_intent']).exists())

    def test_build_failure_cleans_tmpfs_and_exact_link(self):
        self.fixture()
        with self.assertRaises(safety.Refusal):
            self.prepare('build')
        state = safety.read_json(self.plan.journal)
        self.assertEqual(state['stage'], 'rejected')
        self.assertFalse(os.path.lexists(self.plan.candidate / '.env'))
        self.assertFalse(Path(state['temporary_intent']).exists())
        self.assertNotIn(CANARY, self.plan.journal.read_bytes())

    def test_plaintext_not_retained_after_success(self):
        self.fixture()
        self.prepare()
        state = safety.read_json(self.plan.journal)
        self.assertIsNone(state['temporary'])
        self.assertFalse(Path(state['temporary_intent']).exists())
        self.assertFalse(os.path.lexists(self.plan.candidate / '.env'))

    def test_validation_uses_no_key_and_pins_each_release(self):
        self.fixture()
        self.prepare()
        with patch.object(workflow, 'input_secret', side_effect=AssertionError('unexpected_secret_input')):
            workflow.validation(self.plan, self.runner)
        calls = [(words, kwargs) for words, kwargs in self.runner.calls
                 if any(Path(w).name == 'validate_release.php' for w in words)]
        self.assertEqual(len(calls), 2)
        for (_, kwargs), release in zip(calls, (self.plan.active, self.plan.candidate)):
            self.assertEqual(kwargs['extra'], controller.cache_paths(release))
            self.assertEqual(kwargs['write_roots'], [])
        evidence = safety.read_json(self.plan.state / (self.plan.operation_id + '.prepared.json'))
        self.assertFalse(evidence['runtime_transition_authorized'])
        self.assertFalse(evidence['financial_drain_verified'])

    def test_app_key_difference_rejects_candidate(self):
        self.fixture()
        self.prepare()
        self.runner.validation_results[1]['protected']['app.key'] = 'changed-synthetic-identity'
        with self.assertRaises(safety.Refusal):
            workflow.validation(self.plan, self.runner)
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'rejected')
        self.assertFalse((self.plan.state / (self.plan.operation_id + '.prepared.json')).exists())

    def test_unproven_bootstrap_or_database_validation_refused(self):
        self.fixture()
        self.review_change(bootstrap_reviewed=False, database_readonly_authorized=False)
        self.prepare()
        with self.assertRaises(safety.Refusal) as caught:
            workflow.validation(self.plan, self.runner)
        self.assertEqual(caught.exception.args, ('sec05_validation_authority_unproven',))
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'rejected')

    def test_candidate_drift_rejected_before_boot(self):
        self.fixture()
        self.prepare()
        (self.plan.candidate / 'artisan').write_bytes(b'changed')
        with self.assertRaises(safety.Refusal) as caught:
            workflow.validation(self.plan, self.runner)
        self.assertEqual(caught.exception.args, ('sec05_candidate_drift',))

    def test_promotion_in_reference_inventory_refused(self):
        self.fixture()
        reference = Path(self.document['inactivity']['references'][0]['path'])
        reference.write_text(str(self.plan.candidate))
        with self.assertRaises(safety.Refusal):
            self.prepare()
        self.assertFalse(self.plan.candidate.exists())

    def test_live_candidate_process_refuses_cleanup(self):
        self.fixture()
        self.prepare()
        self.scanner.return_value = [424242]
        with self.assertRaises(safety.Refusal) as caught:
            workflow.inactive(self.plan, self.runner)
        self.assertEqual(caught.exception.args, ('sec05_candidate_in_use',))

    def test_reference_alias_retargeting_refused(self):
        self.fixture()
        alias = Path(self.document['inactivity']['aliases'][0]['path'])
        alias.unlink()
        alias.symlink_to(self.path)
        with self.assertRaises(safety.Refusal) as caught:
            self.prepare()
        self.assertEqual(caught.exception.args, ('sec05_reference_alias_drift',))

    def test_no_service_or_crontab_mutation_and_staging_preserved(self):
        self.fixture()
        staging = self.root / 'staging-sentinel'
        staging.write_bytes(b'UNCHANGED')
        with patch.object(runtime, 'cutover', side_effect=AssertionError('transition_called')), \
                patch.object(runtime, 'fence', side_effect=AssertionError('service_called')):
            self.prepare()
            workflow.validation(self.plan, self.runner)
        self.assertEqual(staging.read_bytes(), b'UNCHANGED')
        for words, _ in self.runner.calls:
            self.assertNotIn('systemctl', Path(words[0]).name)
            self.assertNotIn('supervisorctl', Path(words[0]).name)
            if words[0] == '/usr/bin/crontab':
                self.assertEqual(words, ['/usr/bin/crontab', '-u', 'root', '-l'])

    def test_existing_transition_guard_still_refuses_new_plan(self):
        self.fixture()
        runner = Mock()
        with self.assertRaises(safety.Refusal) as caught:
            runtime.cutover(argparse.Namespace(), self.plan, runner)
        self.assertEqual(caught.exception.args, ('observed_topology_transition_blocked',))
        runner.run.assert_not_called()

    def test_secret_input_descriptor_is_closed(self):
        with safety.secret_pipe(CANARY) as descriptor:
            owned = os.dup(descriptor)
            self.assertEqual(workflow.input_secret('synthetic', owned), CANARY)
            with self.assertRaises(OSError):
                os.fstat(owned)

    def test_recovery_requires_exact_approval_and_rejects_candidate(self):
        self.fixture()
        self.prepare()
        state = safety.read_json(self.plan.journal)
        approval = self.root / 'cleanup.json'
        safety.write_json(approval, {'schema': 'sec05.cleanup_approval.v1', 'operation': 'recover',
                                    'manifest_sha256': self.plan.fingerprint,
                                    'journal_sha256': safety.digest(self.plan.journal),
                                    'issued_at': self.document['issued_at'], 'expires_at': self.document['expires_at'],
                                    'cleanup_authorized': True})
        with patch.object(workflow, 'confirm'):
            workflow.recover(self.plan, self.runner, approval)
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'recovered_rejected')
        with self.assertRaises(safety.Refusal):
            workflow.state_for(self.plan, {'built_unvalidated'})

    def test_cleanup_refuses_unbound_link_without_following_it(self):
        self.fixture()
        self.prepare()
        state = safety.read_json(self.plan.journal)
        sentinel = self.root / 'preserve'
        sentinel.write_bytes(b'PRESERVE')
        (self.plan.candidate / '.env').symlink_to(sentinel)
        with self.assertRaises(safety.Refusal):
            workflow.cleanup(self.plan, state, self.runner)
        self.assertEqual(sentinel.read_bytes(), b'PRESERVE')
        self.assertTrue((self.plan.candidate / '.env').is_symlink())

    def test_independent_source_backup_without_candidate_state(self):
        self.fixture('release')
        self.backup_mocks()
        backups.backup_from_plan(self.plan)
        self.assertTrue(self.plan.output.exists())
        evidence = safety.read_json(str(self.plan.output) + '.verified.json')
        self.assertFalse(evidence['reference_inventory_complete'])
        self.assertFalse(evidence['runtime_transition_authorized'])
        self.assertFalse(evidence['restore_rehearsed'])
        self.assertNotIn('candidate', evidence)

    def test_independent_database_backup_uses_profile_not_php(self):
        self.fixture('database')
        self.backup_mocks()
        def producer(sink):
            sink.write(b'SYNTHETIC_DATABASE_TAR')
        with patch.object(backups, 'profile_database_producer', return_value=(producer, ())) as native, \
                patch.object(backups, 'database_producer', side_effect=AssertionError('legacy_php_projection')):
            backups.backup_from_plan(self.plan)
        self.assertEqual(native.call_args.args[0], self.document['connection'])
        self.assertTrue(self.plan.output.exists())

    def test_database_profile_target_mismatch_precedes_password(self):
        self.fixture('database')
        self.document['connection']['dbname'] = 'wrong_target'
        self.rewrite()
        with patch.object(workflow, 'input_secret') as secret:
            with self.assertRaises(safety.Refusal) as caught:
                authority.load(self.path, 'backup')
        self.assertEqual(caught.exception.args, ('sec05_review_subject_mismatch',))
        secret.assert_not_called()

    def test_backup_verification_failure_cleans_owned_partial(self):
        self.fixture('release')
        self.backup_mocks()
        self.verification.side_effect = safety.Refusal('backup_decryption_or_structure_failed')
        with self.assertRaises(safety.Refusal):
            backups.backup_from_plan(self.plan)
        self.assertFalse(self.plan.output.exists())
        state = safety.read_json(self.plan.journal)
        self.assertEqual(state['stage'], 'failed')
        self.assertFalse(Path(state['partial']).exists())

    def test_backup_collision_preserves_existing_ciphertext(self):
        self.fixture('release')
        self.backup_mocks()
        self.plan.output.write_bytes(b'PRESERVE')
        with self.assertRaises(safety.Refusal):
            backups.backup_from_plan(self.plan)
        self.assertEqual(self.plan.output.read_bytes(), b'PRESERVE')
        self.encryption.assert_not_called()

    def test_orphan_publication_is_not_accepted(self):
        self.fixture('release')
        self.backup_mocks()
        original = backups.write_json
        def fail_evidence(path, value, **kwargs):
            if str(path).endswith('.verified.json'):
                raise OSError('synthetic_evidence_failure')
            return original(path, value, **kwargs)
        with patch.object(backups, 'write_json', side_effect=fail_evidence):
            with self.assertRaises(OSError):
                backups.backup_from_plan(self.plan)
        self.assertTrue(self.plan.output.exists())
        self.assertFalse(Path(str(self.plan.output) + '.verified.json').exists())
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'orphan_published')
        with self.assertRaises(safety.Refusal):
            backups.backup_from_plan(self.plan)

    def test_secret_free_fixed_diagnostics(self):
        for error in (safety.Refusal(CANARY.decode()), safety.Refusal(CANARY.decode().lower()),
                      ValueError(CANARY), OSError(CANARY)):
            self.assertEqual(workflow.safe_error(error), 'operation_failed')
        self.fixture()
        with patch.object(workflow, 'harden_process'), \
                patch.object(authority, 'load', side_effect=safety.Refusal(CANARY.decode().lower())), \
                contextlib.redirect_stderr(io.StringIO()) as output:
            self.assertEqual(workflow.main(['validate', '--manifest', str(self.path)]), 1)
        self.assertEqual(output.getvalue(), 'FAIL operation_failed\n')

    def test_abandoned_bound_tmpfs_recovery_preserves_other_resources(self):
        self.fixture()
        self.prepare()
        state = safety.read_json(self.plan.journal)
        name = 'origin-sec05-' + self.plan.operation_id + '-' + 'b' * 24
        temporary = self.plan.ram / name
        temporary.mkdir(mode=0o700)
        os.chown(temporary, self.plan.uid, self.plan.gid)
        (temporary / '.env').write_bytes(CANARY)
        (temporary / '.env').chmod(0o600)
        link = self.plan.candidate / '.env'
        link.symlink_to(temporary / '.env')
        state.update(stage='environment_preparation', temporary={
            'name': name, 'directory': workflow.resource(temporary), 'link': workflow.resource(link)})
        safety.write_json(self.plan.journal, state, replace=True)
        unrelated = self.plan.ram / 'origin-sec05-unrelated'
        unrelated.mkdir()
        (unrelated / 'sentinel').write_bytes(b'PRESERVE')
        approval = self.cleanup_approval()
        with patch.object(workflow, 'confirm'):
            workflow.recover(self.plan, self.runner, approval)
        self.assertFalse(temporary.exists())
        self.assertFalse(os.path.lexists(link))
        self.assertEqual((unrelated / 'sentinel').read_bytes(), b'PRESERVE')

    def test_temporary_inode_mismatch_refuses_deletion(self):
        self.fixture()
        self.prepare()
        state = safety.read_json(self.plan.journal)
        name = 'origin-sec05-' + self.plan.operation_id + '-' + 'c' * 24
        temporary = self.plan.ram / name
        temporary.mkdir(mode=0o700)
        (temporary / '.env').write_bytes(CANARY)
        record = workflow.resource(temporary)
        record['inode'] += 1
        link = self.plan.candidate / '.env'
        link.symlink_to(temporary / '.env')
        state['temporary'] = {'name': name, 'directory': record, 'link': workflow.resource(link)}
        with self.assertRaises(safety.Refusal) as caught:
            workflow.cleanup(self.plan, state, self.runner)
        self.assertEqual(caught.exception.args, ('sec05_resource_identity',))
        self.assertEqual((temporary / '.env').read_bytes(), CANARY)
        self.assertTrue(link.is_symlink())
        self.assertEqual(Path(os.readlink(link)), temporary / '.env')

    def test_promotion_after_build_prevents_validation(self):
        self.fixture()
        self.prepare()
        self.runner.cron = str(self.plan.candidate).encode() + b'\n'
        with self.assertRaises(safety.Refusal):
            workflow.validation(self.plan, self.runner)
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'rejected')
        self.assertFalse(any(any(Path(word).name == 'validate_release.php' for word in words)
                             for words, _ in self.runner.calls))

    def test_validation_subprocess_failure_cleans_spec_and_tmpfs(self):
        self.fixture()
        self.prepare()
        self.runner.fail = 'validate'
        with self.assertRaises(safety.Refusal):
            workflow.validation(self.plan, self.runner)
        state = safety.read_json(self.plan.journal)
        self.assertEqual(state['stage'], 'rejected')
        self.assertIsNone(state['temporary'])
        self.assertFalse(Path(state['temporary_intent']).exists())

    def test_database_ca_drift_rejected(self):
        self.fixture('database')
        Path(self.document['connection']['sslrootcert']).write_text('{}\n')
        with self.assertRaises(safety.Refusal) as caught:
            authority.database_subject(self.plan.data)
        self.assertEqual(caught.exception.args, ('sec05_database_tls_drift',))

    def test_source_backup_producer_failure_not_published(self):
        self.fixture('release')
        self.backup_mocks()
        def failure(sink):
            raise safety.Refusal('synthetic_source_producer_failure')
        with patch.object(backups, 'release_producer', return_value=failure):
            with self.assertRaises(safety.Refusal):
                backups.backup_from_plan(self.plan)
        self.assertFalse(self.plan.output.exists())
        self.assertEqual(safety.read_json(self.plan.journal)['stage'], 'failed')

    def test_source_change_during_backup_blocks_publication(self):
        self.fixture('release')
        self.backup_mocks()
        original = backups.release_producer(self.plan)
        def change(sink):
            original(sink)
            (self.plan.active / 'artisan').write_bytes(b'CHANGED DURING SYNTHETIC STREAM')
        with patch.object(backups, 'release_producer', return_value=change):
            with self.assertRaises(safety.Refusal):
                backups.backup_from_plan(self.plan)
        self.assertFalse(self.plan.output.exists())

    def test_partial_collision_does_not_remove_unowned_file(self):
        self.fixture('release')
        self.backup_mocks()
        partial = self.plan.output.parent / ('.sec05-' + 'd' * 24 + '.partial')
        partial.write_bytes(b'PRESERVE')
        with patch.object(backups.os, 'urandom', return_value=bytes.fromhex('d' * 24)):
            with self.assertRaises(FileExistsError):
                backups.backup_from_plan(self.plan)
        self.assertEqual(partial.read_bytes(), b'PRESERVE')

    def test_cli_closes_unused_key_descriptor_on_authority_failure(self):
        with safety.secret_pipe(CANARY) as descriptor:
            owned = os.dup(descriptor)
            with patch.object(workflow, 'harden_process'), \
                    patch.object(authority, 'load', side_effect=safety.Refusal('sec05_authority_mismatch')), \
                    contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(workflow.main(['prepare', '--manifest', '/synthetic/not-read',
                                                '--key-fd', str(owned)]), 1)
            with self.assertRaises(OSError):
                os.fstat(owned)


class DatabaseDescriptors(unittest.TestCase):
    def test_payload_write_failure_closes_descriptor(self):
        allocated = []
        original = os.memfd_create
        def allocate(*args):
            descriptor = original(*args)
            allocated.append(descriptor)
            return descriptor
        with patch.object(backups.os, 'memfd_create', side_effect=allocate), \
                patch.object(backups.os, 'write', side_effect=OSError('synthetic_write_failure')):
            with self.assertRaises(OSError):
                backups.profile_database_producer({'host': 'synthetic'}, 'synthetic-password')
        with self.assertRaises(OSError):
            os.fstat(allocated[0])

    def test_partial_allocation_failure_closes_first_descriptor(self):
        allocated = []
        original = os.memfd_create
        def allocate(*args):
            if allocated:
                raise OSError('synthetic_second_allocation_failure')
            descriptor = original(*args)
            allocated.append(descriptor)
            return descriptor
        with patch.object(backups.os, 'memfd_create', side_effect=allocate):
            with self.assertRaises(OSError):
                backups.profile_database_producer({'host': 'synthetic'}, 'synthetic-password')
        self.assertEqual(len(allocated), 1)
        with self.assertRaises(OSError):
            os.fstat(allocated[0])

    def test_permission_failure_closes_new_descriptor(self):
        allocated = []
        original = os.memfd_create
        def allocate(*args):
            descriptor = original(*args)
            allocated.append(descriptor)
            return descriptor
        with patch.object(backups.os, 'memfd_create', side_effect=allocate), \
                patch.object(backups.os, 'fchmod', side_effect=OSError('synthetic_permission_failure')):
            with self.assertRaises(OSError):
                backups.profile_database_producer({'host': 'synthetic'}, 'synthetic-password')
        with self.assertRaises(OSError):
            os.fstat(allocated[0])

    def test_profile_credentials_are_memfd_only_and_escaped(self):
        producer, descriptors = backups.profile_database_producer(
            {'host': 'synthetic', 'port': '5432', 'dbname': 'production', 'user': 'backup'}, 'a:b\\c')
        try:
            self.assertTrue(callable(producer))
            self.assertIn(b'a\\:b\\\\c', os.read(descriptors[1], 4096))
            for descriptor in descriptors:
                self.assertEqual(os.fstat(descriptor).st_mode & 0o777, 0o600)
        finally:
            for descriptor in descriptors:
                os.close(descriptor)

    def test_invalid_password_refused_without_values(self):
        with self.assertRaises(safety.Refusal) as caught:
            backups.profile_database_producer({'host': 'synthetic'}, 'synthetic\npassword')
        self.assertEqual(caught.exception.args, ('libpq_password_format',))


def suite(parent, backend):
    global PARENT, BACKEND
    PARENT, BACKEND = parent, backend
    result = unittest.TestSuite()
    for case in (OperatorCases, DatabaseDescriptors):
        result.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(case))
    return result
