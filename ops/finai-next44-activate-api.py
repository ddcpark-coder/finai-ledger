#!/usr/bin/env python3
"""First, reversible activation of the pinned FinAI Laravel API release.

Runs only as the dedicated cPanel account. Uses an existing verified private
DB snapshot; never changes credentials, database schema, grants, SSH or DNS.
Login and all synthetic business APIs remain disabled by the PHP entry point.
The existing document root and cPanel PHP configuration are preserved.
"""
import argparse
import datetime
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import socket
import stat
import subprocess
import urllib.error
import urllib.request

HOME = Path('/home/einteg86')
PRIVATE = HOME / 'finai-laravel-private'
SHARED = PRIVATE / 'shared'
DOCROOT = HOME / 'api.e-integrator.si'
COMMIT = 'bc2777637e8a44bcf2cac51bb670127ac4df36e4'
ARCHIVE_SHA = '583be9c0894c7dc94acb00448d7ffb199a17d09172507ee403333cbee949b712'
MANIFEST_SHA = '3ae64242fbf562524705af9d65b4f14a3f96c4c7a2cf35f8287668280d274bb3'
RELEASE = PRIVATE / ('release-' + COMMIT + '-' + ARCHIVE_SHA[:12])
RECOVERY = PRIVATE / 'next44-recovery'
PHP = '/opt/alt/php84/usr/bin/php'
UID, GID = 1256, 1259
EXPECTED_IP = '212.44.101.133'
SHA = re.compile(r'^[0-9a-f]{64}$')
SNAPSHOT = re.compile(r'^finai-db-\d{8}T\d{6}Z-[0-9a-f]{12}\.sql$')
MAX_ARTIFACT = 15_000_000
MAX_SNAPSHOT = 500_000_000
RUNTIME_EXTRAS = {'bootstrap/cache/packages.php', 'bootstrap/cache/services.php'}
PRIVATE_PATHS = ('/.env', '/.env.production', '/.git/config', '/artisan', '/composer.json',
                 '/vendor/autoload.php', '/bootstrap/app.php', '/config/app.php',
                 '/database/database.sqlite', '/storage/logs/laravel.log')


class Denied(Exception):
    pass


def directory(path, uid, private=False):
    path = Path(path)
    if path.resolve(strict=True) != path.absolute():
        raise Denied('redirected directory')
    info = path.lstat()
    mask = 0o077 if private else 0o022
    if (not stat.S_ISDIR(info.st_mode) or info.st_uid != uid or info.st_mode & mask
            or any(x.startswith('system.posix_acl') for x in os.listxattr(path, follow_symlinks=False))):
        raise Denied('unsafe directory')
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    actual = os.fstat(fd)
    if ((info.st_dev, info.st_ino) != (actual.st_dev, actual.st_ino)
            or actual.st_uid != uid or actual.st_mode & mask):
        os.close(fd)
        raise Denied('directory changed')
    return fd


def identity():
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


def checked_file(dirfd, name, uid, limit, *, private=False, digest=None):
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=dirfd)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(stream.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != uid or info.st_nlink != 1
                or info.st_mode & (0o077 if private else 0o022) or info.st_size > limit):
            raise Denied('unsafe file')
        data = stream.read(limit + 1)
        if len(data) > limit or (digest and hashlib.sha256(data).hexdigest() != digest):
            raise Denied('file integrity mismatch')
        return data, stat.S_IMODE(info.st_mode)


def safe_rel(name):
    if not isinstance(name, str) or not name or name.startswith('/') or '\\' in name or '\0' in name:
        raise Denied('unsafe manifest path')
    parts = name.split('/')
    if any(x in ('', '.', '..') for x in parts) or tuple(parts) != PurePosixPath(name).parts:
        raise Denied('unsafe manifest path')
    return parts


