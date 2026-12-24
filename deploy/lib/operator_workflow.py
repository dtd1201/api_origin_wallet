#!/usr/bin/env python3
"""SEC05 fixed preparation/validation/backup/cleanup CLI. No transition dispatch."""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import stat
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import controller as leaves
import operation_manifest as authority
from operation_manifest import PreparationPlan, BackupPlan
from safety import (Refusal, Runner, canonical, check_release_links, confirm, digest,
                    extract_package, failure_code, harden_process, lock_file, no_plaintext,
                    now, open_regular, private_copy, read_json, require, secret, secret_pipe,
                    tmpfs, tree_identity, trusted, write_json)

LIB = Path(__file__).resolve().parent
STATES = {'preparing', 'candidate_created', 'temporary_planned', 'environment_preparation',
          'building', 'built_unvalidated', 'validating', 'prepared_only', 'rejected',
          'cleanup_failed', 'recovered_rejected'}
ERROR_IDS = frozenset({
    'sec05_configuration_revision_unsupported', 'sec05_dependency_build_unsupported',
    'sec05_authority_mismatch', 'sec05_schema_fields', 'sec05_private_document',
    'sec05_approval_required', 'sec05_fresh_approval_required', 'sec05_source_review_required',
    'sec05_executable_source_trust', 'sec05_active_drift', 'sec05_package_drift',
    'sec05_candidate_drift', 'sec05_candidate_promoted', 'sec05_candidate_in_use',
    'sec05_cleanup_required', 'sec05_cleanup_approval', 'sec05_validation_authority_unproven',
    'sec05_backup_collision', 'sec05_database_target', 'sec05_tool_drift',
    'sec05_invalid_arguments', 'sec05_phase_arguments', 'sec05_state_binding',
    'sec05_candidate_collision', 'sec05_evidence_collision', 'sec05_scheduler_inventory_drift',
    'root_control_required', 'symlink_path_rejected', 'protected_pipe_required',
    'tmpfs_required', 'child_failed', 'confinement_setup_failed', 'candidate_compatibility',
})


def safe_error(error):
    if type(error) is Refusal and len(error.args) == 1 and type(error.args[0]) is str \
            and error.args[0] in ERROR_IDS:
        return error.args[0]
    return 'operation_failed'


def unsupported(args):
    require(not any(getattr(args, key, None) is not None for key in
                    ('revise_environment', 'revision_fd', 'editor', 'revision_approval')),
            'sec05_configuration_revision_unsupported')
    require(getattr(args, 'dependencies', 'packaged') == 'packaged',
            'sec05_dependency_build_unsupported')


def resource(path):
    info = Path(path).lstat()
    return {'path': str(path), 'device': info.st_dev, 'inode': info.st_ino,
            'uid': info.st_uid, 'gid': info.st_gid, 'mode': stat.S_IMODE(info.st_mode)}


def same_resource(record, *, directory=False, symlink=False):
    authority.keys(record, {'path', 'device', 'inode', 'uid', 'gid', 'mode'})
    path = Path(record['path'])
    require(resource(path) == record, 'sec05_resource_identity')
    info = path.lstat()
    require(stat.S_ISLNK(info.st_mode) if symlink else
            stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode),
            'sec05_resource_type')
    if not directory and not symlink:
        require(info.st_nlink == 1, 'sec05_resource_identity')
    return path


def stage(plan, state, value):
    require(value in STATES, 'sec05_state_stage')
    state.update(stage=value, updated_at=now())
    write_json(plan.journal, state, replace=True)


def state_for(plan, allowed, *, check_resources=True):
    state = read_json(plan.journal, root_control=True)
    require(state.get('schema') == 'sec05.preparation_state.v1'
            and state.get('operation_id') == plan.operation_id
            and state.get('manifest_sha256') == plan.fingerprint
            and state.get('package_sha256') == plan.data['package_sha256']
            and state.get('confinement_backend') == plan.backend
            and state.get('active_release') == str(plan.active)
            and state.get('candidate') == str(plan.candidate)
            and state.get('active_identity') == plan.data['active_identity']
            and state.get('stage') in allowed, 'sec05_state_binding')
    if check_resources and state.get('candidate_resource') is not None:
        require(state['candidate_resource']['path'] == str(plan.candidate), 'sec05_resource_scope')
        same_resource(state['candidate_resource'], directory=True)
    return state


