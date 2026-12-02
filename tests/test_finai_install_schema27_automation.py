import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import zipfile

ROOT=Path(__file__).resolve().parents[1]
def load(name,path):
    spec=importlib.util.spec_from_file_location(name,path)
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    return module

m=load('installer',ROOT/'ops/finai-install-schema27-automation.py')
builder=load('builder',ROOT/'ops/finai-build-schema27-automation.py')
activation=load('activate',ROOT/'ops/finai-next44-activate-api.py')

class InstallerTest(unittest.TestCase):
    def setUp(self):
        self.files=builder.build(ROOT/'ops')

    def make_zip(self,files,extra=None):
        output=io.BytesIO()
        with zipfile.ZipFile(output,'w') as archive:
            for name,data in files.items():
                archive.writestr(name,data)
            archive.writestr('manifest.json',json.dumps({'schema':27,'files':m.FILES}))
            if extra: archive.writestr(extra,b'forbidden')
        return output.getvalue()

    def test_exact_ci_candidate(self):
        self.assertEqual(set(self.files),set(m.FILES))
        for name,value in self.files.items():
            self.assertEqual(m.sha(value),m.FILES[name]['sha256'])
            self.assertEqual(m.blob(value),m.FILES[name]['git_blob'])
        data=self.make_zip(self.files)
        with patch.object(m,'ZIP_SHA',m.sha(data)):
            self.assertEqual(m.validate_zip(data),self.files)
        m.verify_gate_delta((ROOT/'ops'/m.GATE).read_bytes(),self.files[m.GATE],self.files)

    def test_archive_rejects_tamper_and_unexpected_entry(self):
        with self.assertRaises(m.Stop): m.validate_zip(b'wrong')
        bad=dict(self.files);bad[m.GATE]+=b'\n'
        for data in (self.make_zip(bad),self.make_zip(self.files,'../wrong')):
            with patch.object(m,'ZIP_SHA',m.sha(data)),self.assertRaises(m.Stop):
                m.validate_zip(data)

    def test_switch_and_rollback(self):
        with tempfile.TemporaryDirectory() as path:
            fd=os.open(path,os.O_RDONLY|os.O_DIRECTORY)
            self.addCleanup(os.close,fd)
            old=(ROOT/'ops'/m.GATE).read_bytes();new=self.files[m.GATE]
            activation.create_new(fd,m.GATE,old,0o700)
            with patch.object(activation,'UID',os.getuid()),patch.object(m,'UID',os.getuid()):
                def denied(): raise m.Stop('synthetic failure')
                with self.assertRaises(m.Stop):
                    m.replace_gate(activation,fd,old,new,denied)
                self.assertEqual(m.read(fd,m.GATE,0o700),old)
                m.replace_gate(activation,fd,old,new,lambda:None)
                self.assertEqual(m.read(fd,m.GATE,0o700),new)
                self.assertEqual(os.listdir(fd),[m.GATE])

    def test_existing_deploy_root_0711_only(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)/'deploy'
            private=Path(tmp)/'private'
            root.mkdir(mode=0o700)
            private.mkdir(mode=0o700)
            with patch.object(m,'ROOT',root),patch.object(m,'UID',os.getuid()):
                for mode in (0o700,0o711):
                    root.chmod(mode)
                    fd=m.directory(root,private=False)
                    os.close(fd)
                for mode in (0o755,0o731,0o777,0o710,0o701):
                    root.chmod(mode)
                    with self.assertRaises(m.Stop):
                        m.directory(root,private=False)
                root.chmod(0o711)
                with self.assertRaises(m.Stop):
                    m.directory(root)
                private.chmod(0o711)
                with self.assertRaises(m.Stop):
                    m.directory(private,private=False)
                private.chmod(0o700)
                os.close(m.directory(private))

    def test_wrong_user_no_host_action(self):
        with patch.object(m.sys,'argv',['install']),patch.object(m.os,'getuid',return_value=1),patch.object(m,'directory') as d:
            self.assertEqual(m.main(),64)
            d.assert_not_called()

if __name__=='__main__': unittest.main()
