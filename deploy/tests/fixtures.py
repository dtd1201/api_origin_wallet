"""Synthetic files only. These fixtures never inspect .env or bootstrap a real app."""
from __future__ import annotations

import argparse
import io
import json
import os
from pathlib import Path
import tarfile
from types import SimpleNamespace


def package(path, entries=None):
    entries = entries or {
        'artisan': b'<?php // synthetic fixture\n',
        'composer.lock': b'{"packages": []}',
        'composer.json': b'{"require": {}}',
        'vendor/composer/installed.json': b'{"packages": []}',
        'bootstrap/app.php': b'<?php // no runtime\n',
        'public/index.php': b'<?php // no runtime\n',
    }
    with tarfile.open(path, 'w') as archive:
        for name, data in entries.items():
            if isinstance(data, tarfile.TarInfo):
                archive.addfile(data)
            else:
                info = tarfile.TarInfo(name)
                info.size = len(data)
                info.mode = 0o644
                archive.addfile(info, io.BytesIO(data))
    os.chmod(path, 0o600)


def snapshot():
    return {'config': {'app': 'synthetic-app', 'mail': 'synthetic-mail'},
            'protected': {'app.key': 'synthetic-identity'}, 'proxy': 'synthetic-proxy',
            'schedule': {'synthetic': {'mutex': 'synthetic-lock', 'condition': True}},
            'routing': 'synthetic-routing', 'schema': 'synthetic-schema',
            'laravel': '12.synthetic', 'php': '8.3', 'queue_database': True, 'persistent_cache': True}


def preparation(root, ram_root, backend):
    from safety import digest, trusted
    # Package and recovery journal checks include every ancestor. A private leaf
    # beneath sticky /tmp is still unsuitable; never mock this production gate.
    trusted(root, directory=True)
    releases = root / 'releases'
    active = releases / 'active-fixture'
    shared = root / 'shared'
    state = root / 'state'
    for directory in [active / 'bootstrap/cache', active / 'public', shared / 'app/public', state]:
        directory.mkdir(mode=0o700, parents=True)
    (active / 'sentinel').write_bytes(b'ACTIVE MUST NOT CHANGE')
    (active / '.env.encrypted').write_bytes(b'SYNTHETIC CIPHERTEXT ONLY')
    os.chmod(active / '.env.encrypted', 0o600)
    (active / 'storage').symlink_to(shared, target_is_directory=True)
    archive = root / 'candidate.tar'
    package(archive)
    m = SimpleNamespace(
        root=releases, active=active, storage=shared, state=state,
        uid=os.geteuid(), gid=os.getegid(), fingerprint='synthetic-manifest', php=Path('/usr/bin/php'), references=[],
        data={'private_config': [], 'public_storage_link': True, 'tmpfs_root': str(ram_root),
              'confinement_backend': backend,
              'environment_cipher': 'AES-256-CBC', 'runtime_environment': {},
              'approved_config_changes': []},
        candidate=lambda name: releases / name,
    )
    args = argparse.Namespace(release_id='candidate-fixture', package=str(archive), sha256=digest(archive),
                              dependencies='packaged', key_fd=None, revise_environment=None, editor=None)
    return m, args


class PreparationRunner:
    def __init__(self, backend, fail_build=False):
        self.backend = backend
        self.fail_build, self.calls = fail_build, []

    def run(self, argv, **kwargs):
        from safety import Refusal
        self.calls.append(([str(v) for v in argv], kwargs))
        if Path(argv[1]).name == 'encrypted_environment.php':
            Path(argv[5]).write_bytes(b'APP_ENV=production\nSYNTHETIC_ONLY=true\n')
            os.chmod(argv[5], 0o600)
        if Path(argv[1]).name == 'build_config.php':
            if self.fail_build:
                raise Refusal('synthetic_injected_build_failure')
            path = Path(argv[2]) / 'bootstrap/cache/config.php'
            path.write_bytes(b'<?php return []; // synthetic\n')
            os.chmod(path, 0o600)
        return b''


