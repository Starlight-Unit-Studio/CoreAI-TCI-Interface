#!/usr/bin/env python3
"""CoreAI 0.5.83: state files of the self-update (host side, run by root).

scripts/coreai-updater.sh calls this helper for everything that is JSON:

  notes CHANGELOG LOCAL_VERSION         sections newer than LOCAL_VERSION
  available FILE COMMIT VERSION NOTES_FILE [ERROR]
                                        result of a check (an error keeps the
                                        last known result)
  status FILE key=value ...             merges fields into status.json
  get FILE KEY                          prints one field
  request FILE                          reads the request of the update window
                                        (no symlinks, small, strict fields)
  auto-queue POLICY AVAILABLE STATUS REQUEST ATTEMPT LOCAL_COMMIT
                                        queues official main only when the
                                        owner explicitly enabled auto-updates
  follow FILE                           passes the installer output through
                                        (stdin to stdout, the update log) and
                                        turns its milestones into progress
  backups FOLDER OUT KEEP DAYS          0.9.9: keeps the newest KEEP database
                                        backups, none older than DAYS, and
                                        writes their start times to OUT

Every file is written to a temporary file in the same directory and renamed,
so a reader never sees half a file. Files are 0640 root:33 so the web app can
read them; it can never write here (var/update is root's).
"""

import json
import os
import re
import stat
import sys
import time
import tempfile
from datetime import datetime, timezone

NOTES_MAX = 8000
REQUEST_MAX = 4096
VERSION_RE = re.compile(r'^[0-9]+\.[0-9]+\.[0-9]+$')
COMMIT_RE = re.compile(r'^[0-9a-f]{40}$')
STATUS_KEYS = {
    'state', 'phase', 'message', 'started_at', 'finished_at', 'from_version',
    'to_version', 'commit', 'restart_ollama', 'requested_by', 'backup',
    'percent', 'step', 'failure_kind', 'attempted_commit', 'automatic',
}

# The installation (phase install) runs from 10 to 90 percent. Each milestone is
# a line that setup.sh, install.sh or the preflight prints; the update test
# checks that every one of them still exists in those scripts.
INSTALL_FROM, INSTALL_TO = 10, 90
MILESTONES = [
    ('Downloading the latest CoreAI: TCI Interface source from main.', 12, 'Downloading new source from GitHub.'),
    ('Current GitHub commit:', 14, 'New source downloaded.'),
    ('Existing installation detected.', 15, 'Replacing source files; preserving persistent data.'),
    ('Preparing isolated parallel operation', 18, 'Preparing the installation.'),
    ('Updating numeric content cache fingerprints', 20, 'Refreshing cache fingerprints.'),
    ('Checking packaged Python sources.', 22, 'Checking Python sources.'),
    ('Building isolated PHP, Python worker, and optional browser images.', 24, 'Building container images.'),
    ('Checking pdo_mysql in the newly built PHP image.', 40, 'Checking the PHP image.'),
    ('Building the image service', 41, 'Building the image service.'),
    ('Building disposable Python sandbox image', 42, 'Building the Python sandbox.'),
    ('Ollama base model', 50, 'Checking installed Cores.'),
    ('Creating separate Ollama model', 53, 'Creating Mara’s Core.'),
    ('Starting the dedicated CoreAI: TCI Interface database', 57, 'Starting the database.'),
    ('Applying all CoreAI: TCI Interface migrations', 60, 'Applying database migrations.'),
    ('Starting the dedicated SearXNG instance', 64, 'Starting web search.'),
    ('Starting CoreAI: TCI Interface web and PHP on', 67, 'Starting web and PHP services.'),
    ('Starting the isolated CoreAI: TCI Interface Python worker.', 73, 'Starting the Python worker.'),
    ('Update service active:', 75, 'Update service configured.'),
    ('Installation successful.', 77, 'Installation finished.'),
    ('Compose-Preflight, Version', 79, 'Checking installed components.'),
    ('Development source successfully installed:', 90, 'Installation verified.'),
]
# Docker builds print "[php 3/7]" or "[ 2/4]": they fill their stretch of the bar.
BUILD_STRETCHES = {24: 40, 42: 50}
BUILD_RE = re.compile(r'\[(?:[\w.-]+ +)?(\d+)/(\d+)\]')
PREFLIGHT_FROM, PREFLIGHT_TO = 79, 89
PREFLIGHT_RE = re.compile(r'^\[(?:OK|WARN|ERROR|FEHLER)\]')
PREFLIGHT_DEFAULT_LINES = 170
STATES = {'idle', 'running', 'done', 'failed'}