def inactive(plan, runner, *, temporary=None):
    """Read-only current inventory; never acquires Scheduler flock or installs cron."""
    review = plan.review
    require(review['inventory_complete'] and review['no_uncontrolled_writers']
            and review['coordination_reviewed'], 'sec05_inactivity_unproven')
    inventory = plan.data['inactivity']
    authority.references(inventory['references'])
    for record in inventory['references']:
        with open_regular(record['path']) as stream:
            data = stream.read(4 * 1024 * 1024 + 1)
        require(len(data) <= 4 * 1024 * 1024 and str(plan.candidate).encode() not in data,
                'sec05_candidate_promoted')
    for alias in inventory['aliases']:
        path, target = Path(alias['path']), trusted(alias['target'])
        trusted(path.parent, directory=True)
        before = resource(path)
        require(before['uid'] == 0 and path.resolve(strict=True) == target,
                'sec05_reference_alias_drift')
        if path.is_symlink():
            spelling = Path(os.readlink(path))
            literal = spelling if spelling.is_absolute() else path.parent / spelling
            require(Path(os.path.normpath(literal)) == target, 'sec05_reference_alias_drift')
        else:
            require(path == target, 'sec05_reference_alias_drift')
            trusted(path)
        # Content is read only through the independently canonical trusted target.
        require(resource(path) == before, 'sec05_reference_alias_drift')
    from production_adapters import read_root_crontab
    cron = read_root_crontab(runner)
    require(hashlib.sha256(cron).hexdigest() == inventory['root_crontab_sha256']
            and str(plan.candidate).encode() not in cron, 'sec05_scheduler_inventory_drift')
    del cron
    from runtime import processes_referencing
    markers = [str(plan.candidate)] + ([str(temporary)] if temporary is not None else [])
    require(not processes_referencing(markers), 'sec05_candidate_in_use')
    require(plan.candidate != plan.active, 'sec05_candidate_promoted')


def acl_nonwrite(paths, plan, runner):
    # Fixed stdlib checker, no application imports. The root enumeration prevents
    # unreadable directories from hiding writable descendants from os.access.
    fd = os.memfd_create('sec05-access-inventory', os.MFD_CLOEXEC)
    try:
        os.fchmod(fd, 0o600)
        with os.fdopen(os.dup(fd), 'w') as stream:
            json.dump([str(path) for path in paths], stream)
        program = ('import json,os,sys; '
                   'paths=json.load(os.fdopen(int(sys.argv[1]))); '
                   'sys.exit(1 if any(os.access(p,os.W_OK) for p in paths) else 0)')
        for uid in (plan.uid, plan.review_uid):
            os.lseek(fd, 0, os.SEEK_SET)
            runner.run(['/usr/bin/python3', '-I', '-B', '-c', program, str(fd)],
                       uid=uid, cwd=LIB, pass_fds=(fd,), timeout=120)
    finally:
        os.close(fd)


