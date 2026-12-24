"""Manifest-bound Production service transitions. No repository-template inference."""
from __future__ import annotations

import contextlib
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import tempfile
import urllib.parse
import urllib.request

from manifest import approval, fresh_record
from production_adapters import transition_guard
from safety import (Refusal, canonical, check_release_links, confirm, digest, lock_file,
                    now, open_regular, private_copy, ram_directory, read_json, require,
                    sync_directory, tree_identity, trusted, write_json, failure_code)

SCHEDULER_FENCE = b'# SEC04 Production scheduler fenced; restore only through reviewed recovery.\n'


def processes_referencing(markers, pids=None):
    found = []
    encoded = [s.encode() for s in markers]
    for proc in Path('/proc').iterdir():
        if not proc.name.isdigit() or int(proc.name) == os.getpid():
            continue
        if pids is not None and int(proc.name) not in pids:
            continue
        try:
            values = [(proc / 'cmdline').read_bytes(), (proc / 'maps').read_bytes()]
            for p in [proc / 'cwd', proc / 'exe', *(proc / 'fd').iterdir()]:
                try:
                    values.append(os.readlink(p).encode())
                except FileNotFoundError:
                    pass
            if any(marker in value for marker in encoded for value in values):
                found.append(int(proc.name))
        except (FileNotFoundError, ProcessLookupError):
            continue
        except PermissionError:
            raise Refusal('process_inventory_incomplete') from None
    return sorted(found)


def reference_contents(m, old, new, original=True):
    result = []
    for ref in m.references:
        path = trusted(ref['path'])
        with open_regular(path) as stream:
            data = stream.read(4 * 1024 * 1024 + 1)
        require(len(data) <= 4 * 1024 * 1024, 'reference_size')
        if original:
            require(hashlib.sha256(data).hexdigest() == ref['sha256'], 'reference_drift')
        require(not any(p.encode() in data for p in m.data['protected_path_markers']), 'staging_reference')
        require(data.count(str(old).encode()) == ref['release_occurrences'], 'reference_release_count')
        pattern = re.escape(str(old).encode()) + rb"(?=[/\s'\";]|$)"
        changed, count = re.subn(pattern, str(new).encode(), data)
        require(count == ref['release_occurrences'] and str(old).encode() not in changed, 'reference_boundary')
        s = path.stat()
        result.append({'path': str(path), 'before': data, 'after': changed,
                       'kind': ref['kind'],
                       'fenced_sha256': hashlib.sha256(SCHEDULER_FENCE).hexdigest()
                           if ref['kind'] == 'scheduler' else None,
                       'mode': stat.S_IMODE(s.st_mode), 'uid': s.st_uid, 'gid': s.st_gid,
                       'before_sha256': hashlib.sha256(data).hexdigest(),
                       'after_sha256': hashlib.sha256(changed).hexdigest()})
    return result


def verify_scheduler_flock(m):
    import shlex
    p = Path(m.data['scheduler']['cron_file'])
    lines = [line for line in p.read_text().splitlines() if line.strip() and not line.lstrip().startswith('#')]
    require(len(lines) == 1, 'single_production_scheduler_entry_required')
    words = shlex.split(lines[0])
    expected = ['*', '*', '*', '*', '*', 'www-data', '/usr/bin/flock', '-n',
                m.data['scheduler']['lock_file'], str(m.php), str(m.active / 'artisan'), 'schedule:run']
    require(words[:len(expected)] == expected and words[len(expected):] in
            [[], ['>>', '/dev/null', '2>&1'], ['>', '/dev/null', '2>&1']], 'scheduler_flock_contract')


def scan_launch_references(m, permitted):
    permitted = {Path(p).resolve() for p in permitted}
    roots = ['/etc/nginx', '/etc/php', '/etc/supervisor', '/etc/cron.d', '/etc/crontab',
             '/var/spool/cron/crontabs', '/etc/systemd/system', '/run/systemd/system']
    for root in roots:
        root = Path(root)
        if not root.exists():
            continue
        files = [root] if root.is_file() else root.rglob('*')
        for p in files:
            if not p.is_file():
                continue
            resolved = p.resolve()
            require(p.stat().st_size <= 4 * 1024 * 1024, 'launcher_inventory_size')
            data = p.read_bytes()
            if str(m.root).encode() in data or b'/var/www/origin_wallet/artisan' in data:
                require(resolved in permitted, 'uninventoried_release_launcher')


