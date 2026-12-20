#!/usr/bin/env python3
"""Tell a preflight whether a CoreAI update runs alongside it (0.9.21).

An update (scripts/coreai-updater.sh run) reinstalls the source, recreates the
services and runs its own preflight. A preflight started by hand at the same
time loses its containers in the middle of live tests and reports errors that
belong to nobody. This guard lets a preflight stop before that happens and say
at its end when something changed while it ran.

It never opens, locks or writes any file of the updater: the updater discards
a waiting update request when its lock is taken. It reads the process table
(/proc), var/update/status.json, var/update/available.json,
var/update/auto-attempt.json, var/update-request/auto.json, VERSION and
var/dev_source_commit, and it only checks whether var/update-request/request.json
exists.

  start ROOT [--self PID] [--wait SECONDS]
      prints one line: STATE, a tab, a detail in English
      own        the preflight is part of an update or an installation
      clear      nothing runs alongside it
      running    an update, an installation or an uninstallation runs now
      preflight  another preflight runs now
      stale      the update status says running, but no update process exists
      pending    an update check or request did not settle within the wait
      due        an opt-in automatic update can start during the preflight
      unknown    the guard itself could not read the situation
  snapshot ROOT [--base SNAPSHOT]
      prints a JSON snapshot; service markers come on stdin, one per line:
      LABEL, tab, IDENTITY, tab, START, tab, STATE. With --base, the files
      part of SNAPSHOT is kept and only the markers are taken now.
  changes ROOT SNAPSHOT [--self PID]
      compares SNAPSHOT with now (markers again on stdin); prints the changes
      in English, joined by "; ", and exits 1 when there are any, 2 when
      the guard itself could not compare
"""
from __future__ import annotations

import argparse
import json
import os
import re
import stat
import sys
import time
from pathlib import Path

COMMIT_RE = re.compile(r'^[0-9a-f]{40}$')
VERSION_RE = re.compile(r'^\d{1,3}\.\d\.\d{1,2}$')
READ_MAX = 65536
SHELLS = {'bash', 'sh', 'dash', 'zsh', 'ksh'}
# Script, kind. Longer names first: scripts/install-native.sh before scripts/install.sh.
SCRIPTS = (
    ('scripts/coreai-updater.sh', 'updater'),
    ('scripts/update-from-main.sh', 'update'),
    ('scripts/install-native.sh', 'install'),
    ('scripts/install.sh', 'install'),
    ('scripts/uninstall.sh', 'uninstall'),
    ('scripts/preflight-native.sh', 'preflight'),
    ('scripts/preflight.sh', 'preflight'),
    ('setup.sh', 'setup'),
)
NAMES = {
    'updater-run': 'the CoreAI updater',
    'update': 'an update from main (scripts/update-from-main.sh)',
    'install': 'the installer',
    'uninstall': 'the uninstaller',
    'setup': 'the CoreAI setup',
    'preflight': 'another preflight',
    'updater-check': 'an update check',
}
CHANGING = ('updater-run', 'update', 'install', 'setup', 'uninstall')


def read_small(path: Path) -> bytes | None:
    """Read a regular file without following a symlink or blocking on a FIFO."""
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0))
    except OSError:
        return None
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_size > READ_MAX:
            return None
        return os.read(fd, READ_MAX + 1)
    except OSError:
        return None
    finally:
        os.close(fd)


def read_json(path: Path) -> dict:
    raw = read_small(path)
    if raw is None:
        return {}
    try:
        data = json.loads(raw.decode('utf-8'))
    except (UnicodeDecodeError, ValueError):
        return {}
    return data if isinstance(data, dict) else {}


def read_line(path: Path) -> str:
    raw = read_small(path)
    if raw is None:
        return ''
    return raw.decode('utf-8', 'replace').strip()[:200]


def exists(path: Path) -> bool:
    try:
        os.lstat(path)
        return True
    except OSError:
        return False


def process_table() -> dict[int, tuple[int, list[str]]]:
    table: dict[int, tuple[int, list[str]]] = {}
    try:
        entries = os.listdir('/proc')
    except OSError:
        return table
    for entry in entries:
        if not entry.isdigit():
            continue
        pid = int(entry)
        try:
            with open(f'/proc/{pid}/cmdline', 'rb') as handle:
                raw = handle.read(READ_MAX)
            ppid = 0
            with open(f'/proc/{pid}/status', 'r', encoding='utf-8', errors='replace') as handle:
                for line in handle:
                    if line.startswith('PPid:'):
                        ppid = int(line.split()[1])
                        break
        except (OSError, ValueError, IndexError):
            continue
        table[pid] = (ppid, [part.decode('utf-8', 'replace') for part in raw.split(b'\0') if part])
    return table


def all_processes_visible(table: dict) -> bool:
    """Root sees every process; without hidepid on /proc everybody does."""
    return os.geteuid() == 0 or 1 in table


def ancestors(pid: int, table: dict) -> list[int]:
    chain, seen = [], set()
    while pid > 0 and pid not in seen and pid in table:
        seen.add(pid)
        chain.append(pid)
        pid = table[pid][0]
    return chain


