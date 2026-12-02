import importlib.util
import pathlib
import tempfile
import unittest
from unittest.mock import patch
import os,json,hashlib,types

root=pathlib.Path(__file__).resolve().parents[1]
def load(name,path):
    spec=importlib.util.spec_from_file_location(name,root/path)
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    return module
m=load('resume','ops/finai-r31-migration-000027-resume.py')
previous=load('previous','ops/finai-r31-migration-000027-apply.py')

class ResumeTest(unittest.TestCase):
    def setUp(self):
        q=chr(96)
        self.user=q+'einteg86_fapi'+q+'@'+q+'localhost'+q
        self.scope=q+'einteg86_finai_dev'.replace('_','\\_')+q+'.*'
        self.usage='GRANT USAGE ON *.* TO '+self.user
        self.scoped='GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON '+self.scope+' TO '+self.user

    def test_exact_grants(self):
        self.assertTrue(m.REQUIRED_DDL <= m.check_live_grants([self.usage,self.scoped]))
        for row in [
            self.scoped.replace('CREATE, ',''),
            self.scoped.replace(self.scope,'*.*'),
            self.scoped.replace(self.scope,self.scope.replace('\\_','_')),
            self.scoped+' WITH GRANT OPTION',
            self.scoped.replace('REFERENCES','DROP'),
            self.scoped.replace('localhost','%'),
            'GRANT ALL PRIVILEGES ON '+self.scope+' TO '+self.user,
        ]:
            with self.subTest(row=row),self.assertRaises(m.Denied):
                m.check_live_grants([self.usage,row])

    def test_runner_unchanged_before_exception_handler(self):
        marker='} catch(Throwable $e) {'
        self.assertEqual(m.PHP_MIGRATE.split(marker)[0],previous.PHP_MIGRATE.split(marker)[0])
        self.assertIn("SHOW GRANTS",m.PHP_GRANTS)
        self.assertNotEqual(m.PHP_GRANTS,m.PHP_NAMES)

    def test_restore_proof_requires_matching_private_artifact(self):
        with tempfile.TemporaryDirectory() as path:
            fd=os.open(path,os.O_RDONLY|os.O_DIRECTORY)
            self.addCleanup(os.close,fd)
            data=b'x'*186652
            digest=hashlib.sha256(data).hexdigest()
            name='finai-db-20261202T122230Z-123456789abc.sql'
            tables=['table_'+str(i) for i in range(122)]
            meta={'application':'finai-ledger','database':m.RESTORE_DB,'source_commit':m.OLD,
                  'sha256':digest,'bytes':len(data),'table_count':122,'tables':tables}
            def read(directory,name,uid,limit,private=False,digest=None):
                raw=(pathlib.Path(path)/name).read_bytes()
                if digest is not None and hashlib.sha256(raw).hexdigest()!=digest:
                    raise m.Denied('digest mismatch')
                return raw,0o600
            a=types.SimpleNamespace(UID=os.getuid(),MAX_SNAPSHOT=500000000,checked_file=read)
            with patch.object(m,'BASE_BACKUP_SHA',digest):
                with self.assertRaises(m.Denied):
                    m.restored_snapshot_proof(a,fd,tables)
                (pathlib.Path(path)/name).write_bytes(data)
                (pathlib.Path(path)/(name+'.json')).write_text(json.dumps(meta))
                m.restored_snapshot_proof(a,fd,tables)
                (pathlib.Path(path)/name).write_bytes(b'changed')
                with self.assertRaises(m.Denied):
                    m.restored_snapshot_proof(a,fd,tables)

    def test_wrong_identity_no_host_actions(self):
        with patch.object(m.sys,'argv',['resume']),patch.object(m.os,'getuid',return_value=1),patch.object(m,'check_modules') as modules:
            self.assertEqual(m.main(),64)
            modules.assert_not_called()

if __name__=='__main__':
    unittest.main()
