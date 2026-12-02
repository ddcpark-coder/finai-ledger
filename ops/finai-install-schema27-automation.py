#!/usr/bin/env python3
"""Operator-only installation of the CI-pinned schema-27 automation candidate.
No database changes, migrations, SSH key edits, public configuration or release switch.
"""
import ast
import fcntl
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import pwd
import re
import socket
import stat
import subprocess
import sys
import zipfile

sys.dont_write_bytecode=True
HOME=Path('/home/einteg86')
PRIVATE=HOME/'finai-laravel-private'
ROOT=HOME/'finai-deploy'
OLD=PRIVATE/'automation-v1'
NEW=PRIVATE/'automation-v2'
GATE='finai-isolated-ssh-gate.py'
ZIP='finai-schema27-automation-candidate.zip'
ZIP_SHA='e2ed3ccf4c91a8d3ed0d012b3a6df2ce1e049f98d1d258252ba66cbefa8beece'
COMMIT='47665d39e58115d367d6b3a4db60002458927216'
ARCHIVE='d98fc0481b7c66e26a5bf83faec8cc34fc0b19eb6bb49e849ec933fff5bb7797'
MANIFEST='acf2d9a2cafb9aa44c29c91acc6fda355dd63fa122c5bad0db31c606fad195b8'
BACKUP='api-pointer-20261202T133022Z-4f98295233cd.json'
OLD_COMMIT='ff9c712238d810a021ce4f2aee4eb8d65e2ab37b'
OLD_ARCHIVE='a98a4890f71b4f8a47e44e9c89acc0b938c622c56a5fc6ef4c760f7270593b9b'
UID=1256
PINS={
    'finai-api-automation.py':'cd6fe86906bb9c4ac03b8434759c923114fc3dbc',
    'finai-next44-activate-api.py':'4681e143ffff4bc6d919a515e508962cc1d52b9d',
    'finai-next45-api-switch.py':'7f860efdba03bf51c83229a65f5bb7b64863c570',
    'finai-laravel-release.py':'998cd704fbdc11b48b9a8b548827601a94bfef1a',
    'finai-next44-db-snapshot.py':'4c18bfd1c3a3e3e06a7cc32153c70fa9c9f11cd0',
}
OLD_GATE='6758f0b0722590e97da091d0bb8abae8afbea08c'
NEW_GATE='313246753ebbc81131d7c18ebca01b13e1b44196'
FILES={"automation-v2/finai-api-automation.py":{"git_blob":"84fe19b3c62dd777a0853997a3de9ec993c5d253","sha256":"5a4406b4e688b9d881956f570eb69dbea015872db72ac83b7d3c38fd98548bc9"},"automation-v2/finai-laravel-release.py":{"git_blob":"998cd704fbdc11b48b9a8b548827601a94bfef1a","sha256":"7a2e132edc3deda75b183847778ec121b7dad38b7a6b9067fc0e74c175b59648"},"automation-v2/finai-next44-activate-api.py":{"git_blob":"7ba2a91bce8aa7642d5a6e478717e6134741581c","sha256":"b1e1ece118680ca369cf0f9d7a7470ada8e53abe180ea45a793f750944d5c397"},"automation-v2/finai-next44-db-snapshot.py":{"git_blob":"4b4338ef8542266e62ae89473139380afffb1db2","sha256":"648688286aed290e88d670a703137094db6052698d6958936f2cce94d8a53237"},"automation-v2/finai-next45-api-switch.py":{"git_blob":"7f860efdba03bf51c83229a65f5bb7b64863c570","sha256":"a2e38ce89396a12432c463fc255de25da9c8ddb513d88c56189c63b040311bc1"},"finai-isolated-ssh-gate.py":{"git_blob":"313246753ebbc81131d7c18ebca01b13e1b44196","sha256":"771e91079c95fc37604154e07a4c58ca0fc1c4af80e55464c722f0a55cda9cff"}}

class Stop(Exception): pass
def require(ok):
    if not ok: raise Stop('installation refused')
def sha(data): return hashlib.sha256(data).hexdigest()
def blob(data): return hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest()

