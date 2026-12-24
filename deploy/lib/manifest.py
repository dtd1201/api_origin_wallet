"""Fail-closed operator evidence schema; repository examples are never authority."""
from __future__ import annotations

import datetime as dt
import os
from pathlib import Path
import pwd
import re

from safety import (canonical, confinement_backend, digest, read_json, relative_file, require,
                    trusted, approval_token)

COMMANDS = sorted([
    'bank-rates:sync', 'nium:reconcile-transfers', 'nium:reconcile-customers',
    'nium:process-dynamic-payouts', 'kyc:dispatch-notifications',
    'nium:discover-virtual-accounts --scheduled --apply', 'nium:sync-wallet-data',
])
RELEASES = Path('/var/www/origin_wallet_releases')
STORAGE = Path('/var/www/origin_wallet/storage')
KINDS = {'nginx', 'fpm', 'supervisor', 'scheduler', 'writer'}


def sha(value):
    require(isinstance(value, str) and re.fullmatch('[0-9a-f]{64}', value) is not None,
            'sha256_required')
    return value


def fresh_record(record, max_seconds=3600):
    now = dt.datetime.now(dt.timezone.utc)
    issued = dt.datetime.fromisoformat(record['issued_at'])
    expires = dt.datetime.fromisoformat(record['expires_at'])
    require(issued.tzinfo is not None and expires.tzinfo is not None
            and issued <= now < expires and (expires-issued).total_seconds() <= max_seconds,
            'fresh_evidence_required')


