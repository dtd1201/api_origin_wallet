#!/usr/bin/env python3
"""SEC06 fixed operator phases. No application PHP runs as root; no cutover."""
from __future__ import annotations

import argparse
import contextlib
from dataclasses import dataclass
import hashlib
import io
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import sys
import tarfile

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))

import backups
import controller
import configuration_update
from manifest import COMMANDS
import operator_workflow as resources
from safety import (Refusal, Runner, archive_members, canonical, digest, harden_process,
                    lock_file, now, open_regular, read_json, relative_file, require,
                    secret_pipe, sync_directory, tmpfs, trusted, unique_object, write_json)

LIB = Path(__file__).resolve().parent
RELEASES = Path('/var/www/origin_wallet_releases')
STORAGE = Path('/var/www/origin_wallet/storage')
WEB_PARENT = Path('/var/www')
STATE = Path('/var/lib/origin-wallet-operator/preparation')
BACKUP_DIR = Path('/var/backups/origin_wallet')
RAM_ROOT = Path('/run')
COORDINATION_ROOT = Path('/var/lib')
NGINX_PREFIX = '/etc/nginx/'
DEPLOY_USER = 'deploy'
NGINX_SITE = Path('/etc/nginx/sites-enabled/api.originwallet.asia')
REFERENCE_PREFIXES = ('/etc/nginx/', '/etc/php/', '/etc/supervisor/', '/etc/systemd/system/')
from production_adapters import POOLS, WRAPPER
WORKER = '/etc/supervisor/conf.d/origin_wallet-worker.conf'
CACHE_NAMES = {'config.php', 'services.php', 'packages.php', 'routes-v7.php', 'events.php'}
REQUIRED_CACHES = {'config.php', 'services.php', 'packages.php'}
DIR_FLAGS = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
SETTINGS_KEYS = {'schema', 'enabled', 'release_root', 'active_release', 'shared_storage',
                 'php_binary', 'environment_cipher', 'runtime_user', 'deploy_user', 'confinement_backend',
                 'ram_root', 'state_dir', 'coordination_lock', 'backup_dir', 'references',
                 'nginx_target', 'runtime_environment', 'required_config', 'http_routes',
                 'bootstrap_review', 'database_validation_authorized', 'database',
                 'database_policy_reviewed'}
ERRORS = frozenset({'simple_settings', 'simple_disabled', 'simple_bootstrap_unreviewed',
                   'simple_database_policy', 'simple_database_target', 'simple_path',
                   'simple_path_drift', 'simple_source_drift', 'simple_candidate_in_use',
                   'simple_collision', 'simple_state_binding', 'simple_cleanup_required',
                   'simple_resource', 'simple_cache_inventory', 'simple_invalid_arguments',
                   'simple_configuration_update',
                   'simple_phase_arguments', 'simple_backup_orphan', 'child_failed',
                   'child_failed_decrypt_capture',
                   'child_failed_update_dotenv',
                   'child_failed_encrypt_verified',
                   'child_failed_build_config',
                   'child_failed_validate_release',
                   'dotenv_invalid_input',
                   'dotenv_parser_alignment',
                   'dotenv_duplicate_variable',
                   'dotenv_invalid_literal',
                   'dotenv_updated_value_mismatch',
                   'dotenv_unrelated_value_changed',
                   'dotenv_invalid_runtime_user',
                   'dotenv_invalid_capture_descriptor',
                   'dotenv_capture_write_failed',
                   'dotenv_unclassified',
                   'confinement_setup_failed', 'candidate_compatibility'})


def safe_error(error):
    return error.args[0] if type(error) is Refusal and len(error.args) == 1 \
        and type(error.args[0]) is str and error.args[0] in ERRORS else 'operation_failed'


def keys(value, names):
    require(type(value) is dict and set(value) == set(names), 'simple_settings')


def sha(value):
    require(type(value) is str and re.fullmatch('[0-9a-f]{64}', value) is not None, 'simple_settings')
    return value


def identity(info):
    return {key: value for key, value in (
        ('device', info.st_dev), ('inode', info.st_ino), ('uid', info.st_uid),
        ('gid', info.st_gid), ('mode', stat.S_IMODE(info.st_mode)))}


def private_json(path):
    path = trusted(path)
    with open_regular(path) as stream:
        info = os.fstat(stream.fileno())
        require(info.st_nlink == 1 and stat.S_IMODE(info.st_mode) == 0o600, 'simple_settings')
        raw = stream.read(131073)
    require(len(raw) <= 131072, 'simple_settings')
    return json.loads(raw, object_pairs_hook=unique_object), raw


def database_profile(value, reviewed):
    required = {'host', 'port', 'dbname', 'user', 'sslmode'}
    require(reviewed is True and type(value) is dict and required <= set(value)
            and set(value) <= required | {'sslrootcert', 'sslcert', 'sslkey'}, 'simple_database_policy')
    require(all(type(v) is str and v and not any(ord(c) < 32 or ord(c) == 127 for c in v)
                for v in value.values()), 'simple_database_policy')
    require({k: value[k] for k in ('host', 'port', 'dbname', 'user')} ==
            {'host': '127.0.0.1', 'port': '5432', 'dbname': 'origin_wallet',
             'user': 'origin_wallet_user'}, 'simple_database_target')
    require(value['sslmode'] in {'require', 'verify-ca', 'verify-full'}, 'simple_database_policy')
    require(value['sslmode'] == 'require' or 'sslrootcert' in value, 'simple_database_policy')
    bindings = {}
    for key in ('sslrootcert', 'sslcert', 'sslkey'):
        if key in value:
            path = trusted(value[key])
            if key == 'sslkey':
                require(stat.S_IMODE(path.stat().st_mode) == 0o600, 'simple_database_policy')
            bindings[key] = digest(path)
    return {'connection': value, 'tls_files': bindings}


def native_tools():
    # Existing fixed OS aliases only. This does not authorize source aliases.
    for value in ('/usr/bin/python3', '/usr/bin/crontab', '/usr/bin/gpg',
                  '/usr/bin/gpgconf', '/usr/bin/pg_dump'):
        path, seen = Path(value), set()
        while path.is_symlink():
            require(path not in seen and len(seen) < 16 and str(path).startswith('/usr/'), 'simple_path')
            seen.add(path)
            trusted(path.parent, directory=True)
            require(path.lstat().st_uid == 0, 'simple_path')
            target = Path(os.readlink(path))
            path = Path(os.path.normpath(target if target.is_absolute() else path.parent / target))
        require(str(path).startswith('/usr/') and trusted(path).stat().st_mode & 0o111, 'simple_path')


