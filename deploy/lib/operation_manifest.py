"""SEC05 operation authorities. No legacy Manifest or transition authority."""
from __future__ import annotations

from dataclasses import dataclass
import datetime as dt
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import pwd
import re
import stat

from manifest import COMMANDS, RELEASES, STORAGE
from production_adapters import OBSERVED, POOLS, WRAPPER
from safety import (canonical, confinement_backend, digest, open_regular, relative_file,
                    require, tmpfs, trusted, unique_object)

LIB = Path(__file__).resolve().parent
SCOPE = 'origin-wallet-production-only'
COMMON = {'schema', 'authority', 'status', 'scope', 'runtime_topology', 'operation_id',
          'issued_at', 'expires_at', 'state_dir', 'coordination_lock', 'tmpfs_root',
          'review', 'tool_sha256'}
PREPARATION = {'release_root', 'active_release', 'shared_storage', 'candidate', 'package',
               'package_sha256', 'active_identity', 'dependencies', 'php_binary',
               'runtime_user', 'review_user', 'environment_cipher', 'public_storage_link',
               'runtime_environment', 'required_config', 'http_routes', 'scheduler_commands',
               'private_config', 'confinement_backend', 'inactivity'}
SOURCE = {'kind', 'output', 'active_release', 'shared_storage', 'active_identity',
          'references', 'reference_inventory_complete'}
DATABASE = {'kind', 'output', 'connection', 'tls_sha256', 'target_identity'}
REVIEW_KEYS = {'schema', 'scope', 'operation_id', 'issued_at', 'expires_at', 'subject_sha256',
               'target_identity', 'source_reviewed', 'root_autoload_reviewed',
               'bootstrap_reviewed', 'database_readonly_authorized', 'inventory_complete',
               'no_uncontrolled_writers', 'coordination_reviewed', 'report'}
FLAGS = {'source_reviewed', 'root_autoload_reviewed', 'bootstrap_reviewed',
         'database_readonly_authorized', 'inventory_complete',
         'no_uncontrolled_writers', 'coordination_reviewed'}
REFERENCE_PREFIXES = ('/etc/nginx/', '/etc/php/', '/etc/supervisor/', '/etc/systemd/system/')
TOOL_FILES = {'python': Path('/usr/bin/python3'), 'gpg': Path('/usr/bin/gpg'),
              'gpgconf': Path('/usr/bin/gpgconf'), 'pg_dump': Path('/usr/bin/pg_dump'),
              'crontab': Path('/usr/bin/crontab')}
SOURCE_TOOLS = ('safety.py', 'controller.py', 'manifest.py', 'backups.py', 'runtime.py',
                'production_adapters.py', 'operation_manifest.py', 'operator_workflow.py',
                'mount_namespace.py')
PHP_TOOLS = ('encrypted_environment.php', 'build_config.php', 'validate_release.php')
STATE_ROOT = Path('/var/lib/origin-wallet-operator')
COORDINATION_ROOT = Path('/var/lib')
BACKUP_ROOT = Path('/var/backups')
NGINX_SITE = '/etc/nginx/sites-enabled/api.originwallet.asia'
NGINX_PREFIX = '/etc/nginx/'
SUPERVISOR_PROGRAM = '/etc/supervisor/conf.d/origin_wallet-worker.conf'


def keys(value, expected):
    require(type(value) is dict and set(value) == set(expected), 'sec05_schema_fields')


def sha(value):
    require(type(value) is str and re.fullmatch('[0-9a-f]{64}', value) is not None,
            'sec05_digest_required')
    return value