def now():
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def read_json(path):
    try:
        with open(path, 'r', encoding='utf-8') as handle:
            data = json.load(handle)
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def write_json(path, data):
    folder = os.path.dirname(os.path.abspath(path))
    fd, tmp = tempfile.mkstemp(prefix='.tmp-', dir=folder)
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(data, handle, ensure_ascii=False, indent=1, sort_keys=True)
            handle.write('\n')
        os.chmod(tmp, 0o640)
        if os.geteuid() == 0:
            os.chown(tmp, 0, 33)
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def version_key(text):
    return tuple(int(part) for part in text.split('.'))


def changelog_notes(changelog, local_version):
    """The changelog sections above LOCAL_VERSION (newest first), trimmed."""
    try:
        with open(changelog, 'r', encoding='utf-8', errors='replace') as handle:
            lines = handle.read().splitlines()
    except OSError:
        return ''
    local = version_key(local_version) if VERSION_RE.match(local_version or '') else None
    out = []
    taking = False
    for line in lines:
        head = re.match(r'^## ([0-9]+\.[0-9]+\.[0-9]+)\b', line)
        if head:
            version = head.group(1)
            if local is not None and version_key(version) <= local:
                break
            taking = True
            out.append(line)
            continue
        if taking:
            out.append(line)
    text = '\n'.join(out).strip()
    if len(text) > NOTES_MAX:
        cut = text.rfind('\n', 0, NOTES_MAX)
        text = text[:cut if cut > 0 else NOTES_MAX].rstrip() + '\n\n...'
    return text


def cmd_available(path, commit, version, notes_file, error=''):
    data = read_json(path)
    data['checked_at'] = now()
    if error:
        data['error'] = error[:200]
    else:
        if not COMMIT_RE.match(commit):
            raise SystemExit('invalid commit')
        data['error'] = ''
        data['latest_commit'] = commit
        data['latest_version'] = version if VERSION_RE.match(version or '') else ''
        notes = ''
        if notes_file:
            try:
                with open(notes_file, 'r', encoding='utf-8', errors='replace') as handle:
                    notes = handle.read(NOTES_MAX + 16).strip()
            except OSError:
                notes = ''
        data['notes'] = notes[:NOTES_MAX + 8]
    write_json(path, data)


def cmd_status(path, pairs):
    data = read_json(path)
    for pair in pairs:
        key, sep, value = pair.partition('=')
        if not sep or key not in STATUS_KEYS:
            raise SystemExit('invalid status field: ' + key)
        if key == 'state' and value not in STATES:
            raise SystemExit('invalid state: ' + value)
        if key in ('restart_ollama', 'automatic'):
            data[key] = value == '1'
        elif key in ('requested_by', 'percent'):
            data[key] = int(value) if value.isdigit() else 0
        else:
            data[key] = value[:600]
    data['updated_at'] = now()
    write_json(path, data)


def cmd_get(path, key):
    value = read_json(path).get(key, '')
    if isinstance(value, bool):
        value = '1' if value else '0'
    print(value)


def cmd_request(path):
    """Prints restart_ollama=0|1 and requested_by=N; exit 2 when unusable."""
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0))
    except OSError:
        return 2
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_size > REQUEST_MAX:
            return 2
        raw = os.read(fd, REQUEST_MAX + 1)
    finally:
        os.close(fd)
    try:
        data = json.loads(raw.decode('utf-8'))
    except (UnicodeDecodeError, ValueError):
        return 2
    if not isinstance(data, dict) or data.get('action') != 'update':
        return 2
    restart = data.get('restart_ollama')
    by = data.get('requested_by')
    if not isinstance(restart, bool) or not isinstance(by, int) or isinstance(by, bool) or by <= 0:
        return 2
    print('restart_ollama=' + ('1' if restart else '0'))
    print('requested_by=' + str(by))
    print('automatic=' + ('1' if data.get('automatic') is True else '0'))
    if data.get('automatic') is True:
        commit = data.get('automatic_commit', '')
        if not isinstance(commit, str) or not COMMIT_RE.fullmatch(commit):
            return 2
        print('automatic_commit=' + commit)
    return 0


def safe_policy(path):
    """Read owner-supplied preferences without following symlinks or giant files."""
    try:
        flags = os.O_RDONLY | os.O_NOFOLLOW | getattr(os, 'O_NONBLOCK', 0)
        fd = os.open(path, flags)
        try:
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode) or info.st_size > REQUEST_MAX:
                return {}
            raw = os.read(fd, REQUEST_MAX + 1)
        finally:
            os.close(fd)
        data = json.loads(raw.decode('utf-8'))
        return data if isinstance(data, dict) else {}
    except (OSError, UnicodeDecodeError, ValueError):
        return {}


def cmd_auto_allowed(policy_path):
    """Called by the worker before backup: a late click on 'Später' wins."""
    policy = safe_policy(policy_path)
    until = policy.get('snooze_until', 0)
    uid = policy.get('requested_by')
    return 0 if (policy.get('enabled') is True
                 and type(uid) is int and uid > 0
                 and type(until) is int and until <= int(time.time())) else 1