def verify_release(root, uid, manifest):
    """Verify every manifest file and reject unreviewed runtime additions."""
    if (not isinstance(manifest, dict) or manifest.get('application') != 'finai-laravel-private'
            or manifest.get('commit') != COMMIT or manifest.get('archive_sha256') != ARCHIVE_SHA
            or not isinstance(manifest.get('files'), list)):
        raise Denied('unexpected release manifest')
    expected = {}
    for row in manifest['files']:
        if not isinstance(row, dict) or set(row) != {'path', 'size', 'sha256'}:
            raise Denied('invalid manifest row')
        safe_rel(row['path'])
        if (row['path'] in expected or type(row['size']) is not int or not 0 <= row['size'] <= MAX_ARTIFACT
                or not isinstance(row['sha256'], str) or not SHA.fullmatch(row['sha256'])):
            raise Denied('invalid manifest row')
        expected[row['path']] = row
    if not {'vendor/autoload.php', 'bootstrap/app.php', 'public/finai-api-build.json'} <= expected.keys():
        raise Denied('missing required release files')
    seen = set()
    for current, names, files in os.walk(root, followlinks=False):
        base = Path(current)
        for name in names:
            info = (base / name).lstat()
            if not stat.S_ISDIR(info.st_mode) or info.st_uid != uid or info.st_mode & 0o022:
                raise Denied('unsafe release directory')
        for name in files:
            path = base / name
            relative = path.relative_to(root).as_posix()
            safe_rel(relative)
            if relative not in expected and relative not in RUNTIME_EXTRAS:
                raise Denied('unreviewed release file')
            fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
            with os.fdopen(fd, 'rb') as stream:
                info = os.fstat(stream.fileno())
                if not stat.S_ISREG(info.st_mode) or info.st_uid != uid or info.st_nlink != 1 or info.st_mode & 0o022:
                    raise Denied('unsafe release file')
                if relative in expected:
                    row = expected[relative]
                    if info.st_size != row['size']:
                        raise Denied('release file size mismatch')
                    digest = hashlib.sha256()
                    for block in iter(lambda: stream.read(1024 * 1024), b''):
                        digest.update(block)
                    if digest.hexdigest() != row['sha256']:
                        raise Denied('release file checksum mismatch')
                    seen.add(relative)
    if seen != set(expected):
        raise Denied('release file missing')
    return len(seen)


def verify_snapshot(dirfd, uid, name, sha):
    if not SNAPSHOT.fullmatch(name) or not SHA.fullmatch(sha):
        raise Denied('invalid snapshot identifier')
    data, _ = checked_file(dirfd, name, uid, MAX_SNAPSHOT, private=True, digest=sha)
    metadata_bytes, _ = checked_file(dirfd, name + '.json', uid, 1_000_000, private=True)
    metadata = json.loads(metadata_bytes)
    if (not data or metadata.get('application') != 'finai-ledger'
            or metadata.get('database') != 'einteg86_finai_dev'
            or metadata.get('source_commit') != COMMIT or metadata.get('sha256') != sha
            or metadata.get('bytes') != len(data) or metadata.get('table_count') != 122
            or len(metadata.get('tables', [])) != 122):
        raise Denied('snapshot verification failed')


PHP_CHECK = r'''
try {
    require $argv[1].'/vendor/autoload.php';
    $v = Dotenv\Dotenv::createImmutable($argv[2])->load();
    if (($v['APP_ENV'] ?? '') !== 'production' || ($v['APP_DEBUG'] ?? '') !== 'false'
        || ($v['DB_CONNECTION'] ?? '') !== 'mysql' || ($v['DB_HOST'] ?? '') !== 'localhost'
        || ($v['DB_PORT'] ?? '') !== '3306' || ($v['DB_DATABASE'] ?? '') !== 'einteg86_finai_dev'
        || ($v['DB_USERNAME'] ?? '') !== 'einteg86_fapi' || ($v['SESSION_SECURE_COOKIE'] ?? '') !== 'true'
        || ($v['FINAI_API_READINESS_ENABLED'] ?? '') !== 'true'
        || ($v['FINAI_AUTH_RELEASE_ENABLED'] ?? '') !== 'false' || !isset($v['APP_KEY'], $v['DB_PASSWORD'])) { exit(1); }
    $db = new PDO('mysql:host=localhost;port=3306;dbname=einteg86_finai_dev;charset=utf8mb4',
        'einteg86_fapi', $v['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'einteg86_finai_dev'
        || $db->query('SELECT CURRENT_USER()')->fetchColumn() !== 'einteg86_fapi@localhost'
        || (int)$db->query('SELECT COUNT(*) FROM migrations')->fetchColumn() !== 26
        || (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'")->fetchColumn() !== 122) { exit(1); }
    echo 'PASS';
} catch (Throwable $e) { exit(1); }
'''