@dataclass(frozen=True, repr=False)
class Settings:
    path: Path
    raw: bytes
    uid: int
    gid: int
    deploy_uid: int

    @property
    def data(self):
        return json.loads(self.raw)

    @property
    def fingerprint(self):
        return hashlib.sha256(self.raw).hexdigest()

    @property
    def active(self):
        return Path(self.data['active_release'])

    @property
    def storage(self):
        return Path(self.data['shared_storage'])

    @property
    def php(self):
        return Path(self.data['php_binary'])

    @property
    def backend(self):
        return self.data['confinement_backend']

    def recheck(self):
        _, raw = private_json(self.path)
        require(raw == self.raw, 'simple_state_binding')


def load_settings(path):
    data, raw = private_json(path)
    keys(data, SETTINGS_KEYS | (set(data) & {'configuration_updates'}))
    configuration_update.policy(data.get('configuration_updates', {}))
    require(data['schema'] == 'sec06.simple.v1', 'simple_settings')
    require(data['enabled'] is True, 'simple_disabled')
    require(data['release_root'] == str(RELEASES) and data['shared_storage'] == str(STORAGE)
            and Path(data['active_release']).parent == RELEASES
            and data['ram_root'] == str(RAM_ROOT) and data['state_dir'] == str(STATE)
            and data['backup_dir'] == str(BACKUP_DIR), 'simple_path')
    require(data['runtime_user'] == 'www-data' and data['deploy_user'] == DEPLOY_USER,
            'simple_settings')
    runtime, deploy = pwd.getpwnam(data['runtime_user']), pwd.getpwnam(data['deploy_user'])
    require(runtime.pw_uid > 0 and runtime.pw_gid > 0 and deploy.pw_uid not in {0, runtime.pw_uid},
            'simple_settings')
    require(data['php_binary'] in {'/usr/bin/php8.2', '/usr/bin/php8.3'}
            and data['confinement_backend'] in {'mount_namespace', 'landlock'}
            and data['environment_cipher'] in {'AES-256-CBC', 'AES-256-GCM'}, 'simple_settings')
    canonical(data['shared_storage'])
    require(Path(data['shared_storage']).is_dir(), 'simple_path')
    for name in ('simple_workflow.py', 'safety.py', 'mount_namespace.py', 'controller.py',
                 'backups.py', 'operator_workflow.py', 'encrypted_environment.php',
                 'build_config.php', 'validate_release.php', 'configuration_update.py', 'update_dotenv.php'):
        trusted(LIB / name)
    trusted(data['php_binary'])
    native_tools()
    for directory in (STATE, BACKUP_DIR, RAM_ROOT):
        trusted(directory, directory=True)
    require(stat.S_IMODE(STATE.stat().st_mode) == 0o700
            and stat.S_IMODE(BACKUP_DIR.stat().st_mode) == 0o700, 'simple_settings')
    tmpfs(RAM_ROOT)
    lock = trusted(data['coordination_lock'])
    require(COORDINATION_ROOT in lock.parents and lock.stat().st_nlink == 1
            and stat.S_IMODE(lock.stat().st_mode) == 0o600, 'simple_settings')
    require(type(data['runtime_environment']) is dict
            and set(data['runtime_environment']) <= {'TRUSTED_PROXIES'}
            and all(type(v) is str and not any(ord(c) < 32 for c in v)
                    for v in data['runtime_environment'].values()), 'simple_settings')
    require(type(data['required_config']) is list and data['required_config']
            and all(type(v) is str and re.fullmatch('[A-Za-z0-9_.]+', v)
                    for v in data['required_config']), 'simple_settings')
    require(type(data['http_routes']) is list and data['http_routes'], 'simple_settings')
    for route in data['http_routes']:
        keys(route, {'method', 'uri'})
        require(route['method'] in {'GET', 'HEAD'} and type(route['uri']) is str
                and route['uri'].startswith('/') and not any(ord(c) < 32 for c in route['uri']),
                'simple_settings')
    keys(data['bootstrap_review'], {'reviewed', 'active_identity', 'packages'})
    require(type(data['bootstrap_review']['reviewed']) is bool
            and type(data['bootstrap_review']['packages']) is list
            and type(data['database_validation_authorized']) is bool
            and type(data['database_policy_reviewed']) is bool, 'simple_settings')
    # A DB policy may remain unresolved for source-only backups. Database backup
    # validates it before reading either password. Preparation does not use it.
    require(type(data['database']) is dict and type(data['references']) is list
            and len(data['references']) <= 64, 'simple_settings')
    required_refs = {WRAPPER, *POOLS, WORKER, data['nginx_target']}
    require(required_refs <= set(data['references']) and len(set(data['references'])) == len(data['references'])
            and str(data['nginx_target']).startswith(NGINX_PREFIX), 'simple_settings')
    for reference in data['references']:
        require(type(reference) is str and 'staging' not in reference.lower()
                and (reference == WRAPPER or reference.startswith(REFERENCE_PREFIXES)), 'simple_path')
        trusted(reference)
    return Settings(Path(path), raw, runtime.pw_uid, runtime.pw_gid, deploy.pw_uid)