def cmd_auto_mark(path, commit):
    """Mark a commit as attempted only once the worker really starts."""
    if not COMMIT_RE.fullmatch(commit):
        raise SystemExit('invalid automatic update commit')
    previous = read_json(path)
    previous['commit'] = commit
    previous['started_at'] = now()
    write_json(path, previous)
    return 0


def cmd_auto_queue(policy_path, available_path, status_path, request_path, attempt_path, local_commit):
    """Server timer only: one opt-in automatic update per new official commit.

    Never start a failed commit again automatically. A newer merge is a new
    candidate. 'Later' is a server-side 60-minute hold, independent of the
    browser and of how many new merges arrive during that hour.
    """
    policy = safe_policy(policy_path)
    uid = policy.get('requested_by')
    until = policy.get('snooze_until', 0)
    if policy.get('enabled') is not True or type(uid) is not int or uid <= 0:
        return 0
    if type(until) is not int or until > int(time.time()):
        return 0
    available = read_json(available_path)
    commit = available.get('latest_commit', '')
    if not isinstance(commit, str) or not COMMIT_RE.fullmatch(commit):
        return 0
    if available.get('error') or commit == local_commit:
        return 0
    status = read_json(status_path)
    if status.get('state') in ('running', 'queued'):
        return 0
    if status.get('state') == 'failed' and status.get('attempted_commit') == commit:
        return 0
    attempt = read_json(attempt_path)
    if attempt.get('commit') == commit:
        return 0
    # Give the owner one full 10-minute check interval to choose 'Später'
    # before the first unattended install of each new merge.
    observed = int(attempt.get('observed_at') or 0)
    if attempt.get('observed_commit') != commit or observed <= 0:
        attempt.update({'observed_commit': commit, 'observed_at': int(time.time())})
        write_json(attempt_path, attempt)
        return 0
    if int(time.time()) - observed < 600:
        return 0
    request = {
        'action': 'update',
        'requested_by': uid,
        'restart_ollama': policy.get('restart_ollama') is True,
        'automatic': True,
        'automatic_commit': commit,
        'requested_at': now(),
    }
    try:
        fd = os.open(request_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640)
    except FileExistsError:
        return 0  # a manually requested update takes priority
    except OSError:
        return 0
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(request, handle)
            handle.write('\n')
        if os.geteuid() == 0:
            os.chown(request_path, 0, 33)
        attempt.update({'queued_commit': commit, 'queued_at': now()})
        write_json(attempt_path, attempt)
    except BaseException:
        try:
            os.unlink(request_path)
        except OSError:
            pass
        raise
    print('Automatisches CoreAI-Update vorgemerkt: ' + commit[:12])
    return 0


def cmd_follow(path):
    """Copies the installer output to stdout line by line and writes progress.

    Never stops early and never raises: the installer writes into this pipe,
    and a broken pipe would end the installation half way.
    """
    try:
        known = read_json(path)
        expected = int(known.get('preflight_lines') or 0) or PREFLIGHT_DEFAULT_LINES
    except Exception:  # noqa: BLE001 - progress is optional, the copy is not
        expected = PREFLIGHT_DEFAULT_LINES
    percent, step, stretch, preflight = INSTALL_FROM, '', None, 0
    out = sys.stdout.buffer
    while True:
        raw = sys.stdin.buffer.readline()
        if not raw:
            break
        try:
            out.write(raw)
            out.flush()
        except Exception:  # noqa: BLE001
            pass
        try:
            line = raw.decode('utf-8', 'replace').strip()
            text = re.sub(r'^\[[^\]]*\]\s*', '', line)
            if 'Preflight failed:' in text or 'Preflight fehlgeschlagen:' in text:
                data = read_json(path)
                data['failure_kind'] = 'preflight'
                data['updated_at'] = now()
                write_json(path, data)
            new_percent, new_step = percent, step
            for marker, mark, label in MILESTONES:
                if marker in text:
                    new_percent, new_step = max(percent, mark), label
                    stretch = mark if mark in BUILD_STRETCHES else None
                    break
            else:
                build = BUILD_RE.search(line) if stretch is not None else None
                if build and int(build.group(2)) > 0:
                    share = min(1.0, int(build.group(1)) / int(build.group(2)))
                    new_percent = max(percent, stretch + int((BUILD_STRETCHES[stretch] - stretch) * share))
                elif PREFLIGHT_RE.match(line):
                    preflight += 1
                    share = min(1.0, preflight / expected)
                    new_percent = max(percent, PREFLIGHT_FROM + int((PREFLIGHT_TO - PREFLIGHT_FROM) * share))
            new_percent = min(INSTALL_TO, new_percent)
            if new_percent != percent or new_step != step:
                percent, step = new_percent, new_step
                data = read_json(path)
                data['percent'] = percent
                if step:
                    data['step'] = step
                data['updated_at'] = now()
                write_json(path, data)
        except Exception:  # noqa: BLE001
            continue
    if preflight:
        try:
            data = read_json(path)
            data['preflight_lines'] = preflight
            write_json(path, data)
        except Exception:  # noqa: BLE001
            pass
    return 0


