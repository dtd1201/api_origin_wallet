#!/usr/bin/env python3
"""Operator-only SEC04 phase controller. Importing it performs no deployment."""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import sys
import tempfile

sys.dont_write_bytecode = True
# Isolated Python mode deliberately omits the script directory from sys.path.
sys.path.insert(0, str(Path(__file__).resolve().parent))

from manifest import Manifest, approval, COMMANDS
from safety import (Refusal, Runner, canonical, check_release_links, clean_environment,
                    confirm, digest, extract_package, harden_process, lock_file, no_plaintext,
                    now, open_regular, private_copy, ram_directory, read_json, require,
                    secret, secret_pipe, sync_directory, tree_identity, trusted, write_json, approval_token,
                    failure_code)

LIB = Path(__file__).resolve().parent


def cache_paths(root):
    return {
        'APP_CONFIG_CACHE': str(root / 'bootstrap/cache/config.php'),
        'APP_SERVICES_CACHE': str(root / 'bootstrap/cache/services.php'),
        'APP_PACKAGES_CACHE': str(root / 'bootstrap/cache/packages.php'),
        'APP_ROUTES_CACHE': str(root / 'bootstrap/cache/routes-v7.php'),
        'APP_EVENTS_CACHE': str(root / 'bootstrap/cache/events.php'),
    }


def permissions(path, uid, gid):
    s = Path(path).lstat()
    require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and s.st_uid == uid
            and s.st_gid == gid and stat.S_IMODE(s.st_mode) == 0o600, 'configuration_permissions')


def active_baseline(m):
    check_release_links(m.active, m.storage)
    no_plaintext(m.active)
    permissions(m.active / '.env.encrypted', 0, 0)
    permissions(m.active / 'bootstrap/cache/config.php', m.uid, m.gid)
    # Prevent package/provider discovery from writing missing active manifests.
    for name in ('services.php', 'packages.php'):
        require((m.active / 'bootstrap/cache' / name).is_file(), 'active_bootstrap_manifest_required')
    require((m.active / 'storage').is_symlink()
            and (m.active / 'storage').resolve() == m.storage, 'active_shared_storage')
    return tree_identity(m.active)


def stage(path, state, value, **extra):
    state.update(stage=value, updated_at=now(), **extra)
    write_json(path, state, replace=Path(path).exists())


def snapshot(m, release, runner, ram, *, spec_path=None):
    spec = ram / ('spec-' + os.urandom(6).hex() + '.json') if spec_path is None else spec_path
    require(spec.parent == ram, 'snapshot_spec_scope')
    write_json(spec, m.data)
    os.chown(spec, m.uid, m.gid)
    try:
        response = runner.run([m.php, '-d', 'display_errors=0', '-d', 'log_errors=0',
                               LIB / 'validate_release.php', release, spec],
                              uid=m.uid, cwd=release,
                              extra={**m.data['runtime_environment'], **cache_paths(release)},
                              timeout=90, capture=True, write_roots=[])
        return json.loads(response)
    finally:
        spec.unlink(missing_ok=True)