def trust_source(plan, runner):
    trusted(plan.active, directory=True)
    require(plan.review['source_reviewed'] and plan.review['root_autoload_reviewed'],
            'sec05_source_review_required')
    check_release_links(plan.active, plan.storage)
    code = []
    cache = plan.active / 'bootstrap/cache'
    def scan_error(error):
        raise Refusal('sec05_source_scan_incomplete') from None
    for here, dirs, files in os.walk(plan.active, followlinks=False, onerror=scan_error):
        for path in [Path(here), *(Path(here) / name for name in dirs + files)]:
            info = path.lstat()
            if path.is_symlink():
                continue  # check_release_links has already limited these two links.
            require(stat.S_ISREG(info.st_mode) or stat.S_ISDIR(info.st_mode), 'sec05_source_type')
            require(not path.is_mount(), 'sec05_source_mount')
            require(not stat.S_ISREG(info.st_mode) or info.st_nlink == 1, 'sec05_source_hardlink')
            if path == cache or cache in path.parents:
                require(info.st_uid in {0, plan.uid} and not info.st_mode & 0o022,
                        'sec05_source_cache_trust')
            else:
                require(info.st_uid == 0 and not info.st_mode & 0o022, 'sec05_executable_source_trust')
                code.append(path)
    acl_nonwrite(code, plan, runner)
    require(leaves.active_baseline(plan) == plan.data['active_identity'], 'sec05_active_drift')
    require(digest(trusted(plan.package)) == plan.data['package_sha256'], 'sec05_package_drift')


def packaged_dependencies(candidate):
    leaves.dependency_versions(candidate)
    installed = read_json(candidate / 'vendor/composer/installed.json')
    require(type(installed) is dict and installed.get('dev') is False
            and installed.get('dev-package-names', []) == [], 'sec05_packaged_production_dependencies')
    packages = installed['packages']
    require(len({p['name'] for p in packages}) == len(packages), 'sec05_packaged_production_dependencies')
    for name in ('vendor/autoload.php', 'vendor/composer/platform_check.php', 'bootstrap/app.php', 'artisan'):
        require((candidate / name).is_file(), 'sec05_packaged_production_dependencies')


def input_secret(prompt, fd):
    if fd is not None:
        require(type(fd) is int and fd >= 3, 'sec05_protected_descriptor')
    try:
        return secret(prompt, fd)
    finally:
        if fd is not None:
            os.close(fd)  # This process owns its inherited copy, never the caller's FD.


def cleanup(plan, state, runner):
    temp = state.get('temporary')
    if temp is None:
        require(not os.path.lexists(plan.candidate / '.env'), 'sec05_unbound_dotenv')
        return
    require(temp['directory']['path'] == str(plan.ram / temp['name'])
            and re_temp_name(temp['name'], plan.operation_id), 'sec05_resource_scope')
    path = Path(temp['directory']['path'])
    canonical(path, exists=False)
    trusted(path.parent, directory=True)
    inactive(plan, runner, temporary=path)
    same_resource(state['candidate_resource'], directory=True)
    if os.path.lexists(path):
        same_resource(temp['directory'], directory=True)
        tmpfs(path)
        require(not path.is_mount(), 'sec05_temporary_mount')
    link = plan.candidate / '.env'
    if os.path.lexists(link):
        require(temp.get('link') is not None and temp['link']['path'] == str(link), 'sec05_unbound_dotenv')
        same_resource(temp['link'], symlink=True)
        require(Path(os.readlink(link)) == path / '.env', 'sec05_unbound_dotenv')
        link.unlink()
    if path.exists():
        require({p.name for p in path.iterdir()} <= {'.env', 'build-spec.json'}, 'sec05_temporary_inventory')
        for child in path.iterdir():
            info = child.lstat()
            require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid in {0, plan.uid}
                    and not info.st_mode & 0o077, 'sec05_temporary_file')
            child.unlink()
        path.rmdir()
    state['temporary'] = None


def re_temp_name(value, operation_id):
    import re
    return type(value) is str and re.fullmatch('origin-sec05-' + re.escape(operation_id) + '-[0-9a-f]{24}', value) is not None


@contextlib.contextmanager
def temporary(plan, state, runner, phase):
    require(state.get('temporary') is None, 'sec05_recover_first')
    name = 'origin-sec05-' + plan.operation_id + '-' + os.urandom(12).hex()
    path = plan.ram / name
    state['temporary_intent'] = str(path)
    stage(plan, state, 'temporary_planned')
    path.mkdir(mode=0o700)
    tmpfs(path)  # Reconfirm backing storage before any secret can be materialized.
    os.chown(path, plan.uid, plan.gid)
    state['temporary'] = {'name': name, 'directory': resource(path), 'link': None}
    stage(plan, state, phase)
    try:
        yield path
    finally:
        cleanup(plan, state, runner)


