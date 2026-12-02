#!/usr/bin/env python3
"""Resume only the failed 000027 transition; reuse verified restored snapshot and extracted candidate."""
import fcntl
import tempfile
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
OLD = 'ff9c712238d810a021ce4f2aee4eb8d65e2ab37b'
OLD_ARCHIVE = 'a98a4890f71b4f8a47e44e9c89acc0b938c622c56a5fc6ef4c760f7270593b9b'
OLD_MANIFEST = 'd84e783ef59a6ea1d6f04590ab9ed4f03378d62f51822e19fd084022a78742fe'
BASE_BACKUP = 'finai-db-20261202T122228Z-f5803e7a3ac7.sql'
BASE_BACKUP_SHA = '45af03e38356fe27b680ec1545f56d7e8977c835493f1194792b915b7571a189'
RESTORE_DB = 'einteg86_finai_qa27'
RESTORE_USER = 'einteg86_finai_r27'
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


ENV = {'PATH':'/usr/bin:/bin','HOME':str(HOME),'LANG':'C'}

# Restore proof is retained on disk; the original restore is not repeated.
def restored_snapshot_proof(a, recovery, tables):
    matches=[]
    for name in os.listdir(recovery):
        if not re.fullmatch(r'finai-db-\d{8}T\d{6}Z-[0-9a-f]{12}\.sql\.json',name):
            continue
        raw,_=a.checked_file(recovery,name,a.UID,1_000_000,private=True)
        meta=json.loads(raw)
        if meta.get('database') != RESTORE_DB or meta.get('sha256') != BASE_BACKUP_SHA:
            continue
        require(meta.get('application')=='finai-ledger' and meta.get('source_commit')==OLD
                and meta.get('table_count')==122 and sorted(meta.get('tables',[]))==sorted(tables)
                and meta.get('bytes')==186652)
        content,_=a.checked_file(recovery,name[:-5],a.UID,a.MAX_SNAPSHOT,private=True,digest=BASE_BACKUP_SHA)
        require(len(content)==186652)
        matches.append(name)
    require(bool(matches))

# A restrictive privilege check: no global write grants, no wildcard database
# scope, no roles, no grant option. Existing application DML may be retained.
REQUIRED_DDL={'CREATE','ALTER','INDEX','REFERENCES'}
REQUIRED_DML={'SELECT','INSERT'}
ALLOWED_RIGHTS=REQUIRED_DDL|REQUIRED_DML|{'UPDATE','DELETE','SHOW VIEW','LOCK TABLES','CREATE TEMPORARY TABLES'}
def check_live_grants(grants):
    q=chr(96)
    principals=[q+'einteg86_fapi'+q+'@'+q+'localhost'+q,
                "'einteg86_fapi'@'localhost'"]
    target=q+'einteg86_finai_dev'.replace('_','\\_')+q+'.*'
    rights=set()
    require(isinstance(grants,list) and 1<=len(grants)<=4)
    for grant in grants:
        require(isinstance(grant,str) and 'WITH GRANT OPTION' not in grant.upper())
        match=re.fullmatch(r'GRANT (.+?) ON (.+?) TO (.+)',grant,re.I)
        require(match is not None)
        privilege,scope,principal=match.groups()
        require(any(principal==x or principal.startswith(x+' ') for x in principals))
        if scope=='*.*':
            require(privilege.upper()=='USAGE')
        else:
            require(scope==target)
            current={p.strip().upper() for p in privilege.split(',')}
            require(current <= ALLOWED_RIGHTS)
            rights |= current
    require(REQUIRED_DDL|REQUIRED_DML <= rights)
    return rights

PHP_GRANTS = PHP_NAMES.replace(
    "echo json_encode($pdo->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),JSON_THROW_ON_ERROR);",
    "echo json_encode($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN),JSON_THROW_ON_ERROR);")

def live_grants(a):
    result=subprocess.run([a.PHP,'-r',PHP_GRANTS,str(a.RELEASE),str(a.SHARED)],
        stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=ENV,timeout=20,check=True)
    require(len(result.stdout)<20000)
    check_live_grants(json.loads(result.stdout))

def db_command(snapshot,binary,user,password,args,**kwargs):
    fd=os.memfd_create('finai-db-options',os.MFD_CLOEXEC)
    try:
        os.fchmod(fd,0o600)
        os.write(fd,snapshot.client_options(user,password))
        os.lseek(fd,0,os.SEEK_SET)
        return subprocess.run([binary,'--defaults-file=/proc/self/fd/'+str(fd),
            '--host=localhost',*args],stderr=subprocess.PIPE,env=ENV,pass_fds=(fd,),
            timeout=120,check=True,**kwargs)
    finally:
        os.close(fd)

