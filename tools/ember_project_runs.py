# -*- coding: utf-8 -*-
"""
CoreAI 0.7.77 (P10 B): a command on the saved files of a project, in the sandbox.

The Python worker (tools/ember_py_worker.py) claims a queued row of stu_console_project_runs
when it has no Python job. The project's files are written into a fresh work directory, and
the command runs there with "sh -c" in the same throw-away container as Mara's Python: no
mount of CoreAI, no host services, read-only root file system, no capabilities, an unprivileged
user and hard limits for memory, CPU, processes and time. Files the command changes stay in the
container: the project in the database is never written from here.

stdout, stderr, the exit code and the duration go back into the row. A cancel request ends the
container within about a second.
"""

import hashlib
import os
import posixpath
import re
import secrets
import shutil
import stat
import subprocess
import tempfile
import time

RUN_TABLE = "stu_console_project_runs"
_PART = re.compile(r"^[\w.][\w. ()+-]{0,79}$", re.UNICODE)


def safe_relpath(path):
    """A project path as the PHP side stores it, or None (no absolute paths, no "..", no
    empty or hidden-trick parts). The database is trusted to hold checked paths; this is a
    second wall before anything touches the disk."""
    if not isinstance(path, str) or not path or len(path) > 200 or "\x00" in path or "\\" in path:
        return None
    if path.startswith("/") or path != posixpath.normpath(path):
        return None
    parts = path.split("/")
    if len(parts) > 8:
        return None
    for part in parts:
        if part in ("", ".", "..") or part != part.strip() or not _PART.match(part):
            return None
    return path


def files_digest(files):
    """One sha256 over path and content of every file, sorted by path (pure)."""
    h = hashlib.sha256()
    for path in sorted(files):
        h.update(path.encode("utf-8") + b"\x00")
        h.update(hashlib.sha256(files[path].encode("utf-8")).hexdigest().encode("ascii") + b"\n")
    return h.hexdigest()


# 0.8.44: the worker runs as root on the host and writes into folders a sandboxed command can change
# (a running process, its work directory). A link the command puts there ("src" -> "/etc") points to the
# HOST path once the worker follows it. Every write and removal therefore walks the path folder by folder
# with O_NOFOLLOW and works relative to the opened folder: a link anywhere in the path is refused, a link
# in place of the file itself is replaced, never followed.
_DIR_FLAGS = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | getattr(os, "O_CLOEXEC", 0)
_FILE_FLAGS = os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | getattr(os, "O_CLOEXEC", 0)


def _open_parent(workdir, rel, create):
    """The folder that holds rel, opened without following a link, and the last name. OSError for a
    link or a file where a folder belongs."""
    parts = rel.split("/")
    fd = os.open(workdir, _DIR_FLAGS)
    try:
        for part in parts[:-1]:
            if create:
                try:
                    os.mkdir(part, 0o777, dir_fd=fd)
                except FileExistsError:
                    pass
            inner = os.open(part, _DIR_FLAGS, dir_fd=fd)
            if create:
                os.fchmod(inner, 0o777)
            os.close(fd)
            fd = inner
        return fd, parts[-1]
    except BaseException:
        os.close(fd)
        raise


def safe_write(workdir, path, content):
    """One file into workdir, replaced in one step, without following any link. ValueError
    unsafe_path for a bad path, unsafe_target when a link, a file or a folder is in the way."""
    rel = safe_relpath(path)
    if rel is None:
        raise ValueError("unsafe_path")
    try:
        fd, name = _open_parent(workdir, rel, True)
    except OSError:
        raise ValueError("unsafe_target")
    try:
        tmp = ".coreai-%s" % secrets.token_hex(8)
        handle = os.open(tmp, _FILE_FLAGS, 0o666, dir_fd=fd)
        try:
            with os.fdopen(handle, "w", encoding="utf-8", newline="") as fh:
                os.fchmod(fh.fileno(), 0o666)
                fh.write(content)
            os.replace(tmp, name, src_dir_fd=fd, dst_dir_fd=fd)
        except BaseException as exc:
            try:
                os.unlink(tmp, dir_fd=fd)
            except OSError:
                pass
            if isinstance(exc, OSError):
                raise ValueError("unsafe_target")
            raise
    finally:
        os.close(fd)


def safe_remove(workdir, path):
    """Remove one file (or a link in its place) from workdir without following a link. Returns
    True when something was removed."""
    rel = safe_relpath(path)
    if rel is None:
        return False
    try:
        fd, name = _open_parent(workdir, rel, False)
    except OSError:
        return False
    try:
        info = os.stat(name, dir_fd=fd, follow_symlinks=False)
        if stat.S_ISREG(info.st_mode) or stat.S_ISLNK(info.st_mode):
            os.unlink(name, dir_fd=fd)
            return True
        return False
    except OSError:
        return False
    finally:
        os.close(fd)