def database_check():
    result = subprocess.run([PHP, '-r', PHP_CHECK, str(RELEASE), str(SHARED)],
                            env={'PATH': '/usr/bin:/bin', 'HOME': str(HOME), 'LANG': 'C'},
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=20, check=True)
    if result.stdout != b'PASS':
        raise Denied('database or private config validation failed')


def wrapper(private, *, ci_synthetic=False):
    private = str(private)
    if not re.fullmatch(r'/[A-Za-z0-9_./-]+', private) or '..' in private.split('/'):
        raise Denied('invalid private path')
    if ci_synthetic:
        if (os.environ.get('CI') != 'true' or os.environ.get('GITHUB_ACTIONS') != 'true'
                or private.startswith('/home/einteg86/')):
            raise Denied('synthetic settings are limited to disposable CI')
        db_host, db_database, db_user = '127.0.0.1', 'finai_ci_disposable', 'finai_ci_disposable'
    else:
        db_host, db_database, db_user = 'localhost', 'einteg86_finai_dev', 'einteg86_fapi'
    return (r'''<?php
declare(strict_types=1);
try {
    $private = '%s';
    $pointer = @file_get_contents($private.'/active-release.json');
    $state = is_string($pointer) && strlen($pointer) < 1024 ? json_decode($pointer, true) : null;
    if (!is_array($state) || !isset($state['commit'], $state['archive_sha256'])
        || !preg_match('/^[0-9a-f]{40}$/D', $state['commit'])
        || !preg_match('/^[0-9a-f]{64}$/D', $state['archive_sha256'])) { throw new RuntimeException(); }
    $commit = $state['commit'];
    $release = $private.'/release-'.$commit.'-'.substr($state['archive_sha256'], 0, 12);
    if (realpath($release) !== $release) { throw new RuntimeException(); }
    $marker = @file_get_contents($release.'/public/finai-api-build.json');
    $markerData = is_string($marker) && strlen($marker) < 4096 ? json_decode($marker, true) : null;
    if (!is_array($markerData) || $markerData !== ['application'=>'finai-ledger-api', 'commit'=>$commit]) { throw new RuntimeException(); }
    if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/finai-api-build.json') {
        header('Content-Type: application/json'); header('Cache-Control: no-store'); echo $marker; return;
    }
    $cache = $private.'/runtime/'.$commit.'/cache';
    $storage = $private.'/shared/storage';
    if (realpath($cache) !== $cache || realpath($storage) !== $storage) { throw new RuntimeException(); }
    $flags = [
        'APP_ENV'=>'production', 'APP_DEBUG'=>'false', 'APP_URL'=>'https://api.e-integrator.si',
        'SESSION_DRIVER'=>'file', 'SESSION_ENCRYPT'=>'true', 'SESSION_SECURE_COOKIE'=>'true',
        'SESSION_SAME_SITE'=>'lax', 'SESSION_DOMAIN'=>'.e-integrator.si',
        'SANCTUM_STATEFUL_DOMAINS'=>'app.e-integrator.si,api.e-integrator.si',
        'FINAI_ALLOWED_ORIGINS'=>'https://app.e-integrator.si',
        'CACHE_STORE'=>'file', 'QUEUE_CONNECTION'=>'sync', 'LOG_CHANNEL'=>'single',
        'DB_CONNECTION'=>'mysql', 'DB_HOST'=>'%s', 'DB_PORT'=>'3306',
        'DB_DATABASE'=>'%s', 'DB_USERNAME'=>'%s',
        'FINAI_AUTH_RELEASE_ENABLED'=>'false', 'FINAI_DEMO_WORKFLOWS_ENABLED'=>'false',
        'FINAI_SYNTHETIC_APPROVED_INVOICE_WORKFLOW_ENABLED'=>'false',
        'FINAI_SYNTHETIC_BUSINESS_GRAPH_ENABLED'=>'false', 'FINAI_SYNTHETIC_COMMERCE_STAGING_ENABLED'=>'false',
        'FINAI_SYNTHETIC_CRM_PERSISTENCE_ENABLED'=>'false', 'FINAI_SYNTHETIC_JOURNAL_PREVIEW_ENABLED'=>'false',
        'FINAI_SYNTHETIC_LEDGER_SCENARIO_ENABLED'=>'false', 'FINAI_SYNTHETIC_RECEIPT_SYNC_ENABLED'=>'false',
        'FINAI_SYNTHETIC_VAULT_ENABLED'=>'false', 'FINAI_SYNTHETIC_WINDOWS_ACK_ENABLED'=>'false',
        'APP_SERVICES_CACHE'=>$cache.'/services.php', 'APP_PACKAGES_CACHE'=>$cache.'/packages.php',
        'APP_CONFIG_CACHE'=>$cache.'/config.php', 'APP_ROUTES_CACHE'=>$cache.'/routes-v7.php',
        'APP_EVENTS_CACHE'=>$cache.'/events.php',
    ];
    foreach (['APP_KEY','DB_PASSWORD','DB_URL','FINAI_API_READINESS_ENABLED'] as $key) {
        unset($_ENV[$key], $_SERVER[$key]); putenv($key);
    }
    foreach ($flags as $key=>$value) { $_ENV[$key]=$value; $_SERVER[$key]=$value; putenv($key.'='.$value); }
    define('LARAVEL_START', microtime(true));
    require $release.'/vendor/autoload.php';
    $app = require $release.'/bootstrap/app.php';
    $app->useEnvironmentPath($private.'/shared');
    $app->useStoragePath($storage);
    $app->handleRequest(\Illuminate\Http\Request::capture());
} catch (Throwable $e) {
    http_response_code(503); header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo '{"status":"unavailable"}';
}
''' % (private, db_host, db_database, db_user)).encode('ascii')