def descendants(pid: int, table: dict) -> set[int]:
    children: dict[int, list[int]] = {}
    for child, (parent, _args) in table.items():
        children.setdefault(parent, []).append(child)
    found, todo = set(), [pid]
    while todo:
        for child in children.get(todo.pop(), []):
            if child not in found:
                found.add(child)
                todo.append(child)
    return found


def script_argument(args: list[str]) -> tuple[int, str] | None:
    """The script a shell runs: bash [options] SCRIPT [arguments]."""
    if not args or os.path.basename(args[0]).lstrip('-') not in SHELLS:
        return None
    index = 1
    while index < len(args):
        arg = args[index]
        if arg in ('-c', '--'):
            return None if arg == '-c' else ((index + 1, args[index + 1]) if index + 1 < len(args) else None)
        if arg in ('-o', '+o', '-O', '+O', '--rcfile', '--init-file'):
            index += 2
            continue
        if arg.startswith('-') or arg.startswith('+'):
            index += 1
            continue
        return index, arg
    return None


def classify(pid: int, args: list[str], root: str) -> str | None:
    found = script_argument(args)
    if found is None:
        return None
    index, script = found
    for rel, kind in SCRIPTS:
        if script != rel and not script.endswith('/' + rel):
            continue
        path = script
        if not os.path.isabs(path):
            try:
                path = os.path.join(os.readlink(f'/proc/{pid}/cwd'), path)
            except OSError:
                path = ''
        if path:
            path = os.path.realpath(path)
            inside = path == os.path.join(root, rel)
            # The updater runs setup.sh from its own download directory.
            if rel == 'setup.sh' and not inside:
                inside = path.startswith('/tmp/coreai-update.') and path.endswith('/setup.sh')
            if not inside:
                return None
        elif rel == 'setup.sh':
            return None  # a setup.sh somewhere, its directory unreadable for this user
        if kind == 'updater':
            action = args[index + 1] if index + 1 < len(args) else ''
            return 'updater-run' if action == 'run' else 'updater-check'
        return kind
    return None


class World:
    """One reading of the processes and the update files."""

    def __init__(self, root: Path, self_pid: int):
        self.root = root
        self.real = os.path.realpath(root)
        self.table = process_table()
        if self_pid not in self.table:
            self_pid = os.getppid()
        own_line = ancestors(self_pid, self.table)
        self.ancestors = own_line
        self.mine = set(own_line) | descendants(self_pid, self.table) | set(ancestors(os.getpid(), self.table))
        self.kinds = {}
        for pid, (_ppid, args) in self.table.items():
            kind = classify(pid, args, self.real)
            if kind:
                self.kinds[pid] = kind
        self.status = read_json(root / 'var/update/status.json')

    def own(self) -> str | None:
        # The outermost one names it: the updater rather than the setup it started.
        found = [self.kinds[pid] for pid in self.ancestors if self.kinds.get(pid) in CHANGING]
        return found[-1] if found else None

    def foreign(self, kinds: tuple[str, ...]) -> list[tuple[int, str]]:
        found = {pid: kind for pid, kind in self.kinds.items() if kind in kinds and pid not in self.mine}
        # Name only the outermost process: the updater, not every installer step below it.
        return sorted((pid, kind) for pid, kind in found.items()
                      if not any(parent in found for parent in ancestors(pid, self.table)[1:]))


def describe(found: list[tuple[int, str]]) -> str:
    return ', '.join(f'{NAMES[kind]} (process {pid})' for pid, kind in found)


def status_detail(status: dict) -> str:
    parts = []
    if status.get('started_at'):
        parts.append('started at ' + str(status['started_at'])[:40])
    if status.get('phase'):
        parts.append('phase ' + str(status['phase'])[:40])
    if status.get('from_version'):
        parts.append('from version ' + str(status['from_version'])[:20])
    return ', '.join(parts)


def automatic_update_due(root: Path, status: dict) -> str | None:
    """The same conditions as the updater's auto-queue, read only."""
    policy = read_json(root / 'var/update-request/auto.json')
    uid, until = policy.get('requested_by'), policy.get('snooze_until', 0)
    if policy.get('enabled') is not True or type(uid) is not int or uid <= 0:
        return None
    if type(until) is not int or until > int(time.time()):
        return None
    available = read_json(root / 'var/update/available.json')
    commit = available.get('latest_commit', '')
    if not isinstance(commit, str) or not COMMIT_RE.fullmatch(commit) or available.get('error'):
        return None
    if commit == read_line(root / 'var/dev_source_commit'):
        return None
    if status.get('state') == 'failed' and status.get('attempted_commit') == commit:
        return None
    if read_json(root / 'var/update/auto-attempt.json').get('commit') == commit:
        return None
    version = available.get('latest_version', '')
    label = f'version {version} ' if isinstance(version, str) and VERSION_RE.fullmatch(version) else ''
    return f'{label}(commit {commit[:12]})'


