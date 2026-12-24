"""Synthetic content planners and blocked-transition tests; no service execution.

These do not claim an implemented persistent fence or a completed financial
drain. The observed topology remains blocked before any service mutation.
"""
from __future__ import annotations

import hashlib
import os
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock

import production_adapters as adapters
import manifest
import runtime
import safety

PARENT = None
OLD = Path('/var/www/origin_wallet_releases/synthetic-old')
NEW = Path('/var/www/origin_wallet_releases/synthetic-new')
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def crontab():
    return (b'MAILTO=root\n# synthetic unrelated jobs\n0 2 * * * /usr/local/bin/maintenance\n'
            + adapters.CRON_ENTRY + b'\n@reboot /usr/local/bin/synthetic-staging-maintenance\n')


def wrapper():
    return (f'#!/bin/sh\nset -eu\ncd {OLD}\n'
            f'export NIUM_SGD_ADMISSION_DIRECTORY={adapters.ADMISSION}\n'
            f'export APP_CONFIG_CACHE={OLD}/bootstrap/cache/config.php\n'
            'exec /usr/sbin/runuser -u www-data -- /usr/bin/php8.3 artisan schedule:run\n').encode()


def supervisor():
    return (f'[program:{adapters.GROUP}]\nprocess_name=%(program_name)s_%(process_num)02d\n'
            f'directory={OLD}\ncommand={" ".join(adapters.worker_arguments(OLD))}\n'
            'autostart=true\nautorestart=true\nstopasgroup=true\nkillasgroup=true\n'
            'user=www-data\nnumprocs=1\nstopwaitsecs=3600\n'
            'stdout_logfile=/var/log/synthetic-production-worker.log\n').encode()


def fpm_pools():
    return {path: (f'[synthetic-pool]\nuser=www-data\nlisten={socket}\n'
                   f'env[APP_CONFIG_CACHE] = {OLD}/bootstrap/cache/config.php\n'
                   'pm.max_children=5\n').encode() for path, socket in adapters.POOLS.items()}


def nginx():
    return (f'server {{\n root {OLD}/public;\n'
            ' location = /synthetic-one {\n'
            f' fastcgi_param SCRIPT_FILENAME {OLD}/public/index.php;\n'
            ' fastcgi_pass unix:/run/php/origin-wallet-sgd-quote-fix.sock;\n }\n'
            ' location = /synthetic-two {\n'
            f' fastcgi_param SCRIPT_FILENAME {OLD}/public/index.php;\n'
            ' fastcgi_pass unix:/run/php/origin-wallet-admin-email-mfa.sock;\n }\n'
            ' location / {\n'
            ' fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;\n'
            ' }\n}\n').encode()


