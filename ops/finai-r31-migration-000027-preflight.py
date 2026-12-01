#!/usr/bin/env python3
"""Operator-only preflight for the staged 000027 release. No DDL, pointer, or gate changes."""
import fcntl
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import sys

sys.dont_write_bytecode = True
HOME = Path('/home/einteg86')
PRIVATE = HOME / 'finai-laravel-private'
TOOLS = PRIVATE / 'automation-v1'
CANDIDATE = '47665d39e58115d367d6b3a4db60002458927216'
ARCHIVE = 'd98fc0481b7c66e26a5bf83faec8cc34fc0b19eb6bb49e849ec933fff5bb7797'
MANIFEST = 'acf2d9a2cafb9aa44c29c91acc6fda355dd63fa122c5bad0db31c606fad195b8'
MIGRATION = 'database/migrations/2026_12_01_000027_create_company_document_approval_policies.php'
MIGRATION_SHA = '1f8d22c5173a37eb26b76ec73066146af9ab847bd61ae31a3d1f706ccfd4cff3'
PINS = {
    'finai-api-automation.py': 'cd6fe86906bb9c4ac03b8434759c923114fc3dbc',
    'finai-next44-activate-api.py': '4681e143ffff4bc6d919a515e508962cc1d52b9d',
    'finai-next45-api-switch.py': '7f860efdba03bf51c83229a65f5bb7b64863c570',
    'finai-laravel-release.py': '998cd704fbdc11b48b9a8b548827601a94bfef1a',
    'finai-next44-db-snapshot.py': '4c18bfd1c3a3e3e06a7cc32153c70fa9c9f11cd0',
}
SHA = re.compile('[0-9a-f]{64}')
COMMIT = re.compile('[0-9a-f]{40}')

class Denied(Exception):
    pass

def require(condition):
    if not condition:
        raise Denied('preflight refused')

def sha(data):
    return hashlib.sha256(data).hexdigest()

def blob(data):
    return hashlib.sha1(b'blob '+str(len(data)).encode('ascii')+b'\0'+data).hexdigest()

def migration_map(manifest):
    rows = [r for r in manifest['files'] if r['path'].startswith('database/migrations/')]
    require(all(re.fullmatch(r'database/migrations/[0-9_]+[a-z][a-z0-9_]*\.php', r['path'])
                and SHA.fullmatch(r['sha256']) for r in rows))
    result = {r['path']: r['sha256'] for r in rows}
    require(len(result) == len(rows))
    return result

def verify_delta(old, new):
    before, after = migration_map(old), migration_map(new)
    require(len(before) == 26 and len(after) == 27 and MIGRATION not in before)
    require(after == {**before, MIGRATION: MIGRATION_SHA})
    return sorted(Path(p).stem for p in before)

def private_dir(path):
    info = path.lstat()
    require(path.resolve(strict=True) == path and stat.S_ISDIR(info.st_mode)
            and info.st_uid == 1256 and not info.st_mode & 0o077)

def load_pinned(name):
    # All modules checked before any of their code executes; no repo download on host.
    p = TOOLS / name
    spec = importlib.util.spec_from_file_location(name, p)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

def check_modules():
    for path in (PRIVATE, TOOLS):
        private_dir(path)
    for name,pin in PINS.items():
        fd = os.open(TOOLS/name, os.O_RDONLY|os.O_NOFOLLOW)
        with os.fdopen(fd,'rb') as f:
            info = os.fstat(f.fileno())
            require(stat.S_ISREG(info.st_mode) and info.st_uid==1256
                    and info.st_nlink==1 and not info.st_mode&0o077 and info.st_size<=1000000)
            require(blob(f.read(1000001)) == pin)

PHP_NAMES = r'''
try {
    require $argv[1].'/vendor/autoload.php';
    $v=Dotenv\Dotenv::createImmutable($argv[2])->load();
    if (($v['DB_CONNECTION']??'')!=='mysql'||($v['DB_HOST']??'')!=='localhost'
        ||($v['DB_PORT']??'')!=='3306'||($v['DB_DATABASE']??'')!=='einteg86_finai_dev'
        ||($v['DB_USERNAME']??'')!=='einteg86_fapi'||!isset($v['DB_PASSWORD'])) exit(1);
    $pdo=new PDO('mysql:host=localhost;port=3306;dbname=einteg86_finai_dev;charset=utf8mb4',
        'einteg86_fapi',$v['DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='einteg86_finai_dev'
        ||$pdo->query('SELECT CURRENT_USER()')->fetchColumn()!=='einteg86_fapi@localhost') exit(1);
    echo json_encode($pdo->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),JSON_THROW_ON_ERROR);
} catch(Throwable $e) {exit(1);}
'''

