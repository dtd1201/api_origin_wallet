"""Streaming encryption and independent complete-stream verification. No restore."""
from __future__ import annotations

import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import re
import select
import signal
import stat
import subprocess
import tarfile
import threading
import time

from safety import (Refusal, clean_environment, digest, now, open_regular, private_copy,
                    ram_directory, read_json, relative_file, require, secret, secret_pipe,
                    sync_directory, tree_identity, trusted, write_json, failure_code)


class HashedWriter:
    def __init__(self, stream):
        self.stream, self.hash, self.count = stream, hashlib.sha256(), 0

    def write(self, block):
        self.hash.update(block)
        self.count += len(block)
        self.stream.write(block)
        return len(block)

    def flush(self):
        self.stream.flush()


class HashedReader:
    def __init__(self, stream):
        self.stream, self.hash, self.count = stream, hashlib.sha256(), 0

    def read(self, size=-1):
        block = self.stream.read(size)
        self.hash.update(block)
        self.count += len(block)
        return block


def gpg_command(home, fd, decrypt=False):
    argv = ['/usr/bin/gpg', '--no-options', '--homedir', str(home), '--batch', '--no-tty',
            '--pinentry-mode', 'loopback', '--passphrase-fd', str(fd), '--no-symkey-cache']
    return argv + (['--decrypt'] if decrypt else ['--symmetric', '--cipher-algo', 'AES256', '--s2k-mode', '3'])


def stop_process(proc):
    if proc.poll() is None:
        os.killpg(proc.pid, signal.SIGKILL)
    proc.wait()


def encrypt(producer, output, password, home, timeout=1800, *, on_open=None):
    failure, summary = [], {}
    with secret_pipe(password) as fd, open_regular(output, 'wb') as encrypted:
        if on_open is not None:
            on_open(os.fstat(encrypted.fileno()))
        proc = subprocess.Popen(gpg_command(home, fd), env=clean_environment(),
                                stdin=subprocess.PIPE, stdout=encrypted, stderr=subprocess.DEVNULL,
                                pass_fds=(fd,), start_new_session=True)

        def feed():
            writer = HashedWriter(proc.stdin)
            try:
                producer(writer)
                writer.flush()
                summary.update(sha256=writer.hash.hexdigest(), bytes=writer.count)
            except BaseException:
                failure.append(True)
            finally:
                try:
                    proc.stdin.close()
                except (BrokenPipeError, OSError):
                    failure.append(True)

        worker = threading.Thread(target=feed, daemon=True)
        worker.start()
        try:
            code = proc.wait(timeout=timeout)
            worker.join(timeout=30)
            require(not worker.is_alive() and not failure and code == 0 and summary.get('bytes', 0) > 0,
                    'backup_producer_or_encryption_failed')
            encrypted.flush()
            os.fsync(encrypted.fileno())
        finally:
            stop_process(proc)
    return summary


def archive_structure(reader, kind):
    names = set()
    with tarfile.open(fileobj=reader, mode='r|') as archive:
        for member in archive:
            name = member.name.rstrip('/') if member.isdir() else member.name
            relative_file(name)
            require(name not in names and len(names) < 200000, 'backup_archive_duplicate_or_limit')
            names.add(name)
            if member.issym():
                require(kind == 'release' and name in {'release/storage', 'release/public/storage'},
                        'backup_unexpected_link')
                require(member.linkname == '/var/www/origin_wallet/storage'
                        + ('/app/public' if name.endswith('public/storage') else ''), 'backup_storage_link')
            else:
                require(member.isfile() or member.isdir(), 'backup_special_file')
            if member.isfile():
                stream = archive.extractfile(member)
                for _ in iter(lambda: stream.read(1024 * 1024), b''):
                    pass
    # tarfile may stop at archive padding; consume the complete decrypted stream.
    for _ in iter(lambda: reader.read(1024 * 1024), b''):
        pass
    if kind == 'database':
        require('toc.dat' in names, 'postgres_archive_toc_required')
    else:
        require({'release/artisan', 'release/.env.encrypted', 'release/bootstrap/cache/config.php'} <= names,
                'release_backup_inventory')
    return len(names)