class Tree:
    """Pinned component-by-component no-follow access to application DATA.

    No global trusted() exception. The known /var/www ancestor and exact
    active bootstrap/cache read policy are local exceptions. All mutations
    are relative to FDs; candidates keep the original permission restrictions.
    """
    def __init__(self, path, settings):
        self.path, self.s, self.chain = Path(path), settings, []
        require(self.path == RELEASES or self.path.parent == RELEASES, 'simple_path')
        canonical(self.path)
        try:
            descriptor = os.open('/', DIR_FLAGS)
            current = Path('/')
            self.chain.append((current, descriptor, identity(os.fstat(descriptor))))
            for name in self.path.parts[1:]:
                descriptor = os.open(name, DIR_FLAGS, dir_fd=descriptor)
                current /= name
                info = os.fstat(descriptor)
                self.chain.append((current, descriptor, identity(info)))
                allowed_web = (current == WEB_PARENT and info.st_uid == settings.deploy_uid
                               and info.st_gid == settings.gid and stat.S_IMODE(info.st_mode) == 0o775)
                require(allowed_web or (info.st_uid in {0, settings.deploy_uid}
                                       and not info.st_mode & 0o022), 'simple_path')
            self.fd = descriptor
            self.record = identity(os.fstat(self.fd))
            from mount_namespace import mounts
            require(not any(entry['path'] == self.path or self.path in entry['path'].parents
                            for entry in mounts()), 'simple_path')
        except BaseException:
            self.close()
            raise

    def close(self):
        for _, fd, _ in reversed(self.chain):
            os.close(fd)
        self.chain = []

    def __enter__(self):
        return self

    def __exit__(self, *unused):
        self.close()

    def recheck(self):
        with contextlib.ExitStack() as stack:
            descriptor = os.open('/', DIR_FLAGS)
            stack.callback(os.close, descriptor)
            require(identity(os.fstat(descriptor)) == self.chain[0][2], 'simple_path_drift')
            for path, _, recorded in self.chain[1:]:
                descriptor = os.open(path.name, DIR_FLAGS, dir_fd=descriptor)
                stack.callback(os.close, descriptor)
                require(identity(os.fstat(descriptor)) == recorded, 'simple_path_drift')

    def active_cache_directory(self, name, info):
        # Existing active topology only; descendants and candidates do not qualify.
        return (self.path == self.s.active and name == 'bootstrap/cache'
                and stat.S_ISDIR(info.st_mode) and info.st_uid == self.s.uid
                and info.st_gid == self.s.gid and stat.S_IMODE(info.st_mode) == 0o775)

    @contextlib.contextmanager
    def directory(self, name='', *, create=False, read_only=False):
        # Only file reads opt into the active-cache compatibility policy.
        self.recheck()
        descriptor = os.dup(self.fd)
        relative = ''
        try:
            for part in (relative_file(name).parts if name else ()):
                relative = relative + '/' + part if relative else part
                if create:
                    try:
                        os.mkdir(part, 0o750, dir_fd=descriptor)
                        fresh = True
                    except FileExistsError:
                        fresh = False
                else:
                    fresh = False
                child = os.open(part, DIR_FLAGS, dir_fd=descriptor)
                os.close(descriptor)
                descriptor = child
                if fresh:
                    os.fchown(descriptor, 0, self.s.gid)
                    os.fchmod(descriptor, 0o750)
                info = os.fstat(descriptor)
                require(info.st_uid in {0, self.s.deploy_uid, self.s.uid}
                        and (not info.st_mode & 0o022 or (read_only and not create
                             and self.active_cache_directory(relative, info)))
                        and info.st_dev == self.record['device'], 'simple_path')
            yield descriptor
            self.recheck()
        finally:
            os.close(descriptor)

    @contextlib.contextmanager
    def file(self, name, *, create=False, uid=0, group=None, mode=0o600, expected=None):
        rel = relative_file(name)
        with self.directory(str(rel.parent) if str(rel.parent) != '.' else '', read_only=not create) as parent:
            if not create:
                before = os.stat(rel.name, dir_fd=parent, follow_symlinks=False)
                require(stat.S_ISREG(before.st_mode) and before.st_nlink == 1, 'simple_path')
            flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL if create else os.O_RDONLY | os.O_NONBLOCK
            descriptor = os.open(rel.name, flags | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600, dir_fd=parent)
            try:
                info = os.fstat(descriptor)
                require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1
                        and info.st_dev == self.record['device'], 'simple_path')
                if not create:
                    require(identity(info) == identity(before), 'simple_path_drift')
                if expected is not None:
                    require(identity(info) == expected, 'simple_path_drift')
                if create:
                    os.fchown(descriptor, uid, group if group is not None else self.s.gid if uid else 0)
                    os.fchmod(descriptor, mode)
                with os.fdopen(descriptor, 'wb' if create else 'rb') as stream:
                    descriptor = -1
                    yield stream
                    if create:
                        stream.flush()
                        os.fsync(stream.fileno())
            finally:
                if descriptor >= 0:
                    os.close(descriptor)

    def put(self, name, data, *, uid=0, mode=0o600):
        with self.file(name, create=True, uid=uid, mode=mode) as stream:
            stream.write(data)

    def link(self, name, target):
        rel = relative_file(name)
        with self.directory(str(rel.parent) if str(rel.parent) != '.' else '') as parent:
            os.symlink(str(target), rel.name, dir_fd=parent)
            return identity(os.stat(rel.name, dir_fd=parent, follow_symlinks=False))

    def unlink_link(self, name, record, target):
        with self.directory() as parent:
            info = os.stat(name, dir_fd=parent, follow_symlinks=False)
            require(stat.S_ISLNK(info.st_mode) and identity(info) == record
                    and os.readlink(name, dir_fd=parent) == str(target), 'simple_resource')
            os.unlink(name, dir_fd=parent)

    def inventory(self):
        result = []
        def walk(descriptor, prefix):
            children = []
            for name in sorted(os.listdir(descriptor)):
                rel = prefix + name
                relative_file(rel)
                info = os.stat(name, dir_fd=descriptor, follow_symlinks=False)
                require(info.st_dev == self.record['device'], 'simple_path')
                if stat.S_ISLNK(info.st_mode):
                    allowed = {'storage': str(self.s.storage), 'public/storage': str(self.s.storage / 'app/public')}
                    require(rel in allowed and os.readlink(name, dir_fd=descriptor) == allowed[rel], 'simple_path')
                    link = allowed[rel]
                else:
                    require((stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode))
                            and (not stat.S_ISREG(info.st_mode) or info.st_nlink == 1)
                            and (not info.st_mode & 0o022 or self.active_cache_directory(rel, info))
                            and info.st_uid in {0, self.s.deploy_uid, self.s.uid}, 'simple_path')
                    link = None
                require(not name.startswith('.env') or name in {'.env.encrypted', '.env.example'}, 'simple_path')
                result.append((rel, info, link))
                if stat.S_ISDIR(info.st_mode):
                    children.append((name, info))
            for name, info in children:
                child = os.open(name, DIR_FLAGS, dir_fd=descriptor)
                try:
                    require(identity(os.fstat(child)) == identity(info), 'simple_path_drift')
                    walk(child, prefix + name + '/')
                finally:
                    os.close(child)
        walk(self.fd, '')
        self.recheck()
        return result

    def signature(self):
        checksum = hashlib.sha256()
        for name, info, link in self.inventory():
            checksum.update((name + '\0' + oct(info.st_mode & 0o7777) + ':'
                             + str(info.st_uid) + ':' + str(info.st_gid) + '\0').encode())
            if link is not None:
                checksum.update(link.encode())
            elif stat.S_ISREG(info.st_mode):
                with self.file(name, expected=identity(info)) as stream:
                    file_hash = hashlib.sha256()
                    for block in iter(lambda: stream.read(1024 * 1024), b''):
                        file_hash.update(block)
                checksum.update(file_hash.hexdigest().encode())
        return checksum.hexdigest()