def unit_properties(runner, unit):
    response = runner.run(['/usr/bin/systemctl', 'show', unit, '--no-pager',
                           '--property=ActiveState,ControlGroup,Result,ExecMainStatus,MainPID,FragmentPath,UnitFileState'],
                          timeout=20, capture=True).decode()
    return dict(line.split('=', 1) for line in response.splitlines() if '=' in line)


def cgroup_pids(group):
    require(group.startswith('/') and group != '/' and '..' not in Path(group).parts, 'service_cgroup')
    base = Path('/sys/fs/cgroup') / group.lstrip('/')
    require(base.exists(), 'cgroup_v2_inventory_required')
    result = set()
    for p in base.rglob('cgroup.procs'):
        result.update(int(v) for v in p.read_text().split())
    if (base / 'cgroup.procs').exists():
        result.update(int(v) for v in (base / 'cgroup.procs').read_text().split())
    return result


def writer_units(m):
    transition_guard(m)
    return [s['unit'] for s in m.data['additional_writer_units']] + [
        m.data['services']['supervisor']['unit'], m.data['services']['fpm']['unit']]


def preflight_services(m, runner):
    result = {}
    protected = m.data['protected_path_markers'] + ['staging']
    for unit in writer_units(m):
        props = unit_properties(runner, unit)
        require(props.get('ActiveState') == 'active' and props.get('ControlGroup'), 'writer_unit_not_active')
        require(not processes_referencing(protected, cgroup_pids(props['ControlGroup'])), 'shared_service_contains_staging')
        result[unit] = props
    for key in ('fpm', 'supervisor'):
        record = m.data['services'][key]
        require(digest(trusted(record['config_file'])) == record['config_sha256'], 'service_configuration_drift')
    return result


def recheck_unit_isolation(m, runner):
    for unit in writer_units(m):
        props = unit_properties(runner, unit)
        if props.get('ActiveState') == 'active':
            require(props.get('ControlGroup') and not processes_referencing(
                m.data['protected_path_markers'] + ['staging'], cgroup_pids(props['ControlGroup'])),
                'shared_service_contains_staging')
        else:
            require(props.get('ActiveState') in {'inactive', 'failed'}, 'writer_transition_in_progress')


def fenced_services(m, runner):
    for unit in writer_units(m):
        props = unit_properties(runner, unit)
        require(props.get('ActiveState') in {'inactive', 'failed'} and props.get('MainPID') == '0',
                'writer_not_stopped')
        require(props.get('Result') == 'success' and props.get('ExecMainStatus') in {'0', '15'}, 'unclean_service_stop')
        require(props.get('UnitFileState') in {'masked', 'masked-runtime'}, 'writer_not_masked')
    require(not processes_referencing([str(m.root), '/var/www/origin_wallet/artisan']), 'remaining_release_process')


def fence(m, runner):
    transition_guard(m)
    # Stop the inventoried worker group before stopping its dedicated Supervisor.
    recheck_unit_isolation(m, runner)
    if unit_properties(runner, m.data['services']['supervisor']['unit']).get('ActiveState') == 'active':
        runner.run(['/usr/bin/supervisorctl', '-c', m.data['services']['supervisor']['config_file'],
                    'stop', m.data['services']['worker_group']], timeout=3700)
    for unit in writer_units(m):
        runner.run(['/usr/bin/systemctl', 'mask', '--runtime', '--now', unit], timeout=180)
    fenced_services(m, runner)
    confirm('All writers are fenced. Review drain results and provider evidence; abort if any execution is uncertain.',
            'DRAIN VERIFIED')