class AdapterPlans(unittest.TestCase):
    def test_exact_root_crontab_entry(self):
        data = crontab()
        plan = adapters.inspect_root_crontab(data, sha(data), OLD)
        self.assertEqual(plan.original, data)
        self.assertEqual(plan.fenced.count(adapters.CRON_FENCE), 1)

    def test_duplicate_root_entry_rejected(self):
        data = crontab() + adapters.CRON_ENTRY + b'\n'
        with self.assertRaises(safety.Refusal) as caught:
            adapters.inspect_root_crontab(data, sha(data), OLD)
        self.assertEqual(caught.exception.args, ('single_production_scheduler_entry_required',))

    def test_unexpected_scheduler_launcher_rejected(self):
        data = crontab() + ('* * * * * ' + str(OLD) + '/artisan schedule:run\n').encode()
        with self.assertRaises(safety.Refusal) as caught:
            adapters.inspect_root_crontab(data, sha(data), OLD)
        self.assertEqual(caught.exception.args, ('unexpected_production_scheduler_entry',))

    def test_unrelated_root_and_staging_cron_bytes_preserved(self):
        data = crontab()
        plan = adapters.inspect_root_crontab(data, sha(data), OLD)
        self.assertEqual(plan.fence_for(data), data.replace(adapters.CRON_ENTRY + b'\n', adapters.CRON_FENCE))
        self.assertEqual(plan.restore_for(plan.fenced), data)

    def test_concurrent_crontab_changes_rejected(self):
        data = crontab()
        plan = adapters.inspect_root_crontab(data, sha(data), OLD)
        for method, value in ((plan.fence_for, data), (plan.restore_for, plan.fenced)):
            with self.assertRaises(safety.Refusal) as caught:
                method(value + b'1 3 * * * /usr/local/bin/unrelated-new-job\n')
            self.assertEqual(caught.exception.args, ('root_crontab_concurrent_change',))

    def test_nonatomic_crontab_install_is_blocked(self):
        data = crontab()
        plan = adapters.inspect_root_crontab(data, sha(data), OLD)
        runner = Mock()
        with self.assertRaises(safety.Refusal) as caught:
            plan.install(runner)
        self.assertEqual(caught.exception.args, ('root_crontab_atomic_install_unproven',))
        runner.run.assert_not_called()

    def test_crontab_read_uses_supported_readonly_operation(self):
        runner = Mock()
        runner.run.return_value = crontab()
        self.assertEqual(adapters.read_root_crontab(runner), crontab())
        runner.run.assert_called_once_with(['/usr/bin/crontab', '-u', 'root', '-l'], capture=True, timeout=15)

    def test_wrapper_contract_and_approved_reference_changes(self):
        data = wrapper()
        proposed = adapters.plan_wrapper(data, sha(data), OLD, NEW)
        self.assertEqual(proposed, data.replace(str(OLD).encode(), str(NEW).encode()))
        self.assertIn(adapters.ADMISSION.encode(), proposed)
        self.assertIn(b'runuser -u www-data -- /usr/bin/php8.3 artisan schedule:run', proposed)

    def test_wrapper_identity_overrides_rejected(self):
        for original, replacement in [(b'-u www-data', b'-u root'), (b'php8.3', b'php8.2'),
                                       (adapters.ADMISSION.encode(), b'/synthetic/unapproved-admission'),
                                       (b'/bootstrap/cache/config.php', b'/wrong-cache.php')]:
            data = wrapper().replace(original, replacement)
            with self.assertRaises(safety.Refusal):
                adapters.plan_wrapper(data, sha(data), OLD, NEW)

    def test_supervisor_exact_production_read_operations(self):
        for action in ('status', 'pid'):
            self.assertEqual(adapters.supervisor_read_command('/synthetic/main.conf', action),
                             ['/usr/bin/supervisorctl', '-c', '/synthetic/main.conf', action, adapters.PROCESS])

    def test_global_and_staging_supervisor_operations_rejected(self):
        for action, target in [('stop', 'all'), ('restart', 'all'), ('update', ''),
                               ('reload', adapters.PROCESS), ('status', 'origin_wallet_staging_worker:*'),
                               ('status', 'origin_wallet_worker:*')]:
            with self.assertRaises(safety.Refusal):
                adapters.supervisor_read_command('/synthetic/main.conf', action, target)

    def test_supervisor_configuration_preserves_queues_and_timeouts(self):
        data = supervisor()
        proposed = adapters.plan_supervisor(data, sha(data), OLD, NEW)
        self.assertEqual(proposed, data.replace(str(OLD).encode(), str(NEW).encode()))
        for required in (b'--queue=default,nium-va-details', b'--max-time=3600', b'stopwaitsecs=3600',
                         b'stdout_logfile=/var/log/synthetic-production-worker.log'):
            self.assertIn(required, proposed)

    def test_unexpected_worker_queues_rejected(self):
        data = supervisor().replace(b'--queue=default,nium-va-details', b'--queue=staging')
        with self.assertRaises(safety.Refusal):
            adapters.plan_supervisor(data, sha(data), OLD, NEW)

    def test_new_worker_projection_requires_pid_cwd_command_and_cache(self):
        value = dict(pid=200, cwd=str(NEW), exe='/usr/bin/php8.3', argv=adapters.worker_arguments(NEW),
                     cache_path=str(NEW / 'bootstrap/cache/config.php'), uid=33, gid=33, process=adapters.PROCESS)
        kwargs = dict(old_pid=100, release=NEW, php='/usr/bin/php8.3', uid=33, gid=33)
        adapters.verify_worker_projection(value, **kwargs)
        for key, bad in [('pid', 100), ('cwd', str(OLD)), ('exe', '/usr/bin/php8.2'),
                         ('argv', adapters.worker_arguments(OLD)), ('uid', 0), ('gid', 0),
                         ('process', 'origin_wallet_staging_worker:origin_wallet_staging_worker_00'),
                         ('cache_path', str(OLD / 'cache.php'))]:
            with self.assertRaises(safety.Refusal):
                adapters.verify_worker_projection(dict(value, **{key: bad}), **kwargs)

    def test_both_fpm_pool_references_and_sockets_preserved(self):
        pools = fpm_pools()
        proposed = adapters.plan_fpm_pools(pools, {key: sha(value) for key, value in pools.items()}, OLD, NEW)
        for path, data in pools.items():
            self.assertEqual(proposed[path], data.replace(str(OLD).encode(), str(NEW).encode()))
            self.assertIn(adapters.POOLS[path].encode(), proposed[path])

    def test_missing_second_fpm_pool_rejected(self):
        pools = fpm_pools()
        pools.pop(next(iter(pools)))
        with self.assertRaises(safety.Refusal):
            adapters.plan_fpm_pools(pools, {key: sha(value) for key, value in pools.items()}, OLD, NEW)

    def test_three_nginx_references_and_dynamic_expression_preserved(self):
        data = nginx()
        proposed = adapters.plan_nginx(data, sha(data), OLD, NEW)
        self.assertEqual(proposed.count(str(NEW).encode()), 3)
        self.assertIn(b'$realpath_root$fastcgi_script_name', proposed)
        for socket in adapters.POOLS.values():
            self.assertIn(socket.encode(), proposed)
        self.assertEqual(proposed, data.replace(str(OLD).encode(), str(NEW).encode()))

    def test_unexpected_nginx_reference_count_rejected(self):
        data = nginx() + ('# unapproved reference ' + str(OLD) + '\n').encode()
        with self.assertRaises(safety.Refusal):
            adapters.plan_nginx(data, sha(data), OLD, NEW)

    def test_hash_drift_and_diagnostics_do_not_reflect_secret(self):
        data = crontab() + b'# ' + CANARY + b'\n'
        with self.assertRaises(safety.Refusal) as caught:
            adapters.inspect_root_crontab(data, '0' * 64, OLD)
        self.assertEqual(caught.exception.args, ('adapter_configuration_drift',))
        self.assertNotIn(CANARY.decode(), str(caught.exception))
        self.assertNotIn(CANARY.decode(), repr(adapters.inspect_root_crontab(data, sha(data), OLD)))