def stage_files(files, workdir):
    """Write the project into workdir. Returns the count."""
    count = 0
    for path, content in files.items():
        safe_write(workdir, path, content)
        count += 1
    return count


def clip(text, limit):
    """Keep the start and the end of a long output (pure)."""
    text = text or ""
    if len(text) <= limit:
        return text
    head = int(limit * 0.4)
    return text[:head] + "\n[... gekuerzt ...]\n" + text[-(limit - head):]


def docker_command(cfg, container, workdir, command):
    """The docker run line (pure): the same walls as Mara's Python."""
    return [
        "docker", "run", "--rm", "--name", container,
        "--network", "bridge",
        "--memory", str(cfg.get("STU_EMBER_PY_MEMORY", "512m")),
        "--memory-swap", str(cfg.get("STU_EMBER_PY_MEMORY", "512m")),
        "--cpus", str(cfg.get("STU_EMBER_PY_CPUS", "1.0")),
        "--pids-limit", str(cfg.get("STU_EMBER_PY_PIDS", "128")),
        "--cap-drop", "ALL", "--security-opt", "no-new-privileges", "--read-only",
        "--tmpfs", "/tmp:rw,noexec,nosuid,size=%s" % cfg.get("STU_EMBER_PY_TMPFS_SIZE", "64m"),
        "--user", "65534:65534",
        "-v", "%s:/work:rw" % workdir,
        "-w", "/work", "-e", "HOME=/tmp", "-e", "PYTHONUNBUFFERED=1", "-e", "PYTHONDONTWRITEBYTECODE=1",
        "-e", "MPLBACKEND=Agg",
        str(cfg.get("STU_EMBER_PROJECT_IMAGE") or cfg.get("STU_EMBER_PY_IMAGE", "ember-py:2")),
        "sh", "-c", command,
    ]


