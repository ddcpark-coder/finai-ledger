import importlib.util
import pathlib
import unittest
from unittest.mock import patch

path=pathlib.Path(__file__).resolve().parents[1]/'ops/finai-r31-migration-000027-preflight.py'
spec=importlib.util.spec_from_file_location('preflight',path)
m=importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

class MigrationDeltaTest(unittest.TestCase):
    def setUp(self):
        self.rows=[{'path':f'database/migrations/2026_11_01_{i:06d}_fixture.php','sha256':'a'*64}
                   for i in range(1,27)]
        self.old={'files':self.rows}
        self.add={'path':m.MIGRATION,'sha256':m.MIGRATION_SHA}
    def test_exact_addition(self):
        self.assertEqual(len(m.verify_delta(self.old,{'files':self.rows+[self.add]})),26)
    def test_changed_existing_migration(self):
        rows=[{**r} for r in self.rows]
        rows[0]['sha256']='b'*64
        with self.assertRaises(m.Denied):
            m.verify_delta(self.old,{'files':rows+[self.add]})
    def test_unknown_or_missing_or_modified_migration(self):
        for rows in (self.rows,self.rows[:-1]+[self.add],
                     self.rows+[{**self.add,'sha256':'b'*64}],
                     self.rows+[self.add,{'path':'database/migrations/2026_12_02_000028_other.php','sha256':'a'*64}]):
            with self.assertRaises(m.Denied):
                m.verify_delta(self.old,{'files':rows})
    def test_duplicate_and_invalid_path(self):
        for row in (self.add,{'path':'database/migrations/../outside.php','sha256':'a'*64}):
            with self.assertRaises(m.Denied):
                m.verify_delta(self.old,{'files':self.rows+[self.add,row]})
    def test_wrong_identity_no_module_execution(self):
        with patch.object(m.sys,'argv',[str(path)]),patch.object(m.os,'getuid',return_value=1),patch.object(m,'check_modules') as modules:
            self.assertEqual(m.main(),64)
            modules.assert_not_called()

if __name__=='__main__':
    unittest.main()