def active_state(s, active):
    signature = active.signature()
    for name, uid in (('.env.encrypted', 0), ('bootstrap/cache/config.php', s.uid)):
        with active.file(name) as stream:
            info = os.fstat(stream.fileno())
            require(info.st_uid == uid and info.st_gid == (0 if uid == 0 else s.gid)
                    and stat.S_IMODE(info.st_mode) == 0o600, 'simple_path')
    with active.directory() as fd:
        require(os.readlink('storage', dir_fd=fd) == str(s.storage), 'simple_path')
    return signature


def reviewed(s, package_sha, active_sha):
    review = s.data['bootstrap_review']
    require(review['reviewed'] is True and review['active_identity'] == active_sha
            and sha(package_sha) in review['packages']
            and s.data['database_validation_authorized'] is True, 'simple_bootstrap_unreviewed')


def inactive(s, runner, candidate=None, temporary=None):
    from production_adapters import read_root_crontab
    from runtime import processes_referencing
    records = []
    for name in s.data['references']:
        path = trusted(name)
        with open_regular(path) as stream:
            info = os.fstat(stream.fileno())
            require(info.st_nlink == 1, 'simple_path')
            data = stream.read(4 * 1024 * 1024 + 1)
        require(len(data) <= 4 * 1024 * 1024
                and (candidate is None or str(candidate).encode() not in data), 'simple_candidate_in_use')
        records.append({'path': name, **identity(info), 'sha256': hashlib.sha256(data).hexdigest()})
    alias, target = NGINX_SITE, Path(s.data['nginx_target'])
    trusted(alias.parent, directory=True)
    info = alias.lstat()
    require(info.st_uid == 0, 'simple_path')
    if alias.is_symlink():
        raw = Path(os.readlink(alias))
        require(Path(os.path.normpath(raw if raw.is_absolute() else alias.parent / raw)) == target,
                'simple_path_drift')
    else:
        require(alias == target, 'simple_path')
    require(alias.resolve(strict=True) == target, 'simple_path_drift')
    cron = read_root_crontab(runner)
    require(candidate is None or str(candidate).encode() not in cron, 'simple_candidate_in_use')
    markers = ([str(candidate)] if candidate else []) + ([str(temporary)] if temporary else [])
    if markers:
        require(not processes_referencing(markers), 'simple_candidate_in_use')
    return {'references': records, 'root_crontab_sha256': hashlib.sha256(cron).hexdigest(),
            'nginx_alias': identity(info)}


def operation_id(value):
    require(type(value) is str and re.fullmatch('[a-z0-9][a-z0-9_-]{2,79}', value) is not None,
            'simple_invalid_arguments')
    return value


def journal_path(op):
    return STATE / ('simple-' + operation_id(op) + '.json')


def save(s, record, stage, *, first=False):
    record.update(stage=stage, updated_at=now())
    write_json(journal_path(record['operation_id']), record, replace=not first)


def new_record(s, op, phase):
    require(not os.path.lexists(journal_path(op)), 'simple_collision')
    return {'schema': 'sec06.operation.v1', 'operation_id': operation_id(op), 'phase': phase,
            'settings_sha256': s.fingerprint, 'confinement_backend': s.backend,
            'active_release': str(s.active), 'temporary': None, 'created_at': now(),
            'runtime_transition_authorized': False, 'financial_drain_verified': False}


def bound_state(s, op, allowed):
    record, _ = private_json(journal_path(op))
    require(record.get('schema') == 'sec06.operation.v1' and record.get('operation_id') == op
            and record.get('phase') == 'preparation' and record.get('settings_sha256') == s.fingerprint
            and record.get('confinement_backend') == s.backend
            and record.get('active_release') == str(s.active) and record.get('stage') in allowed,
            'simple_state_binding')
    candidate = Path(record['candidate'])
    require(candidate.parent == RELEASES and candidate != s.active, 'simple_state_binding')
    return record


def php(s, runner, helper, arguments, *, cwd, caches=None, capture=False, pass_fds=(), writes=()):
    require(s.uid > 0 and runner.backend == s.backend, 'simple_settings')
    try:
        return runner.run([s.php, '-d', 'display_errors=0', '-d', 'log_errors=0', LIB / helper, *arguments],
                          uid=s.uid, cwd=cwd, extra={**s.data['runtime_environment'], **(caches or {})},
                          timeout=120, capture=capture, pass_fds=pass_fds, write_roots=list(writes))
    except Refusal as error:
        if error.args == ('child_failed',):
            codes = {
                'update_dotenv.php': 'child_failed_update_dotenv',
                'build_config.php': 'child_failed_build_config',
                'validate_release.php': 'child_failed_validate_release',
            }
            code = codes.get(helper, 'child_failed')
            if helper == 'encrypted_environment.php' and arguments:
                code = {
                    'decrypt-capture': 'child_failed_decrypt_capture',
                    'encrypt-verified': 'child_failed_encrypt_verified',
                }.get(arguments[0], 'child_failed')
            raise Refusal(code) from None
        raise


def cache_paths(cache):
    return {key: str(cache / Path(value).name) for key, value in controller.cache_paths(Path('/')).items()}


def allocate(s, record):
    root = RAM_ROOT / ('origin-sec06-' + record['operation_id'] + '-' + os.urandom(12).hex())
    record['temporary_intent'] = str(root)
    save(s, record, 'allocating')
    root.mkdir(mode=0o700)
    tmpfs(root)
    os.chown(root, 0, s.gid)
    os.chmod(root, 0o710)
    # Record each exact allocation before proceeding. Incomplete allocation
    # after power loss refuses automatic guessing; no plaintext exists yet.
    record['temporary'] = {'root': resources.resource(root), 'children': {}, 'link': None}
    save(s, record, 'allocating')
    for name, uid, mode in (('inputs', 0, 0o710), ('cache', s.uid, 0o700)):
        child = root / name
        child.mkdir(mode=0o700)
        os.chown(child, uid, s.gid)
        os.chmod(child, mode)
        record['temporary']['children'][name] = resources.resource(child)
        save(s, record, 'allocating')
    save(s, record, 'temporary_ready')
    return root