class BlockedTransitions(unittest.TestCase):
    def model(self):
        return SimpleNamespace(data={'runtime_topology': adapters.OBSERVED,
                                     'drain_verified': True, 'supervisor_state': 'STOPPED',
                                     'scheduler_lock_acquired': True})

    def test_drain_claims_cannot_authorize_observed_cutover(self):
        runner = Mock()
        with self.assertRaises(safety.Refusal) as caught:
            runtime.cutover(SimpleNamespace(), self.model(), runner)
        self.assertEqual(caught.exception.args, ('observed_topology_transition_blocked',))
        runner.run.assert_not_called()

    def test_no_supervisor_kill_or_autostart_on_fence_failure(self):
        runner = Mock()
        with self.assertRaises(safety.Refusal):
            runtime.fence(self.model(), runner)
        with self.assertRaises(safety.Refusal):
            adapters.supervisor_mutation(runner, 'stop', adapters.PROCESS)
        runner.run.assert_not_called()

    def test_staging_state_preserved_and_activation_blocked(self):
        staging = {'pid': 321, 'state': 'RUNNING', 'generation': 'synthetic-staging'}
        before = dict(staging)
        runner = Mock()
        def shared_operation(command, **kwargs):
            if 'all' in command or any('staging' in str(value) or 'supervisord' in str(value)
                                       for value in command):
                staging['state'] = 'TOUCHED'
            raise safety.Refusal('unexpected_runtime_operation')
        runner.run.side_effect = shared_operation
        with self.assertRaises(safety.Refusal):
            runtime.activate(self.model(), runner, [], {})
        self.assertEqual(staging, before)
        runner.run.assert_not_called()

    def test_explicit_rollback_cannot_bypass_unimplemented_fence(self):
        runner = Mock()
        with self.assertRaises(safety.Refusal):
            runtime.rollback(SimpleNamespace(approval='synthetic-reviewed'), self.model(), runner)
        runner.run.assert_not_called()


