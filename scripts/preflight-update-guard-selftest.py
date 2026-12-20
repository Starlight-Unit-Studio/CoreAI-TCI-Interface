#!/usr/bin/env python3
"""Run the preflight update guard (0.9.21) against real processes that act like an update.

Every case builds a throwaway CoreAI directory with stand-in scripts at the real
paths (scripts/coreai-updater.sh, scripts/install.sh, scripts/preflight.sh and
the others). The updater stand-in opens and locks var/update/.lock like the
updater and writes its status file, then sleeps or runs the next step. The
guard blocks of both preflights are cut out of the shipped scripts and run, so
the wiring is tested and not a copy of it. No service, Docker or database is
needed, and nothing outside the throwaway directory is touched.
"""
from __future__ import annotations

import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import unittest

ROOT = Path(__file__).resolve().parents[1]
GUARD = ROOT / 'scripts/preflight-update-guard.py'
PREFLIGHTS = ('scripts/preflight.sh', 'scripts/preflight-native.sh')
LOCAL = 'a' * 40
NEWER = 'b' * 40

UPDATER = r'''#!/usr/bin/env bash
# Stand-in for scripts/coreai-updater.sh: its lock and status steps, then a pause.
set -eu
action="$1"
shift
exec 9>>"$GUARD_ROOT/var/update/.lock"
if command -v flock >/dev/null 2>&1; then
  flock -n 9
fi
if [[ "$action" == run ]]; then
  printf '{"state": "running", "phase": "install", "started_at": "2026-12-20T22:46:00Z", "from_version": "0.9.20"}\n' \
    > "$GUARD_ROOT/var/update/status.json"
fi
if [[ "$action" == check && -n "${QUEUE:-}" ]]; then
  sleep "${HOLD:-1}"
  if command -v flock >/dev/null 2>&1; then
    flock -u 9
  fi
  printf '{"action": "update"}\n' > "$GUARD_ROOT/var/update-request/request.json"
  HOLD=30 bash "$GUARD_ROOT/scripts/coreai-updater.sh" run </dev/null >/dev/null 2>&1 &
  exit 0
fi
rc=0
if (( $# )); then
  "$@" || rc=$?
else
  sleep "${HOLD:-30}"
fi
exit "$rc"
'''

STANDIN = r'''#!/usr/bin/env bash
# Stand-in for a CoreAI script: run the next step or pause.
set -eu
rc=0
if (( $# )); then
  "$@" || rc=$?
else
  sleep "${HOLD:-30}"
fi
exit "$rc"
'''

RUNNER = r'''#!/usr/bin/env bash
# Stand-in preflight: asks the guard about itself, like the real one with --self "$$".
set -eu
rc=0
python3 "$GUARD_ROOT/scripts/preflight-update-guard.py" "$@" --self "$$" || rc=$?
exit "$rc"
'''

SIBLING_RUNNER = r'''#!/usr/bin/env bash
# A preflight whose own subshell runs beside the guard (a pipeline, as in the end check).
set -eu
( sleep 3; true ) | python3 "$GUARD_ROOT/scripts/preflight-update-guard.py" start "$GUARD_ROOT" --wait 0 --self "$$"
'''


def function(source: str, name: str) -> str:
    match = re.search(r'(?m)^' + re.escape(name) + r'\(\) \{\n.*?^\}', source, re.S)
    if match is None:
        raise AssertionError('missing shell function: ' + name)
    return match.group()


def start_block(source: str) -> str:
    begin = source.index('# UPDATE_GUARD (0.9.21): a CoreAI update recreates')
    snap = source.index('update_guard_snapshot="$(', begin)
    return source[begin:source.index('\n', snap) + 1]


def end_block(source: str) -> str:
    begin = source.index('# UPDATE_GUARD (0.9.21): an update, an installation or a restart')
    opening = source.index('if [[ "$update_guard_state" != own ]]; then\n', begin)
    return source[begin:source.index('\nfi\n', opening) + 4]


def compose_base_line(source: str) -> str:
    match = re.search(r'(?m)^  update_guard_snapshot="\$\(service_markers \| python3 [^\n]*--base [^\n]*$', source)
    if match is None:
        raise AssertionError('scripts/preflight.sh: the container snapshot after Docker Compose is missing')
    return match.group().strip() + '\n'