def compare_snapshots(active, candidate, approved_changes):
    leaf_review = bool(approved_changes) and any('from_present' in c for c in approved_changes)
    if leaf_review:
        from configuration_update import configuration_paths, rule
        for change in approved_changes:
            rule(change)
        paths = configuration_paths([c['key'] for c in approved_changes])
        old, new = active.get('reviewed_config'), candidate.get('reviewed_config')
        require(type(old) is dict and type(new) is dict
                and old.get('paths') == new.get('paths') == paths
                and set(old.get('values', {})) == set(new.get('values', {})) == set(paths),
                'candidate_compatibility')
        # The full section is still fingerprinted after removing ONLY approved
        # leaves. All unreviewed siblings and protected sections must match.
        require(set(old.get('config', {})) == set(active['config'])
                and set(new.get('config', {})) == set(candidate['config'])
                and set(old.get('protected', {})) == set(active['protected'])
                and set(new.get('protected', {})) == set(candidate['protected']), 'candidate_compatibility')
        for change in approved_changes:
            key = change['key']
            require(old['values'][key] == {'present': change['from_present'], 'sha256': change['from_sha256']}
                    and new['values'][key] == {'present': change['to_present'], 'sha256': change['to_sha256']},
                    'candidate_compatibility')
        # Reuse the existing strict comparator, with only these leaf-masked
        # fingerprints substituted. Proxy/schedule/routes/schema are unchanged.
        return compare_snapshots({**active, 'config': old['config'], 'protected': old['protected']},
                                 {**candidate, 'config': new['config'], 'protected': new['protected']}, [])
    checks = {
        'application_encryption_and_financial_policies': active['protected'] == candidate['protected'],
        'trusted_proxies': active['proxy'] == candidate['proxy'],
        'scheduler': active['schedule'] == candidate['schedule'],
        'http_routing': active['routing'] == candidate['routing'],
        'database_schema': active['schema'] == candidate['schema'],
        'runtime_versions': active['php'] == candidate['php'] and active['laravel'] == candidate['laravel'],
        'queue_database': active['queue_database'] and candidate['queue_database'],
        'persistent_cache': active['persistent_cache'] and candidate['persistent_cache'],
    }
    approved = {c['key']: c for c in approved_changes}
    changed = set()
    for key in set(active['config']) | set(candidate['config']):
        old, new = active['config'].get(key), candidate['config'].get(key)
        if old != new:
            changed.add(key)
            rule = approved.get(key, {})
            checks['configuration_' + re.sub('[^A-Za-z0-9_]', '_', key)] = (
                rule.get('from_sha256') == old and rule.get('to_sha256') == new
                and bool(rule.get('approval')))
    checks['configuration_approval_exact'] = changed == set(approved)
    for name, passed in checks.items():
        print(('PASS ' if passed else 'FAIL ') + name, flush=True)
    require(all(checks.values()), 'candidate_compatibility')


def dependency_versions(candidate):
    locked = read_json(candidate / 'composer.lock')
    installed = read_json(candidate / 'vendor/composer/installed.json')
    packages = installed['packages'] if isinstance(installed, dict) else installed
    expected = {p['name']: p['version'] for p in locked['packages']}
    actual = {p['name']: p['version'] for p in packages}
    require(expected == actual, 'locked_production_dependencies')


def assert_builder_isolated(m, runner):
    # Evaluate ACL-aware write access as the actual build identity, without writes.
    program = ("import os,sys; from pathlib import Path; r=Path(sys.argv[1]); "
               "paths=[r,*r.rglob('*')]; "
               "sys.exit(1 if any(os.access(p,os.W_OK) for p in paths "
               "if not p.is_symlink()) else 0)")
    runner.run(['/usr/bin/python3', '-I', '-c', program, m.active], uid=m.build_uid,
               timeout=120)


def freeze_candidate(candidate, m):
    for here, dirs, files in os.walk(candidate, followlinks=False):
        for name in dirs + files:
            p = Path(here) / name
            if p.is_symlink():
                continue
            s = p.stat()
            os.chown(p, 0, m.gid)
            os.chmod(p, 0o750 if p.is_dir() or s.st_mode & 0o111 else 0o640)
    os.chown(candidate, 0, m.gid)
    os.chmod(candidate, 0o750)
    cache = candidate / 'bootstrap/cache'
    cache.mkdir(mode=0o700, parents=True, exist_ok=True)
    os.chown(cache, m.uid, m.gid)
    os.chmod(cache, 0o700)


def approved_private_configuration(candidate, m):
    for record in m.data['private_config']:
        old, new = m.active / record['path'], candidate / record['path']
        require(digest(old) == record['active_sha256'] and digest(new) == record['package_sha256'],
                'private_configuration_approval')
        # Replacement is limited to this approved package placeholder.
        new.unlink()
        private_copy(old, new, 0, m.gid)
        os.chmod(new, 0o640)