def encoded_hash(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def window(value):
    try:
        start = dt.datetime.fromisoformat(value['issued_at'])
        end = dt.datetime.fromisoformat(value['expires_at'])
        current = dt.datetime.now(dt.timezone.utc)
        valid = (start.tzinfo is not None and end.tzinfo is not None
                 and start <= current < end and dt.timedelta(0) < end - start <= dt.timedelta(hours=1))
    except (ValueError, TypeError, KeyError):
        valid = False
    require(valid, 'sec05_fresh_approval_required')


def private_document(path):
    path = trusted(path)
    with open_regular(path) as stream:
        info = os.fstat(stream.fileno())
        require(info.st_uid == 0 and info.st_nlink == 1 and stat.S_IMODE(info.st_mode) == 0o600,
                'sec05_private_document')
        raw = stream.read(1024 * 1024 + 1)
    require(len(raw) <= 1024 * 1024, 'sec05_document_limit')
    return json.loads(raw, object_pairs_hook=unique_object), raw


def artifact(record, private=False):
    keys(record, {'file', 'sha256'})
    path = trusted(record['file'])
    if private:
        private_document(path)
    require(digest(path) == sha(record['sha256']), 'sec05_evidence_drift')
    return path


def references(records):
    require(type(records) is list and len(records) <= 128, 'sec05_reference_inventory')
    paths = set()
    for record in records:
        keys(record, {'path', 'sha256'})
        path = trusted(record['path'])
        require((str(path).startswith(REFERENCE_PREFIXES) or str(path) == WRAPPER)
                and 'staging' not in str(path).lower() and path not in paths,
                'sec05_reference_scope')
        info = path.stat()
        require(info.st_nlink == 1 and info.st_size <= 4 * 1024 * 1024, 'sec05_reference_file')
        require(digest(path) == sha(record['sha256']), 'sec05_reference_drift')
        paths.add(path)
    return paths


def connection_profile(value):
    required = {'host', 'hostaddr', 'port', 'dbname', 'user', 'sslmode', 'sslrootcert'}
    require(type(value) is dict and required <= set(value)
            and set(value) <= required | {'sslcert', 'sslkey'}, 'sec05_database_profile')
    require(all(type(item) is str and item and not any(ord(c) < 32 for c in item)
                and '\x7f' not in item for item in value.values()), 'sec05_database_profile')
    require(value['sslmode'] == 'verify-full'
            and value['port'].isdigit() and 0 < int(value['port']) < 65536
            and re.fullmatch(r'[A-Za-z0-9_.-]+', value['host']) is not None
            and all(re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]*', value[k]) is not None
                    and 'staging' not in value[k].lower() for k in ('dbname', 'user')),
            'sec05_database_target')
    try:
        ipaddress.ip_address(value['hostaddr'])
    except ValueError:
        require(False, 'sec05_database_target')
    for key in ('sslrootcert', 'sslcert', 'sslkey'):
        if key in value:
            trusted(value[key])
    return encoded_hash(value)


def database_subject(value):
    connection_profile(value['connection'])
    names = set(value['connection']) & {'sslrootcert', 'sslcert', 'sslkey'}
    keys(value['tls_sha256'], names)
    for name in names:
        require(digest(trusted(value['connection'][name])) == sha(value['tls_sha256'][name]),
                'sec05_database_tls_drift')
    return encoded_hash({'connection': value['connection'], 'tls_sha256': value['tls_sha256']})


@dataclass(frozen=True, repr=False)
class OperationPlan:
    path: Path
    fingerprint: str
    raw: bytes
    review_raw: bytes

    @property
    def data(self):
        # Return a copy: mutable dicts never form stored authority.
        return json.loads(self.raw)

    @property
    def review(self):
        return json.loads(self.review_raw)

    @property
    def state(self):
        return Path(self.data['state_dir'])

    @property
    def operation_id(self):
        return self.data['operation_id']

    @property
    def journal(self):
        return self.state / (self.operation_id + '.json')

    @property
    def lock(self):
        return Path(self.data['coordination_lock'])

    @property
    def ram(self):
        return Path(self.data['tmpfs_root'])

    def recheck(self, *, recovery=False):
        require(digest(trusted(self.path)) == self.fingerprint, 'sec05_manifest_drift')
        private_document(self.path)
        require(digest(artifact(self.data['review'], private=True))
                == hashlib.sha256(self.review_raw).hexdigest(), 'sec05_review_drift')
        artifact(self.review['report'], private=True)
        if not recovery:
            window(self.data)
            window(self.review)


@dataclass(frozen=True, repr=False)
class PreparationPlan(OperationPlan):
    @property
    def active(self):
        return Path(self.data['active_release'])

    @property
    def root(self):
        return Path(self.data['release_root'])

    @property
    def storage(self):
        return Path(self.data['shared_storage'])

    @property
    def candidate(self):
        return Path(self.data['candidate'])

    @property
    def package(self):
        return Path(self.data['package'])

    @property
    def php(self):
        return Path(self.data['php_binary'])

    @property
    def uid(self):
        return pwd.getpwnam(self.data['runtime_user']).pw_uid

    @property
    def gid(self):
        return pwd.getpwnam(self.data['runtime_user']).pw_gid

    @property
    def review_uid(self):
        return pwd.getpwnam(self.data['review_user']).pw_uid

    @property
    def backend(self):
        return self.data['confinement_backend']


@dataclass(frozen=True, repr=False)
class BackupPlan(OperationPlan):
    @property
    def output(self):
        return Path(self.data['output'])

    @property
    def active(self):
        return Path(self.data['active_release'])

    @property
    def storage(self):
        return Path(self.data['shared_storage'])

    @property
    def uid(self):
        return pwd.getpwnam('www-data').pw_uid

    @property
    def gid(self):
        return pwd.getpwnam('www-data').pw_gid

    @property
    def references(self):
        return self.data['references']