def evaluate(root: Path, self_pid: int) -> tuple[str, str]:
    world = World(root, self_pid)
    own = world.own()
    if own:
        return 'own', NAMES[own]
    changing = world.foreign(CHANGING)
    if changing:
        detail = describe(changing)
        if world.status.get('state') == 'running' and status_detail(world.status):
            detail += '; update ' + status_detail(world.status)
        return 'running', detail
    if world.status.get('state') == 'running':
        if all_processes_visible(world.table):
            return 'stale', 'update ' + (status_detail(world.status) or 'without a start time')
        return 'running', 'the update status says so, update ' + (status_detail(world.status) or 'without a start time')
    checks = world.foreign(('updater-check',))
    if checks:
        return 'checking', describe(checks)
    if exists(root / 'var/update-request/request.json'):
        return 'requested', 'an update request waits in var/update-request'
    others = world.foreign(('preflight',))
    if others:
        return 'preflight', describe(others)
    due = automatic_update_due(root, world.status)
    if due:
        return 'due', due
    return 'clear', 'no update, installation or other preflight runs'


def command_start(root: Path, self_pid: int, wait: float) -> int:
    deadline = time.monotonic() + max(0.0, wait)
    announced = False
    while True:
        try:
            state, detail = evaluate(root, self_pid)
        except Exception as error:  # a reading aid must not stop a preflight by its own fault
            state, detail = 'unknown', f'{type(error).__name__}: {str(error)[:200]}'
        if state not in ('checking', 'requested'):
            break
        if time.monotonic() >= deadline:
            state = 'pending'
            detail += f', and no update started within {int(wait)} seconds'
            break
        if not announced:
            print(f'Waiting up to {int(wait)} seconds: {detail}.', file=sys.stderr, flush=True)
            announced = True
        time.sleep(1)
    print(f'{state}\t{detail}')
    return 0


def read_markers(text: str) -> dict[str, list[str]]:
    markers = {}
    for line in text.splitlines():
        parts = line.rstrip('\r').split('\t')
        if len(parts) == 4 and parts[0]:
            markers[parts[0][:120]] = [part[:200] for part in parts[1:]]
    return markers


def snapshot(root: Path, markers_text: str) -> dict:
    status = read_json(root / 'var/update/status.json')
    return {
        'version': read_line(root / 'VERSION'),
        'commit': read_line(root / 'var/dev_source_commit'),
        'update_started_at': str(status.get('started_at', ''))[:40],
        'markers': read_markers(markers_text),
    }


def changes(before: dict, now: dict, running: list[tuple[int, str]]) -> list[str]:
    found = []
    if before.get('version') != now['version']:
        found.append(f"the source version changed from {before.get('version') or 'none'} to {now['version'] or 'none'}")
    if before.get('commit') != now['commit']:
        old, new = (before.get('commit') or 'none')[:12], (now['commit'] or 'none')[:12]
        found.append(f'the installed commit changed from {old} to {new}')
    if before.get('update_started_at') != now['update_started_at'] and now['update_started_at']:
        found.append(f"a CoreAI update started at {now['update_started_at']}")
    old_markers = before.get('markers') if isinstance(before.get('markers'), dict) else {}
    for label in sorted(set(old_markers) | set(now['markers'])):
        old, new = old_markers.get(label), now['markers'].get(label)
        if old == new:
            continue
        if not isinstance(old, list) or len(old) != 3:
            found.append(f'{label} appeared')
        elif new is None:
            found.append(f'{label} disappeared')
        elif old[0] != new[0]:
            found.append(f'{label} was recreated')
        elif old[1] != new[1]:
            found.append(f'{label} restarted')
        else:
            found.append(f'{label} changed from {old[2]} to {new[2]}')
    if running:
        found.append(describe(running) + ' is running now')
    return found


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description='Detect a CoreAI update alongside a preflight.')
    parser.add_argument('command', choices=('start', 'snapshot', 'changes'))
    parser.add_argument('root')
    parser.add_argument('snapshot', nargs='?')
    parser.add_argument('--self', dest='self_pid', type=int, default=os.getppid())
    parser.add_argument('--wait', type=float, default=90.0)
    parser.add_argument('--base')
    args = parser.parse_args(argv)
    root = Path(args.root)
    if args.command == 'start':
        return command_start(root, args.self_pid, args.wait)
    markers_text = '' if sys.stdin is None or sys.stdin.isatty() else sys.stdin.read(READ_MAX)
    if args.command == 'snapshot':
        taken = snapshot(root, markers_text)
        if args.base:
            try:
                base = json.loads(args.base)
            except ValueError:
                base = None
            if isinstance(base, dict):
                base['markers'] = taken['markers']
                taken = base
        print(json.dumps(taken, sort_keys=True))
        return 0
    try:
        before = json.loads(args.snapshot or '')
    except ValueError:
        before = None
    if not isinstance(before, dict):
        print('the snapshot taken at the start of this preflight is unreadable')
        return 2
    try:
        now = snapshot(root, markers_text)
        found = changes(before, now, World(root, args.self_pid).foreign(CHANGING))
    except Exception as error:  # exit 2: the guard failed, not the preflight's checks
        print(f'{type(error).__name__}: {str(error)[:200]}')
        return 2
    if found:
        print('; '.join(found))
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
