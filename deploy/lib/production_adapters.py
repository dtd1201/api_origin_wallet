"""Observed topology: hash-bound inspection/planning, with mutation blocked.

The supplied evidence does not establish a safe atomic root-crontab installation
protocol or a persistent launch/drain fence for the shared Supervisor. These
planners must not be mistaken for operational transition adapters.
"""
from __future__ import annotations

import configparser
from dataclasses import dataclass
import hashlib
import io
import os
from pathlib import Path
import re
import shlex
import stat

from safety import Refusal, canonical, require, trusted


OBSERVED = 'root_crontab_shared_supervisor'
DEDICATED = 'dedicated_services'
WRAPPER = '/usr/local/bin/origin-wallet-sgd-schedule'
LOCK_SPELLING = '/var/run/origin_wallet_sgd_schedule.lock'
LOCK_CANONICAL = '/run/origin_wallet_sgd_schedule.lock'
ADMISSION = '/var/lib/origin-wallet/nium-sgd-admission'
LOG = '/var/log/origin_wallet_sgd_schedule.log'
PROCESS = 'origin_wallet_worker:origin_wallet_worker_00'
GROUP = 'origin_wallet_worker'
CRON_ENTRY = ('* * * * * /usr/bin/flock -n ' + LOCK_SPELLING + ' ' + WRAPPER
              + ' >> ' + LOG + ' 2>&1').encode()
CRON_FENCE = b'# SEC04 Production root-crontab entry fenced; operator recovery required\n'
POOLS = {
    '/etc/php/8.3/fpm-sgd-quote-fix/pool.d/origin-wallet-sgd.conf':
        '/run/php/origin-wallet-sgd-quote-fix.sock',
    '/etc/php/8.3/fpm-sgd-quote-fix/pool.d/origin-wallet-admin-email-mfa.conf':
        '/run/php/origin-wallet-admin-email-mfa.sock',
}


def topology(value):
    require(type(value) is str and value in {DEDICATED, OBSERVED}, 'runtime_topology_required')
    return value


def transition_guard(m):
    # Missing data is used only by legacy mocked orchestration. Real Manifest
    # objects require an explicit topology before any runtime code is reached.
    selected = topology(getattr(m, 'data', {}).get('runtime_topology', DEDICATED))
    require(selected != OBSERVED, 'observed_topology_transition_blocked')


def checked(data, expected_hash):
    require(type(data) is bytes and len(data) <= 4 * 1024 * 1024 and b'\x00' not in data,
            'adapter_input_required')
    require(type(expected_hash) is str and re.fullmatch('[0-9a-f]{64}', expected_hash) is not None
            and hashlib.sha256(data).hexdigest() == expected_hash, 'adapter_configuration_drift')
    return data


@dataclass(frozen=True, repr=False)
class CrontabPlan:
    original: bytes
    fenced: bytes

    def fence_for(self, current):
        require(current == self.original, 'root_crontab_concurrent_change')
        return self.fenced

    def restore_for(self, current):
        require(current == self.fenced, 'root_crontab_concurrent_change')
        return self.original

    def install(self, *args, **kwargs):
        # A read/check followed by crontab installation is not compare-and-swap.
        raise Refusal('root_crontab_atomic_install_unproven')


def inspect_root_crontab(data, expected_hash, active):
    checked(data, expected_hash)
    require(data.endswith(b'\n') and b'\r' not in data, 'root_crontab_format')
    lines = data.splitlines(keepends=True)
    found = []
    markers = [WRAPPER.encode(), LOCK_SPELLING.encode(), LOCK_CANONICAL.encode(),
               str(active).encode(), b'/var/www/origin_wallet/artisan']
    for index, line in enumerate(lines):
        content = line.rstrip(b'\n')
        if not content.strip() or content.lstrip().startswith(b'#'):
            continue
        if content == CRON_ENTRY:
            found.append(index)
        else:
            require(not any(marker in content for marker in markers), 'unexpected_production_scheduler_entry')
    require(len(found) == 1, 'single_production_scheduler_entry_required')
    changed = list(lines)
    changed[found[0]] = CRON_FENCE
    return CrontabPlan(data, b''.join(changed))


def read_root_crontab(runner):
    # Read only, bounded and never printed; no spool access or installer call.
    data = runner.run(['/usr/bin/crontab', '-u', 'root', '-l'], capture=True, timeout=15)
    require(len(data) <= 4 * 1024 * 1024, 'adapter_input_required')
    return data


def inspect_lock_identity(path, device, inode):
    """Read-only inspection, never acquisition/replacement of an execution lock."""
    path = canonical(path)
    trusted(path.parent, directory=True)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC)
    try:
        info = os.fstat(fd)
        current = path.lstat()
        require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid == 0
                and info.st_gid == 0 and stat.S_IMODE(info.st_mode) == 0o644
                and (info.st_dev, info.st_ino) == (device, inode)
                and (current.st_dev, current.st_ino) == (device, inode), 'scheduler_lock_identity')
        return (info.st_dev, info.st_ino)
    finally:
        os.close(fd)


def replace_release(data, old, new, count):
    old, new = str(old).encode(), str(new).encode()
    require(old != new and data.count(old) == count, 'adapter_release_reference_count')
    result, replaced = re.subn(re.escape(old) + rb"(?=[/\s'\";]|$)", lambda match: new, data)
    require(replaced == count and old not in result, 'adapter_release_reference_boundary')
    return result


