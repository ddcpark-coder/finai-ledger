import importlib.util
import pathlib
import unittest
from unittest.mock import patch

path=pathlib.Path(__file__).resolve().parents[1]/'ops/finai-r31-migration-000027-apply.py'
spec=importlib.util.spec_from_file_location('apply000027',path)
m=importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

class MigrationApplyTests(unittest.TestCase):
    def setUp(self):
        q=chr(96)
        self.principal=q+m.RESTORE_USER+q+'@'+q+'localhost'+q
        self.target=q+m.RESTORE_DB.replace('_','\\_')+q+'.*'
        self.usage='GRANT USAGE ON *.* TO '+self.principal
        self.scoped='GRANT ALL PRIVILEGES ON '+self.target+' TO '+self.principal

    def test_exact_restore_grant(self):
        m.check_restore_grants([self.usage,self.scoped])

    def test_global_broad_and_wrong_tenant_grants_fail(self):
        for grants in (
            [self.usage], [self.usage,self.scoped+' WITH GRANT OPTION'],
            [self.scoped,'GRANT SELECT ON *.* TO '+self.principal],
            [self.usage,self.scoped.replace(self.target,'finai_other.*')],
            [self.usage,self.scoped.replace(self.target,self.target.replace('\\_','_'))],
            [self.usage,self.scoped.replace('localhost','%')],
            [self.scoped,'GRANT role_name TO '+self.principal],
        ):
            with self.subTest(grants=grants),self.assertRaises(m.Denied):
                m.check_restore_grants(grants)

    def test_wrong_system_user_never_loads_host_modules(self):
        with patch.object(m.sys,'argv',[str(path)]),patch.object(m.os,'getuid',return_value=1),patch.object(m,'check_modules') as modules:
            self.assertEqual(m.main(),64)
            modules.assert_not_called()

    def test_restore_and_live_schema_targets_are_distinct(self):
        self.assertNotEqual(m.RESTORE_DB,'einteg86_finai_dev')
        self.assertNotEqual(m.RESTORE_USER,'einteg86_fapi')
        self.assertEqual(m.MIGRATION.split('/')[-1],'2026_12_01_000027_create_company_document_approval_policies.php')

if __name__=='__main__':
    unittest.main()