class Manifest:
    def __init__(self, path):
        self.path = trusted(path)
        self.data = read_json(path, root_control=True)
        m = self.data
        require(m['schema'] == 1 and m['status'] == 'OPERATOR_VERIFIED', 'verified_manifest_required')
        require(m['scope'] == 'origin-wallet-production-only', 'production_scope_required')
        self.backend = confinement_backend(m.get('confinement_backend'))
        from production_adapters import topology, transition_guard
        topology(m.get('runtime_topology'))
        transition_guard(self)
        require(m['release_root'] == str(RELEASES) and m['shared_storage'] == str(STORAGE),
                'locked_architecture')
        self.root = trusted(RELEASES, directory=True)
        self.active = trusted(m['active_release'], directory=True)
        require(self.active.parent == self.root and self.active.is_dir(), 'active_release_path')
        self.storage = canonical(STORAGE)
        require(self.storage.is_dir(), 'shared_storage_required')
        self.uid = pwd.getpwnam('www-data').pw_uid
        self.gid = pwd.getpwnam('www-data').pw_gid
        self.build_uid = pwd.getpwnam(m['build_user']).pw_uid
        require(self.build_uid not in {0, self.uid}, 'separate_dependency_builder_required')
        self.php = trusted(m['php_binary'])
        require(re.fullmatch(r'/usr/bin/php8\.[23]', str(self.php)) is not None, 'php_binary')
        self.state = trusted(m['state_dir'], directory=True)
        require(str(self.state).startswith('/var/lib/') and self.state.stat().st_mode & 0o077 == 0,
                'private_state_directory')
        trusted(m['tmpfs_root'], directory=True)
        require(m['scheduler_commands'] == COMMANDS, 'approved_scheduler_inventory')
        require(m['runtime_environment'].keys() <= {'TRUSTED_PROXIES'}, 'runtime_environment_allowlist')
        require(m['environment_cipher'] in {'AES-256-CBC', 'AES-256-GCM'}, 'approved_environment_cipher')
        require(all(isinstance(v, str) and '\n' not in v for v in m['runtime_environment'].values()),
                'runtime_environment_values')
        for kind in ('fpm', 'supervisor'):
            service = m['services'][kind]
            require(service['dedicated_production'] is True, 'shared_service_rejected')
            unit(service['unit'])
        require(m['services']['fpm']['unit'] != m['services']['supervisor']['unit'], 'distinct_services')
        unit(m['services']['nginx']['unit'])
        for service in m['additional_writer_units']:
            require(service['dedicated_production'] is True, 'shared_writer_service_rejected')
            unit(service['unit'])
        all_units = [m['services'][k]['unit'] for k in ('fpm', 'supervisor', 'nginx')]
        all_units += [v['unit'] for v in m['additional_writer_units']]
        require(len(set(all_units)) == len(all_units), 'distinct_runtime_units')
        require(bool(re.fullmatch(r'[A-Za-z0-9_-]+:\*', m['services']['worker_group'])), 'worker_group')
        self.references = m['references']
        require(bool(self.references) and {r['kind'] for r in self.references} >= {'nginx', 'supervisor', 'scheduler'},
                'runtime_references_required')
        paths = set()
        for ref in self.references:
            p = trusted(ref['path'])
            allowed = {'nginx': '/etc/nginx/', 'fpm': '/etc/php/',
                       'supervisor': '/etc/supervisor/', 'scheduler': '/etc/cron.d/',
                       'writer': '/etc/systemd/system/'}
            require(ref['kind'] in KINDS and str(p).startswith(allowed[ref['kind']]), 'reference_scope')
            require(p not in paths and 'staging' not in str(p).lower(), 'duplicate_or_staging_reference')
            paths.add(p)
            sha(ref['sha256'])
            require(isinstance(ref['release_occurrences'], int) and ref['release_occurrences'] > 0,
                    'reference_occurrences')
        require(m['scheduler']['cron_file'] in [r['path'] for r in self.references if r['kind'] == 'scheduler'],
                'scheduler_reference')
        canonical(m['scheduler']['lock_file'])
        for private in m['private_config']:
            p = relative_file(private['path'])
            require(p.parts[0] == 'config' and p.suffix == '.php', 'private_config_scope')
            sha(private['active_sha256'])
            sha(private['package_sha256'])
        require(len({v['path'] for v in m['private_config']}) == len(m['private_config']), 'duplicate_private_config')
        for change in m['approved_config_changes']:
            require(re.fullmatch(r'[a-z][a-z0-9_]*', change['key']) is not None, 'configuration_key')
            sha(change['from_sha256'])
            sha(change['to_sha256'])
            approval_token(change['approval'])
        require(len({v['key'] for v in m['approved_config_changes']}) == len(m['approved_config_changes']),
                'duplicate_configuration_approval')
        require(bool(m['required_config']) and bool(m['http_routes']), 'validation_contract_required')
        for route in m['http_routes']:
            require(route['method'] in {'GET', 'HEAD'} and route['uri'].startswith('/'), 'readonly_route')
        require(m['health']['url'].startswith('https://') and m['health']['status'] == 200,
                'https_health_required')
        require(m['protected_path_markers'] and all(isinstance(v, str) and v.startswith('/')
                for v in m['protected_path_markers']), 'staging_inventory_required')
        require(m['evidence']['all_writers_and_launchers_inventoried'] is True
                and m['evidence']['no_uncontrolled_remote_writers'] is True
                and m['evidence']['staging_isolation_verified'] is True,
                'writer_inventory_required')
        require(m['evidence']['effective_proxy_environment_verified'] is True,
                'effective_proxy_environment_evidence_required')
        require(digest(trusted(m['evidence']['file'])) == sha(m['evidence']['sha256']), 'inventory_evidence')
        self.fingerprint = digest(self.path)

    def candidate(self, name):
        require(re.fullmatch(r'[a-z0-9][a-z0-9._-]{2,95}', name) is not None, 'release_id')
        p = self.root / name
        require(p != self.active, 'active_candidate_rejected')
        return p

    def fresh(self):
        fresh_record(self.data['evidence'], 86400)


def unit(value):
    require(isinstance(value, str) and re.fullmatch(r'[A-Za-z0-9_.@-]+\.service', value) is not None
            and not value.startswith('-'), 'service_unit')
    return value


def approval(path, manifest, state, operation):
    record = read_json(path, root_control=True)
    fresh_record(record)
    require(record['operation'] == operation and record['manifest_sha256'] == manifest.fingerprint
            and record['state_sha256'] == digest(state)
            and record['active_release'] == str(manifest.active), 'approval_binding')
    require(record['webhook_recovery_arranged'] is True
            and record['database_schema_reviewed'] is True
            and record['financial_authorization_current'] is True
            and record['no_unresolved_inflight_execution'] is True,
            'operational_approval_required')
    require(record['runtime_inventory_revalidated'] is True, 'current_runtime_inventory_review_required')
    return record
