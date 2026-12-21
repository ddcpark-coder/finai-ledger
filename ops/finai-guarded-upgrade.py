#!/usr/bin/env python3
"""Schema 27, V2 -> guarded V3. Operator only. No deployment or SSH key changes."""
import ast
import fcntl
import hashlib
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
import types
import zipfile

sys.dont_write_bytecode = True
HERE = Path(__file__).absolute().parent
BASE = '1cc2e56a393ab270dcca31f0792c729040a5842f'
ARCHIVE = '8c332e960f9c505e4d6fbbd1a3012e4fd26047415be4d57df31a397faab76d92'
MANIFEST = '591606a44fe78cdaeb6ff3bac55f08df893bee04aaae9a32665a99bc11508c04'
LEGACY = '4be96fe19207e2288e5ec87359959de692e4bc36192ec941f565ae233f29ab5e'
BUNDLE = '35a925b62e54bfc928efa3f22ea9bfb062afe19b98ace9ed82f620ca0e033faf'
GATE = 'finai-isolated-ssh-gate.py'
API = 'finai-api-automation.py'
NEW = 'automation-v3'
OLD = 'automation-v2'

def require(ok):
    if not ok:
        raise ValueError('incompatible guarded upgrade')

def sha(data):
    return hashlib.sha256(data).hexdigest()

def verified_module(path, data, expected):
    require(sha(data) == expected)
    module = types.ModuleType(path.stem)
    module.__file__ = str(path)
    exec(compile(data, str(path), 'exec'), module.__dict__)
    return module

def legacy():
    path = HERE / 'finai-install-schema27-automation.py'
    require(path.resolve(strict=True) == path)
    return verified_module(path, path.read_bytes(), LEGACY)

def build():
    """Offline CI only. No host paths or inputs."""
    v2 = legacy()
    builder = v2.load(HERE / 'finai-build-schema27-automation.py')
    files = builder.build(HERE, guarded=True)
    require(set(files) == set(v2.FILES))
    for k, data in files.items():
        if k not in (GATE, OLD+'/'+API):
            require(sha(data) == v2.FILES[k]['sha256'])
    require(files[GATE].count(b' / "automation-v2"') == 1)
    files[GATE] = files[GATE].replace(b' / "automation-v2"', b' / "automation-v3"')
    files = {k.replace(OLD+'/', NEW+'/'):v for k,v in files.items()}
    manifest = {'from':OLD, 'to':NEW, 'schema':27, 'active_commit':BASE,
                'active_archive':ARCHIVE, 'active_manifest':MANIFEST,
                'files':{name:sha(data) for name,data in files.items()}}
    files['manifest.json'] = (json.dumps(manifest, sort_keys=True, indent=2)+'\n').encode()
    buf = io.BytesIO()
    with zipfile.ZipFile(buf,'w',compression=zipfile.ZIP_STORED) as out:
        for name,data in sorted(files.items()):
            info = zipfile.ZipInfo(name, (2026,12,21,0,0,0))
            info.create_system = 3
            info.external_attr = (stat.S_IFREG | 0o600) << 16
            out.writestr(info,data)
    return buf.getvalue()

def decode(raw, v2):
    require(sha(raw) == BUNDLE)
    names = {p.replace(OLD+'/',NEW+'/') for p in v2.FILES}
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        require(sorted(z.namelist()) == sorted(names | {'manifest.json'}))
        files = {name:z.read(name) for name in names}
        require(json.loads(z.read('manifest.json')) == {
            'from':OLD,'to':NEW,'schema':27,'active_commit':BASE,'active_archive':ARCHIVE,
            'active_manifest':MANIFEST,'files':{name:sha(data) for name,data in files.items()}})
    for data in files.values():
        ast.parse(data)
    return files

def check_transition(v2, old, candidate):
    require(set(old) == set(v2.FILES))
    require(all(sha(v)==v2.FILES[k]['sha256'] for k,v in old.items()))
    transport = candidate[NEW+'/'+API]
    require(b'FINAI_API_STAGE_GUARD=db-recovery-v1' in transport)
    previous = v2.blob(old[OLD+'/'+API]).encode()
    require(old[GATE].count(previous)==1 and old[GATE].count(b' / "automation-v2"')==1)
    expected = old[GATE].replace(previous, v2.blob(transport).encode()).replace(
        b' / "automation-v2"', b' / "automation-v3"')
    require(candidate[GATE] == expected)
    for name in v2.PINS:
        if name != API:
            require(old[OLD+'/'+name] == candidate[NEW+'/'+name])

