#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
E.M.B.E.R. CoreUI - Python worker with durable generated outputs
=====================================
Fuehrt den Code aus, den Ember per [PY]...[/PY] im Chat erzeugt.

Was es tut:
  1. Pollt stu_ember_py_jobs nach 'queued' Jobs (atomar geclaimt, wie der Browse-Worker).
  2. Schreibt den Code in ein temporaeres Arbeitsverzeichnis ausserhalb von www.
  3. Startet einen wegwerfbaren Docker-Container und laesst den Code dort laufen.
  4. Uebernimmt Ausgabedateien vor der Bereinigung in den dauerhaften Store.
  5. Speichert stdout/stderr/Exitcode/Dauer und das Dateimanifest atomar.

Warum Docker und nicht einfach subprocess:
  Der Worker laeuft als root (er braucht den Docker-Socket). Der Code, den Ember
  schreibt, laeuft NIEMALS in diesem Prozess, sondern nur im Container:
    - kein Mount des E.M.B.E.R.-CoreUI-Projekts, daher keine Konfigurationsdatei im Container
    - --network bridge: volles Internet, aber die Loopback-Dienste des Hosts
      (MariaDB, Ollama, SearXNG auf 127.0.0.1) sind aus dem Container nicht erreichbar
    - --read-only Rootfs, Schreiben nur im Job-Verzeichnis und in /tmp (tmpfs)
    - --cap-drop ALL, --security-opt no-new-privileges, unprivilegierter Nutzer
    - harte Grenzen fuer RAM, CPU, Prozesse und Laufzeit

