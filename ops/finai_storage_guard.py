"""STORAGE-03. Read-only host inspection, projected quota and reversible QA rotation.

The only command is --dry-run. The deployment gate stays unchanged. Its existing
advisory lock must be held during any future staging, rotation or switch.
"""
import argparse
from contextlib import contextmanager
import fcntl
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile

from finai_storage_policy import RELEASE, SHA, quota_status

HOME = Path('/home/einteg86')
UID = 1256
SAFE = re.compile(r'[A-Za-z0-9._@+-]{1,255}')
HEX = re.compile('[a-f0-9]{64}')


class Blocked(ValueError):
    pass


def require(ok, code):
    if not ok:
        raise Blocked(code)


def parse_quota(text):
    """Linux quota -w -v -p, C locale. Reject unlimited or ambiguous results."""
    lines = [line.strip() for line in text.splitlines() if line.strip()]
    require(len(lines) == 3 and re.fullmatch(r'Disk quotas for user einteg86 \(uid 1256\):', lines[0]),
            'quota_identity')
    require(lines[1].split() == 'Filesystem blocks quota limit grace files quota limit grace'.split(),
            'quota_columns')
    row = lines[2].split()
    require(len(row) == 9 and all(re.fullmatch(r'[0-9]{1,18}\*?', s) for s in row[1:]), 'quota_row')
    used, soft, hard, _, inodes, i_soft, i_hard, _ = [int(n.rstrip('*')) for n in row[1:]]
    limits = [n for n in (soft, hard) if n > 0]
    require(limits and all(not n or inodes < n for n in (i_soft, i_hard)), 'quota_unknown_or_inodes')
    return used * 1024, min(limits) * 1024


def require_identity():
    account = pwd.getpwuid(os.geteuid())
    require(os.getuid() == os.geteuid() == UID and account.pw_name == 'einteg86' and
            Path(account.pw_dir) == HOME and HOME.resolve(strict=True) == HOME and
            HOME.stat().st_uid == UID, 'identity')
    metadata(HOME,True)


def account_quota():
    require_identity()
    result = subprocess.run(['/usr/bin/quota','-w','-v','-p','--filesystem=/home/einteg86'],
                            env={'LC_ALL':'C','PATH':'/usr/bin:/bin'}, stdin=subprocess.DEVNULL,
                            capture_output=True, timeout=8, check=False)
    require(result.returncode == 0 and not result.stderr and len(result.stdout) < 4096, 'quota_unavailable')
    return parse_quota(result.stdout.decode('ascii'))


def metadata(path, directory=False):
    m = path.lstat()
    require((stat.S_ISDIR(m.st_mode) if directory else stat.S_ISREG(m.st_mode) and m.st_nlink == 1)
            and not m.st_mode & 0o022 and m.st_uid == os.geteuid()
            and path.is_absolute() and path.resolve(strict=True) == path, 'unsafe_entry')
    return m


def verified_file(path, limit, capture=False):
    before = metadata(path)
    require(before.st_size <= limit, 'size')
    digest = hashlib.sha256()
    data = bytearray()
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        require(os.path.samestat(before, os.fstat(fd)), 'changed_entry')
        length = 0
        while chunk := stream.read(1024 * 1024):
            length += len(chunk)
            require(length <= limit, 'size')
            digest.update(chunk)
            if capture:
                data.extend(chunk)
        after = metadata(path)
        require(length == before.st_size and os.path.samestat(before, after)
                and before.st_ctime_ns == after.st_ctime_ns, 'changed_entry')
    return bytes(data) if capture else digest.hexdigest()


