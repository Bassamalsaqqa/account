"""Regression checks for hosted verification and trusted local fallback."""
import unittest
from pathlib import Path

from verify import decision


class VerificationTest(unittest.TestCase):
    refusal = ["Job was not started because your account has exceeded its quota"]

    def test_all_assistant_validators_are_wired_once(self):
        tools = Path(__file__).resolve().parent
        script = (tools / "verify-web.sh").read_text().splitlines()
        expected = [f"python3 -OB tools/{p.name}" for p in tools.glob("validate-assistant-*.py")]
        self.assertTrue(expected)
        self.assertCountEqual(expected, [line for line in script if line.startswith("python3 -OB tools/validate-assistant-")])

    def test_first_attempt_refusal_allows_local_checks(self):
        run = dict(status="completed", conclusion="failure", run_attempt=1)
        self.assertEqual(decision(run, self.refusal), "local")

    def test_refused_rerun_cannot_clear_previous_test_failure(self):
        run = dict(status="completed", conclusion="failure", run_attempt=1)
        self.assertEqual(decision(run, []), "failed")
        run["run_attempt"] = 2
        self.assertEqual(decision(run, self.refusal), "failed")
        run["conclusion"] = "success"
        self.assertEqual(decision(run, []), "passed")

    def test_unknown_attempt_fails_closed(self):
        run = dict(status="completed", conclusion="startup_failure")
        self.assertEqual(decision(run, self.refusal), "failed")


if __name__ == "__main__":
    unittest.main()