class Fixture:
    def __init__(self):
        self.temp = tempfile.TemporaryDirectory(prefix='coreai-update-guard-')
        self.root = Path(os.path.realpath(self.temp.name)) / 'coreai'
        for folder in ('scripts', 'var/update', 'var/update-request'):
            (self.root / folder).mkdir(parents=True)
        (self.root / 'VERSION').write_text('0.9.20\n')
        (self.root / 'var/dev_source_commit').write_text(LOCAL + '\n')
        shutil.copy(GUARD, self.root / 'scripts/preflight-update-guard.py')
        self.write('scripts/coreai-updater.sh', UPDATER)
        for rel in ('scripts/install.sh', 'scripts/install-native.sh', 'scripts/update-from-main.sh',
                    'scripts/uninstall.sh', 'scripts/preflight-native.sh', 'setup.sh'):
            self.write(rel, STANDIN)
        self.write('scripts/preflight.sh', RUNNER)
        self.env = dict(os.environ, GUARD_ROOT=str(self.root))
        self.started: list[subprocess.Popen] = []

    def write(self, rel: str, text: str) -> Path:
        path = self.root / rel
        path.write_text(text)
        path.chmod(0o750)
        return path

    def background(self, rel: str, *args: str, **env: str) -> subprocess.Popen:
        proc = subprocess.Popen(['bash', str(self.root / rel), *args], env=dict(self.env, **env),
                                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                start_new_session=True)
        self.started.append(proc)
        self.wait_for_process(rel)
        return proc

    def wait_for_process(self, rel: str) -> None:
        target = str(self.root / rel)
        deadline = time.monotonic() + 10
        while time.monotonic() < deadline:
            for entry in os.listdir('/proc'):
                if entry.isdigit():
                    try:
                        args = Path('/proc', entry, 'cmdline').read_bytes().split(b'\0')
                    except OSError:
                        continue
                    if target.encode() in args:
                        if not rel.endswith('coreai-updater.sh') or (self.root / 'var/update/status.json').exists() \
                                or b'check' in args:
                            return
            time.sleep(0.05)
        raise AssertionError('stand-in did not start: ' + rel)

    def run(self, rel: str, *args: str, timeout: float = 30, **env: str) -> subprocess.CompletedProcess:
        return subprocess.run(['bash', str(self.root / rel), *args], env=dict(self.env, **env),
                              stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=timeout)

    def guard(self, *args: str, timeout: float = 30) -> tuple[str, str, subprocess.CompletedProcess]:
        result = self.run('scripts/preflight.sh', *args, timeout=timeout)
        state, _tab, detail = result.stdout.strip().partition('\t')
        return state, detail, result

    def var_listing(self) -> list[tuple[str, int, int]]:
        found = []
        for path in sorted((self.root / 'var').rglob('*')):
            info = path.lstat()
            found.append((str(path.relative_to(self.root)), info.st_size, info.st_mtime_ns))
        return found

    def close(self) -> None:
        for proc in self.started:
            try:
                os.killpg(proc.pid, signal.SIGTERM)
            except (ProcessLookupError, PermissionError):
                pass
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid, signal.SIGKILL)
        # The check stand-in starts its update in the background: end it as well.
        target = str(self.root).encode()
        for entry in os.listdir('/proc'):
            if entry.isdigit():
                try:
                    args = Path('/proc', entry, 'cmdline').read_bytes()
                except OSError:
                    continue
                if target in args and int(entry) != os.getpid():
                    try:
                        os.kill(int(entry), signal.SIGTERM)
                    except (ProcessLookupError, PermissionError):
                        pass
        self.temp.cleanup()