def verify(ciphertext, password, home, expected, kind, timeout=1800):
    with secret_pipe(password) as fd, open_regular(ciphertext) as encrypted:
        proc = subprocess.Popen(gpg_command(home, fd, decrypt=True), env=clean_environment(),
                                stdin=encrypted, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                pass_fds=(fd,), start_new_session=True)
        outcome, failure = {}, []

        def consume():
            reader = HashedReader(proc.stdout)
            try:
                count = archive_structure(reader, kind)
                outcome.update(sha256=reader.hash.hexdigest(), bytes=reader.count, members=count)
            except BaseException:
                failure.append(True)
            finally:
                proc.stdout.close()

        worker = threading.Thread(target=consume, daemon=True)
        worker.start()
        try:
            code = proc.wait(timeout=timeout)
            worker.join(timeout=30)
            require(code == 0 and not worker.is_alive() and not failure, 'backup_decryption_or_structure_failed')
            require(outcome['sha256'] == expected['sha256'] and outcome['bytes'] == expected['bytes'],
                    'backup_original_content_mismatch')
        finally:
            stop_process(proc)
    return outcome


def release_producer(m):
    def produce(sink):
        with tarfile.open(fileobj=sink, mode='w|', dereference=False, format=tarfile.PAX_FORMAT) as archive:
            def add(path, arcname):
                s = path.lstat()
                require(stat.S_ISREG(s.st_mode) or stat.S_ISDIR(s.st_mode) or stat.S_ISLNK(s.st_mode),
                        'backup_source_special_file')
                require(not path.is_mount(), 'backup_nested_mount')
                info = archive.gettarinfo(str(path), arcname=arcname)
                if info.isfile():
                    with open_regular(path) as stream:
                        archive.addfile(info, stream)
                else:
                    archive.addfile(info)
                if info.isdir():
                    for child in sorted(path.iterdir()):
                        add(child, arcname + '/' + child.name)
            add(m.active, 'release')
            for reference in m.references:
                add(Path(reference['path']), 'runtime' + reference['path'])
    return produce