def prepare(args, m, runner):
    require(runner.backend == m.data['confinement_backend'], 'confinement_backend_mismatch')
    candidate = m.candidate(args.release_id)
    require(not os.path.lexists(candidate), 'candidate_destination_exists')
    trusted(args.package)
    identity = active_baseline(m)
    from runtime import reference_contents, verify_scheduler_flock, scan_launch_references
    reference_contents(m, m.active, candidate)  # Compare only; no service/file mutation.
    verify_scheduler_flock(m)
    scan_launch_references(m, [r['path'] for r in m.references])
    state_path = m.state / (args.release_id + '.json')
    require(not state_path.exists(), 'preparation_state_exists_recover_first')
    state = {'schema': 1, 'release': str(candidate), 'active_release': str(m.active),
             'confinement_backend': m.data['confinement_backend'],
             'manifest_sha256': m.fingerprint, 'active_identity': identity,
             'package_sha256': args.sha256, 'created_at': now(), 'revision': False}
    stage(state_path, state, 'preparing')
    try:
        extract_package(args.package, candidate, args.sha256)
        stage(state_path, state, 'candidate_extracted')
        require((candidate / 'artisan').is_file() and (candidate / 'composer.lock').is_file(), 'laravel_package')
        require(not (candidate / 'bootstrap/cache/config.php').exists(), 'prebuilt_config_rejected')
        if args.dependencies == 'composer':
            composer = trusted(m.data['composer_binary'])
            configuration = read_json(candidate / 'composer.json')
            require(not configuration.get('repositories'), 'custom_composer_repositories_rejected')
            assert_builder_isolated(m, runner)
            for here, dirs, files in os.walk(candidate):
                os.chown(here, m.build_uid, m.gid)
                for name in files:
                    os.chown(Path(here) / name, m.build_uid, m.gid)
            with ram_directory(m.data['tmpfs_root'], m.build_uid) as composer_home:
                (composer_home / 'tmp').mkdir(mode=0o700)
                os.chown(composer_home / 'tmp', m.build_uid, pwd.getpwuid(m.build_uid).pw_gid)
                runner.run([m.php, composer, 'install', '--no-dev', '--no-scripts', '--no-plugins',
                            '--no-interaction', '--prefer-dist', '--optimize-autoloader', '--no-progress'],
                           uid=m.build_uid, cwd=candidate,
                           extra={'COMPOSER_HOME': str(composer_home), 'TMPDIR': str(composer_home / 'tmp')},
                           timeout=900, write_roots=[candidate, composer_home])
        dependency_versions(candidate)
        freeze_candidate(candidate, m)
        approved_private_configuration(candidate, m)
        require(not os.path.lexists(candidate / 'storage'), 'package_storage_rejected')
        (candidate / 'storage').symlink_to(m.storage, target_is_directory=True)
        if m.data['public_storage_link']:
            require(not os.path.lexists(candidate / 'public/storage'), 'public_storage_collision')
            (candidate / 'public/storage').symlink_to(m.storage / 'app/public', target_is_directory=True)
        private_copy(m.active / '.env.encrypted', candidate / '.env.encrypted')
        require(digest(candidate / '.env.encrypted') == digest(m.active / '.env.encrypted'), 'ciphertext_reuse')
        with ram_directory(m.data['tmpfs_root'], m.uid) as ram:
            state['temporary_directory'] = str(ram)
            stage(state_path, state, 'environment_preparation')
            key = secret('Existing Laravel environment encryption key: ', args.key_fd)
            plain = ram / '.env'
            with secret_pipe(key) as fd:
                runner.run([m.php, LIB / 'encrypted_environment.php', 'decrypt', m.active,
                            candidate / '.env.encrypted', plain, fd, m.data['environment_cipher']], pass_fds=(fd,))
            os.chown(plain, m.uid, m.gid)
            if args.revise_environment:
                approval_token(args.revise_environment)
                confirm('Approve editing a protected temporary environment; financial policy changes are blocked.',
                        'REVISE ' + args.release_id)
                require(bool(args.editor) and Path(args.editor).is_absolute(), 'explicit_editor_required')
                editor = trusted(args.editor)
                # Interactive editor has TTY input/output; its backups remain inside tmpfs.
                import subprocess
                account = pwd.getpwuid(m.uid)
                with open('/dev/tty', 'r+b', buffering=0) as tty:
                    result = subprocess.run([editor, plain], cwd=ram, env=clean_environment({'HOME': str(ram)}),
                                            user=m.uid, group=account.pw_gid, extra_groups=[],
                                            stdin=tty, stdout=tty, stderr=tty, check=False)
                require(result.returncode == 0, 'environment_editor_failed')
                require(plain.is_file() and not plain.is_symlink(), 'editor_output_type')
                revised = ram / '.env.revised.encrypted'
                with secret_pipe(key) as fd:
                    runner.run([m.php, LIB / 'encrypted_environment.php', 'encrypt-verified', m.active,
                                plain, revised, fd, m.data['environment_cipher']], pass_fds=(fd,))
                # The old artifact is retained under the candidate and in the active release.
                previous = candidate / '.env.previous.encrypted'
                os.rename(candidate / '.env.encrypted', previous)
                private_copy(revised, candidate / '.env.encrypted')
                state.update(revision=True, revision_approval=args.revise_environment)
            del key
            (candidate / '.env').symlink_to(plain)
            try:
                # PHP parses dotenv to enforce proxy/path compatibility before Artisan can clear anything.
                proxy_spec = ram / 'build-spec.json'
                write_json(proxy_spec, m.data)
                os.chown(proxy_spec, m.uid, m.gid)
                runner.run([m.php, LIB / 'build_config.php', candidate, proxy_spec],
                           uid=m.uid, cwd=candidate,
                           extra=cache_paths(candidate), timeout=120,
                           write_roots=[candidate / 'bootstrap/cache'])
                permissions(candidate / 'bootstrap/cache/config.php', m.uid, m.gid)
            finally:
                (candidate / '.env').unlink(missing_ok=True)
                plain.unlink(missing_ok=True)
            no_plaintext(candidate)
            active = snapshot(m, m.active, runner, ram)
            proposed = snapshot(m, candidate, runner, ram)
            state.update(active_snapshot=active, candidate_snapshot=proposed)
            stage(state_path, state, 'validation_review')
            compare_snapshots(active, proposed, m.data['approved_config_changes'])
        state.pop('temporary_directory', None)
        check_release_links(candidate, m.storage)
        require(active_baseline(m) == identity, 'active_release_changed')
        permissions(candidate / '.env.encrypted', 0, 0)
        state['candidate_identity'] = tree_identity(candidate)
        state['environment_sha256'] = digest(candidate / '.env.encrypted')
        stage(state_path, state, 'prepared')
        print('PASS candidate_prepared')
    except BaseException as error:
        if candidate.exists() and (candidate / '.env').is_symlink():
            (candidate / '.env').unlink()
        stage(state_path, state, 'preparation_failed', failed_guard=failure_code(error))
        raise


