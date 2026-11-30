import importlib.util
import pathlib
import unittest

path = pathlib.Path(__file__).resolve().parents[1] / "ops" / "finai-master-release-report.py"
spec = importlib.util.spec_from_file_location("release_report", path)
report = importlib.util.module_from_spec(spec)
spec.loader.exec_module(report)

class ReleaseReportTest(unittest.TestCase):
    def test_four_platforms_and_missing_evidence(self):
        value = {"web": {"state": "verified", "commit": "a"*40, "run_id": "123"}}
        rows = report.normalize(value)
        self.assertEqual(len(rows), 4)
        self.assertEqual(rows[1][1], "unknown")
        rendered = report.render(value)
        self.assertIn("actions/runs/123", rendered)
        self.assertIn("WINDOWS", rendered)
        self.assertIn("Unverified", rendered)

    def test_reject_invalid_or_sensitive_fields(self):
        for value in [
            {"web":{"state":"verified"}},
            {"web":{"commit":"<script>"}},
            {"web":{"run_id":"../other"}},
            {"web":{"password":"synthetic"}},
            {"other":{}},
        ]:
            with self.assertRaises(ValueError):
                report.render(value)