def validate_zip(raw):
    require(sha(raw)==ZIP_SHA)
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        entries=z.infolist()
        require(len(entries)==len(FILES)+1 and set(x.filename for x in entries)==set(FILES)|{'manifest.json'})
        require(all(not x.is_dir() and x.file_size<=100000 and not x.flag_bits&1
            and stat.S_IFMT(x.external_attr>>16) in (0,stat.S_IFREG) for x in entries))
        manifest=json.loads(z.read('manifest.json'))
        require(manifest=={'schema':27,'files':FILES})
        data={name:z.read(name) for name in FILES}
    for name,value in data.items():
        require(sha(value)==FILES[name]['sha256'] and blob(value)==FILES[name]['git_blob'])
        ast.parse(value)
    return data

def verify_gate_delta(old,new,modules):
    expected=old.decode().replace(' / "automation-v1"',' / "automation-v2"')
    for name,pin in PINS.items():
        require(expected.count(pin)==1)
        expected=expected.replace(pin,blob(modules['automation-v2/'+name]))
    require(blob(old)==OLD_GATE and blob(new)==NEW_GATE and expected.encode()==new)

def directory(path,private=True):
    require(path.resolve(strict=True)==path)
    m=path.lstat()
    # Only the existing deployment root may be traverse-only (0711).
    # All secret-bearing directories retain private permissions.
    allowed_modes={0o700,0o711} if path==ROOT and not private else {0o700}
    require(stat.S_ISDIR(m.st_mode) and m.st_uid==UID and stat.S_IMODE(m.st_mode) in allowed_modes
        and not any(k.startswith('system.posix_acl') for k in os.listxattr(path,follow_symlinks=False)))
    fd=os.open(path,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
    s=os.fstat(fd)
    if ((m.st_dev,m.st_ino)!=(s.st_dev,s.st_ino) or s.st_uid!=UID
            or not stat.S_ISDIR(s.st_mode) or stat.S_IMODE(s.st_mode) not in allowed_modes):
        os.close(fd);raise Stop('directory changed')
    return fd

def read(fd,name,mode=None,limit=1000000):
    require(re.fullmatch(r'[A-Za-z0-9_.-]+',name) and name not in ('.','..'))
    with os.fdopen(os.open(name,os.O_RDONLY|os.O_NOFOLLOW,dir_fd=fd),'rb') as f:
        m=os.fstat(f.fileno())
        require(stat.S_ISREG(m.st_mode) and m.st_uid==UID and m.st_nlink==1 and not m.st_mode&0o077
            and (mode is None or stat.S_IMODE(m.st_mode)==mode) and m.st_size<=limit)
        data=f.read(limit+1)
        require(len(data)<=limit)
        return data

def load(path):
    spec=importlib.util.spec_from_file_location(path.stem,path)
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    return module

def install_modules(a,privatefd,modules):
    # No overwrite of v1, no reuse of unverified v2. Preserve partial files for diagnosis.
    if not os.path.lexists(NEW):
        os.mkdir('automation-v2',mode=0o700,dir_fd=privatefd)
        os.fsync(privatefd)
        fd=directory(NEW)
        try:
            for name in PINS:
                a.create_new(fd,name,modules['automation-v2/'+name],0o600)
        finally: os.close(fd)
    fd=directory(NEW)
    try:
        require(set(os.listdir(fd))==set(PINS))
        for name in PINS:
            require(read(fd,name,0o600)==modules['automation-v2/'+name])
    finally: os.close(fd)

def check_key(sshfd):
    content=read(sshfd,'authorized_keys',0o600)
    prefix='restrict,command="'+str(ROOT/GATE)+'" ssh-ed25519 '
    lines=content.decode().splitlines()
    matches=[line for line in lines if line.startswith(prefix)]
    require(len(matches)==1 and matches[0].endswith(' finai-dedicated-deploy'))
    return sha(content)

def replace_gate(a,rootfd,old,new,postcheck):
    """Replace only the pinned file; restore on failed in-lock verification."""
    try:
        a.replace_verified(rootfd,GATE,old,new,0o700)
        require(read(rootfd,GATE,0o700)==new)
        postcheck()
    except BaseException:
        observed=read(rootfd,GATE,0o700)
        if observed==new:
            a.replace_verified(rootfd,GATE,new,old,0o700)
        require(read(rootfd,GATE,0o700)==old)
        print('FINAI_AUTOMATION_V2_ROLLBACK=PASS',flush=True)
        raise

def status_check():
    r=subprocess.run([sys.executable,'-I','-B',str(ROOT/GATE)],
        env={'HOME':str(HOME),'PATH':'/usr/bin:/bin','LANG':'C','SSH_ORIGINAL_COMMAND':'finai:api:status:v1'},
        stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=30,check=True)
    require(set(r.stdout.decode('ascii').splitlines())=={'FINAI_API_GATE=v1','active_commit='+COMMIT,'active_archive='+ARCHIVE})

def main():
    phase='identity';fds=[];locked=False;switched=False
    try:
        require(not sys.argv[1:] and os.getuid()==UID and os.geteuid()==UID and os.getegid()==1259
            and os.getgroups()==[1259] and os.environ.get('HOME')==str(HOME)
            and pwd.getpwuid(UID).pw_name=='einteg86'
            and Path(pwd.getpwuid(UID).pw_dir)==HOME and socket.gethostname().split('.')[0]=='lcp-86'
            and Path('/var/.cagefs/.cagefs.token').exists())
        os.umask(0o077)
        phase='deploy_directory'
        rootfd=directory(ROOT,private=False);fds.append(rootfd)
        phase='private_directory'
        privatefd=directory(PRIVATE);fds.append(privatefd)
        phase='automation_v1_directory'
        oldfd=directory(OLD);fds.append(oldfd)
        phase='ssh_directory'
        sshfd=directory(HOME/'.ssh');fds.append(sshfd)
        phase='lock'
        lock=os.open('.finai-gate.lock',os.O_RDWR|os.O_NOFOLLOW,dir_fd=rootfd);fds.append(lock)
        m=os.fstat(lock)
        require(stat.S_ISREG(m.st_mode) and m.st_uid==UID and m.st_nlink==1 and stat.S_IMODE(m.st_mode)==0o600)
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB);locked=True
        phase='integrity'
        old_gate=read(rootfd,GATE,0o700)
        require(blob(old_gate)==OLD_GATE)
        for name,pin in PINS.items():
            require(blob(read(oldfd,name,0o600))==pin)
        candidate=validate_zip(read(privatefd,ZIP,limit=1000000))
        verify_gate_delta(old_gate,candidate[GATE],candidate)
        key_sha=check_key(sshfd)
        a=load(OLD/'finai-next44-activate-api.py');a.identity()
        oldgate=load(ROOT/GATE)
        user=pwd.getpwuid(UID)
        try: shared_uid=pwd.getpwnam('laskot48').pw_uid
        except KeyError: shared_uid=None
        oldgate.require_target_identity(user,UID,HOME)
        oldgate.require_dedicated_identity(user,UID,HOME,shared_uid)
        oldgate.require_cagefs(oldgate.CAGEFS_TOKEN)
        require(read(privatefd,'ALLOW_API_AUTOMATION',0o600)==b'FINAI_API_AUTOMATION_APPROVED=v1\n')
        phase='release'
        current=read(privatefd,'active-release.json',0o600)
        require(json.loads(current)=={'commit':COMMIT,'archive_sha256':ARCHIVE})
        recovery=a.directory(a.RECOVERY,UID,private=True);fds.append(recovery)
        require(json.loads(read(recovery,BACKUP,0o600))=={'commit':OLD_COMMIT,'archive_sha256':OLD_ARCHIVE})
        a.COMMIT,a.ARCHIVE_SHA=COMMIT,ARCHIVE
        a.RELEASE=PRIVATE/('release-'+COMMIT+'-'+ARCHIVE[:12])
        fds.append(a.directory(a.RELEASE,UID,private=True))
        shared=a.directory(a.SHARED,UID,private=True);fds.append(shared)
        a.checked_file(shared,'.env',UID,50000,private=True)
        prefix='finai-api-'+COMMIT[:12]
        raw,_=a.checked_file(privatefd,prefix+'-manifest.json',UID,a.MAX_ARTIFACT,private=True,digest=MANIFEST)
        a.checked_file(privatefd,prefix+'-package.tar.gz',UID,a.MAX_ARTIFACT,private=True,digest=ARCHIVE)
        manifest=json.loads(raw)
        package=load(OLD/'finai-laravel-release.py')
        package.verify(PRIVATE/(prefix+'-package.tar.gz'),manifest,expected_commit=COMMIT)
        a.verify_release(a.RELEASE,UID,manifest)
        print('FINAI_AUTOMATION_V2_RELEASE_INTEGRITY=PASS',flush=True)
        phase='candidate_modules'
        install_modules(a,privatefd,candidate)
        newa=load(NEW/'finai-next44-activate-api.py')
        newa.COMMIT,newa.ARCHIVE_SHA,newa.RELEASE=COMMIT,ARCHIVE,a.RELEASE
        newa.identity()
        api=load(NEW/'finai-api-automation.py')
        api.same_schema(manifest,manifest)
        phase='database'
        newa.database_check()
        print('FINAI_SCHEMA27_AND_RUNTIME_GRANTS=PASS',flush=True)
        phase='boundary'
        doc=a.directory(a.DOCROOT,UID);fds.append(doc)
        switch=load(NEW/'finai-next45-api-switch.py')
        backups=[n for n in os.listdir(recovery) if re.fullmatch(r'api-htaccess-\d{8}T\d{6}Z-[0-9a-f]{12}\.bak',n)]
        require(len(backups)==1)
        switch.active_public_boundary(doc,recovery,backups[0])
        addresses={r[4][0] for r in socket.getaddrinfo('api.e-integrator.si',443,family=socket.AF_INET,type=socket.SOCK_STREAM)}
        require(addresses=={a.EXPECTED_IP})
        newa.smoke()
        phase='gate_backup'
        backup='schema27-old-gate-'+OLD_GATE+'.py'
        try: a.create_new(recovery,backup,old_gate,0o600)
        except FileExistsError: pass
        require(read(recovery,backup,0o600)==old_gate)
        require(read(rootfd,GATE,0o700)==old_gate and read(privatefd,'active-release.json',0o600)==current
            and check_key(sshfd)==key_sha)
        phase='gate_switch'
        def verify_unchanged():
            require(check_key(sshfd)==key_sha and read(privatefd,'active-release.json',0o600)==current)
        replace_gate(a,rootfd,old_gate,candidate[GATE],verify_unchanged)
        switched=True
        # The real forced command takes this same lock. Release first; status is read only.
        fcntl.flock(lock,fcntl.LOCK_UN);locked=False
        phase='restricted_status'
        try:
            status_check()
        except BaseException:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB);locked=True
            require(read(rootfd,GATE,0o700)==candidate[GATE] and read(privatefd,'active-release.json',0o600)==current
                and check_key(sshfd)==key_sha)
            a.replace_verified(rootfd,GATE,candidate[GATE],old_gate,0o700)
            require(read(rootfd,GATE,0o700)==old_gate)
            switched=False
            print('FINAI_AUTOMATION_V2_ROLLBACK=PASS',flush=True)
            raise
        print('FINAI_AUTOMATION_V2_STATUS=PASS')
        print('FINAI_AUTOMATION_V2_GATE_BACKUP='+backup)
        print('FINAI_SSH_KEYS=UNCHANGED')
        print('FINAI_DB_SCHEMA=UNCHANGED')
        print('FINAI_ACTIVE_API=UNCHANGED')
        print('FINAI_AUTOMATION_V2_INSTALL=PASS')
    except Exception:
        print('FINAI_AUTOMATION_V2_INSTALL=NO_GO')
        print('FINAI_FAILED_PHASE='+phase)
        if switched: print('FINAI_GATE_MAY_BE_V2=YES')
        print('FINAI_DO_NOT_RETRY_BLINDLY=YES')
        return 64
    finally:
        if locked: fcntl.flock(lock,fcntl.LOCK_UN)
        for fd in reversed(fds): os.close(fd)
    return 0
if __name__=='__main__': sys.exit(main())