def main():
    phase = 'identity'
    fds = []
    try:
        require(not sys.argv[1:] and os.getuid()==1256 and os.geteuid()==1256
                and os.getegid()==1259 and os.getgroups()==[1259]
                and os.environ.get('HOME')==str(HOME) and socket.gethostname().split('.')[0]=='lcp-86'
                and Path('/var/.cagefs/.cagefs.token').exists())
        os.umask(0o077)
        phase = 'pinned_modules'
        check_modules()
        a=load_pinned('finai-next44-activate-api.py')
        snapshot=load_pinned('finai-next44-db-snapshot.py')
        package=load_pinned('finai-laravel-release.py')
        switch=load_pinned('finai-next45-api-switch.py')
        automation=load_pinned('finai-api-automation.py')
        a.identity()
        snapshot.preflight_identity()
        phase = 'lock'
        root=HOME/'finai-deploy'
        rootfd=a.directory(root,a.UID);fds.append(rootfd)
        lock=os.open('.finai-gate.lock',os.O_RDWR|os.O_NOFOLLOW,dir_fd=rootfd);fds.append(lock)
        info=os.fstat(lock)
        require(stat.S_ISREG(info.st_mode) and info.st_uid==1256
                and info.st_nlink==1 and not info.st_mode&0o077)
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        phase = 'paths'
        private=a.directory(PRIVATE,a.UID,private=True);fds.append(private)
        shared=a.directory(a.SHARED,a.UID,private=True);fds.append(shared)
        incoming=a.directory(PRIVATE/'incoming',a.UID,private=True);fds.append(incoming)
        recovery=a.directory(a.RECOVERY,a.UID,private=True);fds.append(recovery)
        doc=a.directory(a.DOCROOT,a.UID);fds.append(doc)
        _,mode=a.checked_file(shared,'.env',a.UID,50000,private=True)
        require(mode==0o600)
        phase='old_release'
        p=automation.pointer(a,private)
        old,oldsha=p['commit'],p['archive_sha256']
        require(COMMIT.fullmatch(old) and SHA.fullmatch(oldsha) and old!=CANDIDATE)
        a.COMMIT,a.ARCHIVE_SHA=old,oldsha
        a.RELEASE=PRIVATE/('release-'+old+'-'+oldsha[:12])
        fds.append(a.directory(a.RELEASE,a.UID,private=True))
        prefix='finai-api-'+old[:12]
        old_bytes,_=a.checked_file(private,prefix+'-manifest.json',a.UID,a.MAX_ARTIFACT,private=True)
        a.checked_file(private,prefix+'-package.tar.gz',a.UID,a.MAX_ARTIFACT,private=True,digest=oldsha)
        old_manifest=json.loads(old_bytes)
        package.verify(PRIVATE/(prefix+'-package.tar.gz'),old_manifest,expected_commit=old)
        a.verify_release(a.RELEASE,a.UID,old_manifest)
        phase='candidate_release'
        prefix='finai-api-'+CANDIDATE[:12]
        new_bytes,_=a.checked_file(incoming,prefix+'-manifest.json',a.UID,a.MAX_ARTIFACT,private=True,digest=MANIFEST)
        a.checked_file(incoming,prefix+'-package.tar.gz',a.UID,a.MAX_ARTIFACT,private=True,digest=ARCHIVE)
        new_manifest=json.loads(new_bytes)
        archive=PRIVATE/'incoming'/(prefix+'-package.tar.gz')
        automation.bounded_archive(archive)
        package.verify(archive,new_manifest,expected_commit=CANDIDATE)
        names=verify_delta(old_manifest,new_manifest)
        phase='public_boundary'
        backups=[n for n in os.listdir(recovery) if re.fullmatch(r'api-htaccess-\d{8}T\d{6}Z-[0-9a-f]{12}\.bak',n)]
        require(len(backups)==1)
        switch.active_public_boundary(doc,recovery,backups[0])
        addresses={r[4][0] for r in socket.getaddrinfo('api.e-integrator.si',443,family=socket.AF_INET,type=socket.SOCK_STREAM)}
        require(addresses=={a.EXPECTED_IP})
        a.smoke()
        phase='database'
        a.database_check()
        snapshot.COMMIT,snapshot.ARCHIVE_SHA,snapshot.RELEASE=old,oldsha,a.RELEASE
        data=snapshot.load_database_metadata()
        result=subprocess.run([a.PHP,'-r',PHP_NAMES,str(a.RELEASE),str(a.SHARED)],
            stdout=subprocess.PIPE,stderr=subprocess.PIPE,check=True,timeout=20,
            env={'PATH':'/usr/bin:/bin','HOME':str(HOME),'LANG':'C'})
        require(len(result.stdout)<20000 and json.loads(result.stdout)==names
                and 'company_document_approval_policies' not in data['tables'])
        print('FINAI_000027_PREFLIGHT=PASS',flush=True)
        print('FINAI_ACTIVE_COMMIT='+old,flush=True)
        print('FINAI_ACTIVE_ARCHIVE_SHA256='+oldsha,flush=True)
        print('FINAI_ACTIVE_MANIFEST_SHA256='+sha(old_bytes),flush=True)
        print('FINAI_CANDIDATE_COMMIT='+CANDIDATE,flush=True)
        print('FINAI_MIGRATION_DELTA=000027_ONLY',flush=True)
        print('FINAI_DB_BASELINE=122_TABLES_26_MIGRATIONS',flush=True)
        phase='snapshot'
        a.identity()
        name,digest,size=snapshot.export_snapshot(recovery,a.UID,data['password'],data['tables'])
        del data
        a.verify_snapshot(recovery,a.UID,name,digest)
        print('FINAI_DB_SNAPSHOT=PASS')
        print('FINAI_DB_SNAPSHOT_NAME='+name)
        print('FINAI_DB_SNAPSHOT_SHA256='+digest)
        print('FINAI_DB_SNAPSHOT_BYTES='+str(size))
        print('FINAI_DB_RESTORE=NOT_TESTED_ON_HOST')
        print('FINAI_000027_DDL=NOT_RUN')
        print('FINAI_000027_POINTER=UNCHANGED')
        print('FINAI_000027_PREPARATION=PASS')
    except Exception:
        print('FINAI_000027_PREPARATION=NO_GO')
        print('FINAI_FAILED_PHASE='+phase)
        return 64
    finally:
        for fd in reversed(fds):
            os.close(fd)
    return 0

if __name__=='__main__':
    sys.exit(main())