def prepare(args, plan, runner):
    unsupported(args)
    require(type(plan) is PreparationPlan and runner.backend == plan.backend, 'sec05_authority_mismatch')
    plan.recheck()
    require(not os.path.lexists(plan.candidate) and not os.path.lexists(plan.journal), 'sec05_candidate_collision')
    inactive(plan, runner)
    trust_source(plan, runner)
    state = {'schema': 'sec05.preparation_state.v1', 'operation_id': plan.operation_id,
             'manifest_sha256': plan.fingerprint, 'package_sha256': plan.data['package_sha256'],
             'confinement_backend': plan.backend, 'active_release': str(plan.active),
             'candidate': str(plan.candidate), 'active_identity': plan.data['active_identity'],
             'candidate_resource': None, 'temporary': None, 'created_at': now(), 'stage': 'preparing'}
    write_json(plan.journal, state)
    try:
        extract_package(plan.package, plan.candidate, plan.data['package_sha256'])
        state['candidate_resource'] = resource(plan.candidate)
        packaged_dependencies(plan.candidate)
        inactive(plan, runner)
        leaves.freeze_candidate(plan.candidate, plan)
        state['candidate_resource'] = resource(plan.candidate)
        leaves.approved_private_configuration(plan.candidate, plan)
        require(not os.path.lexists(plan.candidate / 'storage'), 'sec05_storage_collision')
        (plan.candidate / 'storage').symlink_to(plan.storage, target_is_directory=True)
        if plan.data['public_storage_link']:
            require(not os.path.lexists(plan.candidate / 'public/storage'), 'sec05_storage_collision')
            (plan.candidate / 'public/storage').symlink_to(plan.storage / 'app/public', target_is_directory=True)
        private_copy(plan.active / '.env.encrypted', plan.candidate / '.env.encrypted')
        require(digest(plan.candidate / '.env.encrypted') == digest(plan.active / '.env.encrypted'),
                'sec05_ciphertext_reuse')
        stage(plan, state, 'candidate_created')
        with temporary(plan, state, runner, 'environment_preparation') as ram:
            key_fd, args.key_fd = args.key_fd, None
            key = input_secret('Existing Laravel environment encryption key: ', key_fd)
            try:
                # Privileged reviewed vendor autoload path: trust_source ran first.
                trust_source(plan, runner)
                with secret_pipe(key) as fd:
                    runner.run([plan.php, '-d', 'display_errors=0', '-d', 'log_errors=0',
                                LIB / 'encrypted_environment.php', 'decrypt', plan.active,
                                plan.candidate / '.env.encrypted', ram / '.env', fd,
                                plan.data['environment_cipher']], pass_fds=(fd,), timeout=60)
            finally:
                del key
            os.chown(ram / '.env', plan.uid, plan.gid)
            leaves.permissions(ram / '.env', plan.uid, plan.gid)
            inactive(plan, runner)
            link = plan.candidate / '.env'
            link.symlink_to(ram / '.env')
            state['temporary']['link'] = resource(link)
            write_json(ram / 'build-spec.json', plan.data)
            os.chown(ram / 'build-spec.json', plan.uid, plan.gid)
            stage(plan, state, 'building')
            runner.run([plan.php, '-d', 'display_errors=0', '-d', 'log_errors=0',
                        LIB / 'build_config.php', plan.candidate, ram / 'build-spec.json'],
                       uid=plan.uid, cwd=plan.candidate, extra=leaves.cache_paths(plan.candidate),
                       timeout=120, write_roots=[plan.candidate / 'bootstrap/cache'])
            leaves.permissions(plan.candidate / 'bootstrap/cache/config.php', plan.uid, plan.gid)
        check_release_links(plan.candidate, plan.storage)
        no_plaintext(plan.candidate)
        leaves.permissions(plan.candidate / '.env.encrypted', 0, 0)
        trust_source(plan, runner)
        inactive(plan, runner)
        state.update(candidate_identity=tree_identity(plan.candidate),
                     ciphertext_sha256=digest(plan.candidate / '.env.encrypted'),
                     cache_sha256=digest(plan.candidate / 'bootstrap/cache/config.php'))
        stage(plan, state, 'built_unvalidated')
        print('PASS sec05_built_unvalidated')
    except BaseException as error:
        state['failed_guard'] = safe_error(error)
        try:
            cleanup(plan, state, runner)
        except BaseException:
            stage(plan, state, 'cleanup_failed')
            raise Refusal('sec05_cleanup_required') from None
        stage(plan, state, 'rejected')
        raise