class GuardTests(unittest.TestCase):
    def setUp(self):
        self.fx = Fixture()

    def tearDown(self):
        self.fx.close()

    def status(self, **data):
        (self.fx.root / 'var/update/status.json').write_text(json.dumps(data))

    def test_nothing_alongside_is_clear(self):
        state, detail, result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual((state, result.returncode), ('clear', 0), result.stderr)
        self.assertEqual(detail, 'no update, installation or other preflight runs')

    def test_a_running_update_stops_a_preflight_without_touching_the_updater_files(self):
        updater = self.fx.background('scripts/coreai-updater.sh', 'run')
        (self.fx.root / 'var/update-request/request.json').write_text('{"action": "update"}\n')
        before = self.fx.var_listing()
        state, detail, result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual(state, 'running', result.stdout + result.stderr)
        self.assertIn(f'the CoreAI updater (process {updater.pid})', detail)
        self.assertIn('update started at 2026-12-20T22:46:00Z, phase install, from version 0.9.20', detail)
        self.assertEqual(self.fx.var_listing(), before, 'the guard changed a file of the updater')
        if shutil.which('flock'):
            probe = subprocess.run(['flock', '-n', str(self.fx.root / 'var/update/.lock'), 'true'])
            self.assertEqual(probe.returncode, 1, 'the updater lock must still be held by the updater')

    def test_the_updates_own_preflight_continues(self):
        # As in the update: the updater runs setup.sh, which runs the preflight.
        result = self.fx.run('scripts/coreai-updater.sh', 'run', 'bash', str(self.fx.root / 'setup.sh'),
                             'bash', str(self.fx.root / 'scripts/preflight.sh'), 'start', str(self.fx.root), '--wait', '0')
        self.assertEqual(result.stdout.strip(), 'own\tthe CoreAI updater', result.stderr)
        installer = self.fx.run('scripts/install.sh', 'bash', str(self.fx.root / 'scripts/preflight.sh'),
                                'start', str(self.fx.root), '--wait', '0')
        self.assertEqual(installer.stdout.strip(), 'own\tthe installer', installer.stderr)

    def test_an_installer_or_update_from_main_alongside_stops_a_preflight(self):
        for rel, name in (('scripts/install.sh', 'the installer'),
                          ('scripts/install-native.sh', 'the installer'),
                          ('scripts/update-from-main.sh', 'an update from main (scripts/update-from-main.sh)'),
                          ('scripts/uninstall.sh', 'the uninstaller'),
                          ('setup.sh', 'the CoreAI setup')):
            with self.subTest(rel=rel):
                proc = self.fx.background(rel)
                state, detail, result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
                self.assertEqual((state, detail), ('running', f'{name} (process {proc.pid})'), result.stderr)
                os.killpg(proc.pid, signal.SIGTERM)
                proc.wait(timeout=5)

    def test_only_the_outermost_process_of_an_update_is_named(self):
        updater = self.fx.background('scripts/coreai-updater.sh', 'run', 'bash', str(self.fx.root / 'setup.sh'),
                                     'bash', str(self.fx.root / 'scripts/install.sh'))
        self.fx.wait_for_process('scripts/install.sh')
        state, detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual(state, 'running')
        self.assertTrue(detail.startswith(f'the CoreAI updater (process {updater.pid}); update started at'), detail)
        self.assertNotIn('installer', detail)

    def test_a_short_update_check_is_waited_for(self):
        self.fx.background('scripts/coreai-updater.sh', 'check', HOLD='2')
        began = time.monotonic()
        state, detail, result = self.fx.guard('start', str(self.fx.root), '--wait', '15')
        self.assertEqual(state, 'clear', result.stdout + result.stderr)
        self.assertGreaterEqual(time.monotonic() - began, 1.0)
        self.assertRegex(result.stderr, r'Waiting up to 15 seconds: an update check \(process \d+\)\.')

    def test_an_update_queued_by_the_check_stops_the_preflight(self):
        self.fx.background('scripts/coreai-updater.sh', 'check', QUEUE='1', HOLD='1')
        state, detail, result = self.fx.guard('start', str(self.fx.root), '--wait', '20')
        self.assertEqual(state, 'running', result.stdout + result.stderr)
        self.assertRegex(detail, r'^the CoreAI updater \(process \d+\); update started at 2026-12-20T22:46:00Z')

    def test_a_request_that_never_starts_is_reported_after_the_wait(self):
        request = self.fx.root / 'var/update-request/request.json'
        request.write_text('{"action": "update"}\n')
        began = time.monotonic()
        state, detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '2')
        self.assertEqual(state, 'pending')
        self.assertEqual(detail, 'an update request waits in var/update-request, and no update started within 2 seconds')
        self.assertGreaterEqual(time.monotonic() - began, 2.0)
        self.assertEqual(request.read_text(), '{"action": "update"}\n')

    def test_a_running_status_without_an_update_process(self):
        self.status(state='running', phase='install', started_at='2026-12-20T20:00:00Z', from_version='0.9.19')
        spec = importlib.util.spec_from_file_location('update_guard', GUARD)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        visible = module.all_processes_visible(module.process_table())
        state, detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        if visible:
            self.assertEqual((state, detail), ('stale', 'update started at 2026-12-20T20:00:00Z, phase install, from version 0.9.19'))
        else:
            self.assertEqual(state, 'running')

    def test_another_preflight_stops_but_the_preflights_own_subshells_do_not(self):
        other = self.fx.background('scripts/preflight-native.sh')
        state, detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual((state, detail), ('preflight', f'another preflight (process {other.pid})'))
        os.killpg(other.pid, signal.SIGTERM)
        other.wait(timeout=5)
        self.fx.write('scripts/preflight.sh', SIBLING_RUNNER)
        result = self.fx.run('scripts/preflight.sh')
        self.assertEqual(result.stdout.strip().split('\t')[0], 'clear', result.stdout + result.stderr)

    def test_editors_and_other_programs_on_the_scripts_are_not_updates(self):
        proc = subprocess.Popen(['tail', '-f', str(self.fx.root / 'scripts/install.sh')], start_new_session=True,
                                stdout=subprocess.DEVNULL)
        self.fx.started.append(proc)
        cat = subprocess.Popen(['bash', '-c', 'sleep 30; cat "$0"', str(self.fx.root / 'scripts/coreai-updater.sh')],
                               start_new_session=True)
        self.fx.started.append(cat)
        time.sleep(0.3)
        state, _detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual(state, 'clear')

    def test_a_due_automatic_update_is_announced_with_the_updaters_own_conditions(self):
        auto = self.fx.root / 'var/update-request/auto.json'
        available = self.fx.root / 'var/update/available.json'
        auto.write_text(json.dumps({'enabled': True, 'requested_by': 1, 'snooze_until': 0}))
        available.write_text(json.dumps({'latest_commit': NEWER, 'latest_version': '0.9.21', 'error': ''}))
        state, detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
        self.assertEqual((state, detail), ('due', 'version 0.9.21 (commit bbbbbbbbbbbb)'))
        cases = {
            'snoozed': lambda: auto.write_text(json.dumps({'enabled': True, 'requested_by': 1, 'snooze_until': int(time.time()) + 600})),
            'switched off': lambda: auto.write_text(json.dumps({'enabled': False, 'requested_by': 1})),
            'installed': lambda: (self.fx.root / 'var/dev_source_commit').write_text(NEWER + '\n'),
            'attempted': lambda: (self.fx.root / 'var/update/auto-attempt.json').write_text(json.dumps({'commit': NEWER})),
            'failed before': lambda: self.status(state='failed', attempted_commit=NEWER),
            'check error': lambda: available.write_text(json.dumps({'latest_commit': NEWER, 'error': 'GitHub unreachable'})),
        }
        for name, change in cases.items():
            with self.subTest(case=name):
                auto.write_text(json.dumps({'enabled': True, 'requested_by': 1, 'snooze_until': 0}))
                available.write_text(json.dumps({'latest_commit': NEWER, 'latest_version': '0.9.21', 'error': ''}))
                (self.fx.root / 'var/dev_source_commit').write_text(LOCAL + '\n')
                for rel in ('var/update/auto-attempt.json', 'var/update/status.json'):
                    (self.fx.root / rel).unlink(missing_ok=True)
                change()
                state, _detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0')
                self.assertEqual(state, 'clear')

    def test_files_written_by_the_web_app_are_never_followed(self):
        fifo = self.fx.root / 'var/fifo'
        os.mkfifo(fifo)
        (self.fx.root / 'var/update-request/auto.json').symlink_to(fifo)
        (self.fx.root / 'var/update/available.json').symlink_to('/dev/zero')
        state, _detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0', timeout=10)
        self.assertEqual(state, 'clear')
        # A link to a valid policy counts as no policy: the guard reads what the updater reads.
        policy = self.fx.root / 'var/policy.json'
        policy.write_text(json.dumps({'enabled': True, 'requested_by': 1, 'snooze_until': 0}))
        (self.fx.root / 'var/update-request/auto.json').unlink()
        (self.fx.root / 'var/update-request/auto.json').symlink_to(policy)
        (self.fx.root / 'var/update/available.json').unlink()
        (self.fx.root / 'var/update/available.json').write_text(json.dumps({'latest_commit': NEWER, 'latest_version': '0.9.21'}))
        state, _detail, _result = self.fx.guard('start', str(self.fx.root), '--wait', '0', timeout=10)
        self.assertEqual(state, 'clear')

    def test_the_guard_source_has_no_way_to_take_or_change_the_lock(self):
        source = GUARD.read_text()
        for token in ('fcntl', 'flock', 'lockf', '.lock', 'O_WRONLY', 'O_RDWR', 'O_CREAT', "'w'", '"w"',
                      'unlink', 'remove(', 'rename', 'replace(', 'rmtree', 'mkdir', 'kill('):
            self.assertNotIn(token, source, 'the guard must only read: ' + token)

    def snapshot(self, markers: str = '', base: str | None = None) -> str:
        args = [sys.executable, str(self.fx.root / 'scripts/preflight-update-guard.py'), 'snapshot', str(self.fx.root)]
        if base is not None:
            args += ['--base', base]
        return subprocess.run(args, input=markers, capture_output=True, text=True, check=True).stdout.strip()

    def changes(self, before: str, markers: str = '') -> subprocess.CompletedProcess:
        # Through the stand-in preflight, so --self is a preflight and not this test's process.
        return subprocess.run(['bash', str(self.fx.root / 'scripts/preflight.sh'), 'changes', str(self.fx.root), before],
                              env=self.fx.env, input=markers, capture_output=True, text=True, timeout=30)

    def test_changes_during_a_preflight_are_named(self):
        markers = 'the browse container\told\tT1\trunning\nthe php container\tphp1\tT1\trunning\n'
        files_only = self.snapshot()
        before = self.snapshot(markers, base=files_only)
        self.assertEqual(json.loads(before)['markers']['the browse container'], ['old', 'T1', 'running'])
        quiet = self.changes(before, markers)
        self.assertEqual((quiet.returncode, quiet.stdout), (0, ''), quiet.stderr)
        (self.fx.root / 'VERSION').write_text('0.9.21\n')
        (self.fx.root / 'var/dev_source_commit').write_text(NEWER + '\n')
        self.status(state='done', started_at='2026-12-20T22:46:00Z')
        after = 'the browse container\tnew\tT2\trunning\nthe php container\tphp1\tT2\trunning\nthe voice container\tv\tT2\trunning\n'
        result = self.changes(before, after)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertEqual(result.stdout.strip(), '; '.join((
            'the source version changed from 0.9.20 to 0.9.21',
            'the installed commit changed from aaaaaaaaaaaa to bbbbbbbbbbbb',
            'a CoreAI update started at 2026-12-20T22:46:00Z',
            'the browse container was recreated',
            'the php container restarted',
            'the voice container appeared')))
        stopped = self.changes(before, 'the browse container\told\tT1\texited\n')
        self.assertIn('the browse container changed from running to exited', stopped.stdout)
        self.assertIn('the php container disappeared', stopped.stdout)

    def test_an_update_still_running_at_the_end_is_named(self):
        before = self.snapshot()
        updater = self.fx.background('scripts/coreai-updater.sh', 'run')
        result = self.changes(before)
        self.assertEqual(result.returncode, 1)
        self.assertIn(f'the CoreAI updater (process {updater.pid}) is running now', result.stdout)
        self.assertIn('a CoreAI update started at 2026-12-20T22:46:00Z', result.stdout)

    def test_an_unreadable_snapshot_is_a_guard_error_not_a_change(self):
        result = self.changes('not json')
        self.assertEqual((result.returncode, result.stdout.strip()), (2, 'the snapshot taken at the start of this preflight is unreadable'))