def ram_put(s, root, name, data):
    tmpfs(root)
    require(name in {'ciphertext', '.env', '.env.original', 'updates.json', 'candidate-ciphertext',
                     'spec.json'}, 'simple_resource')
    # RAM ancestors are root controlled. The final open is exclusive/no-follow.
    with open_regular(root / 'inputs' / name, 'wb') as stream:
        stream.write(data)
        stream.flush()
        os.fsync(stream.fileno())
        os.fchown(stream.fileno(), s.uid, s.gid)


def gpg_files(home):
    files, directories = [], []
    for path in home.iterdir():
        info = path.lstat()
        if path.name == 'private-keys-v1.d':
            require(stat.S_ISDIR(info.st_mode) and info.st_uid == 0
                    and stat.S_IMODE(info.st_mode) == 0o700 and not path.is_mount()
                    and not any(path.iterdir()), 'simple_resource')
            directories.append(path)
        else:
            require(path.name in {'pubring.kbx', 'trustdb.gpg', 'random_seed'}
                    and stat.S_ISREG(info.st_mode) and info.st_uid == 0
                    and info.st_nlink == 1 and not info.st_mode & 0o077, 'simple_resource')
            files.append(path)
    return files, directories


def cleanup(s, record, runner, candidate=None):
    temporary = record.get('temporary')
    if temporary is None:
        if candidate is not None:
            with candidate.directory() as fd:
                require('.env' not in os.listdir(fd), 'simple_resource')
        return
    root = Path(temporary['root']['path'])
    require(root.parent == RAM_ROOT and re.fullmatch('origin-sec06-' + re.escape(record['operation_id'])
            + '-[0-9a-f]{24}', root.name) is not None, 'simple_resource')
    trusted(RAM_ROOT, directory=True)
    tmpfs(RAM_ROOT)
    inactive(s, runner, candidate.path if candidate else None, root)
    if not os.path.lexists(root):
        # Reboot or cleanup-before-journal crash: no directory is deleted or
        # reconstructed. An extant link still requires its exact recorded inode.
        if candidate is not None:
            require(candidate.record == record['candidate_resource'], 'simple_path_drift')
            with candidate.directory() as fd:
                exists = '.env' in os.listdir(fd)
            if exists:
                require(temporary['link'] is not None, 'simple_resource')
                candidate.unlink_link('.env', temporary['link'], root / 'inputs/.env')
        else:
            require(temporary['link'] is None, 'simple_resource')
        record['temporary'] = None
        return
    resources.same_resource(temporary['root'], directory=True)
    trusted(root, directory=True)
    tmpfs(root)
    require(not root.is_mount() and {p.name for p in root.iterdir()} == set(temporary['children']),
            'simple_resource')
    permitted = {'inputs': {'ciphertext', '.env', '.env.original', 'updates.json',
                            'candidate-ciphertext', 'spec.json'}, 'cache': CACHE_NAMES, 'gnupg': None}
    # Validate the complete inventory before deleting any child or dotenv link.
    for name, resource in temporary['children'].items():
        require(name in permitted, 'simple_resource')
        path = resources.same_resource(resource, directory=True)
        require(path == root / name and not path.is_mount(), 'simple_resource')
        if name == 'gnupg':
            gpg_files(path)
        else:
            require({p.name for p in path.iterdir()} <= permitted[name], 'simple_resource')
            for child in path.iterdir():
                info = child.lstat()
                require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid in {0, s.uid}
                        and not info.st_mode & 0o077 and info.st_dev == root.stat().st_dev, 'simple_resource')
    if candidate is not None:
        require(candidate.record == record['candidate_resource'], 'simple_path_drift')
        with candidate.directory() as fd:
            exists = '.env' in os.listdir(fd)
        if exists:
            require(temporary['link'] is not None, 'simple_resource')
            candidate.unlink_link('.env', temporary['link'], root / 'inputs/.env')
    else:
        require(temporary['link'] is None, 'simple_resource')
    for name in temporary['children']:
        path = root / name
        files, directories = gpg_files(path) if name == 'gnupg' else (list(path.iterdir()), [])
        for child in files:
            child.unlink()
        for child in directories:
            child.rmdir()
        path.rmdir()
    root.rmdir()
    record['temporary'] = None


def extract(s, package, checksum, releases, name):
    with open_regular(trusted(package)) as source:
        require(stream_hash(source) == checksum, 'simple_source_drift')
        source.seek(0)
        with tarfile.open(fileobj=source, mode='r:*') as archive:
            members = archive_members(archive)
            with releases.directory() as fd:
                os.mkdir(name, 0o750, dir_fd=fd)
                child = os.open(name, DIR_FLAGS, dir_fd=fd)
                try:
                    os.fchown(child, 0, s.gid)
                    os.fchmod(child, 0o750)
                finally:
                    os.close(child)
            with Tree(releases.path / name, s) as candidate:
                for member in members:
                    rel = relative_file(member.name.rstrip('/'))
                    directory = str(rel) if member.isdir() else str(rel.parent)
                    if directory != '.':
                        with candidate.directory(directory, create=True):
                            pass
                    if member.isfile():
                        with archive.extractfile(member) as src, candidate.file(str(rel), create=True, group=s.gid,
                                mode=0o750 if member.mode & 0o111 else 0o640) as dst:
                            shutil.copyfileobj(src, dst)


def stream_hash(stream):
    checksum = hashlib.sha256()
    for block in iter(lambda: stream.read(1024 * 1024), b''):
        checksum.update(block)
    return checksum.hexdigest()


def snapshot(s, runner, release, root, reviewed_paths=None):
    spec = {**s.data, 'scheduler_commands': COMMANDS}
    if reviewed_paths:
        spec['reviewed_config_paths'] = reviewed_paths
    ram_put(s, root, 'spec.json', json.dumps(spec).encode())
    try:
        return json.loads(php(s, runner, 'validate_release.php', [release, root / 'inputs/spec.json'],
                              cwd=release, caches=controller.cache_paths(release), capture=True))
    finally:
        (root / 'inputs/spec.json').unlink(missing_ok=True)