def load_state(m, release_id, allowed):
    path = m.state / (release_id + '.json')
    state = read_json(path, root_control=True)
    require(state['manifest_sha256'] == m.fingerprint and state['active_release'] == str(m.active)
            and state.get('confinement_backend') == m.data['confinement_backend']
            and state['release'] == str(m.candidate(release_id)) and state['stage'] in allowed,
            'phase_state_mismatch')
    return path, state


def revalidate(m, state, runner):
    candidate = Path(state['release'])
    require(active_baseline(m) == state['active_identity'], 'active_release_changed')
    check_release_links(candidate, m.storage)
    no_plaintext(candidate)
    permissions(candidate / '.env.encrypted', 0, 0)
    permissions(candidate / 'bootstrap/cache/config.php', m.uid, m.gid)
    require(tree_identity(candidate) == state['candidate_identity'], 'candidate_changed')
    with ram_directory(m.data['tmpfs_root'], m.uid) as ram:
        old = snapshot(m, m.active, runner, ram)
        new = snapshot(m, candidate, runner, ram)
    require(old == state['active_snapshot'] and new == state['candidate_snapshot'], 'validation_evidence_changed')
    compare_snapshots(old, new, m.data['approved_config_changes'])


def recover(args, m):
    path, state = load_state(m, args.release_id,
                             {'preparing', 'candidate_extracted', 'environment_preparation',
                              'validation_review', 'preparation_failed'})
    candidate = m.candidate(args.release_id)
    require(active_baseline(m) == state['active_identity'], 'active_release_changed')
    confirm('Recover abandoned preparation only; the rejected candidate is retained.', 'RECOVER ' + args.release_id)
    link = candidate / '.env'
    temporary = state.get('temporary_directory')
    if temporary:
        temp = canonical(temporary, exists=False)
        require(temp.parent == Path(m.data['tmpfs_root']) and temp.name.startswith('origin-sec04-'),
                'recovery_temporary_scope')
        from runtime import processes_referencing
        require(not processes_referencing([str(candidate), str(temp)]), 'preparation_process_still_running')
        if os.path.lexists(link):
            require(link.is_symlink() and Path(os.readlink(link)) == temp / '.env', 'unexpected_environment_link')
            link.unlink()
        if temp.exists():
            from safety import tmpfs
            tmpfs(temp)
            require(not temp.is_mount(), 'temporary_mountpoint')
            shutil.rmtree(temp)
    require(not os.path.lexists(link), 'environment_cleanup_required')
    stage(path, state, 'recovered_rejected')
    print('PASS abandoned_preparation_recovered')