def unchanged_digest(snapshot,password,tables,*,database,user):
    require('migrations' not in tables and all(snapshot.TABLE.fullmatch(t) for t in tables))
    require((database,user) in [(snapshot.DATABASE,snapshot.DB_USER),(RESTORE_DB,RESTORE_USER)])
    with tempfile.TemporaryFile(dir=PRIVATE/'next44-recovery') as output:
        db_command(snapshot,snapshot.DUMP,user,password,[
            '--single-transaction','--skip-lock-tables','--no-tablespaces',
            '--skip-add-drop-table','--skip-add-locks','--skip-comments','--skip-dump-date',
            '--hex-blob','--skip-triggers','--default-character-set=utf8mb4',
            database,*sorted(tables)],stdout=output)
        output.seek(0)
        return snapshot.verify_dump(output,tables)

# Exact path only, with the actual Laravel Migrator. No application providers or seeds.
PHP_MIGRATE = r'''
function checked(bool $ok): void { if (!$ok) throw new RuntimeException('Guard refused at runner line '.(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']??0)); }
function names(PDO $p): array {
    $result=$p->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    sort($result,SORT_STRING); return $result;
}
function tables(PDO $p): array {
    $result=$p->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    sort($result,SORT_STRING); return $result;
}
function schema(PDO $p): void {
    $t='company_document_approval_policies';
    $rows=$p->query("SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH,COLUMN_KEY
        FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='$t' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
    checked(array_column($rows,'COLUMN_NAME')===['company_id','default_mode','overrides','version','created_at','updated_at']);
    checked($rows[0]['DATA_TYPE']==='bigint' && str_contains($rows[0]['COLUMN_TYPE'],'unsigned') && $rows[0]['COLUMN_KEY']==='PRI'
        && $rows[0]['IS_NULLABLE']==='NO' && $rows[1]['DATA_TYPE']==='varchar' && (int)$rows[1]['CHARACTER_MAXIMUM_LENGTH']===20
        && $rows[1]['IS_NULLABLE']==='NO' && in_array($rows[2]['DATA_TYPE'],['longtext','json'],true)
        && $rows[2]['IS_NULLABLE']==='NO' && $rows[3]['DATA_TYPE']==='int' && str_contains($rows[3]['COLUMN_TYPE'],'unsigned')
        && $rows[3]['IS_NULLABLE']==='NO' && $rows[4]['DATA_TYPE']==='timestamp' && $rows[4]['IS_NULLABLE']==='YES'
        && $rows[5]['DATA_TYPE']==='timestamp' && $rows[5]['IS_NULLABLE']==='YES');
    $fk=$p->query("SELECT k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE
        FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
        ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
        WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME='$t' AND k.COLUMN_NAME='company_id' AND k.REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    checked(count($fk)===1 && $fk[0]['REFERENCED_TABLE_SCHEMA']===$p->query('SELECT DATABASE()')->fetchColumn()
        && $fk[0]['REFERENCED_TABLE_NAME']==='companies' && $fk[0]['REFERENCED_COLUMN_NAME']==='id' && $fk[0]['DELETE_RULE']==='CASCADE');
    checked((int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn()===0);
}
try {
    $release=$argv[1]; $shared=$argv[2]; $path=$argv[3]; $expected=json_decode($argv[4],true,32,JSON_THROW_ON_ERROR);
    $mode=$argv[5]??'host';
    checked(is_array($expected) && count($expected)===26 && count(array_unique($expected))===26);
    $name='2026_12_01_000027_create_company_document_approval_policies';
    checked($path===$release.'/database/migrations/'.$name.'.php' && realpath($path)===$path
        && hash_file('sha256',$path)==='1f8d22c5173a37eb26b76ec73066146af9ab847bd61ae31a3d1f706ccfd4cff3');
    require $release.'/vendor/autoload.php';
    if ($mode==='ci') {
        checked(getenv('CI')==='true' && getenv('GITHUB_ACTIONS')==='true' && !str_starts_with($release,'/home/einteg86/'));
        $host='127.0.0.1';$db='finai_ci_disposable';$user='finai_ci_disposable';$password='synthetic-ci-only';
    } else {
        checked($mode==='host' && $shared==='/home/einteg86/finai-laravel-private/shared'
            && str_starts_with($release,'/home/einteg86/finai-laravel-private/release-47665d39e58115d367d6b3a4db60002458927216-'));
        $v=Dotenv\Dotenv::createImmutable($shared)->load();
        checked(($v['APP_ENV']??'')==='production' && ($v['APP_DEBUG']??'')==='false'
            && ($v['DB_CONNECTION']??'')==='mysql' && ($v['DB_HOST']??'')==='localhost'
            && ($v['DB_PORT']??'')==='3306' && ($v['DB_DATABASE']??'')==='einteg86_finai_dev'
            && ($v['DB_USERNAME']??'')==='einteg86_fapi' && ($v['FINAI_AUTH_RELEASE_ENABLED']??'')==='false'
            && empty($v['DB_URL']) && isset($v['DB_PASSWORD']));
        $host='localhost';$db='einteg86_finai_dev';$user='einteg86_fapi';$password=$v['DB_PASSWORD'];
    }
    $capsule=new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver'=>'mysql','host'=>$host,'port'=>3306,'database'=>$db,
        'username'=>$user,'password'=>$password,'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci',
        'prefix'=>'','strict'=>true,'engine'=>'InnoDB'],'mysql');
    $manager=$capsule->getDatabaseManager();
    $manager->setDefaultConnection('mysql');
    $connection=$manager->connection('mysql');
    $container=$capsule->getContainer();
    Illuminate\Container\Container::setInstance($container);
    $container->instance('db',$manager);
    $container->instance('db.schema',$connection->getSchemaBuilder());
    Illuminate\Support\Facades\Facade::setFacadeApplication($container);
    $pdo=$connection->getPdo();
    checked($pdo->query('SELECT DATABASE()')->fetchColumn()===$db);
    $principal=$pdo->query('SELECT CURRENT_USER()')->fetchColumn();
    checked($mode==='ci'? str_starts_with($principal,$user.'@') : $principal===$user.'@localhost');
    sort($expected,SORT_STRING);
    $before=tables($pdo);
    checked(names($pdo)===$expected && count($before)===122 && !in_array('company_document_approval_policies',$before,true)
        && (int)$pdo->query('SELECT @@FOREIGN_KEY_CHECKS')->fetchColumn()===1);
    $batch=(int)$pdo->query('SELECT MAX(batch) FROM migrations')->fetchColumn();
    $repo=new Illuminate\Database\Migrations\DatabaseMigrationRepository($manager,'migrations');
    $migrator=new Illuminate\Database\Migrations\Migrator($repo,$manager,new Illuminate\Filesystem\Filesystem(),
        new Illuminate\Events\Dispatcher($container));
    $migrator->setConnection('mysql');
    $migrator->run([$path]);
    $expected[]=$name; sort($expected,SORT_STRING);
    $before[]='company_document_approval_policies';sort($before,SORT_STRING);
    checked(names($pdo)===$expected);
    checked(tables($pdo)===$before && count($before)===123);
    checked((int)$pdo->query("SELECT batch FROM migrations WHERE migration='$name'")->fetchColumn()===$batch+1);
    schema($pdo);
    echo 'PASS';
} catch(Throwable $e) {
    // Diagnostic output is allowed only on the synthetic GitHub runner.
    if (($argv[5]??'')==='ci' && getenv('CI')==='true' && getenv('GITHUB_ACTIONS')==='true') {
        fwrite(STDERR,get_class($e).': '.$e->getMessage().PHP_EOL);
    }
    if (($argv[5]??'')==='host') {
        echo 'FINAI_EXCEPTION_CLASS='.get_class($e).PHP_EOL;
        echo 'FINAI_EXCEPTION_LINE='.(int)$e->getLine().PHP_EOL;
        if ($e instanceof PDOException && isset($e->errorInfo[1]))
            echo 'FINAI_DB_DRIVER_CODE='.(int)$e->errorInfo[1].PHP_EOL;
        if (preg_match('/^Guard refused at runner line [0-9]+$/D',$e->getMessage()))
            echo 'FINAI_GUARD='.$e->getMessage().PHP_EOL;
    }
    exit(1);
}
'''