def reject(s, record, runner, error, candidate=None):
    record['failed_guard'] = safe_error(error)
    try:
        cleanup(s, record, runner, candidate)
    except BaseException:
        save(s, record, 'cleanup_failed')
        raise Refusal('simple_cleanup_required') from None
    save(s, record, 'rejected')


def packaged_dependencies(candidate):
    def document(name):
        with candidate.file(name) as stream:
            return json.load(stream, object_pairs_hook=unique_object)
    locked = document('composer.lock')['packages']
    installed = document('vendor/composer/installed.json')
    require(type(installed) is dict and installed.get('dev') is False
            and installed.get('dev-package-names', []) == [], 'simple_settings')
    packages = installed['packages']
    require(len({p['name'] for p in packages}) == len(packages)
            and {p['name']: p['version'] for p in locked} ==
                {p['name']: p['version'] for p in packages}, 'simple_settings')
    for name in ('vendor/autoload.php', 'vendor/composer/platform_check.php', 'bootstrap/app.php',
                 'artisan', 'public/index.php'):
        with candidate.file(name):
            pass


def candidate_cache(s, candidate, ciphertext_sha):
    for name, uid, group in [('.env.encrypted', 0, 0),
                             *[('bootstrap/cache/' + name, s.uid, s.gid) for name in REQUIRED_CACHES]]:
        with candidate.file(name) as stream:
            info = os.fstat(stream.fileno())
            require(info.st_uid == uid and info.st_gid == group
                    and stat.S_IMODE(info.st_mode) == 0o600, 'simple_cache_inventory')
            if name == '.env.encrypted':
                require(stream_hash(stream) == ciphertext_sha, 'simple_source_drift')


def prepare(s, runner, args):
    op, checksum = operation_id(args.operation_id), sha(args.sha256)
    mode = getattr(args, 'mode', None) or 'SOURCE_ONLY'
    update_path = getattr(args, 'config_update', None)
    require(mode in {'SOURCE_ONLY', 'SOURCE_AND_CONFIG'}
            and ((mode == 'SOURCE_AND_CONFIG') == (update_path is not None)), 'simple_phase_arguments')
    require(args.release_id is not None and re.fullmatch('[a-z0-9][a-z0-9._-]{2,95}', args.release_id),
            'simple_invalid_arguments')
    path = RELEASES / args.release_id
    require(path != s.active, 'simple_path')
    s.recheck()
    with Tree(RELEASES, s) as releases, Tree(s.active, s) as active:
        with releases.directory() as fd:
            require(args.release_id not in os.listdir(fd), 'simple_collision')
        original = active_state(s, active)
        reviewed(s, checksum, original)
        receipt = None
        if mode == 'SOURCE_AND_CONFIG':
            update, raw = private_json(update_path)
            receipt = configuration_update.read_contract(update, raw,
                s.data.get('configuration_updates', {}), original, checksum)
            del raw
        inventory = inactive(s, runner, path)
        record = new_record(s, op, 'preparation')
        record.update(candidate=str(path), candidate_resource=None, package=str(trusted(args.package)),
                      package_sha256=checksum, active_identity=original, active_resource=active.record,
                      references=inventory, mode=mode, config_update=receipt)
        save(s, record, 'preparing', first=True)
        candidate = None
        try:
            extract(s, args.package, checksum, releases, args.release_id)
            candidate = Tree(path, s)
            record['candidate_resource'] = candidate.record
            packaged_dependencies(candidate)
            with candidate.directory('bootstrap/cache', create=True):
                pass
            candidate.link('storage', s.storage)
            # Only the existing storage link is required; preserve an optional
            # public-storage link only when present in the active inventory.
            if any(name == 'public/storage' for name, _, _ in active.inventory()):
                candidate.link('public/storage', s.storage / 'app/public')
            with active.file('.env.encrypted') as stream:
                ciphertext = stream.read(4 * 1024 * 1024 + 1)
            require(0 < len(ciphertext) <= 4 * 1024 * 1024, 'simple_resource')
            record['active_ciphertext_sha256'] = hashlib.sha256(ciphertext).hexdigest()
            if mode == 'SOURCE_ONLY':
                candidate.put('.env.encrypted', ciphertext)
                record['ciphertext_sha256'] = record['active_ciphertext_sha256']
            root = allocate(s, record)
            ram_put(s, root, 'ciphertext', ciphertext)
            if receipt is not None:
                ram_put(s, root, 'updates.json', json.dumps(update['updates']).encode())
                del update
            key_fd, args.key_fd = args.key_fd, None
            key = resources.input_secret('Existing environment encryption key: ', key_fd)
            try:
                with secret_pipe(key) as descriptor:
                    plaintext = php(s, runner, 'encrypted_environment.php',
                                    ['decrypt-capture', path, root / 'inputs/ciphertext', '-', descriptor,
                                     s.data['environment_cipher']], cwd=path, capture=True, pass_fds=(descriptor,))
                require(0 < len(plaintext) <= 4 * 1024 * 1024, 'simple_resource')
                if receipt is not None:
                    ram_put(s, root, '.env.original', plaintext)
                    plaintext = php(s, runner, 'update_dotenv.php',
                        [path, root / 'inputs/.env.original', root / 'inputs/updates.json'],
                        cwd=path, capture=True)
                    require(0 < len(plaintext) <= 4 * 1024 * 1024, 'simple_resource')
                ram_put(s, root, '.env', plaintext)
                if receipt is not None:
                    with secret_pipe(key) as descriptor:
                        ciphertext = php(s, runner, 'encrypted_environment.php',
                            ['encrypt-verified', path, root / 'inputs/.env', '-', descriptor,
                             s.data['environment_cipher']], cwd=path, capture=True, pass_fds=(descriptor,))
                    require(0 < len(ciphertext) <= 4 * 1024 * 1024, 'simple_resource')
                    candidate.put('.env.encrypted', ciphertext)
                    # Verify the bytes read BACK from the candidate, not only
                    # the in-memory encryption result. Same key, same helper.
                    with candidate.file('.env.encrypted') as stream:
                        persisted = stream.read(4 * 1024 * 1024 + 1)
                    require(persisted == ciphertext, 'simple_source_drift')
                    ram_put(s, root, 'candidate-ciphertext', persisted)
                    with secret_pipe(key) as descriptor:
                        recovered = php(s, runner, 'encrypted_environment.php',
                            ['decrypt-capture', path, root / 'inputs/candidate-ciphertext', '-', descriptor,
                             s.data['environment_cipher']], cwd=path, capture=True, pass_fds=(descriptor,))
                    require(recovered == plaintext, 'simple_configuration_update')
                    del recovered, persisted
                    record['ciphertext_sha256'] = hashlib.sha256(ciphertext).hexdigest()
                    record['encrypted_roundtrip_verified'] = True
            finally:
                del key
                if 'plaintext' in locals():
                    del plaintext
            record['temporary']['link'] = candidate.link('.env', root / 'inputs/.env')
            save(s, record, 'building')
            ram_put(s, root, 'spec.json', json.dumps({'schema': 'sec06.build.v1',
                'workspace': str(root), 'bootstrap_reviewed': True,
                'runtime_environment': s.data['runtime_environment']}).encode())
            php(s, runner, 'build_config.php', [path, root / 'inputs/spec.json'], cwd=path,
                caches=cache_paths(root / 'cache'), writes=[root / 'cache'])
            require(REQUIRED_CACHES <= {p.name for p in (root / 'cache').iterdir()} <= CACHE_NAMES,
                    'simple_cache_inventory')
            inactive(s, runner, path, root)
            for file in sorted((root / 'cache').iterdir()):
                info = file.lstat()
                require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid == s.uid
                        and stat.S_IMODE(info.st_mode) == 0o600, 'simple_cache_inventory')
                with open_regular(file) as src:
                    payload = src.read(4 * 1024 * 1024 + 1)
                require(len(payload) <= 4 * 1024 * 1024 and str(root).encode() not in payload,
                        'simple_cache_inventory')
                candidate.put('bootstrap/cache/' + file.name, payload, uid=s.uid)
            cleanup(s, record, runner, candidate)
            candidate_cache(s, candidate, record['ciphertext_sha256'])
            require(active_state(s, active) == original and active.record == record['active_resource'],
                    'simple_source_drift')
            require(inactive(s, runner, path) == inventory, 'simple_source_drift')
            s.recheck()
            record['candidate_identity'] = candidate.signature()
            save(s, record, 'built_unvalidated')
            print('PASS simple_built_unvalidated')
        except BaseException as error:
            reject(s, record, runner, error, candidate)
            raise
        finally:
            if candidate is not None:
                candidate.close()