def atomic_reference(record, data):
    path = trusted(record['path'])
    require(digest(path) in {record['before_sha256'], record['after_sha256'], record.get('fenced_sha256')},
            'reference_modified_during_transition')
    fd, name = tempfile.mkstemp(prefix='.sec04-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
            os.fchown(stream.fileno(), record['uid'], record['gid'])
            os.fchmod(stream.fileno(), record['mode'])
        os.replace(name, path)
        sync_directory(path.parent)
    finally:
        Path(name).unlink(missing_ok=True)


def validate_services(m, runner):
    runner.run(['/usr/sbin/nginx', '-t'], timeout=30)
    fpm = m.data['services']['fpm']
    runner.run([trusted(fpm['binary']), '--test', '--fpm-config', fpm['config_file']], timeout=30)
    # Supervisor's parser is invoked without constructing/running a supervisord.
    program = ('from supervisor.options import ServerOptions; import sys; '
               'ServerOptions().realize(["-c", sys.argv[1]], doc="SEC04 config validation")')
    runner.run(['/usr/bin/python3', '-I', '-c', program,
                m.data['services']['supervisor']['config_file']], timeout=30)


def health(m):
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, req, fp, code, msg, headers, newurl):
            return None
    url = m.data['health']['url']
    parsed = urllib.parse.urlsplit(url)
    require(parsed.path == '/api/test' and parsed.username is None and parsed.password is None
            and not parsed.fragment, 'nonfinancial_health_route_required')
    query = parsed.query + ('&' if parsed.query else '') + 'sec04_probe=' + os.urandom(12).hex()
    url = urllib.parse.urlunsplit(parsed._replace(query=query))
    opener = urllib.request.build_opener(NoRedirect())
    with opener.open(urllib.request.Request(url, headers={'Cache-Control': 'no-cache'}), timeout=15) as response:
        require(response.status == m.data['health']['status'], 'public_health_status')
        response.read(4096)


def activate(m, runner, expected_references, initial_units):
    transition_guard(m)
    for record in expected_references:
        expected = record['fenced_sha256'] if record['kind'] == 'scheduler' else record['after_sha256']
        require(digest(record['path']) == expected, 'activated_reference_identity')
    fpm = m.data['services']['fpm']['unit']
    runner.run(['/usr/bin/systemctl', 'unmask', '--runtime', fpm], timeout=20)
    runner.run(['/usr/bin/systemctl', 'start', fpm], timeout=60)
    runner.run(['/usr/bin/systemctl', 'reload', m.data['services']['nginx']['unit']], timeout=30)
    props = unit_properties(runner, fpm)
    require(props.get('ActiveState') == 'active' and props.get('MainPID') != initial_units[fpm].get('MainPID'),
            'fresh_fpm_required')
    health(m)
    for unit in writer_units(m):
        if unit == fpm:
            continue
        runner.run(['/usr/bin/systemctl', 'unmask', '--runtime', unit], timeout=20)
        runner.run(['/usr/bin/systemctl', 'start', unit], timeout=60)
        props = unit_properties(runner, unit)
        require(props.get('ActiveState') == 'active' and props.get('MainPID') != initial_units[unit].get('MainPID'),
                'fresh_writer_required')
    status = runner.run(['/usr/bin/supervisorctl', '-c', m.data['services']['supervisor']['config_file'],
                         'status', m.data['services']['worker_group']], timeout=20, capture=True)
    lines = status.decode().splitlines()
    require(bool(lines) and all(re.search(r'\sRUNNING\s', line) for line in lines), 'worker_running_required')


def persist_reference_plan(directory, records):
    directory.mkdir(mode=0o700)
    clean = []
    for index, record in enumerate(records):
        for side in ('before', 'after'):
            with open_regular(directory / (str(index) + '.' + side), 'wb') as stream:
                stream.write(record[side])
                stream.flush()
                os.fsync(stream.fileno())
        clean.append({k: v for k, v in record.items() if k not in {'before', 'after'}})
    sync_directory(directory)
    return clean