def operator_fixture(root, ram_root, backend, *, kind='preparation'):
    """SEC05 synthetic authority only; never a real host/DB/application review."""
    import datetime as dt
    import pwd
    import operation_manifest as authority
    from safety import digest, tree_identity, write_json
    releases, shared = root / 'releases', root / 'shared'
    active = releases / 'active-fixture'
    states = root / 'states'
    refs = root / 'references'
    destination = root / 'backups'
    for directory in (active / 'bootstrap/cache', active / 'vendor', active / 'public',
                      shared / 'app/public', states / 'preparation', states / 'backups', refs, destination):
        directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    uid, gid = pwd.getpwnam('www-data').pw_uid, pwd.getpwnam('www-data').pw_gid
    for name, data in {'artisan': b'<?php // synthetic\n', 'vendor/autoload.php': b'<?php // inert\n',
                       '.env.encrypted': b'SYNTHETIC ENCRYPTED ENVIRONMENT',
                       'bootstrap/cache/config.php': b'<?php return []; // synthetic cache\n',
                       'bootstrap/cache/services.php': b'<?php return [];\n',
                       'bootstrap/cache/packages.php': b'<?php return [];\n'}.items():
        (active / name).write_bytes(data)
        (active / name).chmod(0o600)
    os.chown(active / 'bootstrap/cache/config.php', uid, gid)
    (active / 'storage').symlink_to(shared, target_is_directory=True)
    source = root / 'source.tar'
    package(source, {'artisan': b'<?php // synthetic\n', 'composer.lock': b'{"packages": []}',
                     'composer.json': b'{"require": {}}',
                     'vendor/composer/installed.json': b'{"packages": [], "dev": false, "dev-package-names": []}',
                     'vendor/autoload.php': b'<?php // inert\n',
                     'vendor/composer/platform_check.php': b'<?php // inert\n',
                     'bootstrap/app.php': b'<?php // inert\n', 'public/index.php': b'<?php // inert\n'})
    reference_paths = [refs / name for name in ('wrapper', 'pool-one', 'pool-two', 'worker', 'site')]
    for path in reference_paths:
        path.write_text(str(active) + '\n')
        path.chmod(0o600)
    alias = refs / 'site-enabled'
    alias.symlink_to(reference_paths[-1])
    lock = root / 'coordination.lock'
    lock.touch(mode=0o600)
    report = root / 'review-report.json'
    write_json(report, {'synthetic_only': True, 'not_host_or_financial_evidence': True})
    current = dt.datetime.now(dt.timezone.utc)
    stamps = {'issued_at': (current - dt.timedelta(seconds=30)).isoformat(),
              'expires_at': (current + dt.timedelta(minutes=30)).isoformat()}
    cron = b'* * * * * /synthetic/production-wrapper\n'
    m = {'schema': 'sec05.preparation.v1' if kind == 'preparation' else 'sec05.backup.v1',
         'authority': 'preparation_only' if kind == 'preparation' else 'backup_only',
         'status': 'OPERATOR_APPROVED', 'scope': authority.SCOPE,
         'runtime_topology': authority.OBSERVED, 'operation_id': 'synthetic-operation', **stamps,
         'state_dir': str(states / ('preparation' if kind == 'preparation' else 'backups')),
         'coordination_lock': str(lock), 'tmpfs_root': str(ram_root),
         'tool_sha256': {}, 'review': {}}
    profile = {'host': 'production.synthetic.invalid', 'hostaddr': '192.0.2.10', 'port': '5432',
               'dbname': 'synthetic_production', 'user': 'synthetic_backup', 'sslmode': 'verify-full',
               'sslrootcert': str(report)}
    if kind == 'preparation':
        m.update(release_root=str(releases), active_release=str(active), shared_storage=str(shared),
                 candidate=str(releases / 'candidate-fixture'), package=str(source), package_sha256=digest(source),
                 active_identity=tree_identity(active), dependencies='packaged', php_binary='/usr/bin/php8.3',
                 runtime_user='www-data', review_user=pwd.getpwuid(65534).pw_name,
                 environment_cipher='AES-256-CBC', public_storage_link=True, runtime_environment={},
                 required_config=['app.key'], http_routes=[{'method': 'GET', 'uri': '/synthetic'}],
                 scheduler_commands=authority.COMMANDS, private_config=[], confinement_backend=backend,
                 inactivity={'root_crontab_sha256': __import__('hashlib').sha256(cron).hexdigest(),
                             'references': [{'path': str(p), 'sha256': digest(p)} for p in reference_paths],
                             'aliases': [{'path': str(alias), 'target': str(reference_paths[-1])}]})
        subject = authority.encoded_hash({'active_identity': m['active_identity'], 'package_sha256': m['package_sha256']})
    elif kind == 'release':
        m.update(kind='release', output=str(destination / 'source.tar.gpg'), active_release=str(active),
                 shared_storage=str(shared), active_identity=tree_identity(active), reference_inventory_complete=False,
                 references=[{'path': str(p), 'sha256': digest(p)} for p in reference_paths])
        subject = m['active_identity']
    else:
        m.update(kind='database', output=str(destination / 'database.tar.gpg'), connection=profile,
                 tls_sha256={'sslrootcert': digest(report)},
                 target_identity='a' * 64)
        subject = authority.encoded_hash({'connection': profile, 'tls_sha256': m['tls_sha256']})
    review = {'schema': 'sec05.review.v1', 'scope': authority.SCOPE,
              'operation_id': m['operation_id'], **stamps, 'subject_sha256': subject,
              'target_identity': 'a' * 64, **{name: True for name in authority.FLAGS},
              'report': {'file': str(report), 'sha256': digest(report)}}
    review_path = root / 'review.json'
    write_json(review_path, review)
    m['review'] = {'file': str(review_path), 'sha256': digest(review_path)}
    manifest_path = root / 'manifest.json'
    write_json(manifest_path, m)
    patches = {'RELEASES': releases, 'STORAGE': shared, 'STATE_ROOT': states,
               'COORDINATION_ROOT': root, 'BACKUP_ROOT': destination,
               'REFERENCE_PREFIXES': (str(refs) + '/',), 'WRAPPER': str(reference_paths[0]),
               'POOLS': {str(p): '/synthetic/socket' for p in reference_paths[1:3]},
               'NGINX_SITE': str(alias), 'NGINX_PREFIX': str(refs) + '/',
               'SUPERVISOR_PROGRAM': str(reference_paths[3])}
    return manifest_path, m, patches, cron
