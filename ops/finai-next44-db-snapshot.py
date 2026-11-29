#!/usr/bin/env python3
"""Create one private, checksum-verified snapshot of the FinAI table data.

This is NOT an API deployment, migration, restore, or grant change. It uses the
existing private configuration, but never prints it or puts credentials in
arguments, environment variables, shell history, or a persistent option file.
The database principal and expected 122-table baseline are checked before use.
The result must only be restored into an empty, separately verified FinAI DB.
"""
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import socket
import stat
import subprocess
import sys

HOME = Path('/home/einteg86')
PRIVATE = HOME / 'finai-laravel-private'
SHARED = PRIVATE / 'shared'
COMMIT = 'bc2777637e8a44bcf2cac51bb670127ac4df36e4'
ARCHIVE_SHA = '583be9c0894c7dc94acb00448d7ffb199a17d09172507ee403333cbee949b712'
MANIFEST_SHA = '3ae64242fbf562524705af9d65b4f14a3f96c4c7a2cf35f8287668280d274bb3'
RELEASE = PRIVATE / ('release-' + COMMIT + '-' + ARCHIVE_SHA[:12])
DATABASE = 'einteg86_finai_dev'
DB_USER = 'einteg86_fapi'
PHP = '/opt/alt/php84/usr/bin/php'
DUMP = '/bin/mariadb-dump'
UID, GID = 1256, 1259
EXPECTED_TABLES = 122
EXPECTED_MIGRATIONS = 26
MAX_ARTIFACT = 15_000_000
MAX_SNAPSHOT = 500_000_000
TABLE = re.compile(r'^[A-Za-z0-9_]{1,64}$')
CREATE_TABLE = re.compile(rb'^CREATE TABLE `([^`]+)`\s*\(')
DANGEROUS_DATABASE_SQL = re.compile(rb'^\s*(?:CREATE\s+DATABASE|DROP\s+DATABASE|USE\s+)', re.IGNORECASE)


class Denied(Exception):
    pass


def private_dir(path, uid):
    path = Path(path)
    if path.resolve(strict=True) != path.absolute():
        raise Denied('redirected private path')
    info = path.lstat()
    if (not stat.S_ISDIR(info.st_mode) or info.st_uid != uid or info.st_mode & 0o077
            or any(x.startswith('system.posix_acl') for x in os.listxattr(path, follow_symlinks=False))):
        raise Denied('unsafe private directory')
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    opened = os.fstat(fd)
    if ((info.st_dev, info.st_ino) != (opened.st_dev, opened.st_ino)
            or opened.st_uid != uid or opened.st_mode & 0o077):
        os.close(fd)
        raise Denied('private directory changed')
    return fd


def preflight_identity():
    if (os.getuid() != UID or os.geteuid() != UID or os.getegid() != GID
            or os.getgroups() != [GID] or os.environ.get('HOME') != str(HOME)
            or socket.gethostname().split('.', 1)[0] != 'lcp-86'):
        raise Denied('unexpected system identity')
    with open('/proc/self/status', encoding='ascii') as stream:
        caps = {line.split(':', 1)[0]: line.split(':', 1)[1].strip() for line in stream
                if line.startswith(('CapEff:', 'CapPrm:'))}
    if (int(caps['CapEff'], 16) or int(caps['CapPrm'], 16)
            or os.access('/home/laskot48/public_html', os.W_OK, effective_ids=True)
            or os.access('/home/laskot48/apps/stng-production', os.W_OK, effective_ids=True)):
        raise Denied('unexpected system privileges')


def verify_artifact(parent, uid, name, expected):
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=parent)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(stream.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != uid or info.st_nlink != 1
                or info.st_mode & 0o022 or info.st_size > MAX_ARTIFACT):
            raise Denied('unsafe release artifact')
        data = stream.read(MAX_ARTIFACT + 1)
        if len(data) > MAX_ARTIFACT or hashlib.sha256(data).hexdigest() != expected:
            raise Denied('release checksum mismatch')