def validation(plan, runner):
    require(type(plan) is PreparationPlan and runner.backend == plan.backend, 'sec05_authority_mismatch')
    plan.recheck()
    state = state_for(plan, {'built_unvalidated'}, check_resources=False)
    evidence = plan.state / (plan.operation_id + '.prepared.json')
    require(not os.path.lexists(evidence), 'sec05_evidence_collision')
    try:
        require(state.get('candidate_resource') is not None
                and state['candidate_resource']['path'] == str(plan.candidate), 'sec05_resource_scope')
        same_resource(state['candidate_resource'], directory=True)
        trusted(plan.candidate, directory=True)
        inactive(plan, runner)
        trust_source(plan, runner)
        require(plan.review['bootstrap_reviewed'] and plan.review['database_readonly_authorized'],
                'sec05_validation_authority_unproven')
        require(state.get('temporary') is None, 'sec05_recover_first')
        check_release_links(plan.candidate, plan.storage)
        no_plaintext(plan.candidate)
        packaged_dependencies(plan.candidate)
        leaves.permissions(plan.candidate / '.env.encrypted', 0, 0)
        leaves.permissions(plan.candidate / 'bootstrap/cache/config.php', plan.uid, plan.gid)
        require(tree_identity(plan.candidate) == state['candidate_identity']
                and digest(plan.candidate / '.env.encrypted') == state['ciphertext_sha256']
                and state['ciphertext_sha256'] == digest(plan.active / '.env.encrypted')
                and digest(plan.candidate / 'bootstrap/cache/config.php') == state['cache_sha256'],
                'sec05_candidate_drift')
        with temporary(plan, state, runner, 'validating') as ram:
            active = leaves.snapshot(plan, plan.active, runner, ram, spec_path=ram / 'build-spec.json')
            candidate = leaves.snapshot(plan, plan.candidate, runner, ram, spec_path=ram / 'build-spec.json')
            # Legacy comparison prints section identifiers derived from input;
            # SEC05 exposes fixed outcomes only, never that private buffer.
            with contextlib.redirect_stdout(io.StringIO()):
                leaves.compare_snapshots(active, candidate, [])
        trust_source(plan, runner)
        inactive(plan, runner)
        require(tree_identity(plan.candidate) == state['candidate_identity'], 'sec05_candidate_drift')
        stage(plan, state, 'prepared_only')
        write_json(evidence, {'schema': 'sec05.preparation_evidence.v1',
                             'operation_id': plan.operation_id, 'manifest_sha256': plan.fingerprint,
                             'journal_sha256': digest(plan.journal), 'package_sha256': plan.data['package_sha256'],
                             'confinement_backend': plan.backend, 'candidate': str(plan.candidate),
                             'candidate_identity': state['candidate_identity'],
                             'active_identity': state['active_identity'],
                             'ciphertext_sha256': state['ciphertext_sha256'], 'cache_sha256': state['cache_sha256'],
                             'compatibility': {'active': active, 'candidate': candidate},
                             'cleanup_complete': True, 'stage': 'prepared_only', 'verified_at': now(),
                             'runtime_transition_authorized': False, 'financial_drain_verified': False})
        print('PASS sec05_prepared_only')
    except BaseException as error:
        state['failed_guard'] = safe_error(error)
        try:
            cleanup(plan, state, runner)
        except BaseException:
            stage(plan, state, 'cleanup_failed')
            raise Refusal('sec05_cleanup_required') from None
        stage(plan, state, 'rejected')
        raise