REWRITE = b'''\n# FinAI NEXT44 API routing; existing cPanel PHP directives above remain intact.\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %%{HTTPS} !=on\n    RewriteCond %%{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteRule ^ https://api.e-integrator.si%%{REQUEST_URI} [R=301,L,NE]\n    RewriteCond %%{REQUEST_FILENAME} !-f\n    RewriteCond %%{REQUEST_FILENAME} !-d\n    RewriteRule ^ index.php [L]\n</IfModule>\n<FilesMatch "^\\.">\n    Require all denied\n</FilesMatch>\n'''.replace(b'%%', b'%')


def safe_htaccess(content):
    if b'\0' in content or len(content) > 65536:
        raise Denied('invalid existing htaccess')
    for line in content.decode('utf-8').splitlines():
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        directive = line.split(None, 1)[0].lower()
        if directive not in {'<ifmodule', '</ifmodule>', 'php_value', 'php_flag'}:
            raise Denied('existing htaccess needs manual review')
    return content + REWRITE


def public_boundary(docfd, uid):
    """Refuse unexpected public files before creating a PHP entry point."""
    expected = {'.htaccess', '.user.ini', 'php.ini', '.well-known'}
    if set(os.listdir(docfd)) != expected:
        raise Denied('unexpected document root contents')
    for name in expected:
        info = os.stat(name, dir_fd=docfd, follow_symlinks=False)
        valid_kind = stat.S_ISDIR(info.st_mode) if name == '.well-known' else stat.S_ISREG(info.st_mode)
        if not valid_kind or info.st_uid != uid or info.st_mode & 0o022:
            raise Denied('unsafe document root content')


def create_new(dirfd, name, content, mode):
    fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode, dir_fd=dirfd)
    info = os.fstat(fd)
    try:
        os.fchmod(fd, mode)
        with os.fdopen(fd, 'wb') as out:
            out.write(content)
            out.flush()
            os.fsync(out.fileno())
    except BaseException:
        try:
            current = os.stat(name, dir_fd=dirfd, follow_symlinks=False)
            if (current.st_dev, current.st_ino) == (info.st_dev, info.st_ino):
                os.unlink(name, dir_fd=dirfd)
        except FileNotFoundError:
            pass
        raise
    os.fsync(dirfd)
    return (info.st_dev, info.st_ino)


def remove_owned(dirfd, name, inode, expected):
    try:
        fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=dirfd)
    except FileNotFoundError:
        return
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(stream.fileno())
        if ((info.st_dev, info.st_ino) != inode or not stat.S_ISREG(info.st_mode)
                or hashlib.sha256(stream.read(len(expected) + 1)).digest() != hashlib.sha256(expected).digest()):
            raise Denied('rollback target changed')
    os.unlink(name, dir_fd=dirfd)
    os.fsync(dirfd)