# Child output is captured ONLY in process memory: it includes the password.
# Do not print it, even on failure. No database changes are made here.
PHP_CONFIG = r'''
try {
    require $argv[1].'/vendor/autoload.php';
    $v = Dotenv\Dotenv::createImmutable($argv[2])->load();
    if (($v['DB_CONNECTION'] ?? '') !== 'mysql' || ($v['DB_HOST'] ?? '') !== 'localhost'
        || ($v['DB_PORT'] ?? '') !== '3306' || ($v['DB_DATABASE'] ?? '') !== 'einteg86_finai_dev'
        || ($v['DB_USERNAME'] ?? '') !== 'einteg86_fapi' || !isset($v['DB_PASSWORD'])) { exit(1); }
    $pdo = new PDO('mysql:host=localhost;port=3306;dbname=einteg86_finai_dev;charset=utf8mb4',
        'einteg86_fapi', $v['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'einteg86_finai_dev'
        || $pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== 'einteg86_fapi@localhost') { exit(1); }
    $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $nonInnoDB = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND (engine IS NULL OR engine <> 'InnoDB')")->fetchColumn();
    $views = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.views WHERE table_schema=DATABASE()")->fetchColumn();
    $triggers = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()")->fetchColumn();
    $routines = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()")->fetchColumn();
    $events = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE()")->fetchColumn();
    $migrations = (int)$pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
    echo json_encode(['password'=>$v['DB_PASSWORD'], 'tables'=>$tables,
        'migrations'=>$migrations, 'non_innodb'=>$nonInnoDB, 'views'=>$views, 'triggers'=>$triggers,
        'routines'=>$routines, 'events'=>$events], JSON_THROW_ON_ERROR);
} catch (Throwable $e) { exit(1); }
'''


def load_database_metadata():
    result = subprocess.run([PHP, '-r', PHP_CONFIG, str(RELEASE), str(SHARED)],
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            env={'PATH': '/usr/bin:/bin', 'HOME': str(HOME), 'LANG': 'C'},
                            timeout=20, check=True)
    if len(result.stdout) > 50_000:
        raise Denied('unexpected database metadata')
    data = json.loads(result.stdout)
    if set(data) != {'password', 'tables', 'migrations', 'non_innodb', 'views', 'triggers', 'routines', 'events'}:
        raise Denied('unexpected database metadata')
    if (not isinstance(data['password'], str) or not re.fullmatch(r'[\x20-\x7e]{16,72}', data['password'])
            or not isinstance(data['tables'], list) or len(data['tables']) != EXPECTED_TABLES
            or len(set(data['tables'])) != EXPECTED_TABLES
            or any(not isinstance(x, str) or not TABLE.fullmatch(x) for x in data['tables'])
            or data['migrations'] != EXPECTED_MIGRATIONS
            or any(data[x] != 0 for x in ('non_innodb', 'views', 'triggers', 'routines', 'events'))):
        raise Denied('database differs from reviewed table-only baseline')
    return data


def client_options(username, password):
    if not TABLE.fullmatch(username) or not re.fullmatch(r'[\x20-\x7e]{1,72}', password):
        raise Denied('invalid private database options')
    escaped = password.replace('\\', '\\\\').replace('"', '\\"')
    return ('[client]\nuser="' + username + '"\npassword="' + escaped + '"\n').encode('ascii')


def verify_dump(stream, expected_tables):
    expected = set(expected_tables)
    if not expected or len(expected) != len(expected_tables) or any(not TABLE.fullmatch(x) for x in expected):
        raise Denied('invalid table baseline')
    digest = hashlib.sha256()
    found = set()
    size = 0
    for line in stream:
        size += len(line)
        if size > MAX_SNAPSHOT:
            raise Denied('snapshot exceeds limit')
        if DANGEROUS_DATABASE_SQL.match(line):
            raise Denied('snapshot must not select or create a database')
        digest.update(line)
        match = CREATE_TABLE.match(line)
        if match:
            try:
                name = match.group(1).decode('ascii')
            except UnicodeError:
                raise Denied('unexpected table name') from None
            if name in found or name not in expected:
                raise Denied('unexpected table in snapshot')
            found.add(name)
    if not size or found != expected:
        raise Denied('snapshot missing expected table schemas')
    return size, digest.hexdigest()


