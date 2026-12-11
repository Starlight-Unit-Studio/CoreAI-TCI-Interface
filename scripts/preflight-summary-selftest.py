#!/usr/bin/env python3
"""Run actual preflight diagnostics/final blocks without services or production data."""
from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


def fragment(source):
    # Extract the shipping definitions, never substitute a test-only renderer.
    functions = []
    for name in ('ok', 'warn', 'fail'):
        match = re.search(r'(?m)^' + name + r'\(\) \{\n.*?^\}', source, re.S)
        if match is None:
            raise AssertionError('Missing preflight diagnostic function: ' + name)
        functions.append(match.group())
    footer = source[source.rfind('\nif (( FAILURES > 0 )); then'):]
    if not footer.startswith('\nif (( FAILURES > 0 )); then'):
        raise AssertionError('Missing preflight final status block')
    return '\n'.join(functions), footer


class SummaryTests(unittest.TestCase):
    def run_fragment(self, path, actions):
        source = (ROOT / path).read_text()
        definitions, footer = fragment(source)
        state = '\n'.join(re.findall(r'(?m)^(?:FAILURES=0|FAILURE_MESSAGES=\(\))$', source))
        program = 'set -Eeuo pipefail\nIFS=$\'\\n\\t\'\n' + state + '\n' + definitions + '\n' + actions + '\n' + footer
        return subprocess.run(['bash', '-c', program], capture_output=True, text=True, timeout=5)

    def test_errors_remain_blocking_and_repeat_the_actual_details_at_the_end(self):
        first = 'Read aloud-self-test: Voice read FAIL: account deletion queues its audio'
        second = 'Another check: line one\nline two: literal $(never-run) %s'
        actions = "fail '" + first + "'\nwarn 'optional tool absent'\nok 'later success'\nfail '" + second + "'\n"
        for path in ('scripts/preflight.sh', 'scripts/preflight-native.sh'):
            with self.subTest(path=path):
                result = self.run_fragment(path, actions)
                self.assertEqual(result.returncode, 1, result.stderr)
                self.assertNotIn('Preflight successful', result.stdout)
                self.assertEqual(result.stderr.count(first), 2)
                self.assertEqual(result.stderr.count(second), 2)
                summary = result.stderr.split('Preflight failed: 2 issue(s).\n', 1)[1]
                self.assertEqual(summary, 'Failed checks (repeated from above):\n[ERROR] ' + first + '\n[ERROR] ' + second + '\n')
                self.assertNotIn('optional tool', summary)

    def test_warnings_do_not_fail_a_preflight_or_create_an_empty_error(self):
        for path in ('scripts/preflight.sh', 'scripts/preflight-native.sh'):
            for actions in ("warn 'optional tool absent'\nok 'actual passed check'", "ok 'actual passed check'"):
                with self.subTest(path=path, actions=actions):
                    result = self.run_fragment(path, actions)
                    self.assertEqual(result.returncode, 0, result.stderr)
                    self.assertIn('Preflight successful.', result.stdout)
                    self.assertNotIn('Preflight failed', result.stderr)
                    self.assertNotIn('[ERROR]', result.stderr)


if __name__ == '__main__':
    unittest.main(verbosity=2)