def tools(m, preparation):
    names = {'python', *SOURCE_TOOLS}
    if preparation:
        names |= {'php', 'crontab', *PHP_TOOLS}
    else:
        names |= {'gpg', 'gpgconf'}
        if m['kind'] == 'database':
            names.add('pg_dump')
    keys(m['tool_sha256'], names)
    for name in names:
        path = (Path(m['php_binary']) if name == 'php' else
                TOOL_FILES[name] if name in TOOL_FILES else LIB / name)
        if name in TOOL_FILES or name == 'php':
            # Inspect existing OS tool links only; never resolve an application,
            # package, state or candidate alias into a trusted source path.
            require(str(path).startswith('/usr/'), 'sec05_tool_path')
            current = path
            visited = set()
            while current.is_symlink():
                require(current not in visited and len(visited) < 16, 'sec05_tool_path')
                visited.add(current)
                trusted(current.parent, directory=True)
                require(current.lstat().st_uid == 0, 'sec05_tool_path')
                target = Path(os.readlink(current))
                current = target if target.is_absolute() else current.parent / target
                current = Path(os.path.normpath(current))
                require(str(current).startswith('/usr/'), 'sec05_tool_path')
            path = trusted(current)
            require(path.stat().st_nlink == 1 and path.stat().st_mode & 0o111, 'sec05_tool_path')
        require(digest(trusted(path)) == sha(m['tool_sha256'][name]), 'sec05_tool_drift')


