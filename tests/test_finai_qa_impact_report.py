import importlib.util
import pathlib
import unittest

script = pathlib.Path(__file__).resolve().parents[1] / "ops" / "finai-qa-impact-report.py"
spec = importlib.util.spec_from_file_location("impact", script)
impact = importlib.util.module_from_spec(spec)
spec.loader.exec_module(impact)

class ImpactReportTest(unittest.TestCase):
    def test_classification_is_conservative(self):
        suites = [{"id": name, "scopes": [name]} for name in ("stable", "changed", "missing")]
        def fake(revision, name, scopes, runtime):
            if name == "missing":
                raise ValueError("unavailable dependency")
            return {"fingerprint": revision if name == "changed" else "constant"}
        rows = impact.report("old", "new", "runtime", suites, fake)
        self.assertEqual([r["status"] for r in rows],
                         ["UNCHANGED_INPUTS", "CHANGED_INPUTS", "UNKNOWN_RUN_REQUIRED"])
        self.assertTrue(all(r["skip_authorized"] is False for r in rows))