def cutover(args, m, runner):
    transition_guard(m)
    from backups import backup_evidence
    from controller import load_state, revalidate, stage
    path, state = load_state(m, args.release_id, {'backup_verified'})
    require(args.approval is not None, 'cutover_approval_required')
    approval(args.approval, m, path, 'cutover')
    revalidate(m, state, runner)
    backup_evidence(m, state)
    records = reference_contents(m, m.active, Path(state['release']))
    verify_scheduler_flock(m)
    scan_launch_references(m, [r['path'] for r in records])
    initial = preflight_services(m, runner)
    directory = m.state / (args.release_id + '.references')
    state['references'] = persist_reference_plan(directory, records)
    state['initial_units'] = initial
    state['reference_directory'] = str(directory)
    stage(path, state, 'cutover_planned')
    confirm('Authorize this separate Production cutover; backups and compatibility checks passed.', 'CUTOVER ' + args.release_id)
    with lock_file(m.data['scheduler']['lock_file'], existing=True):
        try:
            stage(path, state, 'scheduler_fencing')
            for record in records:
                if record['kind'] == 'scheduler':
                    atomic_reference(record, SCHEDULER_FENCE)
            stage(path, state, 'fencing')
            fence(m, runner)
            stage(path, state, 'fenced')
            # Close the preflight race before the first service-reference mutation.
            revalidate(m, state, runner)
            for index, record in enumerate(records):
                if record['kind'] == 'scheduler':
                    continue
                stage(path, state, 'switching_references', next_reference=index)
                atomic_reference(record, record['after'])
            stage(path, state, 'references_switched')
            validate_services(m, runner)
            stage(path, state, 'activating')
            activate(m, runner, records, initial)
            for record in records:
                if record['kind'] == 'scheduler':
                    atomic_reference(record, record['after'])
            stage(path, state, 'cutover_verified')
            print('PASS production_cutover_verified')
        except BaseException as error:
            # Fail closed. Never silently restart old/new financial execution.
            for record in records:
                if record['kind'] == 'scheduler':
                    try:
                        atomic_reference(record, SCHEDULER_FENCE)
                    except Exception:
                        state['scheduler_requires_operator_recovery'] = True
            for unit in writer_units(m):
                try:
                    runner.run(['/usr/bin/systemctl', 'mask', '--runtime', '--now', unit], timeout=180)
                except Exception:
                    state['fence_requires_operator_recovery'] = True
            state['failed_during'] = state['stage']
            state['failed_guard'] = failure_code(error)
            stage(path, state, 'cutover_failed')
            raise


def rollback(args, m, runner):
    transition_guard(m)
    from backups import backup_evidence
    from controller import load_state, revalidate, stage
    path, state = load_state(m, args.release_id,
                             {'cutover_planned', 'scheduler_fencing', 'fencing', 'fenced', 'switching_references', 'references_switched', 'activating',
                              'cutover_verified', 'cutover_failed', 'rollback_fencing', 'rollback_references',
                              'rollback_failed'})
    require(args.approval is not None, 'rollback_approval_required')
    approval(args.approval, m, path, 'rollback')
    revalidate(m, state, runner)  # Includes current schema and current financial authorization.
    backup_evidence(m, state)
    records = []
    directory = trusted(state['reference_directory'], directory=True)
    for index, record in enumerate(state['references']):
        entry = dict(record)
        entry['before'] = (directory / (str(index) + '.before')).read_bytes()
        entry['after'] = (directory / (str(index) + '.after')).read_bytes()
        require(hashlib.sha256(entry['before']).hexdigest() == entry['before_sha256']
                and hashlib.sha256(entry['after']).hexdigest() == entry['after_sha256'], 'rollback_reference_snapshot')
        records.append(entry)
    confirm('Authorize compatibility-gated rollback; no database or financial evidence will be restored.',
            'ROLLBACK ' + args.release_id)
    with lock_file(m.data['scheduler']['lock_file'], existing=True):
        try:
            for record in records:
                if record['kind'] == 'scheduler':
                    atomic_reference(record, SCHEDULER_FENCE)
            stage(path, state, 'rollback_fencing')
            # fence() also handles services already stopped by a partial cutover.
            fence(m, runner)
            revalidate(m, state, runner)
            for index, record in enumerate(records):
                if record['kind'] == 'scheduler':
                    continue
                stage(path, state, 'rollback_references', next_reference=index)
                atomic_reference(record, record['before'])
            validate_services(m, runner)
            reversed_records = [dict(r, after_sha256=r['before_sha256']) for r in records]
            activate(m, runner, reversed_records, state['initial_units'])
            for record in records:
                if record['kind'] == 'scheduler':
                    atomic_reference(record, record['before'])
            stage(path, state, 'rollback_verified')
            print('PASS compatible_rollback_verified')
        except BaseException as error:
            for record in records:
                if record['kind'] == 'scheduler':
                    try:
                        atomic_reference(record, SCHEDULER_FENCE)
                    except Exception:
                        state['scheduler_requires_operator_recovery'] = True
            for unit in writer_units(m):
                try:
                    runner.run(['/usr/bin/systemctl', 'mask', '--runtime', '--now', unit], timeout=180)
                except Exception:
                    state['fence_requires_operator_recovery'] = True
            state['failed_during'] = state['stage']
            state['failed_guard'] = failure_code(error)
            stage(path, state, 'rollback_failed')
            raise