class WiringTests(unittest.TestCase):
    """The shipped blocks of both preflights, cut out and run in a throwaway directory."""

    def setUp(self):
        self.fx = Fixture()
        self.markers = self.fx.root / 'var/markers.txt'

    def tearDown(self):
        self.fx.close()

    def program(self, path: str, middle: str = '') -> str:
        source = (ROOT / path).read_text()
        definitions = '\n'.join(function(source, name) for name in ('ok', 'warn', 'fail'))
        footer = source[source.rindex('\nif (( FAILURES > 0 )); then'):]
        base = compose_base_line(source) if path == 'scripts/preflight.sh' else ''
        return ('#!/usr/bin/env bash\nset -Eeuo pipefail\nIFS=$\'\\n\\t\'\n'
                f'PROJECT_ROOT={self.fx.root}\nFAILURES=0\nFAILURE_MESSAGES=()\n'
                + definitions + '\n'
                + f'service_markers() {{\n  cat {self.markers} 2>/dev/null || true\n}}\n'
                + start_block(source) + base
                + "ok 'checks after the update guard'\n" + middle + '\n'
                + end_block(source) + footer)

    def label(self, path: str) -> str:
        return 'the browse container' if path == 'scripts/preflight.sh' else 'ember-coreui-browse.service'

    def test_a_running_update_ends_both_preflights_before_any_check(self):
        updater = self.fx.background('scripts/coreai-updater.sh', 'run')
        for path in PREFLIGHTS:
            with self.subTest(path=path):
                self.fx.write('scripts/preflight.sh', self.program(path))
                result = self.fx.run('scripts/preflight.sh')
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertNotIn('checks after the update guard', result.stdout)
                message = ('A CoreAI update, installation or uninstallation is running right now: '
                           f'the CoreAI updater (process {updater.pid}); update started at 2026-12-20T22:46:00Z, '
                           'phase install, from version 0.9.20. It restarts the services and runs its own preflight, '
                           'so this preflight stops here.')
                self.assertEqual(result.stderr.count(message), 2, result.stderr)
                self.assertIn('Preflight stopped early: 1 issue(s).\nFailed checks (repeated from above):\n[ERROR] ' + message,
                              result.stderr)

    def test_an_update_during_the_run_fails_both_preflights_at_the_end(self):
        for path in PREFLIGHTS:
            with self.subTest(path=path):
                label = self.label(path)
                (self.fx.root / 'VERSION').write_text('0.9.20\n')
                self.markers.write_text(f'{label}\told\tT1\trunning\n')
                middle = (f"printf '0.9.21\\n' > {self.fx.root}/VERSION\n"
                          f"printf '%s\\t%s\\t%s\\t%s\\n' '{label}' new T2 running > {self.markers}\n")
                self.fx.write('scripts/preflight.sh', self.program(path, middle))
                result = self.fx.run('scripts/preflight.sh')
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertIn('[OK]', result.stdout)
                self.assertIn('No CoreAI update, installation or other preflight runs alongside this preflight.', result.stdout)
                message = ('A CoreAI update, an installation or a service restart happened during this preflight: '
                           f'the source version changed from 0.9.20 to 0.9.21; {label} was recreated. '
                           'Checks that ran at the same time can have failed for that reason alone; '
                           'run the preflight again once it has finished.')
                self.assertEqual(result.stderr.count(message), 2, result.stderr)
                self.assertIn('Preflight failed: 1 issue(s).', result.stderr)

    def test_a_quiet_run_passes_both_preflights(self):
        for path in PREFLIGHTS:
            with self.subTest(path=path):
                self.markers.write_text(f'{self.label(path)}\tsame\tT1\trunning\n')
                self.fx.write('scripts/preflight.sh', self.program(path))
                result = self.fx.run('scripts/preflight.sh')
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertIn('No CoreAI update, installation or service restart happened during this preflight.', result.stdout)
                self.assertIn('Preflight successful.', result.stdout)
                self.assertNotIn('[ERROR]', result.stderr)

    def test_the_updates_own_preflight_is_not_failed_by_its_own_installation(self):
        for path in PREFLIGHTS:
            with self.subTest(path=path):
                (self.fx.root / 'VERSION').write_text('0.9.20\n')
                (self.fx.root / 'var/update/status.json').unlink(missing_ok=True)
                middle = f"printf '0.9.21\\n' > {self.fx.root}/VERSION\n"
                self.fx.write('scripts/preflight-native.sh', self.program(path, middle))
                result = self.fx.run('scripts/coreai-updater.sh', 'run', 'bash', str(self.fx.root / 'scripts/preflight-native.sh'))
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertIn('This preflight runs as part of a CoreAI update or installation.', result.stdout)
                self.assertNotIn('happened during this preflight', result.stdout + result.stderr)

    def test_a_due_automatic_update_is_a_warning(self):
        (self.fx.root / 'var/update-request/auto.json').write_text(json.dumps({'enabled': True, 'requested_by': 1}))
        (self.fx.root / 'var/update/available.json').write_text(json.dumps({'latest_commit': NEWER, 'latest_version': '0.9.21'}))
        for path in PREFLIGHTS:
            with self.subTest(path=path):
                self.fx.write('scripts/preflight.sh', self.program(path))
                result = self.fx.run('scripts/preflight.sh')
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertIn('[WARN]   An automatic CoreAI update to version 0.9.21 (commit bbbbbbbbbbbb) is due and can start '
                              'during this preflight; the last check of this preflight reports it if it does. '
                              'To hold it for 60 minutes first, choose Later in the update popup.', result.stderr)

    def test_a_live_test_names_a_browse_container_that_went_away(self):
        source = (ROOT / 'scripts/preflight.sh').read_text()
        ids, inspect = self.fx.root / 'var/ids', self.fx.root / 'var/inspect'
        program = ('set -Eeuo pipefail\nIFS=$\'\\n\\t\'\n'
                   f'compose() {{ [[ "$1 $2 $3" == "ps -q browse" ]] && cat {ids}; }}\n'
                   f'docker() {{ cat {inspect}; }}\n'
                   + function(source, 'service_marker') + '\n' + function(source, 'service_change_note') + '\n'
                   + 'before="$(service_marker browse)"\n'
                   + f'cat {self.fx.root}/var/next-ids > {ids}; cat {self.fx.root}/var/next-inspect > {inspect}\n'
                   + "printf '%s' \"$(service_change_note browse \"$before\")\"\n")
        cases = {
            'unchanged': ('c1', 'c1 T1 running', 'c1', 'c1 T1 running', ''),
            'removed': ('c1', 'c1 T1 running', '', '', ' (the browse container stopped or was removed while this test ran)'),
            'recreated': ('c1', 'c1 T1 running', 'c2', 'c2 T2 running',
                          ' (the browse container was recreated while this test ran, as a CoreAI update does)'),
            'restarted': ('c1', 'c1 T1 running', 'c1', 'c1 T2 running', ' (the browse container restarted or stopped while this test ran)'),
        }
        for name, (id1, inspect1, id2, inspect2, expected) in cases.items():
            with self.subTest(case=name):
                ids.write_text(id1 + '\n' if id1 else '')
                inspect.write_text(inspect1)
                (self.fx.root / 'var/next-ids').write_text(id2 + '\n' if id2 else '')
                (self.fx.root / 'var/next-inspect').write_text(inspect2)
                result = subprocess.run(['bash', '-c', program], capture_output=True, text=True, timeout=10)
                self.assertEqual((result.returncode, result.stdout), (0, expected), result.stderr)

    def test_every_browse_live_test_carries_the_container_note(self):
        source = (ROOT / 'scripts/preflight.sh').read_text()
        begin = source.index('  if is_enabled "${COREUI_INSTALL_BROWSE:-0}" && service_running browse; then\n    if compose exec -T browse php -r')
        block = source[begin:source.index("\n  mention_test=''", begin)]
        runs = re.findall(r'compose exec -T -e COREAI_BROWSE_LIVE=1 browse python3 scripts/', block)
        self.assertEqual(len(runs), 8)
        self.assertEqual(block.count('    browse_marker="$(service_marker browse)"\n'), 8)
        self.assertEqual(block.count('$(service_change_note browse "$browse_marker")"'), 8)


if __name__ == '__main__':
    unittest.main(verbosity=2)