def validate(s, runner, op):
    s.recheck()
    record = bound_state(s, op, {'built_unvalidated'})
    candidate = None
    try:
        mode = record.get('mode', 'SOURCE_ONLY')
        require(mode in {'SOURCE_ONLY', 'SOURCE_AND_CONFIG'}, 'simple_state_binding')
        changes = []
        if mode == 'SOURCE_AND_CONFIG':
            require(record.get('encrypted_roundtrip_verified') is True, 'simple_state_binding')
            changes = configuration_update.check_receipt(record.get('config_update'),
                s.data.get('configuration_updates', {}), record['active_identity'], record['package_sha256'])
        else:
            require(record.get('config_update') is None, 'simple_state_binding')
        paths = [change['key'] for change in changes]
        candidate = Tree(record['candidate'], s)
        require(candidate.record == record['candidate_resource']
                and candidate.signature() == record['candidate_identity'], 'simple_path_drift')
        candidate_cache(s, candidate, record['ciphertext_sha256'])
        with Tree(s.active, s) as active:
            original = active_state(s, active)
            require(original == record['active_identity'] and active.record == record['active_resource'],
                    'simple_source_drift')
            reviewed(s, record['package_sha256'], original)
            require(digest(trusted(record['package'])) == record['package_sha256'], 'simple_source_drift')
            require(inactive(s, runner, candidate.path) == record['references'], 'simple_source_drift')
            root = allocate(s, record)
            old = snapshot(s, runner, active.path, root, paths)
            new = snapshot(s, runner, candidate.path, root, paths)
            with contextlib.redirect_stdout(io.StringIO()):
                controller.compare_snapshots(old, new, changes)
            cleanup(s, record, runner, candidate)
            require(active_state(s, active) == original
                    and candidate.signature() == record['candidate_identity'], 'simple_source_drift')
            inactive(s, runner, candidate.path)
            s.recheck()
            record.update(compatibility={'active': old, 'candidate': new}, cleanup_complete=True,
                          persistent_cache_validated=True, environment_key_required_at_boot=False,
                          database_validation_scope='current_database_readonly_snapshot',
                          post_migration_runtime_validated=False)
            save(s, record, 'prepared_only')
            print('PASS simple_prepared_only')
    except BaseException as error:
        reject(s, record, runner, error, candidate)
        raise
    finally:
        if candidate is not None:
            candidate.close()


def recover(s, runner, op):
    s.recheck()
    record = bound_state(s, op, {'preparing', 'allocating', 'temporary_ready', 'building',
                                 'built_unvalidated', 'cleanup_failed', 'rejected'})
    with Tree(record['candidate'], s) as candidate:
        require(candidate.record == record['candidate_resource'], 'simple_path_drift')
        inactive(s, runner, candidate.path)
        from safety import confirm
        confirm('Remove only bound temporary resources; retain the rejected candidate.', 'RECOVER ' + op)
        cleanup(s, record, runner, candidate)
        save(s, record, 'recovered_rejected')
        print('PASS simple_recovered_rejected')


def source_producer(tree, references):
    def produce(sink):
        with tarfile.open(fileobj=sink, mode='w|', format=tarfile.PAX_FORMAT) as archive:
            entries = tree.inventory()
            for name, info, link in entries:
                member = tarfile.TarInfo('release/' + name)
                member.mode, member.uid, member.gid, member.mtime = (
                    stat.S_IMODE(info.st_mode), info.st_uid, info.st_gid, info.st_mtime)
                if link is not None:
                    member.type, member.linkname = tarfile.SYMTYPE, link
                    archive.addfile(member)
                elif stat.S_ISDIR(info.st_mode):
                    member.type = tarfile.DIRTYPE
                    archive.addfile(member)
                else:
                    member.size = info.st_size
                    with tree.file(name, expected=identity(info)) as stream:
                        archive.addfile(member, stream)
            for record in references['references']:
                path = trusted(record['path'])
                with open_regular(path) as stream:
                    info = os.fstat(stream.fileno())
                    require(identity(info) == {k: record[k] for k in identity(info)}, 'simple_path_drift')
                    content = stream.read(4 * 1024 * 1024 + 1)
                require(hashlib.sha256(content).hexdigest() == record['sha256']
                        and b'staging' not in content.lower(), 'simple_source_drift')
                member = tarfile.TarInfo('runtime' + str(path))
                member.mode, member.size = 0o600, len(content)
                archive.addfile(member, io.BytesIO(content))
    return produce