def load(path, phase, *, recovery=False):
    require(phase in {'prepare', 'validate', 'backup', 'recover'}, 'sec05_operation_required')
    m, raw = private_document(path)
    require(type(m) is dict, 'sec05_schema_fields')
    for name in ('revise_environment', 'revision', 'revision_fd', 'editor', 'approved_config_changes'):
        require(name not in m, 'sec05_configuration_revision_unsupported')
    if 'dependencies' in m:
        require(m['dependencies'] == 'packaged', 'sec05_dependency_build_unsupported')
    prep = phase != 'backup'
    require(m.get('schema') == ('sec05.preparation.v1' if prep else 'sec05.backup.v1')
            and m.get('authority') == ('preparation_only' if prep else 'backup_only'),
            'sec05_authority_mismatch')
    extra = PREPARATION if prep else SOURCE if m.get('kind') == 'release' else DATABASE
    keys(m, COMMON | extra)
    require(m['status'] == 'OPERATOR_APPROVED' and m['scope'] == SCOPE
            and m['runtime_topology'] == OBSERVED, 'sec05_approval_required')
    require(type(m['operation_id']) is str
            and re.fullmatch(r'[a-z0-9][a-z0-9_-]{2,79}', m['operation_id']) is not None,
            'sec05_operation_id')
    if not recovery:
        window(m)
    state = trusted(m['state_dir'], directory=True)
    require(state == STATE_ROOT / ('preparation' if prep else 'backups')
            and stat.S_IMODE(state.stat().st_mode) == 0o700,
            'sec05_state_directory')
    lock = trusted(m['coordination_lock'])
    require(COORDINATION_ROOT in lock.parents and lock.stat().st_nlink == 1
            and stat.S_IMODE(lock.stat().st_mode) == 0o600, 'sec05_coordination_lock')
    trusted(m['tmpfs_root'], directory=True)
    tmpfs(m['tmpfs_root'])
    review_path = artifact(m['review'], private=True)
    review, review_raw = private_document(review_path)
    keys(review, REVIEW_KEYS)
    require(review['schema'] == 'sec05.review.v1' and review['scope'] == SCOPE
            and review['operation_id'] == m['operation_id'], 'sec05_review_binding')
    require(all(type(review[k]) is bool for k in FLAGS)
            and review['no_uncontrolled_writers'] and review['coordination_reviewed'],
            'sec05_source_review_required')
    artifact(review['report'], private=True)
    if not recovery:
        window(review)
    tools(m, prep)
    if prep:
        require(m['release_root'] == str(RELEASES) and m['shared_storage'] == str(STORAGE),
                'sec05_locked_paths')
        trusted(m['release_root'], directory=True)
        active = trusted(m['active_release'], directory=True)
        candidate = canonical(m['candidate'], exists=False)
        require(active.parent == RELEASES and candidate.parent == RELEASES and candidate != active
                and re.fullmatch(r'[a-z0-9][a-z0-9._-]{2,95}', candidate.name) is not None,
                'sec05_candidate_path')
        canonical(m['shared_storage'])
        require(Path(m['shared_storage']).is_dir(), 'sec05_storage_required')
        trusted(m['package'])
        require(digest(m['package']) == sha(m['package_sha256']), 'sec05_package_drift')
        sha(m['active_identity'])
        require(m['runtime_user'] == 'www-data' and pwd.getpwnam(m['runtime_user']).pw_uid > 0
                and pwd.getpwnam(m['runtime_user']).pw_gid > 0
                and pwd.getpwnam(m['review_user']).pw_uid not in {0, pwd.getpwnam('www-data').pw_uid},
                'sec05_runtime_identity')
        require(m['php_binary'] in {'/usr/bin/php8.2', '/usr/bin/php8.3'}
                and m['environment_cipher'] in {'AES-256-CBC', 'AES-256-GCM'}
                and type(m['public_storage_link']) is bool, 'sec05_preparation_policy')
        require(type(m['runtime_environment']) is dict
                and set(m['runtime_environment']) <= {'TRUSTED_PROXIES'}
                and all(type(v) is str and not any(ord(c) < 32 for c in v)
                        for v in m['runtime_environment'].values()), 'sec05_runtime_environment')
        require(m['scheduler_commands'] == COMMANDS and type(m['required_config']) is list
                and bool(m['required_config']) and all(type(v) is str and re.fullmatch(r'[a-zA-Z0-9_.]+', v)
                                                     for v in m['required_config']), 'sec05_validation_contract')
        require(type(m['http_routes']) is list and bool(m['http_routes']), 'sec05_validation_contract')
        for route in m['http_routes']:
            keys(route, {'method', 'uri'})
            require(route['method'] in {'GET', 'HEAD'} and type(route['uri']) is str
                    and route['uri'].startswith('/') and not any(ord(c) < 32 for c in route['uri']),
                    'sec05_validation_contract')
        require(type(m['private_config']) is list, 'sec05_private_configuration')
        seen = set()
        for record in m['private_config']:
            keys(record, {'path', 'active_sha256', 'package_sha256'})
            name = relative_file(record['path'])
            require(name.parts[0] == 'config' and name.suffix == '.php' and name not in seen,
                    'sec05_private_configuration')
            seen.add(name)
            sha(record['active_sha256'])
            sha(record['package_sha256'])
        confinement_backend(m['confinement_backend'])
        keys(m['inactivity'], {'root_crontab_sha256', 'references', 'aliases'})
        sha(m['inactivity']['root_crontab_sha256'])
        paths = references(m['inactivity']['references'])
        require(Path(WRAPPER) in paths and all(Path(p) in paths for p in POOLS)
                and Path(SUPERVISOR_PROGRAM) in paths
                and any(str(p).startswith(NGINX_PREFIX) for p in paths)
                and review['inventory_complete'], 'sec05_inactivity_inventory')
        require(type(m['inactivity']['aliases']) is list, 'sec05_inactivity_inventory')
        for alias in m['inactivity']['aliases']:
            keys(alias, {'path', 'target'})
            require(alias['path'] == NGINX_SITE
                    and Path(alias['target']) in paths, 'sec05_alias_inventory')
        require(len(m['inactivity']['aliases']) == 1, 'sec05_alias_inventory')
        subject = encoded_hash({'active_identity': m['active_identity'], 'package_sha256': m['package_sha256']})
        require(review['source_reviewed'] and review['root_autoload_reviewed'], 'sec05_source_review_required')
        plan_type = PreparationPlan
    else:
        require(m['kind'] in {'release', 'database'}, 'sec05_backup_kind')
        output = canonical(m['output'], exists=False)
        trusted(output.parent, directory=True)
        require(output.suffix == '.gpg' and BACKUP_ROOT in output.parents
                and stat.S_IMODE(output.parent.stat().st_mode) == 0o700,
                'sec05_backup_destination')
        if m['kind'] == 'release':
            active = trusted(m['active_release'], directory=True)
            require(active.parent == RELEASES and m['shared_storage'] == str(STORAGE), 'sec05_locked_paths')
            canonical(m['shared_storage'])
            references(m['references'])
            require(type(m['reference_inventory_complete']) is bool and review['source_reviewed'],
                    'sec05_source_review_required')
            subject = sha(m['active_identity'])
        else:
            subject = database_subject(m)
            require(sha(m['target_identity']) == review['target_identity']
                    and review['database_readonly_authorized'], 'sec05_database_target')
        plan_type = BackupPlan
    require(sha(review['subject_sha256']) == subject, 'sec05_review_subject_mismatch')
    return plan_type(Path(path), hashlib.sha256(raw).hexdigest(), raw, review_raw)