def run_command(cfg, run_id, files, command, base, cancelled=lambda: False, stop=None):
    """Stage, run, collect. Returns a dict for finish_run. `cancelled` is asked about once a
    second; `stop(container)` ends a container (tools/ember_py_worker.py stop_container)."""
    timeout = int(float(cfg.get("STU_EMBER_PROJECT_RUN_TIMEOUT", "120")))
    limit = int(cfg.get("STU_EMBER_PY_STORE_CHARS", "16000"))
    os.makedirs(base, exist_ok=True)
    root = tempfile.mkdtemp(prefix="run%d_" % int(run_id), dir=base)
    workdir = os.path.join(root, "work")
    os.mkdir(workdir, 0o777)
    os.chmod(workdir, 0o777)
    container = "ember-run-%d-%s" % (int(run_id), secrets.token_hex(6))
    result = {"status": "error", "stdout": "", "stderr": "", "exit_code": None, "duration_ms": 0,
              "error": None, "files_count": 0, "files_sha256": files_digest(files)}
    stopped = True
    try:
        result["files_count"] = stage_files(files, workdir)
        started = time.monotonic()
        stopped = False
        try:
            proc = subprocess.Popen(docker_command(cfg, container, workdir, command),
                                    stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        except FileNotFoundError:
            stopped = True
            result["error"] = "docker_missing"
            return result
        reason = None
        while True:
            try:
                out, err = proc.communicate(timeout=1.0)
                break
            except subprocess.TimeoutExpired:
                if time.monotonic() - started > timeout:
                    reason = "timeout"
                elif cancelled():
                    reason = "cancelled"
                if reason:
                    if stop is not None:
                        stop(container)
                    try:
                        out, err = proc.communicate(timeout=20)
                    except subprocess.TimeoutExpired:
                        proc.kill()
                        out, err = proc.communicate()
                    break
        result["duration_ms"] = int((time.monotonic() - started) * 1000)
        result["stdout"] = clip((out or b"").decode("utf-8", "replace"), limit)
        result["stderr"] = clip((err or b"").decode("utf-8", "replace"), limit)
        stopped = stop(container) if stop is not None else True
        if reason == "cancelled":
            result["status"] = "cancelled"
            result["error"] = "cancelled"
        elif reason == "timeout":
            result["error"] = "timeout"
        else:
            rc = proc.returncode
            if rc is not None and 0 <= rc < 125:
                result["exit_code"] = rc
                result["status"] = "done"
            else:
                result["error"] = "docker_runtime_error"
        if not stopped:
            result["status"] = "error"
            result["error"] = "sandbox_stop_unconfirmed"
        return result
    except ValueError as exc:
        result["error"] = str(exc)
        return result
    finally:
        if stopped:
            shutil.rmtree(root, ignore_errors=True)


# ----------------------------------------------------------------------------- database

def table_ready(conn):
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT id, cancel_requested_at FROM %s LIMIT 0" % RUN_TABLE)
        return True
    except Exception:
        return False


def claim_next_run(conn, pid):
    """Atomically one queued run to running, or None."""
    with conn.cursor() as cur:
        cur.execute("SELECT id FROM %s WHERE status='queued' ORDER BY id ASC LIMIT 1" % RUN_TABLE)
        row = cur.fetchone()
        if not row:
            return None
        cur.execute("UPDATE %s SET status='running', started_at=NOW(), worker_pid=%%s "
                    "WHERE id=%%s AND status='queued'" % RUN_TABLE, (pid, row["id"]))
        if cur.rowcount != 1:
            return None
        cur.execute("SELECT * FROM %s WHERE id=%%s" % RUN_TABLE, (row["id"],))
        return cur.fetchone()


def recover(conn, pid, stop, base=None):
    """0.9.40 (#374): at a worker start, before any run, as the process manager does with its processes: a command an
    earlier worker left running in a sandbox of its own ends now (docker ends neither it nor its container when the
    worker dies), every run still marked running ends as worker_restart, so the step of a task that waits for it is
    settled from its record at once, and the copies of project files such runs left in the work base are removed once
    every leftover sandbox has stopped. stop(container) is tools/ember_py_worker.py stop_container. A command in a
    lasting environment ends when the worker start pauses the environments (ember_project_env.pause_all).
    Returns (runs ended, work folders removed)."""
    try:
        done = subprocess.run(["docker", "ps", "-aq", "--filter", "name=ember-run-"],
                              stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=20)
        leftovers = [x for x in done.stdout.decode("ascii", "ignore").split() if x]
        listed = done.returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        leftovers, listed = [], False
    stopped = [bool(stop(container)) for container in leftovers]
    with conn.cursor() as cur:
        cur.execute("UPDATE %s SET status='error', error='worker_restart', finished_at=NOW() "
                    "WHERE status='running' AND (worker_pid IS NULL OR worker_pid<>%%s)" % RUN_TABLE, (int(pid),))
        ended = cur.rowcount
    removed = 0
    # Only a run's own folder (run_command: "run<id>_" from mkdtemp), never one a sandbox might still write to.
    if base and listed and all(stopped) and os.path.isdir(base):
        for name in sorted(os.listdir(base)):
            path = os.path.join(base, name)
            if re.match(r"^run\d{1,20}_[A-Za-z0-9_]{1,64}$", name) and os.path.isdir(path) and not os.path.islink(path):
                shutil.rmtree(path, ignore_errors=True)
                removed += 0 if os.path.exists(path) else 1
    return ended, removed


def load_files(conn, run):
    with conn.cursor() as cur:
        cur.execute("SELECT path, content FROM stu_console_project_files WHERE project_id=%s AND user_id=%s",
                    (run["project_id"], run["user_id"]))
        return {r["path"]: r["content"] for r in cur.fetchall()}


def cancel_requested(conn, run_id):
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT cancel_requested_at FROM %s WHERE id=%%s" % RUN_TABLE, (run_id,))
            row = cur.fetchone()
        return bool(row and row.get("cancel_requested_at"))
    except Exception:
        return False


def finish_run(conn, run_id, pid, result):
    with conn.cursor() as cur:
        cur.execute(
            "UPDATE %s SET status=%%s, exit_code=%%s, stdout=%%s, stderr=%%s, error=%%s, duration_ms=%%s, "
            "files_count=%%s, files_sha256=%%s, finished_at=NOW() WHERE id=%%s AND status='running' AND worker_pid=%%s"
            % RUN_TABLE,
            (result["status"], result["exit_code"], result["stdout"], result["stderr"],
             (result["error"] or None) and str(result["error"])[:255], result["duration_ms"],
             result["files_count"], result["files_sha256"], run_id, pid))
        return cur.rowcount == 1


def run_in_env(cfg, run_id, info, command, cancelled=lambda: False):
    """0.8.45: one command in the workspace's lasting environment (docker exec). What it installs or
    creates stays for the next command. Same timeout, cancel and output rules as run_command."""
    import ember_project_env
    timeout = int(float(cfg.get("STU_EMBER_PROJECT_RUN_TIMEOUT", "120")))
    limit = int(cfg.get("STU_EMBER_PY_STORE_CHARS", "16000"))
    tag = "r%d" % int(run_id)
    result = {"status": "error", "stdout": "", "stderr": "", "exit_code": None, "duration_ms": 0, "error": None}
    started = time.monotonic()
    try:
        proc = subprocess.Popen(ember_project_env.exec_command(info["project_id"], info["mode"], command, tag),
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    except FileNotFoundError:
        result["error"] = "docker_missing"
        return result
    reason = None
    while True:
        try:
            out, err = proc.communicate(timeout=1.0)
            break
        except subprocess.TimeoutExpired:
            if time.monotonic() - started > timeout:
                reason = "timeout"
            elif cancelled():
                reason = "cancelled"
            if reason:
                ember_project_env.end_group(info["project_id"], info["mode"], tag, grace=2)
                try:
                    out, err = proc.communicate(timeout=20)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    out, err = proc.communicate()
                break
    result["duration_ms"] = int((time.monotonic() - started) * 1000)
    result["stdout"] = clip((out or b"").decode("utf-8", "replace"), limit)
    err_text = (err or b"").decode("utf-8", "replace")
    result["stderr"] = clip(err_text, limit)
    if reason == "cancelled":
        result["status"] = "cancelled"
        result["error"] = "cancelled"
    elif reason == "timeout":
        result["error"] = "timeout"
    elif proc.returncode is not None and 0 <= proc.returncode <= 255 and not err_text.startswith("Error response from daemon"):
        result["exit_code"] = proc.returncode
        result["status"] = "done"
    else:
        result["error"] = "docker_runtime_error"
    return result


def blocked_note(blocked):
    """0.8.45 (pure): what a run says in front of its stderr when saved files could not be copied into
    the environment because a link or folder a command made is in the way; '' when none."""
    if not blocked:
        return ""
    names = ", ".join(sorted(blocked)[:10]) + (" und %d weitere" % (len(blocked) - 10) if len(blocked) > 10 else "")
    return ("CoreAI: Diese gespeicherten Dateien sind nicht aktuell in der Arbeitsumgebung, weil ein Link oder Ordner "
            "im Weg ist: %s. Entferne ihn mit einem Befehl (z. B. rm -rf PFAD) oder setze die Umgebung zurueck.\n" % names)


def env_ready(conn, cfg):
    """0.8.45: commands run in the lasting environment when it is switched on and migration 059 exists."""
    import ember_project_env
    return ember_project_env.settings(cfg)["enabled"] and ember_project_env.table_ready(conn)


def process_run(conn, cfg, run, base, stop):
    run_id = int(run["id"])
    pid = os.getpid()
    files = load_files(conn, run)
    # 0.8.46: in the lasting environment a command needs no saved files (apt-get, a database, npm init).
    lasting = env_ready(conn, cfg)
    if not files and not lasting:
        result = {"status": "error", "stdout": "", "stderr": "", "exit_code": None, "duration_ms": 0,
                  "error": "no_files", "files_count": 0, "files_sha256": files_digest({})}
    elif lasting:
        import ember_project_env
        meta = dict((p, hashlib.sha256(c.encode("utf-8")).hexdigest()) for p, c in files.items())
        try:
            info = ember_project_env.prepare(conn, cfg, base, run["project_id"], run["user_id"], lambda: meta,
                                             lambda paths: dict((p, files[p]) for p in paths if p in files),
                                             caller=("run", run_id))
            info["project_id"] = str(run["project_id"])
            result = run_in_env(cfg, run_id, info, str(run["command"]), cancelled=lambda: cancel_requested(conn, run_id))
            result["stderr"] = blocked_note(info.get("blocked")) + result["stderr"]
            ember_project_env.touch(conn, info["project_id"])
            try:
                ember_project_env.measure(conn, base, info["project_id"], info["mode"])
            except Exception:
                pass
        except FileNotFoundError:
            result = {"status": "error", "stdout": "", "stderr": "", "exit_code": None, "duration_ms": 0, "error": "docker_missing"}
        except (ValueError, RuntimeError) as exc:
            result = {"status": "error", "stdout": "", "stderr": "", "exit_code": None, "duration_ms": 0, "error": str(exc)[:60]}
        result["files_count"] = len(files)
        result["files_sha256"] = files_digest(files)
    else:
        result = run_command(cfg, run_id, files, str(run["command"]), base,
                             cancelled=lambda: cancel_requested(conn, run_id), stop=stop)
    finish_run(conn, run_id, pid, result)
    print("[run %d] %s exit=%s in %dms (%d Dateien)" % (run_id, result["status"], result["exit_code"],
                                                       result["duration_ms"], result["files_count"]), flush=True)
    return result
