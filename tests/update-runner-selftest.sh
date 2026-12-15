#!/usr/bin/env bash
# CoreAI 0.5.83: offline test of the host updater (scripts/coreai-updater.sh).
# git, curl, systemctl and the Compose stack are stand-ins; no GitHub, Docker,
# Ollama or /opt path is touched. Needs root (the updater hands files to UID 33).
set -Eeuo pipefail
IFS=$'\n\t'

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
# 0.8.37: a temporary folder where the stand-in programs may run (a hardened host mounts /tmp noexec).
# shellcheck source=scripts/lib/exec-tmp.sh
source "$ROOT/scripts/lib/exec-tmp.sh"
WORK="$(coreai_exec_mktemp coreai-updater-test "$ROOT")" || { echo 'Update runner test: no temporary folder allows running programs' >&2; exit 1; }
trap 'rm -rf -- "$WORK"' EXIT
APP="$WORK/opt/ember-coreui"
BIN="$WORK/bin"
LOG="$WORK/calls.log"
A=$(printf 'a%.0s' {1..40})
B=$(printf 'b%.0s' {1..40})
mkdir -p "$APP/scripts/lib" "$APP/var" "$BIN" "$WORK/remote"
cp "$ROOT/scripts/coreai-updater.sh" "$APP/scripts/"
cp "$ROOT/scripts/lib/coreai_update_state.py" "$APP/scripts/lib/"
printf '0.5.83\n' > "$APP/VERSION"
printf '%s\n' "$A" > "$APP/var/dev_source_commit"
printf 'COREUI_HTTP_PORT=9080\nCOREUI_INSTALL_BROWSE=1\n' > "$APP/var/compose.env"
: > "$LOG"

# What main offers.
printf '0.5.84\n' > "$WORK/remote/VERSION"
cat > "$WORK/remote/CHANGELOG.md" <<'MD'
# CoreAI: TCI Interface

## 0.5.85 - 31.10.2026

- Noch neuer.

## 0.5.84 - 30.10.2026

- **Neue Stimme:** Mara spricht.

## 0.5.83 - 29.10.2026

- Schon installiert.
MD
cat > "$WORK/remote/setup.sh" <<SETUP
#!/usr/bin/env bash
set -Eeuo pipefail
TARGET_DIR='$APP'
printf 'setup %s\n' "\${COREUI_SETUP_SOURCE:-}" >> '$LOG'
printf '[CoreAI: TCI Interface Setup] Downloading the latest CoreAI: TCI Interface source from main.\n'
printf '[CoreAI: TCI Interface] Building isolated PHP, Python worker, and optional browser images.\n'
printf '#7 [php 3/6] RUN apt-get update\n' >&2
[[ "\${FAKE_SETUP_FAIL:-}" != 1 ]] || exit 9
printf '[CoreAI: TCI Interface] Installation successful. Local endpoint: http://127.0.0.1:9080/\n'
printf '[OK]     Preflight-Zeile\n'
printf '[CoreAI: TCI Interface Setup] Development source successfully installed: %s\n' '$B'
printf '0.5.85\n' > "\$TARGET_DIR/VERSION"
printf '%s\n' '$B' > "\$TARGET_DIR/var/dev_source_commit"
SETUP

cat > "$APP/scripts/stack.sh" <<STACK
#!/usr/bin/env bash
printf 'stack %s\n' "\$*" >> '$LOG'
if [[ "\$1" == exec ]]; then
  [[ "\${FAKE_DUMP_FAIL:-}" != 1 ]] || exit 3
  printf -- '-- MariaDB dump\nCREATE DATABASE ember_coreui;\n'
fi
STACK
cat > "$BIN/git" <<GIT
#!/usr/bin/env bash
printf 'git %s\n' "\$*" >> '$LOG'
[[ "\${FAKE_GIT_FAIL:-}" != 1 ]] || exit 128
[[ "\$1" == ls-remote ]] && printf '%s\trefs/heads/main\n' '$B'
GIT
cat > "$BIN/curl" <<CURL
#!/usr/bin/env bash
out=''; url=''
while ((\$#)); do
  case "\$1" in -o) shift; out="\$1" ;; http*) url="\$1" ;; esac
  shift
done
printf 'curl %s\n' "\$url" >> '$LOG'
case "\$url" in
  */$B/VERSION) cp '$WORK/remote/VERSION' "\$out" ;;
  */$B/CHANGELOG.md) cp '$WORK/remote/CHANGELOG.md' "\$out" ;;
  */$B/setup.sh) cp "\${FAKE_SETUP_FILE:-$WORK/remote/setup.sh}" "\$out" ;;
  http://127.0.0.1:*) exit 0 ;;
  *) exit 22 ;;