def recover(plan, runner, approval):
    require(type(plan) is PreparationPlan, 'sec05_authority_mismatch')
    plan.recheck(recovery=True)
    state = state_for(plan, STATES - {'prepared_only', 'recovered_rejected'})
    decision, _ = authority.private_document(approval)
    authority.keys(decision, {'schema', 'operation', 'manifest_sha256', 'journal_sha256',
                              'issued_at', 'expires_at', 'cleanup_authorized'})
    authority.window(decision)
    require(decision['schema'] == 'sec05.cleanup_approval.v1' and decision['operation'] == 'recover'
            and decision['manifest_sha256'] == plan.fingerprint
            and decision['journal_sha256'] == digest(plan.journal)
            and decision['cleanup_authorized'] is True, 'sec05_cleanup_approval')
    inactive(plan, runner)
    confirm('Remove only journal-bound temporary resources; retain the rejected candidate.',
            'RECOVER ' + plan.operation_id)
    cleanup(plan, state, runner)
    stage(plan, state, 'recovered_rejected')
    print('PASS sec05_recovered_rejected')


def parser():
    class FixedParser(argparse.ArgumentParser):
        def error(self, message):
            self.exit(2, 'FAIL sec05_invalid_arguments\n')
    p = FixedParser(description=__doc__)
    p.add_argument('phase', choices=['prepare', 'validate', 'backup', 'recover'])
    p.add_argument('--manifest', required=True)
    p.add_argument('--key-fd', type=int)
    p.add_argument('--password-fd', type=int)
    p.add_argument('--database-password-fd', type=int)
    p.add_argument('--cleanup-approval')
    p.add_argument('--dependencies', default='packaged')
    for flag in ('--revise-environment', '--revision-fd', '--editor', '--revision-approval'):
        p.add_argument(flag, nargs='?', const='unsupported')
    return p


def main(argv=None):
    harden_process()
    args = parser().parse_args(argv)
    try:
        unsupported(args)
        require(os.geteuid() == 0, 'sec05_operator_root_required')
        descriptors = [v for v in (args.key_fd, args.password_fd, args.database_password_fd) if v is not None]
        require(len(set(descriptors)) == len(descriptors) and all(fd >= 3 for fd in descriptors),
                'sec05_protected_descriptor')
        require((args.phase == 'prepare' or args.key_fd is None)
                and (args.phase == 'backup' or (args.password_fd is None and args.database_password_fd is None))
                and (args.phase == 'recover' or args.cleanup_approval is None), 'sec05_phase_arguments')
        plan = authority.load(args.manifest, args.phase, recovery=args.phase == 'recover')
        with lock_file(plan.lock, existing=True):
            if type(plan) is PreparationPlan:
                runner = Runner(plan.backend, protected_paths=(plan.active, plan.storage))
                if args.phase == 'prepare':
                    prepare(args, plan, runner)
                elif args.phase == 'validate':
                    validation(plan, runner)
                else:
                    require(args.cleanup_approval is not None, 'sec05_cleanup_approval')
                    recover(plan, runner, args.cleanup_approval)
            else:
                from backups import backup_from_plan
                password_fd, args.password_fd = args.password_fd, None
                database_fd, args.database_password_fd = args.database_password_fd, None
                backup_from_plan(plan, password_fd, database_fd)
        return 0
    except (Exception, KeyboardInterrupt) as error:
        print('FAIL ' + safe_error(error), file=sys.stderr)
        return 1
    finally:
        # Inputs not yet handed to a phase still belong to this CLI instance.
        for name in ('key_fd', 'password_fd', 'database_password_fd'):
            descriptor = getattr(args, name, None)
            if descriptor is not None and descriptor >= 3:
                with contextlib.suppress(OSError):
                    os.close(descriptor)


if __name__ == '__main__':
    sys.exit(main())