def parser():
    class OperatorParser(argparse.ArgumentParser):
        def error(self, message):
            # Do not reflect unknown argument values (including an accidentally
            # supplied secret) into terminal output or logs.
            self.exit(2, 'FAIL invalid_arguments\n')
    p = OperatorParser(description='Operator-only encrypted environment deployment phases')
    p.add_argument('phase', choices=['prepare', 'backup', 'cutover', 'rollback', 'retire', 'recover'])
    p.add_argument('--manifest', required=True)
    p.add_argument('--release-id', required=True)
    p.add_argument('--package')
    p.add_argument('--sha256')
    p.add_argument('--dependencies', choices=['packaged', 'composer'], default='packaged')
    p.add_argument('--key-fd', type=int)
    p.add_argument('--revise-environment', metavar='APPROVAL_REFERENCE')
    p.add_argument('--editor')
    p.add_argument('--approval')
    p.add_argument('--output')
    p.add_argument('--password-fd', type=int)
    p.add_argument('--kind', choices=['release', 'database'], default='release')
    p.add_argument('--backup-evidence')
    return p


def main(argv=None):
    harden_process()
    args = parser().parse_args(argv)
    try:
        require(os.geteuid() == 0, 'operator_root_required')
        m = Manifest(args.manifest)
        if args.phase not in {'recover', 'rollback'}:
            m.fresh()
        with lock_file(m.state / 'deployment.lock'):
            runner = Runner(m.backend, protected_paths=(m.active, m.storage, *m.data['protected_path_markers']))
            if args.phase == 'prepare':
                require(args.package is not None and args.sha256 is not None, 'package_and_digest_required')
                prepare(args, m, runner)
            elif args.phase == 'recover':
                recover(args, m)
            elif args.phase == 'backup':
                from backups import backup
                backup(args, m, runner)
            else:
                from runtime import cutover, rollback, retire
                {'cutover': cutover, 'rollback': rollback, 'retire': retire}[args.phase](args, m, runner)
        return 0
    except (Exception, KeyboardInterrupt) as error:
        # Never echo paths, subprocess output, secrets or exception chains.
        print('FAIL ' + failure_code(error) + '; inspect the protected phase journal and operator runbook.', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
