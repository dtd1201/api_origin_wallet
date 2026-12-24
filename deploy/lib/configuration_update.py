"""Bound SEC06 private update input. Receipts contain names/digests, never values."""
from __future__ import annotations

import hashlib
import re

from safety import require

ERROR = 'simple_configuration_update'
HASH = re.compile(r'[0-9a-f]{64}')
PATH = re.compile(r'[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)+')
IMMUTABLE = ('app.', 'database.', 'services.', 'queue.', 'cache.', 'filesystems.',
             'logging.', 'mail.', 'session.', 'trustedproxy.')


def exact(value, fields):
    require(type(value) is dict and set(value) == set(fields), ERROR)


def configuration_paths(paths):
    require(type(paths) is list and 0 < len(paths) <= 32
            and all(type(p) is str and PATH.fullmatch(p) for p in paths)
            and len(set(paths)) == len(paths), ERROR)
    require(not any(a.startswith(b + '.') for a in paths for b in paths if a != b), ERROR)
    return sorted(paths)


def policy(value):
    require(type(value) is dict and len(value) <= 32, ERROR)
    for name, path in value.items():
        require(type(name) is str and re.fullmatch('[A-Z_][A-Z0-9_]*', name)
                and type(path) is str, ERROR)
        # This phase cannot change application keys/cipher, connection settings,
        # infrastructure paths or credentials. New opt-ins require a settings review.
        require(not name.startswith(('APP_', 'DB_', 'DATABASE_', 'CACHE_', 'QUEUE_', 'LOG_',
                                     'MAIL_', 'AWS_', 'REDIS_', 'SESSION_', 'TRUSTED_', 'LARAVEL_'))
                and not re.search(r'(?:^|_)(?:KEY|SECRET|PASSWORD|TOKEN|CREDENTIALS?|CIPHER)(?:_|$)', name), ERROR)
        require(not path.startswith(IMMUTABLE), ERROR)
    if value:
        configuration_paths(list(value.values()))
    return value


def rule(value):
    exact(value, {'key', 'from_present', 'from_sha256', 'to_present', 'to_sha256', 'approval'})
    configuration_paths([value['key']])
    require(not value['key'].startswith(IMMUTABLE), ERROR)
    for prefix in ('from', 'to'):
        present, digest = value[prefix + '_present'], value[prefix + '_sha256']
        require(type(present) is bool and ((type(digest) is str and HASH.fullmatch(digest))
                                         if present else digest is None), ERROR)
    require(type(value['approval']) is str
            and re.fullmatch('[A-Za-z0-9][A-Za-z0-9._:-]{0,99}', value['approval']), ERROR)
    require((value['from_present'], value['from_sha256'])
            != (value['to_present'], value['to_sha256']), ERROR)
    return value


def read_contract(data, raw, allowed, active_identity, package_sha256):
    exact(data, {'schema', 'active_identity', 'package_sha256', 'updates', 'reviewed_changes'})
    require(data['schema'] == 'sec06.config-update.v1'
            and data['active_identity'] == active_identity
            and data['package_sha256'] == package_sha256, ERROR)
    allowed = policy(allowed)
    updates = data['updates']
    require(type(updates) is dict and updates and set(updates) <= set(allowed), ERROR)
    require(all(type(v) is str and len(v.encode()) <= 65536
                and not any(ord(c) < 32 or ord(c) == 127 for c in v) for v in updates.values()), ERROR)
    changes = data['reviewed_changes']
    require(type(changes) is list and len(changes) == len(updates), ERROR)
    for change in changes:
        rule(change)
    paths = configuration_paths([c['key'] for c in changes])
    require(set(paths) == {allowed[k] for k in updates}
            and all(c['to_present'] is True for c in changes), ERROR)
    receipt = {'schema': data['schema'], 'sha256': hashlib.sha256(raw).hexdigest(),
               'active_identity': active_identity, 'package_sha256': package_sha256,
               'dotenv_keys': sorted(updates), 'reviewed_changes': changes}
    return receipt


def check_receipt(receipt, allowed, active_identity, package_sha256):
    exact(receipt, {'schema', 'sha256', 'active_identity', 'package_sha256',
                    'dotenv_keys', 'reviewed_changes'})
    require(type(receipt['sha256']) is str and HASH.fullmatch(receipt['sha256']), ERROR)
    # Revalidate the persisted nonsecret receipt without retaining the private input.
    data = {k: receipt[k] for k in ('schema', 'active_identity', 'package_sha256', 'reviewed_changes')}
    names = receipt['dotenv_keys']
    require(type(names) is list and names and all(type(n) is str for n in names)
            and len(names) == len(set(names)), ERROR)
    data['updates'] = {k: '' for k in names}
    read_contract(data, b'', allowed, active_identity, package_sha256)
    return receipt['reviewed_changes']