def plan_wrapper(data, expected_hash, old, new):
    checked(data, expected_hash)
    required = [f'cd {old}', f'export NIUM_SGD_ADMISSION_DIRECTORY={ADMISSION}',
                f'export APP_CONFIG_CACHE={old}/bootstrap/cache/config.php',
                'exec /usr/sbin/runuser -u www-data -- /usr/bin/php8.3 artisan schedule:run']
    try:
        lines = data.decode().splitlines()
    except UnicodeError:
        raise Refusal('scheduler_wrapper_contract') from None
    require(lines and lines[0] in {'#!/bin/sh', '#!/bin/bash'}, 'scheduler_wrapper_contract')
    executable = [line for line in lines[1:] if line.strip() and not line.lstrip().startswith('#')]
    if executable and executable[0] in {'set -eu', 'set -euo pipefail'}:
        require(executable[0] != 'set -euo pipefail' or lines[0] == '#!/bin/bash',
                'scheduler_wrapper_contract')
        executable = executable[1:]
    require(executable == required, 'scheduler_wrapper_contract')
    return replace_release(data, old, new, 2)


def parse_program(data, expected_hash):
    checked(data, expected_hash)
    parser = configparser.ConfigParser(interpolation=None, strict=True)
    try:
        parser.read_file(io.StringIO(data.decode()))
    except (configparser.Error, UnicodeError):
        raise Refusal('supervisor_program_contract') from None
    require(not parser.defaults() and parser.sections() == ['program:' + GROUP],
            'supervisor_program_contract')
    return parser['program:' + GROUP]


def worker_arguments(active):
    return ['php', str(Path(active) / 'artisan'), 'queue:work', 'database',
            '--queue=default,nium-va-details', '--sleep=3', '--tries=20', '--max-time=3600']


def plan_supervisor(data, expected_hash, old, new):
    values = parse_program(data, expected_hash)
    expected = {'directory': str(old), 'user': 'www-data', 'numprocs': '1',
                'autostart': 'true', 'autorestart': 'true', 'stopasgroup': 'true',
                'killasgroup': 'true', 'stopwaitsecs': '3600',
                'process_name': '%(program_name)s_%(process_num)02d'}
    require(all(values.get(key) == value for key, value in expected.items()),
            'supervisor_program_contract')
    try:
        arguments = shlex.split(values.get('command', ''))
    except ValueError:
        raise Refusal('supervisor_worker_command') from None
    require(arguments == worker_arguments(old), 'supervisor_worker_command')
    proposed = replace_release(data, old, new, 2)
    after = parse_program(proposed, hashlib.sha256(proposed).hexdigest())
    require(all(after[key] == values[key] for key in values if key not in {'directory', 'command'}),
            'supervisor_unrelated_configuration_changed')
    return proposed


def supervisor_read_command(main_config, action, process=PROCESS):
    require(action in {'status', 'pid'} and process == PROCESS, 'supervisor_unscoped_operation_rejected')
    return ['/usr/bin/supervisorctl', '-c', str(main_config), action, PROCESS]


def supervisor_mutation(*args, **kwargs):
    raise Refusal('shared_supervisor_persistent_fence_unproven')


def verify_worker_projection(value, *, old_pid, release, php, uid, gid):
    require(type(value.get('pid')) is int and value['pid'] > 1 and value['pid'] != old_pid
            and value.get('cwd') == str(release) and value.get('exe') == str(php)
            and value.get('argv') == worker_arguments(release)
            and value.get('cache_path') == str(Path(release) / 'bootstrap/cache/config.php')
            and value.get('uid') == uid and value.get('gid') == gid
            and value.get('process') == PROCESS, 'supervisor_worker_identity')


def plan_fpm_pools(contents, hashes, old, new):
    require(set(contents) == set(POOLS) and set(hashes) == set(POOLS), 'fpm_pool_inventory')
    result = {}
    for path, socket in POOLS.items():
        data = checked(contents[path], hashes[path])
        require(len(re.findall(rb'(?m)^\s*user\s*=\s*www-data\s*$', data)) == 1
                and len(re.findall(rb'(?m)^\s*listen\s*=\s*' + re.escape(socket.encode()) + rb'\s*$', data)) == 1,
                'fpm_pool_contract')
        cache = re.escape((str(old) + '/bootstrap/cache/config.php').encode())
        require(len(re.findall(rb'(?m)^\s*env\[APP_CONFIG_CACHE\]\s*=\s*' + cache + rb'\s*$', data)) == 1,
                'fpm_cache_reference')
        result[path] = replace_release(data, old, new, 1)
    return result


def plan_nginx(data, expected_hash, old, new):
    checked(data, expected_hash)
    public = re.escape((str(old) + '/public').encode())
    require(len(re.findall(rb'(?m)^[ \t]*root[ \t]+' + public + rb';[ \t]*$', data)) == 1,
            'nginx_document_root')
    require(len(re.findall(rb'(?m)^[ \t]*fastcgi_param[ \t]+SCRIPT_FILENAME[ \t]+'
                           + public + rb'/index\.php;[ \t]*$', data)) == 2, 'nginx_script_references')
    dynamic = rb'(?m)^[ \t]*fastcgi_param[ \t]+SCRIPT_FILENAME[ \t]+\$realpath_root\$fastcgi_script_name;[ \t]*$'
    require(len(re.findall(dynamic, data)) == 1, 'nginx_dynamic_script_reference')
    proposed = replace_release(data, old, new, 3)
    require(re.findall(dynamic, data) == re.findall(dynamic, proposed), 'nginx_dynamic_script_reference')
    return proposed