def replace_verified(dirfd, name, expected, replacement, mode):
    current, current_mode = checked_file(dirfd, name, UID, 65536)
    if current != expected or current_mode != mode:
        raise Denied('document root changed during switch')
    temp = '.finai-switch-' + secrets.token_hex(12)
    inode = create_new(dirfd, temp, replacement, mode)
    try:
        current, current_mode = checked_file(dirfd, name, UID, 65536)
        if current != expected or current_mode != mode:
            raise Denied('document root changed during switch')
        os.replace(temp, name, src_dir_fd=dirfd, dst_dir_fd=dirfd)
        os.fsync(dirfd)
    finally:
        remove_owned(dirfd, temp, inode, replacement)


def mkdir_private(parent, name, path):
    try:
        os.mkdir(name, 0o700, dir_fd=parent)
    except FileExistsError:
        pass
    return directory(path, UID, private=True)


def runtime_setup(private_fd, shared_fd):
    opened = []
    try:
        storage = mkdir_private(shared_fd, 'storage', SHARED / 'storage'); opened.append(storage)
        app = mkdir_private(storage, 'app', SHARED / 'storage/app'); opened.append(app)
        opened.append(mkdir_private(app, 'private', SHARED / 'storage/app/private'))
        framework = mkdir_private(storage, 'framework', SHARED / 'storage/framework'); opened.append(framework)
        cache = mkdir_private(framework, 'cache', SHARED / 'storage/framework/cache'); opened.append(cache)
        opened.append(mkdir_private(cache, 'data', SHARED / 'storage/framework/cache/data'))
        for name in ('sessions', 'views'):
            opened.append(mkdir_private(framework, name, SHARED / 'storage/framework' / name))
        opened.append(mkdir_private(storage, 'logs', SHARED / 'storage/logs'))
        runtime = mkdir_private(private_fd, 'runtime', PRIVATE / 'runtime'); opened.append(runtime)
        release_runtime = mkdir_private(runtime, COMMIT, PRIVATE / 'runtime' / COMMIT); opened.append(release_runtime)
        runtime_cache = mkdir_private(release_runtime, 'cache', PRIVATE / 'runtime' / COMMIT / 'cache')
        opened.append(runtime_cache)
        if os.listdir(runtime_cache):
            raise Denied('runtime cache must be empty for first activation')
    finally:
        for fd in reversed(opened):
            os.close(fd)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, message, headers, new_url):
        return None


def request(url, *, body=True):
    req = urllib.request.Request(url, method='GET', headers={'Accept': 'application/json', 'Cache-Control': 'no-store'})
    try:
        with urllib.request.build_opener(NoRedirect()).open(req, timeout=12) as response:
            return response.status, response.read(16385) if body else b'', response.headers.get('Location')
    except urllib.error.HTTPError as exc:
        try:
            return exc.code, exc.read(16385) if body else b'', exc.headers.get('Location')
        finally:
            exc.close()


def smoke(fetch=request):
    base = 'https://api.e-integrator.si'
    status, body, _ = fetch(base + '/up')
    if status != 200 or len(body) > 16384:
        raise Denied('API health check failed')
    status, body, _ = fetch(base + '/finai-api-build.json')
    if status != 200 or json.loads(body) != {'application': 'finai-ledger-api', 'commit': COMMIT}:
        raise Denied('API release marker failed')
    status, body, _ = fetch(base + '/api/readiness')
    if status != 200 or json.loads(body) != {'status': 'database-reachable'}:
        raise Denied('API database readiness failed')
    status, _, _ = fetch(base + '/api/me', body=False)
    if status != 401:
        raise Denied('anonymous API access not denied')
    for path in PRIVATE_PATHS:
        status, _, _ = fetch(base + path, body=False)
        if status not in {401, 403, 404, 410}:
            raise Denied('private path not denied')
    status, _, location = fetch('http://api.e-integrator.si/up', body=False)
    if status not in {301, 302, 307, 308} or location != base + '/up':
        raise Denied('HTTP redirect failed')