def main():
    phase = 'identity'
    ddl_started = False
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
        require((old,oldsha)==(OLD,OLD_ARCHIVE))
        a.COMMIT,a.ARCHIVE_SHA=old,oldsha
        a.RELEASE=PRIVATE/('release-'+old+'-'+oldsha[:12])
        fds.append(a.directory(a.RELEASE,a.UID,private=True))
        prefix='finai-api-'+old[:12]
        old_bytes,_=a.checked_file(private,prefix+'-manifest.json',a.UID,a.MAX_ARTIFACT,private=True)
        a.checked_file(private,prefix+'-package.tar.gz',a.UID,a.MAX_ARTIFACT,private=True,digest=oldsha)
        require(sha(old_bytes)==OLD_MANIFEST)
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
        a.verify_snapshot(recovery,a.UID,BASE_BACKUP,BASE_BACKUP_SHA)
        print('FINAI_000027_RECHECK=PASS',flush=True)
        phase='live_grants'
        live_grants(a)
        print('FINAI_TEMPORARY_DDL_PRIVILEGES=PASS',flush=True)
        phase='restore_proof'
        restored_snapshot_proof(a,recovery,data['tables'])
        print('FINAI_PRIOR_RESTORE_PROOF=PASS',flush=True)
        phase='fresh_snapshot'
        name,digest,size=snapshot.export_snapshot(recovery,a.UID,data['password'],data['tables'])
        a.verify_snapshot(recovery,a.UID,name,digest)
        require(digest==BASE_BACKUP_SHA and size==186652)
        print('FINAI_DB_SNAPSHOT_NAME='+name,flush=True)
        print('FINAI_DB_SNAPSHOT_SHA256='+digest,flush=True)
        print('FINAI_DB_UNCHANGED_SINCE_VERIFIED_RESTORE=PASS',flush=True)
        phase='unchanged_data_before'
        old_tables=[t for t in data['tables'] if t!='migrations']
        before=unchanged_digest(snapshot,data['password'],old_tables,database=snapshot.DATABASE,user=snapshot.DB_USER)
        phase='existing_candidate'
        new_prefix='finai-api-'+CANDIDATE[:12]
        a.checked_file(private,new_prefix+'-package.tar.gz',a.UID,a.MAX_ARTIFACT,private=True,digest=ARCHIVE)
        a.checked_file(private,new_prefix+'-manifest.json',a.UID,a.MAX_ARTIFACT,private=True,digest=MANIFEST)
        release=PRIVATE/('release-'+CANDIDATE+'-'+ARCHIVE[:12])
        a.COMMIT,a.ARCHIVE_SHA,a.RELEASE=CANDIDATE,ARCHIVE,release
        fds.append(a.directory(release,a.UID,private=True))
        count=a.verify_release(release,a.UID,new_manifest)
        a.runtime_setup(private,shared)
        print('FINAI_EXISTING_CANDIDATE=PASS',flush=True)
        old_pointer,mode=a.checked_file(private,'active-release.json',a.UID,4096,private=True)
        require(mode==0o600)
        switch.checked_pointer(old_pointer,OLD,OLD_ARCHIVE)
        a.identity()
        phase='migration'
        ddl_started=True
        result=subprocess.run([a.PHP,'-r',PHP_MIGRATE,str(release),str(a.SHARED),
            str(release/MIGRATION),json.dumps(names),'host'],
            stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=ENV,timeout=90,check=False)
        if result.returncode:
            for line in result.stdout.decode('ascii',errors='replace').splitlines():
                if re.fullmatch(r'FINAI_EXCEPTION_CLASS=[A-Za-z0-9_\\]+|FINAI_EXCEPTION_LINE=[0-9]+|FINAI_DB_DRIVER_CODE=[0-9]+|FINAI_GUARD=Guard refused at runner line [0-9]+',line):
                    print(line,flush=True)
        require(result.returncode==0 and result.stdout==b'PASS')
        print('FINAI_000027_DDL=PASS',flush=True)
        print('FINAI_DB_SCHEMA=123_TABLES_27_MIGRATIONS',flush=True)
        phase='unchanged_data_after'
        require(unchanged_digest(snapshot,data['password'],old_tables,
            database=snapshot.DATABASE,user=snapshot.DB_USER)==before)
        del data
        print('FINAI_EXISTING_TABLE_DATA=UNCHANGED',flush=True)
        phase='switch'
        new_pointer=(json.dumps({'archive_sha256':ARCHIVE,'commit':CANDIDATE},sort_keys=True)+'\n').encode('ascii')
        def old_smoke():
            a.COMMIT=OLD
            try: a.smoke()
            finally: a.COMMIT=CANDIDATE
        pointer_backup=switch.switch_pointer(private,recovery,old_pointer,new_pointer,a.smoke,old_smoke)
        print('FINAI_API_PREVIOUS_POINTER_BACKUP='+pointer_backup)
        print('FINAI_API_RELEASE_FILES_VERIFIED='+str(count))
        print('FINAI_ACTIVE_COMMIT='+CANDIDATE)
        print('FINAI_API_HEALTH_AND_BOUNDARY=PASS')
        print('FINAI_API_AUTH_RELEASE=DISABLED')
        print('FINAI_000027_MIGRATION=PASS')
        print('FINAI_AUTOMATION_SCHEMA_UPGRADE=REQUIRED')
        print('FINAI_REVOKE_TEMPORARY_DDL_PRIVILEGES=REQUIRED')
    except Exception:
        print('FINAI_000027_MIGRATION=NO_GO')
        print('FINAI_FAILED_PHASE='+phase)
        print('FINAI_REVOKE_TEMPORARY_DDL_PRIVILEGES=REQUIRED')
        if ddl_started:
            print('FINAI_SCHEMA_MAY_HAVE_CHANGED=YES')
            print('FINAI_DO_NOT_RETRY_OR_DROP_TABLE=YES')
        else:
            print('FINAI_000027_DDL=NOT_RUN')
        return 64
    finally:
        for fd in reversed(fds):
            os.close(fd)
    return 0

if __name__=='__main__':
    sys.exit(main())