def backup(s, runner, args):
    s.recheck()
    require(args.kind in {'release', 'database'} and args.output is not None, 'simple_phase_arguments')
    output = Path(args.output)
    require(output.parent == BACKUP_DIR and re.fullmatch('[A-Za-z0-9][A-Za-z0-9._-]*[.]gpg', output.name)
            is not None, 'simple_path')
    require(not os.path.lexists(output), 'simple_collision')
    record = new_record(s, args.operation_id, 'backup')
    record.update(kind=args.kind, output=str(output))
    owned, published, partial = None, False, None
    journal_owned = False
    try:
        with contextlib.ExitStack() as stack:
            if args.kind == 'release':
                require(args.database_password_fd is None, 'simple_phase_arguments')
                source = stack.enter_context(Tree(s.active, s))
                original = active_state(s, source)
                refs = inactive(s, runner)
                producer = source_producer(source, refs)
                record.update(active_identity=original, active_resource=source.record,
                              references=refs, reference_inventory_complete=False, atomic_source_snapshot=False)
            else:
                profile = database_profile(s.data['database'], s.data['database_policy_reviewed'])
                record['database_profile'] = profile
            save(s, record, 'creating', first=True)
            journal_owned = True
            root = allocate(s, record)
            home = root / 'gnupg'
            home.mkdir(mode=0o700)
            record['temporary']['children']['gnupg'] = resources.resource(home)
            save(s, record, 'creating')
            password_fd, args.password_fd = args.password_fd, None
            password = resources.input_secret('Existing GPG backup password: ', password_fd)
            try:
                if args.kind == 'database':
                    fd, args.database_password_fd = args.database_password_fd, None
                    credential = resources.input_secret('Existing database credential: ', fd)
                    try:
                        producer, descriptors = backups.profile_database_producer(profile['connection'], credential.decode())
                        for descriptor in descriptors:
                            stack.callback(os.close, descriptor)
                    finally:
                        del credential
                partial = BACKUP_DIR / ('.simple-' + os.urandom(12).hex() + '.partial')
                record['partial'] = str(partial)
                def on_open(info):
                    nonlocal owned
                    owned = identity(info)
                    record['partial_resource'] = owned
                    save(s, record, 'streaming')
                verified = backups.verified_stream(producer, partial, password, home, args.kind, on_open=on_open)
            finally:
                del password
            cleanup(s, record, runner)
            s.recheck()
            if args.kind == 'release':
                require(active_state(s, source) == original and inactive(s, runner) == refs, 'simple_source_drift')
            else:
                require(database_profile(s.data['database'], s.data['database_policy_reviewed']) == profile,
                        'simple_database_policy')
            require(owned is not None and identity(partial.lstat()) == owned, 'simple_resource')
            os.link(partial, output, follow_symlinks=False)
            published = True
            partial.unlink()
            sync_directory(BACKUP_DIR)
            record.update(ciphertext_sha256=digest(output), content=verified, restore_rehearsed=False,
                          cleanup_complete=True)
            record.pop('partial', None)
            record.pop('partial_resource', None)
            save(s, record, 'verified')
            print('PASS simple_encrypted_backup_verified')
    except BaseException as error:
        if owned is not None and partial is not None and os.path.lexists(partial):
            require(identity(partial.lstat()) == owned and stat.S_ISREG(partial.lstat().st_mode), 'simple_resource')
            partial.unlink()
        if journal_owned:
            record['failed_guard'] = safe_error(error)
            try:
                cleanup(s, record, runner)
            except BaseException:
                record['cleanup_required'] = True
            save(s, record, 'orphan_published' if published else 'failed')
        raise


def parser():
    class FixedParser(argparse.ArgumentParser):
        def error(self, message):
            self.exit(2, 'FAIL simple_invalid_arguments\n')
    p = FixedParser(description=__doc__)
    p.add_argument('phase', choices=['prepare', 'validate', 'backup', 'recover'])
    p.add_argument('--settings', required=True)
    p.add_argument('--operation-id', required=True)
    for name in ('release-id', 'package', 'sha256', 'kind', 'output'):
        p.add_argument('--' + name)
    for name in ('key-fd', 'password-fd', 'database-password-fd'):
        p.add_argument('--' + name, type=int)
    p.add_argument('--mode', choices=['SOURCE_ONLY', 'SOURCE_AND_CONFIG'])
    p.add_argument('--config-update')
    return p


def main(argv=None):
    harden_process()
    args = parser().parse_args(argv)
    try:
        require(os.geteuid() == 0, 'simple_settings')
        operation_id(args.operation_id)
        fds = [value for value in (args.key_fd, args.password_fd, args.database_password_fd) if value is not None]
        require(all(fd >= 3 for fd in fds) and len(set(fds)) == len(fds), 'simple_phase_arguments')
        prepare_fields = (args.release_id, args.package, args.sha256)
        require((all(v is not None for v in prepare_fields) if args.phase == 'prepare'
                 else all(v is None for v in prepare_fields))
                and (args.phase == 'prepare' or args.key_fd is None)
                and (args.phase == 'prepare' or (args.mode is None and args.config_update is None))
                and (args.phase == 'backup' or (args.kind is None and args.output is None
                     and args.password_fd is None and args.database_password_fd is None)), 'simple_phase_arguments')
        s = load_settings(args.settings)
        runner = Runner(s.backend, protected_paths=(s.active, s.storage, RELEASES))
        with lock_file(s.data['coordination_lock'], existing=True):
            if args.phase == 'prepare':
                prepare(s, runner, args)
            elif args.phase == 'validate':
                validate(s, runner, args.operation_id)
            elif args.phase == 'recover':
                recover(s, runner, args.operation_id)
            else:
                backup(s, runner, args)
        return 0
    except (Exception, KeyboardInterrupt) as error:
        print('FAIL ' + safe_error(error), file=sys.stderr)
        return 1
    finally:
        for name in ('key_fd', 'password_fd', 'database_password_fd'):
            fd = getattr(args, name, None)
            if fd is not None and fd >= 3:
                with contextlib.suppress(OSError):
                    os.close(fd)


if __name__ == '__main__':
    sys.exit(main())