def check_pointer(data):
    require(json.loads(data) == {'commit':BASE, 'archive_sha256':ARCHIVE})

def transition(raw, install):
    # The package arrives on stdin. The operator must independently verify
    # these scripts against reviewed repository bytes before invoking them.
    require(sys.flags.isolated and os.getuid()==os.geteuid()==1256 and
            os.getegid()==1259 and os.getgroups()==[1259])
    v2 = legacy()
    files = decode(raw,v2)
    user = pwd.getpwuid(v2.UID)
    require(user.pw_name=='einteg86' and Path(user.pw_dir)==v2.HOME
            and os.environ.get('HOME')==str(v2.HOME)
            and socket.gethostname().split('.')[0]=='lcp-86')
    os.umask(0o077)
    opened = []
    def keep(fd):
        opened.append(fd)
        return fd
    try:
        root = keep(v2.directory(v2.ROOT, private=False))
        private = keep(v2.directory(v2.PRIVATE))
        source = keep(v2.directory(v2.PRIVATE/OLD))
        ssh = keep(v2.directory(v2.HOME/'.ssh'))
        lock = keep(os.open('.finai-gate.lock', os.O_RDONLY|os.O_NOFOLLOW, dir_fd=root))
        m = os.fstat(lock)
        require(stat.S_ISREG(m.st_mode) and m.st_nlink==1 and m.st_uid==v2.UID and stat.S_IMODE(m.st_mode)==0o600)
        fcntl.flock(lock, fcntl.LOCK_EX|fcntl.LOCK_NB)
        old = {OLD+'/'+n:v2.read(source,n,0o600) for n in v2.PINS}
        old[GATE] = v2.read(root,GATE,0o700)
        check_transition(v2,old,files)
        gate = verified_module(v2.ROOT/GATE,old[GATE],v2.FILES[GATE]['sha256'])
        try:
            shared_uid = pwd.getpwnam('laskot48').pw_uid
        except KeyError:
            shared_uid = None
        gate.require_target_identity(user,v2.UID,v2.HOME)
        gate.require_dedicated_identity(user,v2.UID,v2.HOME,shared_uid)
        gate.require_cagefs(gate.CAGEFS_TOKEN)
        keys = v2.check_key(ssh)
        require(v2.read(private,'ALLOW_API_AUTOMATION',0o600)==b'FINAI_API_AUTOMATION_APPROVED=v1\n')
        current = v2.read(private,'active-release.json',0o600)
        check_pointer(current)
        # Reuse reviewed core modules. No import from editable search paths.
        def core(name):
            key = OLD+'/'+name
            return verified_module(v2.PRIVATE/key,old[key],v2.FILES[key]['sha256'])
        a = core('finai-next44-activate-api.py')
        a.identity()
        a.COMMIT,a.ARCHIVE_SHA,a.MANIFEST_SHA = BASE,ARCHIVE,MANIFEST
        a.RELEASE = v2.PRIVATE/('release-'+BASE+'-'+ARCHIVE[:12])
        keep(a.directory(a.RELEASE,a.UID,private=True))
        shared = keep(a.directory(a.SHARED,a.UID,private=True))
        a.checked_file(shared,'.env',a.UID,50000,private=True)
        recovery = keep(a.directory(a.RECOVERY,a.UID,private=True))
        doc = keep(a.directory(a.DOCROOT,a.UID))
        backups = [n for n in os.listdir(recovery) if re.fullmatch(r'api-htaccess-\d{8}T\d{6}Z-[0-9a-f]{12}\.bak',n)]
        require(len(backups)==1)
        core('finai-next45-api-switch.py').active_public_boundary(doc,recovery,backups[0])
        prefix = 'finai-api-'+BASE[:12]
        encoded = v2.read(private,prefix+'-manifest.json',0o600,limit=a.MAX_ARTIFACT)
        require(sha(encoded)==MANIFEST)
        manifest = json.loads(encoded)
        archive = prefix+'-package.tar.gz'
        require(sha(v2.read(private,archive,0o600,limit=a.MAX_ARTIFACT))==ARCHIVE)
        core('finai-laravel-release.py').verify(v2.PRIVATE/archive,manifest,expected_commit=BASE)
        a.verify_release(a.RELEASE,a.UID,manifest)
        candidate = files[NEW+'/'+API]
        helper = verified_module(v2.PRIVATE/NEW/API,candidate,'bf33cccae2a57feffab623aa5699f65475cac1749b0d18afdd7eba09ca07d088')
        helper.same_schema(manifest,manifest)
        a.database_check()
        require({r[4][0] for r in socket.getaddrinfo('api.e-integrator.si',443,family=socket.AF_INET,
                type=socket.SOCK_STREAM)}=={a.EXPECTED_IP})
        a.smoke()
        def unchanged():
            require(v2.read(private,'ALLOW_API_AUTOMATION',0o600)==b'FINAI_API_AUTOMATION_APPROVED=v1\n')
            require(sha(v2.read(private,prefix+'-manifest.json',0o600,limit=a.MAX_ARTIFACT))==MANIFEST)
            require(v2.read(private,'active-release.json',0o600)==current and v2.check_key(ssh)==keys)
            for name in v2.PINS:
                require(v2.read(source,name,0o600)==old[OLD+'/'+name])
        unchanged()
        require(v2.read(root,GATE,0o700)==old[GATE])
        if os.path.lexists(v2.PRIVATE/NEW):
            target = keep(v2.directory(v2.PRIVATE/NEW))
            require(set(os.listdir(target))==set(v2.PINS))
            for name in v2.PINS:
                require(v2.read(target,name,0o600)==files[NEW+'/'+name])
        else:
            target = None
        print('FINAI_GUARDED_PREFLIGHT=PASS',flush=True)
        if not install:
            return
        backup = 'before-guarded-'+sha(old[GATE])[:16]+'.py'
        try:
            a.create_new(recovery,backup,old[GATE],0o600)
        except FileExistsError:
            pass
        require(v2.read(recovery,backup,0o600)==old[GATE])
        if target is None:
            os.mkdir(NEW,0o700,dir_fd=private)
            os.fsync(private)
            target = keep(v2.directory(v2.PRIVATE/NEW))
            for name in v2.PINS:
                a.create_new(target,name,files[NEW+'/'+name],0o600)
        def verify_candidate():
            unchanged()
            require(set(os.listdir(target))==set(v2.PINS))
            for name in v2.PINS:
                require(v2.read(target,name,0o600)==files[NEW+'/'+name])
            # Direct status inside the existing lock. Re-entering the SSH gate would deadlock.
            result = subprocess.run([sys.executable,'-I','-B',str(v2.PRIVATE/NEW/API)],
                env={'HOME':str(v2.HOME),'PATH':'/usr/bin:/bin','LANG':'C','SSH_ORIGINAL_COMMAND':'finai:api:status:v1'},
                stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=30,check=True)
            require(result.stdout.decode('ascii').splitlines()==['FINAI_API_GATE=v1',
                'FINAI_API_STAGE_GUARD=db-recovery-v1','active_commit='+BASE,'active_archive='+ARCHIVE])
        verify_candidate()
        v2.replace_gate(a,root,old[GATE],files[GATE],verify_candidate)
        print('FINAI_GUARDED_SWITCH=PASS')
    finally:
        for fd in reversed(opened):
            os.close(fd)

def main():
    if sys.argv[1:]==['--build']:
        raw = build()
        decode(raw,legacy())
        sys.stdout.buffer.write(raw)
    elif sys.argv[1:] in (['--verify'],['--install']):
        transition(sys.stdin.buffer.read(1000001),sys.argv[1]=='--install')
    else:
        raise ValueError('explicit mode required')

if __name__=='__main__':
    try:
        main()
    except Exception:
        sys.exit('FINAI_GUARDED_UPGRADE=NO_GO')