WICHTIG: Dieser Worker haelt bewusst NICHT den globalen Ollama-Lock. Der aufrufende
PHP-Request haelt ihn bereits fuer den kompletten Turn (Call #1 -> Python -> Call #2).
Wuerde der Worker ihn ebenfalls anfordern, gaebe es einen garantierten Deadlock.

Abhaengigkeiten:
    pip install pymysql          (die vorhandene /opt/ember-venv reicht)
    docker + gebautes Image      (siehe tools/ember_py.Dockerfile)

Start:
    python3 tools/ember_py_worker.py --once     # genau einen Job, dann Ende
    python3 tools/ember_py_worker.py --poll 2   # Dauerloop (systemd)
"""

import os
import json
import secrets
import re
import sys
import time
import shutil
import signal
import argparse
import subprocess
import tempfile
import threading
import traceback
from pathlib import Path

from ember_artifacts import (
    collect_outputs, discard_outputs, empty_manifest,
    recover_workspace_outputs, recover_stdout_html,
)
from ember_inputs import InputError, resolve_inputs, stage_inputs
import ember_project_runs
import ember_project_env
import ember_project_procs
import coreai_file_erasure

try:
    import pymysql
except ImportError:
    pymysql = None

# ----------------------------------------------------------------------------- config

PROJECT_ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))

DEFAULTS = {
    "STU_DB_HOST": "127.0.0.1",
    "STU_DB_PORT": "13306",
    "STU_DB_NAME": "ember_coreui",
    "STU_DB_USER": "ember_coreui",
    "STU_DB_PASS": "",
    "STU_EMBER_PY_IMAGE": "ember-py:2",
    "STU_EMBER_PY_EXEC_TIMEOUT": "60",
    "STU_EMBER_PY_MEMORY": "512m",
    "STU_EMBER_PY_CPUS": "1.0",
    "STU_EMBER_PY_PIDS": "128",
    "STU_EMBER_PY_TMPFS_SIZE": "64m",
    "STU_EMBER_PY_STORE_CHARS": "16000",
    "STU_EMBER_PY_WORKDIR": os.path.join(PROJECT_ROOT, "var", "ember_py"),
    # 0.7.77 (P10 B): commands on project files; the image is the Python sandbox unless set.
    "STU_EMBER_PROJECT_IMAGE": "",
    "STU_EMBER_PROJECT_RUN_TIMEOUT": "120",
    # 0.7.78 (P10 C): processes that keep running (programs, shells, development servers).
    "STU_EMBER_PROJECT_PROCS": "3",
    "STU_EMBER_PROJECT_PROC_SECONDS": "1800",
    "STU_EMBER_PROJECT_PROC_IDLE": "300",
}

# 0.9.13: lasting work environment settings, read from config.local.php only when the operator
# defines them; ember_project_env.settings() keeps its defaults and bounds otherwise (memory and
# CPUs then follow STU_EMBER_PY_MEMORY and STU_EMBER_PY_CPUS as before). Until 0.9.13 the worker
# never read them, while Settings showed the configured pause and deletion times.
READ_WHEN_SET = (
    "STU_EMBER_ENV_ENABLED",
    "STU_EMBER_ENV_PAUSE_MINUTES",
    "STU_EMBER_ENV_DELETE_DAYS",
    "STU_EMBER_ENV_MAX_MB",
    "STU_EMBER_ENV_MEMORY",
    "STU_EMBER_ENV_CPUS",
    "STU_EMBER_ENV_PIDS",
    "STU_EMBER_ENV_TMPFS_SIZE",
)

DEFAULT_CONFIG = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "api", "config.local.php"))


def parse_php_config(path):
    """Liest define('KEY', <expr>) aus config.local.php - identische Logik wie im
    Browse-Worker, damit es genau eine Quelle der Wahrheit gibt."""
    cfg = dict(DEFAULTS)
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as fh:
            src = fh.read()
    except OSError as exc:
        print("[config] WARN konnte %s nicht lesen: %s" % (path, exc), flush=True)
        return cfg

    for key in list(cfg.keys()) + ["STU_DB_PORT"] + list(READ_WHEN_SET):
        m = re.search(r"define\(\s*['\"]" + re.escape(key) + r"['\"]\s*,\s*(.+?)\)\s*;",
                      src, re.DOTALL)
        if not m:
            continue
        expr = m.group(1).strip()
        if "getenv(" in expr:
            env_m = re.search(r"getenv\(\s*['\"]([^'\"]+)['\"]\s*\)", expr)
            if env_m and os.environ.get(env_m.group(1)):
                cfg[key] = os.environ[env_m.group(1)]
                continue
            # 0.9.13: without the variable the fallback after "?:" counts, never its name.
            expr = re.sub(r"getenv\(\s*['\"][^'\"]+['\"]\s*\)", "", expr)
        # 0.9.12: a bare true or false is a switch, as in the browse worker.
        switch = re.fullmatch(r"(?:.*\?:\s*)?(true|false)", expr, re.I | re.S)
        if switch:
            cfg[key] = "1" if switch.group(1).lower() == "true" else "0"
            continue
        lit = re.findall(r"'((?:[^'\\]|\\.)*)'|\"((?:[^\"\\]|\\.)*)\"", expr)
        if lit:
            val = lit[-1][0] or lit[-1][1]
            cfg[key] = val.replace("\\'", "'").replace('\\"', '"')
        else:
            num = re.search(r"(-?\d+(?:\.\d+)?)", expr)
            if num:
                cfg[key] = num.group(1)
    return cfg


# ----------------------------------------------------------------------------- db


def db_connect(cfg):
    if pymysql is None:
        raise RuntimeError("Fehlt: pip install pymysql")
    return pymysql.connect(
        host=cfg["STU_DB_HOST"],
        user=cfg["STU_DB_USER"],
        password=cfg["STU_DB_PASS"],
        database=cfg["STU_DB_NAME"],
        port=int(cfg.get("STU_DB_PORT", "13306") or "13306"),
        charset="utf8mb4",
        autocommit=True,
        cursorclass=pymysql.cursors.DictCursor,
    )


def ensure_jobs_table(conn):
    with conn.cursor() as cur:
        cur.execute("""
            CREATE TABLE IF NOT EXISTS stu_ember_py_jobs (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              status ENUM('queued','running','done','error') NOT NULL DEFAULT 'queued',
              code MEDIUMTEXT NOT NULL,
              stdout MEDIUMTEXT NULL,
              stderr MEDIUMTEXT NULL,
              exit_code INT NULL,
              duration_ms INT NULL,
              channel VARCHAR(32) NOT NULL DEFAULT 'global',
              trigger_user_id INT NULL,
              recipient_uid INT NULL,
              error TEXT NULL,
              worker_pid INT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              started_at DATETIME NULL,
              finished_at DATETIME NULL,
              PRIMARY KEY (id),
              KEY idx_status (status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        """)


def claim_next_job(conn):
    """Atomar genau einen queued-Job auf running setzen und zurueckgeben."""
    with conn.cursor() as cur:
        cur.execute("SELECT id FROM stu_ember_py_jobs WHERE status='queued' ORDER BY id ASC LIMIT 1")
        row = cur.fetchone()
        if not row:
            return None
        job_id = row["id"]
        cur.execute(
            "UPDATE stu_ember_py_jobs SET status='running', started_at=NOW(), worker_pid=%s "
            "WHERE id=%s AND status='queued'",
            (os.getpid(), job_id),
        )
        if cur.rowcount != 1:
            return None  # ein anderer Worker war schneller
        cur.execute("SELECT * FROM stu_ember_py_jobs WHERE id=%s", (job_id,))
        return cur.fetchone()


def finish_job(conn, job_id, status, stdout="", stderr="", exit_code=None,
               duration_ms=0, error=None, limit=16000, manifest=None):
    def clip(s):
        s = s or ""
        if len(s) <= limit:
            return s
        head = int(limit * 0.4)
        return s[:head] + "\n[... gekuerzt ...]\n" + s[-(limit - head):]

    with conn.cursor() as cur:
        cur.execute(
            "UPDATE stu_ember_py_jobs SET status=%s, stdout=%s, stderr=%s, exit_code=%s, "
            "duration_ms=%s, error=%s, artifacts_json=%s, finished_at=NOW() "
            "WHERE id=%s AND status='running' AND worker_pid=%s",
            (status, clip(stdout), clip(stderr), exit_code, int(duration_ms), error,
             json.dumps(manifest or empty_manifest(), ensure_ascii=True, separators=(",", ":")),
             job_id, os.getpid()),
        )
        return cur.rowcount == 1


# ----------------------------------------------------------------------------- ausfuehrung


def work_base(cfg):
    base = cfg.get("STU_EMBER_PY_WORKDIR") or os.path.join(PROJECT_ROOT, "var", "ember_py")
    return base if os.path.isabs(base) else os.path.join(PROJECT_ROOT, base)


def stop_container(container):
    """Confirm quiescence before collecting or removing the sandbox directory."""
    try:
        result = subprocess.run(["docker", "rm", "--force", container],
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=15)
        missing = b"No such container" in result.stderr or b"No such object" in result.stderr
        return result.returncode == 0 or missing
    except (OSError, subprocess.TimeoutExpired):
        return False


def run_in_container(cfg, job_id, code, *, publish_outputs=False, inputs=(), verify_inputs=None):
    """Return stdout, stderr, exit code, duration, error and a v1 manifest.

    The separate output bind mount prevents replacing its host-side root with a
    link. The durable store is never exposed to model code. A container whose
    shutdown cannot be confirmed yields no outputs and retains its temporary work.
    """
    base = work_base(cfg)
    os.makedirs(base, exist_ok=True)
    workdir = tempfile.mkdtemp(prefix="job%d_" % job_id, dir=base)
    sandbox = os.path.join(workdir, "work")
    output = os.path.join(workdir, "output")
    container = "ember-py-%d-%s" % (job_id, secrets.token_hex(6))
    timeout = int(float(cfg.get("STU_EMBER_PY_EXEC_TIMEOUT", "60")))
    stdout, stderr, rc, dur, err = "", "", None, 0, None
    manifest = empty_manifest()
    stopped = True
    try:
        input_dir = os.path.join(workdir, "input")
        input_manifest = stage_inputs(PROJECT_ROOT, inputs, input_dir)
        if verify_inputs is not None:
            verify_inputs()
        os.mkdir(sandbox, 0o777)
        os.mkdir(output, 0o777)
        os.chmod(sandbox, 0o777)
        os.chmod(output, 0o777)
        os.mkdir(os.path.join(sandbox, "output"), 0o755)
        script = os.path.join(sandbox, "main.py")
        with open(script, "w", encoding="utf-8") as fh:
            fh.write(code)
        os.chmod(script, 0o644)
        cmd = [
            "docker", "run", "--rm", "--name", container,
            "--network", "bridge",
            "--memory", str(cfg.get("STU_EMBER_PY_MEMORY", "512m")),
            "--memory-swap", str(cfg.get("STU_EMBER_PY_MEMORY", "512m")),
            "--cpus", str(cfg.get("STU_EMBER_PY_CPUS", "1.0")),
            "--pids-limit", str(cfg.get("STU_EMBER_PY_PIDS", "128")),
            "--cap-drop", "ALL", "--security-opt", "no-new-privileges", "--read-only",
            "--tmpfs", "/tmp:rw,noexec,nosuid,size=%s" % cfg.get("STU_EMBER_PY_TMPFS_SIZE", "64m"),
            "--user", "65534:65534",
            "-v", "%s:/work:rw" % sandbox,
            "-v", "%s:/work/output:rw" % output,
            # Cloud/coding models often use /mnt/data for generated files.
            # This is the SAME bounded per-job output dir, not a host /mnt/data
            # mount and never the persistent artifact store.
            "-v", "%s:/mnt/data:rw" % output,
            "-v", "%s:/work/input:ro" % input_dir,
            "-w", "/work", "-e", "HOME=/tmp", "-e", "MPLBACKEND=Agg",
            "-e", "PYTHONUNBUFFERED=1", "-e", "EMBER_OUTPUT_DIR=/work/output",
            "-e", "EMBER_INPUT_MANIFEST=/work/input/manifest.json",
            str(cfg.get("STU_EMBER_PY_IMAGE", "ember-py:2")),
            "python", "-I", "/work/main.py",
        ]
        started = time.monotonic()
        stopped = False
        try:
            proc = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout + 10)
            stdout = proc.stdout.decode("utf-8", "replace")
            stderr = proc.stderr.decode("utf-8", "replace")
            rc = proc.returncode
            stopped = stop_container(container)
            if not 0 <= rc < 125:
                err = "docker_runtime_error"
        except subprocess.TimeoutExpired as exc:
            stdout = (exc.stdout or b"").decode("utf-8", "replace")
            stderr = (exc.stderr or b"").decode("utf-8", "replace")
            stopped = stop_container(container)
            err = "timeout nach %ds - der Code lief zu lange" % timeout
        except FileNotFoundError:
            stopped = True
            err = "docker ist auf diesem Host nicht installiert/erreichbar"
        finally:
            dur = int((time.monotonic() - started) * 1000)
        if not stopped:
            err = "sandbox_stop_unconfirmed; temporary work retained for operator cleanup"
            manifest["warnings"].append("sandbox_stop_unconfirmed")
        elif publish_outputs:
            recovered = 0
            stdout_recovered = False
            try:
                # Many cloud coding models write ./mini_game.html or
                # ./project/index.html despite the designated output path.
                # Inspect only the stopped, isolated sandbox work directory.
                recovered = recover_workspace_outputs(sandbox, output)
                if recovered == 0 and rc == 0:
                    stdout_recovered = recover_stdout_html(stdout, output)
            except OSError:
                manifest["warnings"].append("workspace_recovery_unavailable")
            saved_warnings = list(manifest["warnings"])
            from content_origin.artifacts import finalizer
            manifest = collect_outputs(output, base, int(job_id), partial=bool(err or rc != 0),
                                       finalize=finalizer(Path(PROJECT_ROOT), input_manifest['files']))
            if 'origin_marking_failed' in manifest['warnings']:
                discard_outputs(base, manifest)
                manifest['files'] = []
                err = 'content_origin_unavailable'
            manifest["warnings"].extend(saved_warnings)
            if recovered:
                manifest["warnings"].append("workspace_output_recovered")
            if stdout_recovered:
                manifest["warnings"].append("stdout_html_recovered")
        manifest["inputs"] = input_manifest["files"]
    except InputError as exc:
        err = str(exc)
        manifest["warnings"].append(err)
    finally:
        if stopped:
            shutil.rmtree(workdir, ignore_errors=True)
    return stdout, stderr, rc, dur, err, manifest


def process_job(conn, cfg, job):
    job_id = int(job["id"])
    code = job.get("code") or ""
    limit = int(cfg.get("STU_EMBER_PY_STORE_CHARS", "16000"))
    print("[job %d] starte (%d Zeichen Code)" % (job_id, len(code)), flush=True)
    bound = (job.get("channel") == "console" and int(job.get("recipient_uid") or 0) > 0
             and bool(job.get("session_id")) and int(job.get("trigger_message_id") or 0) > 0)
    try:
        inputs = resolve_inputs(conn, job) if bound else []

        def verify_inputs():
            if resolve_inputs(conn, job) != inputs:
                raise InputError("input_context_changed")

        stdout, stderr, rc, dur, err, manifest = run_in_container(
            cfg, job_id, code, publish_outputs=bound, inputs=inputs,
            verify_inputs=verify_inputs if bound else None)
    except InputError as exc:
        stdout, stderr, rc, dur, err, manifest = "", "", None, 0, str(exc), empty_manifest()
    if rc not in (None, 0) and not err:
        err = "python_exit_nonzero"
    # A PHP timeout/cancellation wins. Do not overwrite it. If the DB throws,
    # commit outcome is unknown: retain copies rather than deleting live files.
    accepted = finish_job(conn, job_id, "error" if err else "done", stdout, stderr, rc, dur,
                          err, limit, manifest)
    if not accepted and manifest["files"]:
        discard_outputs(work_base(cfg), manifest)
    print("[job %d] %s rc=%s in %dms (%d Dateien)" %
          (job_id, ("fehlgeschlagen" if err else "fertig") if accepted else "verworfen", rc, dur, len(manifest["files"])), flush=True)


# ----------------------------------------------------------------------------- main

_STOP = False


def _on_signal(signum, frame):
    global _STOP
    _STOP = True
    print("[worker] Signal %s - beende nach dem aktuellen Job" % signum, flush=True)


def env_orphans_cli(cfg, queue):
    """0.8.98 (#457): the reviewed clean-up of environments whose workspace was deleted before erasure
    requests existed. Without --env-orphans-queue nothing changes. English, as all operator output."""
    conn = db_connect(cfg)
    if not ember_project_env.erasure_ready(conn):
        print("Environment erasure is not available: database migration 067 is missing. Run the update first.")
        return 2
    ids, total = ember_project_env.orphans(conn, work_base(cfg))
    if ids is None:
        print("Docker did not answer; leftover containers cannot be checked. Nothing was changed.")
        return 2
    for pid in ids:
        print("leftover environment of a deleted workspace: %s" % pid)
    print("Leftover environments of deleted workspaces: %d (workspaces in the database: %d)." % (len(ids), total))
    if not queue:
        if ids:
            print("Nothing was changed. After review, queue them with --env-orphans-queue; the worker removes them.")
        return 0
    if ids and total == 0:
        print("The database holds no workspace at all; refusing to queue anything (wrong database?). Nothing was changed.")
        return 2
    queued = ember_project_env.queue_orphans(conn, ids)
    print("Queued for erasure: %d. The running worker removes them and keeps any it cannot remove for a later attempt." % queued)
    return 0


def main():
    ap = argparse.ArgumentParser(description="Ember Python-Worker")
    ap.add_argument("--config", default=DEFAULT_CONFIG, help="Pfad zu config.local.php")
    ap.add_argument("--once", action="store_true", help="genau einen Job abarbeiten")
    ap.add_argument("--poll", type=float, default=2.0, help="Pollintervall in Sekunden")
    # 0.8.98 (#457): environments left over from workspaces deleted before this version, for review.
    ap.add_argument("--env-orphans", action="store_true",
                    help="list leftover environments of deleted workspaces and exit (changes nothing)")
    ap.add_argument("--env-orphans-queue", action="store_true",
                    help="queue the listed leftovers for erasure by the running worker and exit")
    args = ap.parse_args()

    cfg = parse_php_config(args.config)
    if args.env_orphans or args.env_orphans_queue:
        return env_orphans_cli(cfg, args.env_orphans_queue)
    signal.signal(signal.SIGTERM, _on_signal)
    signal.signal(signal.SIGINT, _on_signal)

    conn = db_connect(cfg)
    ensure_jobs_table(conn)
    with conn.cursor() as cur:
        # Installer migration 011 must precede worker startup.
        cur.execute("SELECT artifacts_json,session_id,trigger_message_id,trigger_revision FROM stu_ember_py_jobs LIMIT 0")
    print("[worker] startet. Image=%s DB=%s Timeout=%ss"
          % (cfg.get("STU_EMBER_PY_IMAGE"), cfg.get("STU_DB_NAME"),
             cfg.get("STU_EMBER_PY_EXEC_TIMEOUT")), flush=True)

    runs_ready = ember_project_runs.table_ready(conn)
    if not runs_ready:
        print("[worker] Projektlaeufe aus (Migration 047 fehlt).", flush=True)

    # 0.8.45 (#274): lasting work environments pause, end or reset on their own time. At the start,
    # before any run or process, the running ones pause: what an earlier worker left running there ends.
    envs_ready = (not args.once) and ember_project_env.settings(cfg)["enabled"] and ember_project_env.table_ready(conn)
    if envs_ready:
        try:
            ember_project_env.pause_all(conn, log=lambda m: print("[worker] " + m, flush=True))
        except Exception as exc:
            print("[worker] Arbeitsumgebungen beim Start nicht pausiert: %s" % exc, flush=True)
    elif not args.once:
        print("[worker] Dauerhafte Arbeitsumgebungen aus (abgeschaltet oder Migration 059 fehlt).", flush=True)
    # 0.9.40 (#374): after the environments paused, the runs an earlier worker left behind end (their own sandboxes and
    # their copies of project files too).
    if runs_ready and not args.once:
        try:
            ended, removed = ember_project_runs.recover(conn, os.getpid(), stop_container, work_base(cfg))
            if ended or removed:
                print("[worker] Runs left by an earlier worker ended: %d; their work folders removed: %d." % (ended, removed),
                      flush=True)
        except Exception as exc:
            print("[worker] Runs of an earlier worker not ended: %s" % type(exc).__name__, flush=True)
    envs_tended = 0.0
    # 0.8.98 (#457): erasure requests of deleted workspaces are carried out even with the environments
    # switched off: what they left from an earlier time is still removed.
    erasures_ready = (not args.once) and ember_project_env.erasure_ready(conn)
    file_erasures_ready = (not args.once) and coreai_file_erasure.ready(conn)
    if not args.once and not file_erasures_ready:
        print("[worker] Account file erasure unavailable (migration 070 missing).", flush=True)
    if not args.once and not erasures_ready:
        print("[worker] Environment erasure off (database migration 067 missing).", flush=True)

    # 0.7.78 (P10 C): processes run in a thread of their own with their own connection, so a
    # long Python job does not hold up their output, input or preview requests.
    procs = None
    if args.once:
        pass
    elif ember_project_procs.table_ready(conn):
        manager = ember_project_procs.ProcManager(lambda: db_connect(cfg), cfg, work_base(cfg), stop_container, os.getpid())
        procs = threading.Thread(target=manager.run, args=(lambda: _STOP,), name="project-procs", daemon=True)
        procs.start()
    else:
        print("[worker] Projektprozesse aus (Migration 048 fehlt).", flush=True)

    while not _STOP:
        if (envs_ready or erasures_ready or file_erasures_ready) and time.monotonic() - envs_tended >= 30:
            envs_tended = time.monotonic()
            if file_erasures_ready:
                try:
                    result = coreai_file_erasure.process(conn, PROJECT_ROOT, work_base(cfg))
                    if result['completed'] or result['pending']:
                        print("[worker] Account file erasure: %d completed, %d pending." % (result['completed'], result['pending']), flush=True)
                        if result['errors']:
                            print("[worker] Account file erasure retry reasons: " + ', '.join(sorted(result['errors'])), flush=True)
                except Exception as exc:
                    print("[worker] Account file erasure failed: %s" % type(exc).__name__, flush=True)
            if erasures_ready:
                try:
                    ember_project_env.process_erasures(conn, work_base(cfg), log=lambda m: print("[worker] " + m, flush=True))
                except Exception as exc:
                    print("[worker] Environment erasure not carried out: %s" % type(exc).__name__, flush=True)
            if envs_ready:
                try:
                    ember_project_env.tend(conn, cfg, work_base(cfg), log=lambda m: print("[worker] " + m, flush=True))
                except Exception as exc:
                    print("[worker] Arbeitsumgebungen nicht gepflegt: %s" % exc, flush=True)
        try:
            job = claim_next_job(conn)
        except Exception as exc:
            print("[worker] DB-Problem: %s - verbinde neu" % exc, flush=True)
            time.sleep(3)
            try:
                conn = db_connect(cfg)
            except Exception:
                time.sleep(5)
            continue

        if not job:
            # 0.7.77 (P10 B): a command on project files, when no Python job waits.
            run = None
            if runs_ready:
                try:
                    run = ember_project_runs.claim_next_run(conn, os.getpid())
                except Exception as exc:
                    print("[worker] Projektlauf nicht abholbar: %s" % exc, flush=True)
            if run:
                try:
                    ember_project_runs.process_run(conn, cfg, run, work_base(cfg), stop_container)
                except Exception:
                    tb = traceback.format_exc()
                    print("[worker] Projektlauf-Fehler:\n%s" % tb, flush=True)
                    try:
                        ember_project_runs.finish_run(conn, int(run["id"]), os.getpid(), {
                            "status": "error", "exit_code": None, "stdout": "", "stderr": "",
                            "error": "worker_error", "duration_ms": 0, "files_count": 0, "files_sha256": None})
                    except Exception:
                        pass
                if args.once:
                    return 0
                continue
            if args.once:
                print("[worker] kein Job offen.", flush=True)
                return 0
            time.sleep(max(0.5, args.poll))
            continue

        try:
            process_job(conn, cfg, job)
        except Exception:
            tb = traceback.format_exc()
            print("[worker] unerwarteter Fehler:\n%s" % tb, flush=True)
            try:
                finish_job(conn, int(job["id"]), "error", "", "", None, 0, tb[:800])
            except Exception:
                pass

        if args.once:
            return 0

    if procs is not None:
        # The manager ends its processes (exit code, last output) when _STOP is set.
        procs.join(60)
    return 0


if __name__ == "__main__":
    sys.exit(main())