@contextmanager
def installation_lock(web):
    metadata(web, True)
    path = web / '.finai-gate.lock'
    before = metadata(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        require(os.path.samestat(before,os.fstat(fd)) and stat.S_IMODE(before.st_mode)==0o600, 'lock_integrity')
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
        require(os.path.samestat(before,metadata(path)), 'lock_switched')
    finally:
        os.close(fd)


def tree_hash(root):
    """Bind all relative names, empty directories, sizes, modes and file bytes."""
    metadata(root, True)
    digest = hashlib.sha256()
    count = size = 0
    def visit(path):
        nonlocal count, size
        parent = metadata(path, True)
        for child in sorted(path.iterdir()):
            count += 1
            require(count <= 50000 and SAFE.fullmatch(child.name), 'unexpected_entry')
            name = child.relative_to(root).as_posix()
            kind = stat.S_ISDIR(child.lstat().st_mode)
            m = metadata(child, kind)
            require(m.st_dev == parent.st_dev, 'mount_boundary')
            content = 'dir' if kind else verified_file(child, 150 * 1024**2)
            digest.update(json.dumps([name,stat.S_IMODE(m.st_mode),content],separators=(',',':')).encode())
            if kind:
                visit(child)
            else:
                size += m.st_size
        require(metadata(path, True).st_ctime_ns == parent.st_ctime_ns, 'tree_changed')
    visit(root)
    require(size > 0, 'empty_release')
    return digest.hexdigest()


def inventory(home, kind, history):
    """history must come from an independently pinned promotion/restore manifest."""
    require(kind in ('laravel','web') and type(history) is list and 3<=len(history)<=500, 'history')
    web = home / 'finai-deploy'
    api = home / 'finai-laravel-private'
    if kind=='laravel':
        root = api
        metadata(api, True)
        pointer = json.loads(verified_file(api/'active-release.json',4096,True))
        require(set(pointer)=={'commit','archive_sha256'} and SHA.fullmatch(pointer['archive_sha256']), 'pointer')
        active = 'release-'+pointer['commit']+'-'+pointer['archive_sha256'][:12]
        require(RELEASE.fullmatch(active), 'pointer')
        names = {p.name for p in root.iterdir() if p.name.startswith('release-')}
    else:
        root = web/'releases'
        mirror = web/'public-releases'
        metadata(root, True)
        metadata(mirror, True)
        target = web/'current'
        require(target.is_symlink() and target.lstat().st_uid == os.geteuid(), 'web_pointer')
        dest = Path(os.readlink(target))
        require(dest.parent==mirror and HEX.fullmatch(dest.name) and dest==dest.resolve(strict=True), 'web_pointer')
        active = dest.name
        names = {p.name for p in root.iterdir()} | {p.name for p in mirror.iterdir()}
    receipts = {}
    seen = set()
    for r in history:
        name = r['name']
        sha = r['archive_sha256']
        require((RELEASE if kind=='laravel' else HEX).fullmatch(name) and HEX.fullmatch(sha) and
                (name.endswith('-'+sha[:12]) if kind=='laravel' else name==sha) and
                name not in receipts and type(r['sequence']) is int and r['sequence']>0 and
                r['sequence'] not in seen and type(r['protected']) is bool, 'history_conflict')
        seen.add(r['sequence'])
        receipts[name]=r
    require(active in names and active in receipts and set(receipts)<=names, 'inventory_mismatch')
    if kind=='laravel':
        require(receipts[active]['archive_sha256']==pointer['archive_sha256'], 'active_digest')
    protected = set(names) - set(receipts)
    verified = []
    for name,r in receipts.items():
        valid = r.get('promoted') is True and r.get('restore_archive_sha256')==r['archive_sha256']
        try:
            valid = valid and tree_hash(root/name)==r['tree_sha256']
            if kind=='laravel':
                filename='finai-api-'+RELEASE.fullmatch(name).group(1)[:12]+'-package.tar.gz'
                copies=[p for p in (api/filename,api/'incoming'/filename) if p.exists() or p.is_symlink()]
                valid = valid and bool(copies) and all(verified_file(p,100*1024**2)==r['archive_sha256']
                                                        for p in copies)
            if kind=='web':
                valid = valid and tree_hash(mirror/name)==r['mirror_sha256'] and \
                    verified_file(web/'archives'/(name+'.tar.gz'),100*1024**2)==name
        except (OSError, Blocked, KeyError):
            valid=False
        if valid:
            verified.append(name)
        if not valid or r['protected']:
            protected.add(name)
    require(active in verified, 'active_unverified')
    reserves = sorted((n for n in verified if n!=active and not receipts[n]['protected']),
                      key=lambda n:receipts[n]['sequence'], reverse=True)[:2]
    require(len(reserves)==2, 'two_verified_reserves_required')
    keep = protected | {active,*reserves}
    return {'active':active, 'reserves':reserves, 'keep':sorted(keep),
            'protected_count':len(protected),'candidates':sorted(names-keep)}


def archive_action(directory, digest):
    require(isinstance(digest,str) and HEX.fullmatch(digest), 'archive_digest')
    metadata(directory,True)
    found=False
    for p in directory.iterdir():
        if p.name.endswith('.tar.gz'):
            pattern = (r'finai-api-[a-f0-9]{12}-package\.tar\.gz' if directory.name=='incoming'
                       else r'[a-f0-9]{64}\.tar\.gz')
            require(re.fullmatch(pattern,p.name), 'unexpected_tar')
            value=verified_file(p,100*1024**2)
            if directory.name=='archives':
                require(value+'.tar.gz'==p.name, 'archive_collision')
            found |= value==digest
        else:
            require(directory.name=='incoming' and re.fullmatch(r'finai-api-[a-f0-9]{12}-manifest\.json', p.name), 'unexpected_archive')
            metadata(p)
    return 'reuse' if found else 'stage_once'


def preflight(home, manifest, quota):
    require(manifest['account']=='einteg86' and type(manifest['required_bytes']) is int and
            manifest['required_bytes']>0, 'invalid_projection')
    status = quota_status(*quota,manifest['required_bytes'])
    api = home/'finai-laravel-private'
    web = home/'finai-deploy'
    report={'mode':'dry-run','quota':status,'used_bytes':quota[0],'limit_bytes':quota[1],
            'required_bytes':manifest['required_bytes'],'delete_enabled':False,'archives_removed':0}
    for kind,folder in [('laravel',api/'incoming'),('web',web/'archives')]:
        report[kind]=inventory(home,kind,manifest[kind])
        report[kind]['incoming']=archive_action(folder,manifest[kind+'_incoming_sha256'])
    if report['laravel']['incoming']=='stage_once':
        for path in api.glob('finai-api-*-package.tar.gz'):
            require(re.fullmatch(r'finai-api-[a-f0-9]{12}-package\.tar\.gz',path.name),'unexpected_archive')
            if verified_file(path,100*1024**2)==manifest['laravel_incoming_sha256']:
                report['laravel']['incoming']='reuse'
    report['deployment_blocked']=status in ('BLOCK','UNKNOWN_BLOCK')
    return report


def rehearse_rotation(manifest, quota, prepare, check_restore):
    """Exercise rotation and rollback under a fresh disposable directory, never a caller path."""
    with tempfile.TemporaryDirectory(prefix='finai-sp02-rehearsal-') as tmp:
        home=Path(tmp).resolve(strict=True)
        require(not home.is_relative_to(Path('/home/einteg86')) and os.geteuid()!=UID, 'not_sandbox')
        prepare(home)
        web=home/'finai-deploy'
        with installation_lock(web):
            report=preflight(home,manifest,quota)
            require(not report['deployment_blocked'], 'quota_block')
            staged=home/'.rotation'
            staged.mkdir(mode=0o700)
            moved=[]
            try:
                for kind,dirs in [('laravel',[home/'finai-laravel-private']),
                                  ('web',[web/'releases',web/'public-releases'])]:
                    for name in report[kind]['candidates']:
                        for folder in dirs:
                            original=folder/name
                            previous=staged/(folder.name+'-'+name)
                            require(not previous.exists() and not previous.is_symlink(), 'quarantine_collision')
                            metadata(original,True)
                            original.rename(previous)
                            moved.append((previous,original))
                require(check_restore(home,report) is True, 'restore_failed')
            finally:
                for previous,original in reversed(moved):
                    require(not original.exists() and not original.is_symlink(), 'rollback_collision')
                    previous.rename(original)
            require(preflight(home,manifest,quota)==report,'rollback_mismatch')
            return {'mode':'rehearsal','rolled_back':len(moved),'live_delete':False}


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--dry-run',action='store_true',required=True)
    parser.add_argument('--manifest-sha256',required=True)
    args=parser.parse_args()
    try:
        require_identity()
        with installation_lock(HOME/'finai-deploy'):
            data=sys.stdin.buffer.read(2000001)
            require(len(data)<=2000000 and hashlib.sha256(data).hexdigest()==args.manifest_sha256,'manifest')
            report=preflight(HOME,json.loads(data),account_quota())
        print(json.dumps(report,sort_keys=True))
        return 2 if report['deployment_blocked'] else 0
    except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError, RecursionError):
        print(json.dumps({'mode':'dry-run','deployment_blocked':True,'quota':'UNKNOWN_BLOCK',
                          'delete_enabled':False,'reason':'unverified_identity_quota_lock_or_inventory'}))
        return 2


if __name__=='__main__':
    sys.exit(main())