class AdapterFilesystem(unittest.TestCase):
    def setUp(self):
        safety.trusted(PARENT, directory=True)
        temp = tempfile.TemporaryDirectory(prefix='sec04c-adapter-', dir=PARENT)
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_observed_lock_mode_inspected_without_inode_replacement(self):
        lock = self.root / 'scheduler.lock'
        lock.write_bytes(b'')
        lock.chmod(0o644)
        info = lock.stat()
        self.assertEqual(adapters.inspect_lock_identity(lock, info.st_dev, info.st_ino),
                         (info.st_dev, info.st_ino))
        self.assertEqual((lock.stat().st_dev, lock.stat().st_ino, lock.stat().st_mode & 0o777),
                         (info.st_dev, info.st_ino, 0o644))

    def test_strict_writable_ancestor_rejection_retained(self):
        parent = self.root / 'untrusted'
        parent.mkdir()
        parent.chmod(0o775)
        active = parent / 'active'
        active.mkdir(mode=0o755)
        with self.assertRaises(safety.Refusal) as caught:
            safety.trusted(active, directory=True)
        self.assertEqual(caught.exception.args, ('root_control_required',))

    def test_nonroot_active_release_owner_rejected(self):
        active = self.root / 'active'
        active.mkdir(mode=0o755)
        os.chown(active, 65534, 65534)
        with self.assertRaises(safety.Refusal) as caught:
            safety.trusted(active, directory=True)
        self.assertEqual(caught.exception.args, ('root_control_required',))

    def test_verified_observed_manifest_remains_blocked(self):
        self.assertEqual(adapters.topology(adapters.DEDICATED), adapters.DEDICATED)
        for index, selected in enumerate((None, 'unknown', adapters.OBSERVED)):
            value = {'schema': 1, 'status': 'OPERATOR_VERIFIED',
                     'scope': 'origin-wallet-production-only',
                     'confinement_backend': 'mount_namespace'}
            if selected is not None:
                value['runtime_topology'] = selected
            path = self.root / f'manifest-{index}.json'
            safety.write_json(path, value)
            with self.assertRaises(safety.Refusal) as caught:
                manifest.Manifest(path)
            expected = ('observed_topology_transition_blocked' if selected == adapters.OBSERVED
                        else 'runtime_topology_required')
            self.assertEqual(caught.exception.args, (expected,))

    def test_interrupted_observed_transition_preserves_existing_fence(self):
        data = crontab()
        plan = adapters.inspect_root_crontab(data, sha(data), OLD)
        persisted = self.root / 'synthetic-fenced-crontab'
        persisted.write_bytes(plan.fenced)
        runner = Mock()
        model = SimpleNamespace(data={'runtime_topology': adapters.OBSERVED})
        for operation in (runtime.cutover, runtime.rollback):
            with self.assertRaises(safety.Refusal):
                operation(SimpleNamespace(), model, runner)
            self.assertEqual(persisted.read_bytes(), plan.fenced)
        runner.run.assert_not_called()


def suite(parent):
    global PARENT
    PARENT = parent
    result = unittest.TestSuite()
    for case in (AdapterPlans, BlockedTransitions, AdapterFilesystem):
        result.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(case))
    return result