def no_mounts(root):
    root = Path(root)
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        mount = line.split(' - ', 1)[0].split()[4]
        mount = re.sub(r'\\([0-7]{3})', lambda m: chr(int(m[1], 8)), mount)
        p = Path(mount)
        require(p != root and root not in p.parents, 'retirement_mountpoint')


def retirement_gate(target, active, shared):
    target, active, shared = canonical(target), canonical(active), canonical(shared)
    require(target != active and target != shared and target not in shared.parents
            and shared not in target.parents and target.parent == active.parent, 'protected_retirement_path')
    require(target.is_dir() and shutil.rmtree.avoids_symlink_attacks, 'safe_retirement_platform')
    no_mounts(target)
    check_release_links(target, shared)


def retire(args, m, runner):
    from controller import active_baseline
    target = m.candidate(args.release_id)
    retirement_gate(target, m.active, m.storage)
    baseline = active_baseline(m)
    require(args.backup_evidence is not None and args.approval is not None, 'retirement_evidence_required')
    record = read_json(args.backup_evidence, root_control=True)
    require(record['stage'] == 'verified' and record['kind'] == 'release'
            and record['release'] == str(target) and record['active_identity'] == tree_identity(target)
            and digest(trusted(record['output'])) == record['ciphertext_sha256'], 'retirement_backup_binding')
    decision = read_json(args.approval, root_control=True)
    fresh_record(decision)
    require(decision['operation'] == 'retire' and decision['release'] == str(target)
            and decision['manifest_sha256'] == m.fingerprint
            and decision['backup_evidence_sha256'] == digest(args.backup_evidence)
            and decision['retention_holds_released'] is True, 'retirement_approval_binding')
    scan_launch_references(m, [r['path'] for r in m.references])
    for ref in m.references:
        require(str(target).encode() not in Path(ref['path']).read_bytes(), 'retirement_service_reference')
    require(not processes_referencing([str(target)]), 'retirement_process_reference')
    confirm('Delete only this explicitly selected backed-up release. Shared-storage links are not followed.',
            'RETIRE ' + args.release_id)
    journal = m.state / ('retire-' + args.release_id + '-' + os.urandom(6).hex() + '.json')
    state = {'release': str(target), 'manifest_sha256': m.fingerprint, 'stage': 'approved', 'created_at': now()}
    write_json(journal, state)
    with lock_file(m.data['scheduler']['lock_file'], existing=True):
        retirement_gate(target, m.active, m.storage)
        require(not processes_referencing([str(target)]), 'retirement_process_reference')
        scan_launch_references(m, [r['path'] for r in m.references])
        tombstone = target.parent / ('.' + target.name + '.retiring-' + os.urandom(12).hex())
        require(not os.path.lexists(tombstone), 'retirement_tombstone_collision')
        state.update(stage='renaming', tombstone=str(tombstone))
        write_json(journal, state, replace=True)
        os.rename(target, tombstone)
        sync_directory(target.parent)
        state['stage'] = 'deleting'
        write_json(journal, state, replace=True)
        no_mounts(tombstone)
        shutil.rmtree(tombstone)
        sync_directory(target.parent)
        require(active_baseline(m) == baseline and m.storage.is_dir(), 'retirement_active_storage_check')
        state['stage'] = 'retired'
        write_json(journal, state, replace=True)
    print('PASS selected_release_retired')
