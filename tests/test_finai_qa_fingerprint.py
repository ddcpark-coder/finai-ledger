import importlib.util
import pathlib
import subprocess
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = pathlib.Path(__file__).resolve().parents[1] / "ops" / "finai-qa-fingerprint.py"
spec = importlib.util.spec_from_file_location("fingerprint", SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

class FingerprintTest(unittest.TestCase):
    def test_dependency_changes_invalidate_but_unrelated_changes_do_not(self):
        with tempfile.TemporaryDirectory() as folder:
            root = pathlib.Path(folder)
            def run(*args):
                return subprocess.check_output(["git", "-C", folder, *args])
            run("init", "-q")
            run("config", "user.email", "qa@example.test")
            run("config", "user.name", "Synthetic QA")
            (root / "app.txt").write_text("v1")
            (root / "notes.txt").write_text("draft")
            run("add", ".")
            run("commit", "-qm", "initial")
            with patch.object(module, "git", side_effect=run):
                def fp(runtime="python-test"):
                    return module.fingerprint("HEAD", "demo", ["app.txt"], runtime)["fingerprint"]
                first = fp()
                (root / "notes.txt").write_text("updated")
                run("commit", "-qam", "unrelated")
                self.assertEqual(first, fp())
                self.assertNotEqual(first, fp("different-runtime"))
                (root / "app.txt").write_text("v2")
                run("commit", "-qam", "dependency")
                self.assertNotEqual(first, fp())
                for invalid in ["missing.txt", "../app.txt", ":*", "*.txt"]:
                    with self.assertRaises((ValueError, subprocess.CalledProcessError)):
                        module.fingerprint("HEAD", "demo", [invalid], "python-test")
