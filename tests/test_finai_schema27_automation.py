import ast
import importlib.util
import pathlib
import tempfile
import unittest

root=pathlib.Path(__file__).resolve().parents[1]
def load(path):
    spec=importlib.util.spec_from_file_location('module',path)
    m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
    return m

builder=load(root/'ops/finai-build-schema27-automation.py')

class Schema27Tests(unittest.TestCase):
    def setUp(self):
        self.files=builder.build(root/'ops')

    def test_pins_and_deterministic_gate(self):
        self.assertEqual(self.files,builder.build(root/'ops'))
        gate=self.files[builder.GATE].decode()
        original=(root/'ops'/builder.GATE).read_text()
        expected=original.replace(' / "automation-v1"',' / "automation-v2"')
        for path,data in self.files.items():
            if path==builder.GATE:
                continue
            name=pathlib.Path(path).name
            expected=expected.replace(builder.PINS[name],builder.blob(data))
        self.assertEqual(gate,expected)
        self.assertEqual(len(self.files),6)
        for data in self.files.values():
            ast.parse(data)

    def test_schema_guard_exact_names_and_digests(self):
        with tempfile.TemporaryDirectory() as tmp:
            p=pathlib.Path(tmp)/'automation.py'
            p.write_bytes(self.files['automation-v2/finai-api-automation.py'])
            api=load(p)
            rows=[{'path':'database/migrations/'+name+'.php','sha256':'a'*64} for name in builder.MIGRATIONS]
            rows[-1]['sha256']=builder.NEW_MIGRATION_SHA
            manifest={'files':rows}
            api.same_schema(manifest,manifest)
            for bad in [rows[:-1],rows+[{'path':'database/migrations/new.php','sha256':'b'*64}],
                        [{**rows[0],'sha256':'c'*64}]+rows[1:],
                        rows[:-1]+[{**rows[-1],'sha256':'d'*64}]]:
                with self.assertRaises(api.Denied):
                    api.same_schema(manifest,{'files':bad})
            self.assertEqual(api.parse('finai:api:status:v1'),('status',()))
            with self.assertRaises(api.Denied):
                api.parse('finai:api:migrate:v1')

    def test_schema_checks_updated_and_originals_pinned(self):
        a=self.files['automation-v2/finai-next44-activate-api.py'].decode()
        s=self.files['automation-v2/finai-next44-db-snapshot.py'].decode()
        self.assertIn("fetchColumn() !== 27",a)
        self.assertIn("fetchColumn() !== 123",a)
        self.assertIn("SHOW GRANTS",a)
        self.assertIn(builder.MIGRATIONS[-1],a)
        self.assertIn("EXPECTED_TABLES = 123",s)
        self.assertIn("EXPECTED_MIGRATIONS = 27",s)
        self.assertIn("company_document_approval_policies",s)
        for name,pin in builder.PINS.items():
            self.assertEqual(builder.blob((root/'ops'/name).read_bytes()),pin)

    def test_guarded_variant_preserves_schema_and_rebinds_gate(self):
        guarded=builder.build(root/'ops',guarded=True)
        path='automation-v2/finai-api-automation.py'
        self.assertEqual({k for k in guarded if guarded[k]!=self.files[k]}, {path,builder.GATE})
        self.assertIn(b'FINAI_API_STAGE_GUARD=db-recovery-v1',guarded[path])
        self.assertIn(builder.NEW_MIGRATION_SHA.encode(),guarded[path])
        self.assertIn(builder.blob(guarded[path]).encode(),guarded[builder.GATE])
        self.assertNotIn(builder.blob(self.files[path]).encode(),guarded[builder.GATE])
        with tempfile.TemporaryDirectory() as tmp:
            p=pathlib.Path(tmp)
            for name in builder.PINS:
                (p/name).write_bytes((root/'ops'/name).read_bytes())
            (p/'finai-api-guarded.py').write_bytes(b'changed')
            with self.assertRaises(ValueError):
                builder.build(p,guarded=True)

    def test_modified_input_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            p=pathlib.Path(tmp)
            for name in builder.PINS:
                (p/name).write_bytes((root/'ops'/name).read_bytes())
            with (p/builder.GATE).open('ab') as f:
                f.write(b'\n')
            with self.assertRaises(ValueError):
                builder.build(p)

if __name__=='__main__':
    unittest.main()