# 0.9.9 (#453): the database backups the updater takes before an update are kept
# for a limited time only. The newest BACKUPS_KEPT stay, none older than
# BACKUP_MAX_DAYS; a half-written dump left by a crash goes after a day and is
# listed until then, since it may hold part of the database.
# backups.json lists the remaining backups as start times only (no names, sizes
# or contents). The web app reads it to know until when a deleted account may
# still be inside a backup (api/account_erasure_ledger.php).
BACKUP_RE = re.compile(r'^coreai-([0-9]{8})-([0-9]{6})-v[0-9A-Za-z.+_-]*\.sql\.gz$')
BACKUP_PART_RE = re.compile(r'^coreai-[0-9]{8}-[0-9]{6}-v[0-9A-Za-z.+_-]*\.sql\.gz\.part$')
BACKUP_PART_MAX_AGE = 86400


def backup_started(name, info):
    """The start time in the file name (UTC, written by backup_database), else the file time."""
    match = BACKUP_RE.match(name)
    if match:
        try:
            stamp = datetime.strptime(match.group(1) + match.group(2), '%Y%m%d%H%M%S')
            return int(stamp.replace(tzinfo=timezone.utc).timestamp())
        except ValueError:
            pass
    return int(info.st_mtime)


def cmd_backups(folder, out, keep, max_days, now_ts=None):
    """Prunes the built-in backups and writes their start times; prints the number removed."""
    if not keep.isdigit() or not max_days.isdigit() or int(keep) < 1 or int(max_days) < 1:
        raise SystemExit('invalid backup limits')
    keep, max_age = int(keep), int(max_days) * 86400
    current = int(time.time()) if now_ts is None else now_ts
    if os.path.islink(folder) or not os.path.isdir(folder):
        raise SystemExit('backup folder missing')
    found, partial, removed, failed = [], [], 0, 0
    with os.scandir(folder) as entries:
        for entry in entries:
            if not entry.name.startswith('coreai-'):
                continue
            info = entry.stat(follow_symlinks=False)
            if not stat.S_ISREG(info.st_mode):
                continue
            if BACKUP_PART_RE.match(entry.name):
                if current - int(info.st_mtime) > BACKUP_PART_MAX_AGE:
                    try:
                        os.unlink(entry.path)
                        continue
                    except OSError:
                        failed += 1
                # A half-written dump may still hold what it read: listed while it exists.
                partial.append(backup_started(entry.name[:-len('.part')], info))
                continue
            if entry.name.endswith('.sql.gz'):
                found.append((backup_started(entry.name, info), entry.path))
    found.sort(reverse=True)
    kept = []
    for position, (started, path) in enumerate(found):
        if position < keep and current - started <= max_age:
            kept.append(started)
            continue
        try:
            os.unlink(path)
            removed += 1
        except OSError:
            failed += 1
            kept.append(started)
    write_json(out, {'version': 1, 'backups': sorted(kept + partial), 'updated_at': current,
                     'keep': keep, 'max_days': max_age // 86400})
    print(removed)
    return 1 if failed else 0


def main(argv):
    if len(argv) < 2:
        raise SystemExit(__doc__)
    command = argv[1]
    if command == 'notes' and len(argv) == 4:
        print(changelog_notes(argv[2], argv[3]))
        return 0
    if command == 'available' and len(argv) in (6, 7):
        cmd_available(argv[2], argv[3], argv[4], argv[5], argv[6] if len(argv) == 7 else '')
        return 0
    if command == 'status' and len(argv) >= 3:
        cmd_status(argv[2], argv[3:])
        return 0
    if command == 'get' and len(argv) == 4:
        cmd_get(argv[2], argv[3])
        return 0
    if command == 'request' and len(argv) == 3:
        return cmd_request(argv[2])
    if command == 'auto-allowed' and len(argv) == 3:
        return cmd_auto_allowed(argv[2])
    if command == 'auto-mark' and len(argv) == 4:
        return cmd_auto_mark(argv[2], argv[3])
    if command == 'auto-queue' and len(argv) == 8:
        return cmd_auto_queue(*argv[2:])
    if command == 'follow' and len(argv) == 3:
        return cmd_follow(argv[2])
    if command == 'backups' and len(argv) == 6:
        return cmd_backups(*argv[2:])
    raise SystemExit(__doc__)


if __name__ == '__main__':
    sys.exit(main(sys.argv))