esac
CURL
cat > "$BIN/systemctl" <<SYSTEMCTL
#!/usr/bin/env bash
printf 'systemctl %s\n' "\$*" >> '$LOG'
exit 0
SYSTEMCTL
chmod 0755 "$BIN"/* "$APP/scripts/"*.sh "$WORK/remote/setup.sh"
export PATH="$BIN:$PATH"
UPD="$APP/scripts/coreai-updater.sh"
json() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get(sys.argv[2], ""))' "$1" "$2"; }
fail() { echo "FAIL: $*" >&2; exit 1; }

# Fail early with the precise Bash error instead of hiding it behind the
# generic Preflight result. The real host updater must parse before use.
bash -n "$UPD" || fail 'host updater Bash syntax'

# Check: newest main, its version and the changelog above the installed version.
"$UPD" check > /dev/null
AV="$APP/var/update/available.json"
[[ "$(json "$AV" latest_commit)" == "$B" && "$(json "$AV" latest_version)" == '0.5.84' ]] || fail 'check result'
notes="$(json "$AV" notes)"
[[ "$notes" == *'## 0.5.85'* && "$notes" == *'**Neue Stimme:**'* && "$notes" != *'Schon installiert'* ]] || fail "notes: $notes"
[[ "$(stat -c '%a %g' "$AV")" == '640 33' ]] || fail 'available.json 0640 root:33'
[[ "$(stat -c '%a %u' "$APP/var/update-request")" == '770 33' && "$(stat -c '%a' "$APP/var/backups")" == '700' ]] || fail 'folders'
# GitHub down: the last result stays, the error is noted; "Jetzt pruefen" file is consumed.
touch "$APP/var/update-request/check"
FAKE_GIT_FAIL=1 "$UPD" check > /dev/null
[[ "$(json "$AV" error)" == 'github_unreachable' && "$(json "$AV" latest_commit)" == "$B" ]] || fail 'error keeps last result'
[[ ! -e "$APP/var/update-request/check" ]] || fail 'check request not consumed'

# Automatic updates are server-side and disabled by default. Even when
# enabled, a one-hour Later pause prevents queueing; after the grace period
# a new official commit may queue, but a late pause still wins before backup.
POL="$APP/var/update-request/auto.json"
ATT="$APP/var/update/auto-attempt.json"
printf '{"enabled":true,"requested_by":7,"restart_ollama":false,"snooze_until":2147483647}\n' > "$POL"
"$UPD" check > /dev/null
[[ ! -e "$APP/var/update-request/request.json" ]] || fail 'auto update ignored the Later pause'
printf '{"observed_commit":"%s","observed_at":1}\n' "$B" > "$ATT"
printf '{"enabled":true,"requested_by":7,"restart_ollama":false,"snooze_until":0}\n' > "$POL"
"$UPD" check > /dev/null
auto="$APP/var/update-request/request.json"
[[ -f "$auto" && "$(json "$auto" automatic)" == 'True' ]] || fail 'auto update not queued after grace'
[[ "$(json "$auto" automatic_commit)" == "$B" ]] || fail 'auto update not pinned to checked commit'
# The Inhaber presses 'Später' before the host begins a queued auto update.
printf '{"enabled":true,"requested_by":7,"restart_ollama":false,"snooze_until":2147483647}\n' > "$POL"
: > "$LOG"
"$UPD" run > /dev/null
[[ ! -e "$auto" && ! -e "$APP/var/update/status.json" ]] || fail 'late Later did not cancel unstarted automatic update'
! grep -q '^setup\|^stack' "$LOG" || fail 'auto update executed despite Later pause'
[[ "$(json "$ATT" commit)" == '' ]] || fail 'cancelled auto request marked as attempted'
printf '{"enabled":false,"requested_by":7,"restart_ollama":false,"snooze_until":0}\n' > "$POL"

# Run without a request: nothing happens.
"$UPD" run > /dev/null
[[ ! -e "$APP/var/update/status.json" ]] || fail 'run without request'
# A planted symlink is removed, never followed.
ln -s /etc/hostname "$APP/var/update-request/request.json"
"$UPD" run > /dev/null
[[ ! -e "$APP/var/update-request/request.json" && ! -L "$APP/var/update-request/request.json" && ! -e "$APP/var/update/status.json" ]] || fail 'symlink request'
# Malformed requests too.
printf '{"action":"update","requested_by":"1; rm -rf /","restart_ollama":true}' > "$APP/var/update-request/request.json"
"$UPD" run > /dev/null
[[ ! -e "$APP/var/update-request/request.json" && ! -e "$APP/var/update/status.json" ]] || fail 'malformed request'
! grep -q '^setup' "$LOG" || fail 'setup ran for an invalid request'

# A failing backup stops before anything changes.
printf '{"action":"update","requested_by":1,"restart_ollama":true}' > "$APP/var/update-request/request.json"
FAKE_DUMP_FAIL=1 "$UPD" run > /dev/null 2>&1 && fail 'failed backup reported success'
ST="$APP/var/update/status.json"
[[ "$(json "$ST" state)" == 'failed' && "$(json "$ST" phase)" == 'backup' ]] || fail 'backup failure state'
! grep -q '^setup' "$LOG" || fail 'setup ran without a backup'
[[ "$(cat "$APP/VERSION")" == '0.5.83' ]] || fail 'version changed after failed backup'

# A setup.sh that would install somewhere else is refused.
sed "s|^TARGET_DIR=.*|TARGET_DIR='/opt/elsewhere'|" "$WORK/remote/setup.sh" > "$WORK/remote/other-setup.sh"
printf '{"action":"update","requested_by":1,"restart_ollama":false}' > "$APP/var/update-request/request.json"
FAKE_SETUP_FILE="$WORK/remote/other-setup.sh" "$UPD" run > /dev/null 2>&1 && fail 'foreign target accepted'
[[ "$(json "$ST" phase)" == 'download' && "$(json "$ST" message)" == *'targets a different directory'* ]] || fail 'foreign target state'
! grep -q '^setup' "$LOG" || fail 'foreign setup ran'

# A failing installation: state failed, the stack is brought up so the window can say so.
printf '{"action":"update","requested_by":1,"restart_ollama":false}' > "$APP/var/update-request/request.json"
: > "$LOG"
FAKE_SETUP_FAIL=1 "$UPD" run > /dev/null 2>&1 && fail 'failed setup reported success'
[[ "$(json "$ST" state)" == 'failed' && "$(json "$ST" phase)" == 'install' ]] || fail 'install failure state'
grep -q '^stack up -d$' "$LOG" || fail 'stack not brought up after failure'

# Installer progress: every milestone still exists in setup.sh, install.sh or the preflight.
python3 -I - "$ROOT" <<'PY' || fail 'a progress milestone no longer exists in the installer'
import importlib.util, sys
root = sys.argv[1]
spec = importlib.util.spec_from_file_location('state', root + '/scripts/lib/coreai_update_state.py')
state = importlib.util.module_from_spec(spec)
spec.loader.exec_module(state)
text = ''.join(open(root + '/' + f, encoding='utf-8').read() for f in ('setup.sh', 'scripts/install.sh', 'scripts/preflight.sh'))
missing = [marker for marker, _, _ in state.MILESTONES if marker not in text]
marks = [mark for _, mark, _ in state.MILESTONES]
assert not missing, missing
assert marks == sorted(marks) and marks[0] > state.INSTALL_FROM and marks[-1] == state.INSTALL_TO, marks
PY
FOLLOW=(python3 -I "$APP/scripts/lib/coreai_update_state.py" follow)
PST="$WORK/progress.json"
pct() { json "$PST" percent; }
printf '{"preflight_lines": 10}' > "$PST"
printf '%s\n' '[CoreAI: TCI Interface] Building isolated PHP, Python worker, and optional browser images.' '#7 [php 3/6] RUN apt-get update' \
  > "$WORK/t1.txt"
"${FOLLOW[@]}" "$PST" < "$WORK/t1.txt" > "$WORK/t1.out"
cmp -s "$WORK/t1.txt" "$WORK/t1.out" || fail 'the installer output is not passed through unchanged'
[[ "$(pct)" == 32 && "$(json "$PST" step)" == 'Building container images.' ]] || fail "docker build progress: $(cat "$PST")"
{ cat "$WORK/t1.txt"; printf '#3 [php 1/6] FROM php\n'; } | "${FOLLOW[@]}" "$PST" > /dev/null
[[ "$(pct)" == 32 ]] || fail 'progress never goes back'
{ printf '%s\n' 'CoreAI: TCI Interface Compose-Preflight, Version 0.5.84'; for i in 1 2 3 4 5; do printf '[OK]     Check %s\n' "$i"; done; } \
  | "${FOLLOW[@]}" "$PST" > /dev/null
[[ "$(pct)" == 84 && "$(json "$PST" step)" == 'Checking installed components.' ]] || fail "preflight progress: $(cat "$PST")"
[[ "$(json "$PST" preflight_lines)" == 5 ]] || fail 'preflight length kept for the next update'
printf '[CoreAI: TCI Interface Setup] Development source successfully installed: x\n' | "${FOLLOW[@]}" "$PST" > /dev/null
[[ "$(pct)" == 90 ]] || fail 'installation ends at 90 percent'
# Garbage and a missing status folder never stop the copy (a broken pipe would stop the installer).
head -c 20000 /dev/urandom > "$WORK/junk.bin"
"${FOLLOW[@]}" "$WORK/missing/status.json" < "$WORK/junk.bin" > "$WORK/junk.out" || fail 'follower failed on junk'
cmp -s "$WORK/junk.bin" "$WORK/junk.out" || fail 'junk not passed through'

# The real thing: backup, official setup of main, workers and Ollama restarted.
printf '{"action":"update","requested_by":5,"restart_ollama":true}' > "$APP/var/update-request/request.json"
: > "$LOG"
"$UPD" run > /dev/null
[[ "$(json "$ST" state)" == 'done' && "$(json "$ST" phase)" == 'done' ]] || fail "done state: $(cat "$ST")"
[[ "$(json "$ST" from_version)" == '0.5.83' && "$(json "$ST" to_version)" == '0.5.85' && "$(json "$ST" commit)" == "$B" ]] || fail 'versions in status'
[[ "$(json "$ST" requested_by)" == '5' && "$(json "$ST" restart_ollama)" == 'True' ]] || fail 'request fields in status'
[[ "$(json "$ST" percent)" == 100 && "$(json "$ST" step)" == 'Done.' ]] || fail 'done at 100 percent'
grep -q 'Development source successfully installed' "$APP/var/update/update.log" || fail 'installer output not in the update log'
grep -q '#7 \[php 3/6\]' "$APP/var/update/update.log" || fail 'installer errors (stderr) not in the update log'
[[ ! -e "$APP/var/update-request/request.json" ]] || fail 'request not consumed'
grep -q '^setup main$' "$LOG" || fail 'setup.sh from main not run'
grep -q '^stack restart pyworker browse$' "$LOG" || fail 'workers not restarted'
grep -q '^systemctl restart ollama$' "$LOG" || fail 'Ollama not restarted'
backup="$(json "$ST" backup)"
[[ "$backup" == var/backups/coreai-*-v0.5.83.sql.gz && -f "$APP/$backup" ]] || fail "backup file: $backup"
gzip -dc "$APP/$backup" | grep -q 'CREATE DATABASE ember_coreui' || fail 'backup content'
[[ "$(stat -c '%a' "$APP/$backup")" == '600' ]] || fail 'backup is root only'
[[ "$(sed -n '1p' <(grep -n 'stack exec' "$LOG" | cut -d: -f1))" -lt "$(grep -n '^setup' "$LOG" | cut -d: -f1)" ]] || fail 'backup before setup'
grep -q 'Update requested by account 5' "$APP/var/update/update.log" || fail 'update log'
[[ -f "$APP/var/update/update.log.1" ]] || fail 'previous log kept'
# The window has nothing to offer afterwards (installed commit = main).
[[ "$(json "$AV" latest_commit)" == "$B" && "$(cat "$APP/var/dev_source_commit")" == "$B" ]] || fail 'check after update'

# Without Ollama restart, Ollama stays untouched; browse off: only the Python worker.
printf '{"action":"update","requested_by":5,"restart_ollama":false}' > "$APP/var/update-request/request.json"
printf 'COREUI_HTTP_PORT=9080\nCOREUI_INSTALL_BROWSE=0\n' > "$APP/var/compose.env"
: > "$LOG"
"$UPD" run > /dev/null
! grep -q 'systemctl restart ollama' "$LOG" || fail 'Ollama restarted without being asked'
grep -q '^stack restart pyworker$' "$LOG" || fail 'browse restarted although off'
# Five backups are kept.
for i in 1 2 3 4 5; do
  touch -d "-$i hour" "$APP/var/backups/coreai-$(date -u -d "-$i hour" +%Y%m%d-%H%M%S)-v0.5.0.sql.gz"
done
printf '{"action":"update","requested_by":5,"restart_ollama":false}' > "$APP/var/update-request/request.json"
"$UPD" run > /dev/null
[[ "$(find "$APP/var/backups" -name 'coreai-*.sql.gz' | wc -l)" == 5 ]] || fail 'backups not pruned to 5'
[[ "$(json "$ST" backup)" == var/backups/coreai-*.sql.gz && -f "$APP/$(json "$ST" backup)" ]] || fail 'the new backup was pruned'
# 0.9.9 (#453): none older than 90 days, a crashed half dump after a day, and the
# web app's list holds start times only. The check timer prunes without an update.
BL="$APP/var/update/backups.json"
old_backup="$APP/var/backups/coreai-$(date -u -d '-91 days' +%Y%m%d-%H%M%S)-v0.5.0.sql.gz"
young_backup="$APP/var/backups/coreai-$(date -u -d '-89 days' +%Y%m%d-%H%M%S)-v0.5.0.sql.gz"
old_part="$APP/var/backups/coreai-$(date -u -d '-2 days' +%Y%m%d-%H%M%S)-v0.5.0.sql.gz.part"
young_part="$APP/var/backups/coreai-$(date -u +%Y%m%d-%H%M%S)-v0.5.0.sql.gz.part"
: > "$old_part"; : > "$young_part"; touch -d '-2 days' "$old_part"
: > "$old_backup"
"$UPD" check > /dev/null
[[ ! -e "$old_backup" && ! -e "$old_part" && -e "$young_part" ]] || fail 'the check did not prune by age'
[[ "$(find "$APP/var/backups" -name 'coreai-*.sql.gz' | wc -l)" == 5 ]] || fail 'the check changed the newest five'
python3 - "$BL" "$young_part" <<'PY' || fail 'a half dump that is still there is not listed'
import json, os, sys
from datetime import datetime, timezone
data = json.load(open(sys.argv[1]))
stamp = os.path.basename(sys.argv[2]).split('-')
started = int(datetime.strptime(stamp[1] + stamp[2], '%Y%m%d%H%M%S').replace(tzinfo=timezone.utc).timestamp())
assert len(data['backups']) == 6 and started in data['backups'], data
PY
rm -f -- "$young_part"
find "$APP/var/backups" -name 'coreai-*.sql.gz' | sort | head -n 4 | xargs rm -f --
: > "$young_backup"; touch -d '-91 days' "$young_backup"
"$UPD" check > /dev/null
[[ -e "$young_backup" ]] || fail 'a backup of 89 days by its name was removed'
[[ "$(stat -c '%a %g' "$BL")" == '640 33' ]] || fail 'backups.json 0640 root:33'
python3 - "$BL" "$APP/var/backups" <<'PY' || fail 'backups.json'
import json, os, re, sys, time
data = json.load(open(sys.argv[1]))
assert set(data) == {'version', 'backups', 'updated_at', 'keep', 'max_days'}, data
assert data['version'] == 1 and data['keep'] == 5 and data['max_days'] == 90, data
assert all(isinstance(t, int) for t in data['backups']) and data['backups'] == sorted(data['backups']), data
names = sorted(n for n in os.listdir(sys.argv[2]) if n.endswith('.sql.gz'))
assert len(data['backups']) == len(names) == 2, (data, names)
assert abs(data['backups'][0] - (time.time() - 89 * 86400)) < 600, data
assert abs(data['updated_at'] - time.time()) < 600, data
text = open(sys.argv[1]).read()
assert 'coreai-' not in text and 'v0.5' not in text, text
PY

# An update cut off (server restart): the next check marks it as interrupted.
python3 -I "$APP/scripts/lib/coreai_update_state.py" status "$ST" state=running phase=install
"$UPD" check > /dev/null
[[ "$(json "$ST" state)" == 'failed' && "$(json "$ST" message)" == *'interrupted'* ]] || fail 'interrupted update'
# While an update holds the lock, a check waits and still consumes its request.
exec 8>>"$APP/var/update/.lock"
flock -n 8
touch "$APP/var/update-request/check"
printf '{"action":"update","requested_by":1,"restart_ollama":false}' > "$APP/var/update-request/request.json"
: > "$LOG"
"$UPD" check > /dev/null
"$UPD" run > /dev/null
[[ ! -e "$APP/var/update-request/check" && ! -e "$APP/var/update-request/request.json" ]] || fail 'requests left behind under lock'
! grep -q '^git\|^setup' "$LOG" || fail 'worked while another update held the lock'
exec 8>&-

echo 'PASS: update check, notes, refused requests, backup first, official setup, installer progress, worker and Ollama restart, failures, pruning by count and age, backup times list, lock'
