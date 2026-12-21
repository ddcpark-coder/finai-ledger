import json
import os
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

ops = Path(__file__).resolve().parents[1]/'ops'
m = runpy.run_path(str(ops/'finai-guarded-upgrade.py'))
v2 = m['legacy']()
builder = v2.load(ops/'finai-build-schema27-automation.py')
raw = m['build']()
new = m['decode'](raw,v2)
old = builder.build(ops)
gate = m['GATE']

class GuardedUpgrade(unittest.TestCase):
    def test_exact_package_only(self):
        self.assertEqual(raw,m['build']())
        m['check_transition'](v2,old,new)
        with self.assertRaises(ValueError):
            m['decode'](raw+b'x',v2)
        for key in old:
            with self.assertRaises(ValueError):
                m['check_transition'](v2,{**old,key:old[key]+b'x'},new)
        for key in new:
            with self.assertRaises(ValueError):
                m['check_transition'](v2,old,{**new,key:new[key]+b'\n'})

    def test_compatibility_and_identity(self):
        state = {'commit':m['BASE'],'archive_sha256':m['ARCHIVE']}
        m['check_pointer'](json.dumps(state))
        for key in state:
            with self.assertRaises(ValueError):
                m['check_pointer'](json.dumps({**state,key:'0'*len(state[key])}))
        with patch.object(os,'getuid',return_value=1),patch.object(os,'mkdir') as mkdir:
            with self.assertRaises(ValueError):
                m['transition'](raw,True)
            mkdir.assert_not_called()
        self.assertIn(b'db-recovery-v1',new['automation-v3/finai-api-automation.py'])
        self.assertNotIn(b' / "automation-v2"',new[gate])

    def test_real_atomic_switch_rollback_in_disposable_directory(self):
        a = v2.load(ops/'finai-next44-activate-api.py')
        with tempfile.TemporaryDirectory() as tmp, patch.object(a,'UID',os.getuid()), patch.object(v2,'UID',os.getuid()):
            fd = os.open(tmp,os.O_RDONLY|os.O_DIRECTORY)
            try:
                a.create_new(fd,gate,old[gate],0o700)
                def interrupted():
                    self.assertEqual(v2.read(fd,gate,0o700),new[gate])
                    raise RuntimeError('simulated failed validation')
                with self.assertRaises(RuntimeError):
                    v2.replace_gate(a,fd,old[gate],new[gate],interrupted)
                self.assertEqual(v2.read(fd,gate,0o700),old[gate])
                v2.replace_gate(a,fd,old[gate],new[gate],lambda:None)
                self.assertEqual(v2.read(fd,gate,0o700),new[gate])
                self.assertEqual(os.listdir(fd),[gate])
            finally:
                os.close(fd)

if __name__=='__main__':
    unittest.main()
