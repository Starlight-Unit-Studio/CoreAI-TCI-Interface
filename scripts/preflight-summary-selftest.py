#!/usr/bin/env python3
"""Run actual preflight diagnostics and stop blocks without services or production data."""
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


STOP = '\nif (( FAILURES > 0 )); then\n'
REPEAT = ("  printf 'Failed checks (repeated from above):\\n' >&2\n"
          "  printf '[ERROR] %s\\n' \"${FAILURE_MESSAGES[@]}\" >&2\n  exit 1\n")
# Every place that ends a preflight on recorded failures; a new one must be added here.
# 0.9.21: the update guard at the start of both preflights ends a run while an update runs.
STOP_BLOCKS = {'scripts/preflight.sh': 3, 'scripts/preflight-native.sh': 2}


def stop_blocks(source):
    blocks, start = [], source.find(STOP)
    while start >= 0:
        end = source.find('\nfi\n', start)
        if end < 0:
            raise AssertionError('Unterminated preflight stop block')
        blocks.append(source[start:end + 4])
        start = source.find(STOP, end)
    return blocks


class SummaryTests(unittest.TestCase):
    def run_fragment(self, path, actions, middle=''):
        source = (ROOT / path).read_text()
        definitions, footer = fragment(source)
        state = '\n'.join(re.findall(r'(?m)^(?:FAILURES=0|FAILURE_MESSAGES=\(\))$', source))
        program = 'set -Eeuo pipefail\nIFS=$\'\\n\\t\'\n' + state + '\n' + definitions + '\n' + actions + '\n' + middle + footer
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

    def test_every_stop_block_repeats_the_details(self):
        for path, count in STOP_BLOCKS.items():
            with self.subTest(path=path):
                blocks = stop_blocks((ROOT / path).read_text())
                self.assertEqual(len(blocks), count)
                for block in blocks:
                    self.assertIn(REPEAT, block)

    def test_early_stop_repeats_the_details_and_skips_later_checks(self):
        first = 'Packaged file check: scripts/voice-read-selftest.php is missing'
        second = 'Nginx blocks voice input (voice_input missing or microphone denied).'
        early = stop_blocks((ROOT / 'scripts/preflight.sh').read_text())[0]
        self.assertIn("Preflight stopped early: %d issue(s).", early)
        later = "\nok 'host checks after the early stop'\n"
        result = self.run_fragment('scripts/preflight.sh', "fail '" + first + "'\nwarn 'optional tool absent'\nfail '" + second + "'", early + later)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertNotIn('host checks after the early stop', result.stdout)
        self.assertNotIn('Preflight failed', result.stderr)
        summary = result.stderr.split('Preflight stopped early: 2 issue(s).\n', 1)[1]
        self.assertEqual(summary, 'Failed checks (repeated from above):\n[ERROR] ' + first + '\n[ERROR] ' + second + '\n')
        passed = self.run_fragment('scripts/preflight.sh', "ok 'actual passed check'", early + later)
        self.assertEqual(passed.returncode, 0, passed.stderr)
        self.assertIn('host checks after the early stop', passed.stdout)
        self.assertIn('Preflight successful.', passed.stdout)
        self.assertNotIn('stopped early', passed.stderr)


if __name__ == '__main__':
    unittest.main(verbosity=2)
