import hashlib
import importlib.util
import io
from pathlib import Path
import unittest

p = Path(__file__).resolve().parents[1] / "ops" / "finai-api-automation.py"
spec = importlib.util.spec_from_file_location("api", p)
api = importlib.util.module_from_spec(spec)
spec.loader.exec_module(api)

class ApiAutomation(unittest.TestCase):
    def test_commands(self):
        c, d, n = "a"*40, "b"*64, "c"*40
        self.assertEqual(api.parse("finai:api:status:v1"), ("status", ()))
        self.assertEqual(api.parse(f"finai:api:stage:v1:{c}:{d}:{d}")[0], "stage")
        self.assertEqual(api.parse(f"finai:api:promote:v1:{c}:{d}:{n}:{d}:{d}")[0], "promote")
        for value in ("id", "finai:api:status:v1:extra", "finai:api:stage:v1:../x",
                      f"finai:api:promote:v1:{c}:{d}:{c}:{d}:{d}"):
            with self.assertRaises(api.Denied):
                api.parse(value)

    def test_frame(self):
        a, m = b"archive", b"manifest"
        frame = len(m).to_bytes(8, "big") + m + a
        self.assertEqual(api.read_frame(io.BytesIO(frame), api.digest(a), api.digest(m)), (a,m))
        for bad in (frame[:-1], b"", (api.LIMIT+1).to_bytes(8,"big"), frame+b"x"):
            with self.assertRaises(api.Denied):
                api.read_frame(io.BytesIO(bad), api.digest(a), api.digest(m))

    def test_schema_guard(self):
        def manifest(d):
            return {"files":[{"path":"database/migrations/one.php","sha256":d}]}
        api.same_schema(manifest("a"), manifest("a"))
        with self.assertRaises(api.Denied):
            api.same_schema(manifest("a"), manifest("b"))
        with self.assertRaises(api.Denied):
            api.same_schema({"files":[]}, {"files":[]})

if __name__ == "__main__":
    unittest.main()