def activate(docfd, privatefd, recoveryfd, old, old_mode, php, pointer, run_smoke=smoke):
    """Stage new files, atomically switch rewrite, roll back on any failure."""
    new = safe_htaccess(old)
    backup_name = 'api-htaccess-' + datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + secrets.token_hex(6) + '.bak'
    create_new(recoveryfd, backup_name, old, 0o600)
    backup_data, _ = checked_file(recoveryfd, backup_name, UID, 65536, private=True)
    if backup_data != old:
        raise Denied('recovery point verification failed')
    pointer_inode = entry_inode = None
    switch_attempted = False
    try:
        pointer_inode = create_new(privatefd, 'active-release.json', pointer, 0o600)
        entry_inode = create_new(docfd, 'index.php', php, 0o644)
        switch_attempted = True
        replace_verified(docfd, '.htaccess', old, new, old_mode)
        run_smoke()
    except BaseException:
        try:
            if switch_attempted:
                current, current_mode = checked_file(docfd, '.htaccess', UID, 65536)
                if current == new and current_mode == old_mode:
                    replace_verified(docfd, '.htaccess', new, old, old_mode)
                elif current != old or current_mode != old_mode:
                    raise Denied('cannot safely restore changed htaccess')
            if entry_inode is not None:
                remove_owned(docfd, 'index.php', entry_inode, php)
            if pointer_inode is not None:
                remove_owned(privatefd, 'active-release.json', pointer_inode, pointer)
        except BaseException:
            print('FINAI_API_ROLLBACK=NO_GO')
            raise
        print('FINAI_API_ROLLBACK=PASS')
        raise
    return backup_name


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--snapshot-name', required=True)
    parser.add_argument('--snapshot-sha256', required=True)
    args = parser.parse_args()
    os.umask(0o077)
    opened = []
    try:
        identity()
        privatefd = directory(PRIVATE, UID, private=True); opened.append(privatefd)
        sharedfd = directory(SHARED, UID, private=True); opened.append(sharedfd)
        releasefd = directory(RELEASE, UID, private=True); opened.append(releasefd)
        recoveryfd = directory(RECOVERY, UID, private=True); opened.append(recoveryfd)
        docfd = directory(DOCROOT, UID); opened.append(docfd)
        checked_file(sharedfd, '.env', UID, 50000, private=True)
        prefix = 'finai-api-' + COMMIT[:12]
        checked_file(privatefd, prefix + '-package.tar.gz', UID, MAX_ARTIFACT, digest=ARCHIVE_SHA)
        manifest_bytes, _ = checked_file(privatefd, prefix + '-manifest.json', UID, MAX_ARTIFACT, digest=MANIFEST_SHA)
        count = verify_release(RELEASE, UID, json.loads(manifest_bytes))
        verify_snapshot(recoveryfd, UID, args.snapshot_name, args.snapshot_sha256)
        database_check()
        addresses = {row[4][0] for row in socket.getaddrinfo('api.e-integrator.si', 443,
                                                              family=socket.AF_INET, type=socket.SOCK_STREAM)}
        if addresses != {EXPECTED_IP}:
            raise Denied('unexpected DNS target')
        public_boundary(docfd, UID)
        old, old_mode = checked_file(docfd, '.htaccess', UID, 65536)
        safe_htaccess(old)
        for fd, name in ((privatefd, 'active-release.json'), (docfd, 'index.php'),
                         (docfd, 'finai-api-build.json')):
            try:
                os.stat(name, dir_fd=fd, follow_symlinks=False)
            except FileNotFoundError:
                continue
            raise Denied('unexpected existing deployment target')
        identity()
        runtime_setup(privatefd, sharedfd)
        pointer = (json.dumps({'archive_sha256': ARCHIVE_SHA, 'commit': COMMIT}, sort_keys=True) + '\n').encode('ascii')
        backup_name = activate(docfd, privatefd, recoveryfd, old, old_mode, wrapper(PRIVATE), pointer)
        print('FINAI_RELEASE_FILES_VERIFIED=' + str(count))
        print('FINAI_API_RELEASE=' + COMMIT)
        print('FINAI_API_HTACCESS_RECOVERY=' + str(RECOVERY / backup_name))
        print('FINAI_API_HEALTH=PASS')
        print('FINAI_API_DB_READINESS=PASS')
        print('FINAI_API_UNAUTHORIZED=PASS')
        print('FINAI_API_PRIVATE_BOUNDARY=PASS')
        print('FINAI_API_HTTPS_REDIRECT=PASS')
        print('FINAI_API_AUTH_RELEASE=DISABLED')
        print('FINAI_API_ACTIVATION=PASS')
    except (Denied, OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError, urllib.error.URLError):
        raise SystemExit('FINAI_API_ACTIVATION=NO_GO; inspect backup and public state before retry') from None
    finally:
        for fd in reversed(opened):
            os.close(fd)


if __name__ == '__main__':
    main()
