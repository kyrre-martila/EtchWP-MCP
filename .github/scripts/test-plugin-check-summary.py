"""Regression tests for the Plugin Check baseline gate."""
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest

SCRIPT = pathlib.Path(__file__).with_name("plugin-check-summary.py")


class BaselineGate(unittest.TestCase):
    def run_gate(self, report):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            (root / "report").write_text(report)
            (root / "baseline").write_text(json.dumps({
                "counts": {"a.php|ERROR|rule.a": 1}
            }))
            result = subprocess.run(
                [sys.executable, str(SCRIPT), str(root / "report"),
                 str(root / "baseline")],
                env={**os.environ, "GITHUB_STEP_SUMMARY": str(root / "summary")},
                capture_output=True, text=True,
            )
            return result

    def report(self, file="a.php", severity="ERROR", code="rule.a", count=1):
        return "FILE: " + file + "\n" + json.dumps(
            [{"type": severity, "code": code}] * count
        ) + "\n"

    def test_existing(self):
        self.assertEqual(self.run_gate(self.report()).returncode, 0)

    def test_fixed(self):
        self.assertEqual(self.run_gate("").returncode, 0)

    def test_increased_count(self):
        result = self.run_gate(self.report(count=2))
        self.assertEqual(result.returncode, 1)
        self.assertIn("Findings above baseline (per file and rule): 1", result.stdout)

    def test_new_file(self):
        self.assertEqual(self.run_gate(self.report(file="b.php")).returncode, 1)

    def test_new_rule(self):
        self.assertEqual(self.run_gate(self.report(code="rule.b")).returncode, 1)

    def test_new_warning(self):
        self.assertEqual(self.run_gate(self.report(severity="WARNING")).returncode, 1)

    def test_invalid_reports(self):
        for report in ("garbage", "FILE: a.php\n", "FILE: a.php\n{}",
                       self.report() + self.report()):
            with self.subTest(report=report):
                result = self.run_gate(report)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("Traceback", result.stderr)


if __name__ == "__main__":
    unittest.main()