def export_snapshot(directory, uid, password, tables, *, binary=DUMP, host='localhost', user=DB_USER,
                    database=DATABASE):
    """Write a new private SQL snapshot and JSON manifest, never overwrite."""
    if not TABLE.fullmatch(database) or host not in {'localhost', '127.0.0.1'}:
        raise Denied('unexpected database destination')
    token = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + secrets.token_hex(6)
    temp = '.finai-db-' + token + '.tmp'
    final = 'finai-db-' + token + '.sql'
    manifest_name = final + '.json'
    file_fd = None
    memfd = None
    created = None
    published = False
    created_manifest = None
    try:
        file_fd = os.open(temp, os.O_CREAT | os.O_EXCL | os.O_RDWR | os.O_NOFOLLOW, 0o600,
                          dir_fd=directory)
        info = os.fstat(file_fd)
        created = (info.st_dev, info.st_ino)
        if info.st_uid != uid or not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            raise Denied('unsafe snapshot destination')
        memfd = os.memfd_create('finai-db-options', os.MFD_CLOEXEC)
        os.fchmod(memfd, 0o600)
        os.write(memfd, client_options(user, password))
        os.lseek(memfd, 0, os.SEEK_SET)
        command = [binary, '--defaults-file=/proc/self/fd/' + str(memfd), '--host=' + host,
                   '--single-transaction', '--skip-lock-tables', '--no-tablespaces',
                   '--skip-add-drop-table', '--skip-add-locks', '--skip-comments', '--skip-dump-date',
                   '--hex-blob', '--skip-triggers', '--default-character-set=utf8mb4', database]
        # stderr can contain connection details; keep it out of logs.
        completed = subprocess.run(command, stdout=file_fd, stderr=subprocess.PIPE,
                                   env={'PATH': '/usr/bin:/bin', 'HOME': str(HOME), 'LANG': 'C'},
                                   pass_fds=(memfd,), timeout=120, check=False)
        if completed.returncode != 0:
            raise Denied('database export failed')
        os.fsync(file_fd)
        os.lseek(file_fd, 0, os.SEEK_SET)
        with os.fdopen(os.dup(file_fd), 'rb') as source:
            size, digest = verify_dump(source, tables)
        meta = {'application': 'finai-ledger', 'database': database, 'source_commit': COMMIT,
                'created_utc': token.split('-')[0], 'sha256': digest, 'bytes': size,
                'table_count': len(tables), 'tables': sorted(tables),
                'scope': 'table schemas and rows; no triggers, views, routines or events',
                'restore_requirement': 'empty separately verified FinAI database'}
        # link() is an atomic, no-overwrite publication of the verified file.
        os.link(temp, final, src_dir_fd=directory, dst_dir_fd=directory, follow_symlinks=False)
        published = True
        out = os.open(manifest_name, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW,
                      0o600, dir_fd=directory)
        info = os.fstat(out)
        created_manifest = (info.st_dev, info.st_ino)
        with os.fdopen(out, 'w', encoding='utf-8') as stream:
            json.dump(meta, stream, sort_keys=True)
            stream.write('\n')
            stream.flush()
            os.fsync(stream.fileno())
        os.unlink(temp, dir_fd=directory)
        os.fsync(directory)
        return final, digest, size
    except BaseException:
        # Only remove this process's unmodified new inode, never other files.
        if created_manifest is not None:
            try:
                info = os.stat(manifest_name, dir_fd=directory, follow_symlinks=False)
                if stat.S_ISREG(info.st_mode) and (info.st_dev, info.st_ino) == created_manifest:
                    os.unlink(manifest_name, dir_fd=directory)
            except FileNotFoundError:
                pass
        if created is not None:
            for name in (temp, final) if published else (temp,):
                try:
                    info = os.stat(name, dir_fd=directory, follow_symlinks=False)
                    if stat.S_ISREG(info.st_mode) and (info.st_dev, info.st_ino) == created:
                        os.unlink(name, dir_fd=directory)
                except FileNotFoundError:
                    pass
        raise
    finally:
        if file_fd is not None:
            os.close(file_fd)
        if memfd is not None:
            os.close(memfd)


def main():
    os.umask(0o077)
    parent = shared = release = destination = None
    try:
        if sys.argv[1:]:
            raise Denied('unexpected arguments')
        preflight_identity()
        parent = private_dir(PRIVATE, UID)
        shared = private_dir(SHARED, UID)
        release = private_dir(RELEASE, UID)
        env = os.stat('.env', dir_fd=shared, follow_symlinks=False)
        if (not stat.S_ISREG(env.st_mode) or env.st_uid != UID or env.st_nlink != 1
                or stat.S_IMODE(env.st_mode) != 0o600):
            raise Denied('unsafe private configuration')
        verify_artifact(parent, UID, 'finai-api-' + COMMIT[:12] + '-package.tar.gz', ARCHIVE_SHA)
        verify_artifact(parent, UID, 'finai-api-' + COMMIT[:12] + '-manifest.json', MANIFEST_SHA)
        data = load_database_metadata()
        preflight_identity()
        try:
            os.mkdir('next44-recovery', 0o700, dir_fd=parent)
        except FileExistsError:
            pass
        destination = private_dir(PRIVATE / 'next44-recovery', UID)
        filename, digest, size = export_snapshot(destination, UID, data['password'], data['tables'])
        print('FINAI_DB_SNAPSHOT=PASS')
        print('FINAI_DB_SNAPSHOT_PATH=' + str(PRIVATE / 'next44-recovery' / filename))
        print('FINAI_DB_SNAPSHOT_SHA256=' + digest)
        print('FINAI_DB_SNAPSHOT_TABLES=' + str(len(data['tables'])))
        print('FINAI_DB_SNAPSHOT_BYTES=' + str(size))
        print('FINAI_DB_RESTORE=NOT_TESTED_ON_HOST')
    except (Denied, OSError, ValueError, KeyError, TypeError, AttributeError, subprocess.SubprocessError):
        raise SystemExit('FINAI_DB_SNAPSHOT=NO_GO') from None
    finally:
        for fd in (destination, release, shared, parent):
            if fd is not None:
                os.close(fd)


if __name__ == '__main__':
    main()
