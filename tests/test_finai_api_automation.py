import hashlib
import importlib.util
import io
from pathlib import Path
import unittest
from unittest.mock import Mock, patch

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

    def test_stage_refuses_writes_before_recovery_and_db_checks(self):
        old = {"commit": "a"*40, "archive_sha256": "b"*64}
        manifest = b'{"files":[{"path":"database/migrations/one.php","sha256":"same"}]}'
        backup = "api-htaccess-20261220T000000Z-123456abcdef.bak"
        for reason in ("backup", "database", "pointer", "valid"):
            with self.subTest(reason=reason):
                host, package, switch = Mock(), Mock(), Mock()
                host.PRIVATE = Path("/synthetic")
                host.checked_file.return_value = (manifest, 0o600)
                host.directory.return_value = 41
                if reason == "database":
                    host.database_check.side_effect = api.Denied("db")
                with (patch.object(api, "load", side_effect=[host, package, switch]),
                      patch.object(api, "parse", return_value=("stage", ("c"*40,"d"*64,"e"*64))),
                      patch.object(api, "pointer", side_effect=[old, {} if reason=="pointer" else old]),
                      patch.object(api, "read_frame", return_value=(b"data", manifest)),
                      patch.object(api.os, "listdir", return_value=[] if reason=="backup" else [backup]),
                      patch.object(api.os, "close"), patch.object(api.os, "umask"),
                      patch.object(api.tempfile, "TemporaryDirectory", side_effect=RuntimeError("first write")) as temp,
                      patch.object(api, "existing_or_create") as persist):
                    with self.assertRaises(RuntimeError if reason=="valid" else api.Denied):
                        api.main()
                    persist.assert_not_called()
                    if reason=="valid":
                        temp.assert_called_once()
                    else:
                        temp.assert_not_called()
                    if reason!="backup":
                        host.database_check.assert_called_once()
                        switch.active_public_boundary.assert_called_once()

if __name__ == "__main__":
    unittest.main()