def database_producer(m, runner, ram):
    from controller import LIB
    raw = runner.run([m.php, LIB / 'database_connection.php', m.active],
                     uid=m.uid, cwd=m.active, timeout=15, capture=True, write_roots=[])
    connection = json.loads(raw)
    del raw
    allowed = {'host', 'port', 'dbname', 'user', 'password', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey'}
    require(connection.keys() <= allowed, 'libpq_connection_fields')
    password = str(connection.pop('password', ''))
    return profile_database_producer(connection, password, service_name='sec04')


def profile_database_producer(connection, password, *, service_name='sec05'):
    """Fixed native dump; descriptors are owned immediately, including failures."""
    require(service_name in {'sec04', 'sec05'} and set(connection) <=
            {'host', 'hostaddr', 'port', 'dbname', 'user', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey'},
            'libpq_connection_fields')
    service = '[' + service_name + ']\nconnect_timeout=5\n'
    for key, value in connection.items():
        value = str(value)
        require('\n' not in value and '\r' not in value and '\x00' not in value, 'libpq_value')
        service += key + '=' + value + '\n'
    escape = lambda value: str(value).replace('\\', '\\\\').replace(':', '\\:')
    require(type(password) is str and not any(c in password for c in ('\n', '\r', '\x00')),
            'libpq_password_format')
    passfile = ':'.join(escape(connection.get(k, '*')) for k in ('host', 'port', 'dbname', 'user'))
    passfile += ':' + escape(password) + '\n'
    descriptors = []
    try:
        for label, payload in (('service', service), ('password', passfile)):
            descriptor = os.memfd_create('sec04-libpq-' + label, os.MFD_CLOEXEC)
            descriptors.append(descriptor)
            os.fchmod(descriptor, 0o600)
            pending = memoryview(payload.encode())
            while pending:
                written = os.write(descriptor, pending)
                require(written > 0, 'libpq_descriptor_write')
                pending = pending[written:]
            os.lseek(descriptor, 0, os.SEEK_SET)
        fd, pass_fd = descriptors
    except BaseException:
        for descriptor in descriptors:
            os.close(descriptor)
        raise
    del service, password, passfile

    def produce(sink):
        proc = subprocess.Popen(['/usr/bin/pg_dump', '--format=tar', '--no-owner', '--no-privileges',
                                 '--no-password', '--serializable-deferrable'],
                                env=clean_environment({'PGSERVICEFILE': '/proc/self/fd/' + str(fd),
                                                       'PGPASSFILE': '/proc/self/fd/' + str(pass_fd),
                                                       'PGSERVICE': service_name}),
                                stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                pass_fds=(fd, pass_fd), start_new_session=True)
        deadline = time.monotonic() + 1500
        try:
            while True:
                require(time.monotonic() < deadline, 'database_backup_timeout')
                ready, _, _ = select.select([proc.stdout], [], [], 1)
                if not ready:
                    continue
                block = os.read(proc.stdout.fileno(), 1024 * 1024)
                if not block:
                    break
                sink.write(block)
            require(proc.wait(timeout=30) == 0, 'database_backup_producer_failed')
        finally:
            proc.stdout.close()
            stop_process(proc)
    return produce, (fd, pass_fd)


def verified_stream(producer, partial, password, home, kind, *, on_open=None):
    """Shared leaf for simple inputs; no candidate/Manifest authority assumed."""
    require(kind in {'release', 'database'}, 'backup_kind_required')
    try:
        original = encrypt(producer, partial, password, home, on_open=on_open)
        return verify(partial, password, home, original, kind)
    finally:
        subprocess.run(['/usr/bin/gpgconf', '--homedir', str(home), '--kill', 'gpg-agent'],
                       env=clean_environment(), stdin=subprocess.DEVNULL,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       timeout=15, check=True)


def source_plan_identity(plan):
    """Strict source-only inventory, never application execution or storage data."""
    from controller import active_baseline
    from operation_manifest import references
    from safety import check_release_links, no_plaintext
    from operator_workflow import resource
    trusted(plan.active, directory=True)
    check_release_links(plan.active, plan.storage)
    no_plaintext(plan.active)
    cache = plan.active / 'bootstrap/cache'
    def scan_error(error):
        raise Refusal('sec05_source_scan_incomplete') from None
    for here, dirs, files in os.walk(plan.active, followlinks=False, onerror=scan_error):
        for path in [Path(here), *(Path(here) / name for name in dirs + files)]:
            info = path.lstat()
            if path.is_symlink():
                continue
            require((stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode))
                    and not path.is_mount() and not info.st_mode & 0o022
                    and (info.st_uid == 0 or ((path == cache or cache in path.parents) and info.st_uid == plan.uid))
                    and (not stat.S_ISREG(info.st_mode) or info.st_nlink == 1), 'sec05_source_trust')
    identity = active_baseline(plan)
    require(identity == plan.data['active_identity'], 'sec05_backup_source_drift')
    references(plan.data['references'])
    snapshot = []
    for record in plan.data['references']:
        with open_regular(record['path']) as stream:
            content = stream.read(4 * 1024 * 1024 + 1)
        require(len(content) <= 4 * 1024 * 1024 and b'staging' not in content.lower(),
                'sec05_backup_reference_scope')
        snapshot.append({'resource': resource(record['path']), 'sha256': digest(record['path'])})
    return {'active_identity': identity, 'active_resource': resource(plan.active), 'references': snapshot}


def backup_from_plan(plan, password_fd=None, database_password_fd=None):
    """Independent SEC05 backup. Never consumes candidate or legacy phase state."""
    from operation_manifest import BackupPlan, database_subject
    from operator_workflow import input_secret, resource, safe_error
    unused = {fd for fd in (password_fd, database_password_fd) if fd is not None}
    partial = None
    partial_identity = None
    record = None
    journal_owned = False
    published = False
    def take(prompt, fd):
        unused.discard(fd)
        return input_secret(prompt, fd)
    try:
        require(type(plan) is BackupPlan, 'sec05_authority_mismatch')
        plan.recheck()
        m = plan.data
        require(m['kind'] == 'database' or database_password_fd is None, 'sec05_phase_arguments')
        output = plan.output
        evidence_path = Path(str(output) + '.verified.json')
        require(not any(os.path.lexists(p) for p in (output, evidence_path, plan.journal)),
                'sec05_backup_collision')
        if m['kind'] == 'release':
            source_snapshot = source_plan_identity(plan)
        else:
            require(database_subject(m) == plan.review['subject_sha256']
                    and m['target_identity'] == plan.review['target_identity'], 'sec05_database_target')
        partial = output.parent / ('.sec05-' + os.urandom(12).hex() + '.partial')
        record = {'schema': 'sec05.backup_state.v1', 'operation_id': plan.operation_id,
                  'manifest_sha256': plan.fingerprint, 'kind': m['kind'],
                  'stage': 'creating', 'created_at': now(), 'partial': str(partial),
                  'output': str(output), 'evidence': str(evidence_path),
                  'runtime_transition_authorized': False, 'financial_drain_verified': False}
        if m['kind'] == 'release':
            record['source_snapshot'] = source_snapshot
        write_json(plan.journal, record)
        journal_owned = True
        password = take('Existing GPG backup password: ', password_fd)
        try:
            with ram_directory(m['tmpfs_root']) as ram:
                record['temporary_resource'] = resource(ram)
                write_json(plan.journal, record, replace=True)
                home = ram / 'gnupg'
                home.mkdir(mode=0o700)
                with contextlib.ExitStack() as descriptors:
                    if m['kind'] == 'release':
                        producer = release_producer(plan)
                    else:
                        db_password = take('Existing database backup credential: ', database_password_fd)
                        try:
                            producer, allocated = profile_database_producer(m['connection'], db_password.decode())
                            for descriptor in allocated:
                                descriptors.callback(os.close, descriptor)
                        finally:
                            del db_password
                    def owned(info):
                        nonlocal partial_identity
                        partial_identity = (info.st_dev, info.st_ino)
                        record['partial_identity'] = list(partial_identity)
                        write_json(plan.journal, record, replace=True)
                    try:
                        expected = encrypt(producer, partial, password, home, on_open=owned)
                        record.update(stage='ciphertext_created', content=expected)
                        write_json(plan.journal, record, replace=True)
                        verified = verify(partial, password, home, expected, m['kind'])
                    finally:
                        subprocess.run(['/usr/bin/gpgconf', '--homedir', str(home), '--kill', 'gpg-agent'],
                                       env=clean_environment(), stdin=subprocess.DEVNULL,
                                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                       timeout=15, check=True)
        finally:
            del password
        plan.recheck()
        if m['kind'] == 'release':
            require(source_plan_identity(plan) == source_snapshot, 'sec05_backup_source_drift')
        else:
            require(database_subject(m) == plan.review['subject_sha256'], 'sec05_database_target')
        require(partial_identity is not None
                and (partial.lstat().st_dev, partial.lstat().st_ino) == partial_identity,
                'sec05_backup_partial_identity')
        os.link(partial, output, follow_symlinks=False)
        published = True
        partial.unlink()
        sync_directory(output.parent)
        record.update(stage='ciphertext_published', ciphertext_sha256=digest(output),
                      content=verified, verified_at=now())
        record.pop('temporary_resource', None)
        write_json(plan.journal, record, replace=True)
        evidence = {**record, 'schema': 'sec05.backup_evidence.v1', 'stage': 'verified',
                    'journal_sha256': digest(plan.journal),
                    'subject_sha256': plan.review['subject_sha256'],
                    'target_identity': m.get('target_identity'),
                    'active_identity': m.get('active_identity'),
                    'reference_inventory_complete': m.get('reference_inventory_complete', False),
                    'atomic_source_snapshot': False, 'restore_rehearsed': False}
        evidence.pop('partial', None)
        evidence.pop('partial_identity', None)
        write_json(evidence_path, evidence)
        print('PASS sec05_encrypted_backup_verified')
    except BaseException as error:
        if partial is not None and partial_identity is not None and os.path.lexists(partial):
            info = partial.lstat()
            require(stat.S_ISREG(info.st_mode) and (info.st_dev, info.st_ino) == partial_identity,
                    'sec05_backup_partial_identity')
            partial.unlink()
        if record is not None and journal_owned:
            record.update(stage='orphan_published' if published else 'failed',
                          failed_guard=safe_error(error), updated_at=now())
            write_json(plan.journal, record, replace=True)
        raise
    finally:
        for descriptor in unused:
            with contextlib.suppress(OSError):
                os.close(descriptor)


def backup(args, m, runner):
    from controller import active_baseline, load_state, stage, revalidate
    require(args.output is not None, 'backup_output_required')
    state_path, state = load_state(m, args.release_id, {'prepared', 'backup_verified'})
    revalidate(m, state, runner)
    from runtime import reference_contents, verify_scheduler_flock
    reference_contents(m, m.active, Path(state['release']))
    verify_scheduler_flock(m)
    output = Path(args.output)
    require(output.is_absolute() and output.suffix == '.gpg', 'encrypted_backup_destination')
    trusted(output.parent, directory=True)
    require(m.root not in output.parents and Path('/var/www/origin_wallet') not in output.parents,
            'backup_destination_must_be_outside_application')
    require(not os.path.lexists(output), 'backup_destination_exists')
    record_path = Path(str(output) + '.verified.json')
    require(not os.path.lexists(record_path), 'backup_evidence_destination_exists')
    partial = output.parent / ('.sec04-' + os.urandom(12).hex() + '.partial')
    journal = m.state / ('backup-' + os.urandom(12).hex() + '.json')
    record = {'kind': args.kind, 'release': str(m.active), 'candidate': state['release'],
              'manifest_sha256': m.fingerprint, 'active_identity': state['active_identity'],
              'stage': 'creating', 'created_at': now(), 'partial': str(partial)}
    write_json(journal, record)
    try:
        password = secret('Existing GPG backup password: ', args.password_fd)
        with ram_directory(m.data['tmpfs_root']) as ram:
            home = ram / 'gnupg'
            home.mkdir(mode=0o700)
            db_fd = None
            try:
                if args.kind == 'release':
                    producer = release_producer(m)
                else:
                    producer, db_fd = database_producer(m, runner, ram)
                expected = encrypt(producer, partial, password, home)
                record.update(stage='ciphertext_created', content=expected)
                write_json(journal, record, replace=True)
                verified = verify(partial, password, home, expected, args.kind)
            finally:
                if db_fd is not None:
                    for descriptor in db_fd:
                        os.close(descriptor)
                runner.run(['/usr/bin/gpgconf', '--homedir', home, '--kill', 'gpg-agent'], timeout=15)
        del password
        require(active_baseline(m) == state['active_identity'], 'backup_source_changed')
        # Hard-link finalization is atomic and fails if the destination exists.
        os.link(partial, output, follow_symlinks=False)
        partial.unlink()
        sync_directory(output.parent)
        record.update(stage='verified', output=str(output), ciphertext_sha256=digest(output),
                      content=verified, verified_at=now())
        record.pop('partial', None)
        write_json(record_path, record)
        write_json(journal, record, replace=True)
        state.setdefault('backups', {})[args.kind] = str(record_path)
        stage(state_path, state, 'backup_verified')
        print('PASS encrypted_backup_verified')
    except BaseException as error:
        partial.unlink(missing_ok=True)
        record.update(stage='failed', updated_at=now(), failed_guard=failure_code(error))
        write_json(journal, record, replace=True)
        raise


def backup_evidence(m, state):
    require(set(state.get('backups', {})) >= {'release', 'database'}, 'release_and_database_backups_required')
    for kind in ('release', 'database'):
        record = read_json(state['backups'][kind], root_control=True)
        require(record['stage'] == 'verified' and record['kind'] == kind
                and record['manifest_sha256'] == m.fingerprint
                and record['active_identity'] == state['active_identity']
                and record['candidate'] == state['release']
                and digest(trusted(record['output'])) == record['ciphertext_sha256'], 'backup_evidence_invalid')
