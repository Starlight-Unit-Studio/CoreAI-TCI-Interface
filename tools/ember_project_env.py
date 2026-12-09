# -*- coding: utf-8 -*-
"""
CoreAI 0.8.45 (issue #274): a lasting work environment per workspace, like a developer's machine.

Before, every command of a project ran in a fresh container that was thrown away afterwards: what
"npm install", "pip install" or a virtual environment had set up was gone for the next command, and a
running development server could not be reached from a test. Now every workspace (a project, or the
workspace of an ordinary chat) has one container that keeps running while it is used:

- /work holds the saved project files (copied in before every command, link-safe) next to everything
  commands create there (node_modules, .venv, build output). Files a command creates are not saved to
  the project; saved files always win over a command's change of the same file.
- /home/sandbox is the home folder: npm cache, pip --user packages, global npm tools, shell history.
- Commands (Ausfuehren) and processes (Prozesse) run in that container with "docker exec", so they share
  installed packages and localhost: a test reaches the development server the way it would on a machine.
- An account with the role Inhaber or Admin gets a container with root inside (writable system, the
  capabilities apt and service users need), so Mara can install system packages (apt-get install
  mariadb-server, postgresql, redis) that stay installed. Every other account gets an unprivileged
  container with a read-only system; npm, pip and venv work there.
- Unused for STU_EMBER_ENV_PAUSE_MINUTES (30) the container stops: RAM and CPU are free, files, homes and
  installed system packages stay. The next command starts it again. Unused for STU_EMBER_ENV_DELETE_DAYS
  (7) the environment is removed. "Umgebung zuruecksetzen" removes it at once; the next command starts a
  fresh one. Nothing of the host is mounted; the walls of the sandbox (no host services, memory, CPU and
  process limits) stay.

The host folders live under <work base>/envs/<project id>/ (root only); only work/ and home/ are mounted.

0.8.98 (issue #457): deleting a project, a chat or an account removes the environment's row by ON DELETE
CASCADE. The deletion also writes a request into stu_console_env_erasures (migration 067, no foreign key);
process_erasures() removes the container and the folder of every workspace that no longer exists, checks
that both are gone and keeps the request with its error and a later attempt when they are not. A removal
is never reported as done while a container or a file is left.
"""

import json
import os
import shutil
import subprocess
import sys
import threading
import time

from ember_project_runs import safe_relpath, safe_remove, safe_write

ENV_TABLE = "stu_console_project_envs"
ERASE_TABLE = "stu_console_env_erasures"
ERASE_REASONS = ("project", "chat", "account", "orphan")
HOME = "/home/sandbox"
NAME_PREFIX = "ember-env-"
PATH = ("/home/sandbox/.local/bin:/home/sandbox/.npm-global/bin:/work/node_modules/.bin:/work/.venv/bin:"
        "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin")
ROOT_CAPS = ("CHOWN", "DAC_OVERRIDE", "FOWNER", "FSETID", "KILL", "SETGID", "SETUID", "NET_BIND_SERVICE")
_LOCKS = {}
_LOCKS_GUARD = threading.Lock()
_REMOVE_RETRY = {}  # project id => monotonic time before which tend() does not try a failed removal again


# ----------------------------------------------------------------------------- pure helpers

def valid_project_id(project_id):
    """A project id as the database stores it (32 hex characters), or None (pure)."""
    value = str(project_id or "")
    return value if len(value) == 32 and all(c in "0123456789abcdef" for c in value) else None


def container_name(project_id):
    pid = valid_project_id(project_id)
    if pid is None:
        raise ValueError("bad_project")
    return NAME_PREFIX + pid


def settings(cfg):
    """The configured times and limits (pure)."""
    def number(key, default, low, high):
        try:
            value = float(cfg.get(key, default))
        except (TypeError, ValueError):
            value = float(default)
        return max(low, min(high, value))
    return {
        "enabled": str(cfg.get("STU_EMBER_ENV_ENABLED", "true")).strip().lower() not in ("0", "false", "no", "off", ""),
        "pause_s": int(number("STU_EMBER_ENV_PAUSE_MINUTES", 30, 1, 1440) * 60),
        "delete_s": int(number("STU_EMBER_ENV_DELETE_DAYS", 7, 0, 365) * 86400),
        "max_bytes": int(number("STU_EMBER_ENV_MAX_MB", 8192, 256, 1048576) * 1024 * 1024),
        "memory": str(cfg.get("STU_EMBER_ENV_MEMORY", cfg.get("STU_EMBER_PY_MEMORY", "1024m"))),
        "cpus": str(cfg.get("STU_EMBER_ENV_CPUS", cfg.get("STU_EMBER_PY_CPUS", "1.0"))),
        "pids": str(cfg.get("STU_EMBER_ENV_PIDS", "512")),
        "tmpfs": str(cfg.get("STU_EMBER_ENV_TMPFS_SIZE", "256m")),
        "image": str(cfg.get("STU_EMBER_PROJECT_IMAGE") or cfg.get("STU_EMBER_PY_IMAGE", "ember-py:2")),
    }


def mode_for_level(level, guest):
    """root for Inhaber (0) and Admin (1), user for everyone else and for guests (pure)."""
    try:
        level = int(level)
    except (TypeError, ValueError):
        level = 4
    return "root" if not guest and level in (0, 1) else "user"


def env_paths(base, project_id):
    pid = valid_project_id(project_id)
    if pid is None:
        raise ValueError("bad_project")
    root = os.path.join(base, "envs", pid)
    return {"root": root, "work": os.path.join(root, "work"), "home": os.path.join(root, "home"),
            "manifest": os.path.join(root, "manifest.json")}


def create_command(cfg, project_id, paths, mode):
    """The docker run line of an environment's container (pure). It only sleeps; commands come with
    docker exec. Nothing of the host is mounted apart from the environment's own work and home."""
    s = settings(cfg)
    line = [
        "docker", "run", "-d", "--init", "--name", container_name(project_id),
        "--label", "coreai.env=%s" % valid_project_id(project_id), "--label", "coreai.env.mode=%s" % mode,
        "--network", "bridge",
        "--memory", s["memory"], "--memory-swap", s["memory"], "--cpus", s["cpus"], "--pids-limit", s["pids"],
        "--cap-drop", "ALL", "--security-opt", "no-new-privileges",
        "--tmpfs", "/tmp:rw,nosuid,size=%s" % s["tmpfs"],
        "-v", "%s:/work:rw" % paths["work"], "-v", "%s:%s:rw" % (paths["home"], HOME),
        "-w", "/work",
        "-e", "HOME=" + HOME, "-e", "PATH=" + PATH,
        "-e", "NPM_CONFIG_PREFIX=%s/.npm-global" % HOME, "-e", "NPM_CONFIG_CACHE=%s/.npm-cache" % HOME,
        "-e", "PYTHONUNBUFFERED=1", "-e", "MPLBACKEND=Agg",
    ]
    if mode == "root":
        # A writable system (kept while the container exists) and the capabilities apt, dpkg and services
        # that switch to their own user need. Still no privileged mode, no host devices, no new privileges.
        line += ["--user", "0:0"]
        for cap in ROOT_CAPS:
            line += ["--cap-add", cap]
        line += ["-e", "DEBIAN_FRONTEND=noninteractive"]
    else:
        line += ["--user", "65534:65534", "--read-only"]
    line += [s["image"], "sleep", "infinity"]
    return line


def exec_command(project_id, mode, command, tag, interactive=False):
    """The docker exec line of one command (pure). The command runs in a new session; its process group
    id is written to /tmp/.coreai-<tag>.pgid so it can be ended with all its children."""
    if not tag or not all(c.isalnum() or c in "-_" for c in tag):
        raise ValueError("bad_tag")
    user = "0:0" if mode == "root" else "65534:65534"
    # The small shell leads the group and catches TERM/INT/HUP (a caught signal is reset to default in
    # the command it starts), so the command gets the signal and the shell returns its real exit code
    # (143 after TERM, as before with docker run --init).
    # docker exec starts with umask 0000; 022 as in a fresh container, so nothing a command creates is world-writable.
    script = 'umask 022; trap : TERM INT HUP; echo $$ > /tmp/.coreai-%s.pgid; sh -c "$1"; exit $?' % tag
    line = ["docker", "exec"]
    if interactive:
        line.append("-i")
    line += ["-u", user, "-w", "/work", container_name(project_id), "setsid", "-w", "sh", "-c", script, "coreai", command]
    return line


def kill_command(project_id, mode, tag, signal="TERM"):
    """The docker exec line that ends a command's whole process group (pure)."""
    if signal not in ("TERM", "KILL"):
        raise ValueError("bad_signal")
    if not tag or not all(c.isalnum() or c in "-_" for c in tag):
        raise ValueError("bad_tag")
    user = "0:0" if mode == "root" else "65534:65534"
    # dash's kill knows no "--"; Python is always in the sandbox image.
    script = ("import os, signal\ntry:\n    os.killpg(int(open('/tmp/.coreai-%s.pgid').read().strip()), signal.SIG%s)\n"
              "except (OSError, ValueError):\n    pass\n" % (tag, signal))
    return ["docker", "exec", "-u", user, container_name(project_id), "python3", "-I", "-c", script]


def lifecycle_action(row, busy, now, cfg):
    """What the worker does with an environment (pure): "reset", "delete", "pause" or None.
    row has state, last_used (epoch seconds), reset_requested and, when known, mode and account_mode
    (the mode the account has now); busy is True while a run or a process of the workspace is queued
    or running. A mode that no longer fits the account (a role changed) is reset like a request."""
    if busy:
        return None
    if row.get("reset_requested") or (row.get("account_mode") and row.get("account_mode") != row.get("mode")):
        return "reset"
    s = settings(cfg)
    idle = now - float(row.get("last_used") or now)
    if s["delete_s"] > 0 and idle >= s["delete_s"]:
        return "delete"
    if row.get("state") == "active" and idle >= s["pause_s"]:
        return "pause"
    return None


def erase_backoff(attempts):
    """Seconds until the next attempt after a failed erasure (pure): 1, 2, 4 ... minutes, at most 1 hour."""
    try:
        attempts = max(0, int(attempts))
    except (TypeError, ValueError):
        attempts = 0
    return min(3600, 60 * 2 ** min(attempts, 6))


def sync_plan(manifest, files):
    """Saved files to write and tracked files to remove (pure). manifest and files map path => sha256."""
    write = sorted(p for p, sha in files.items() if manifest.get(p) != sha)
    remove = sorted(p for p in manifest if p not in files)
    return write, remove


# ----------------------------------------------------------------------------- host side

def project_lock(project_id):
    with _LOCKS_GUARD:
        lock = _LOCKS.get(project_id)
        if lock is None:
            lock = _LOCKS[project_id] = threading.Lock()
        return lock


def ensure_dirs(paths):
    os.makedirs(paths["root"], mode=0o700, exist_ok=True)
    os.chmod(paths["root"], 0o711)
    for key in ("work", "home"):
        try:
            os.mkdir(paths[key], 0o777)
        except FileExistsError:
            pass
        if os.path.islink(paths[key]) or not os.path.isdir(paths[key]):
            raise ValueError("unsafe_target")
        os.chmod(paths[key], 0o777)


def read_manifest(paths):
    try:
        with open(paths["manifest"], encoding="utf-8") as fh:
            data = json.load(fh)
        return dict((str(k), str(v)) for k, v in data.items()) if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def write_manifest(paths, manifest):
    tmp = paths["manifest"] + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(manifest, fh, sort_keys=True)
    os.replace(tmp, paths["manifest"])


def _disk_matches(workdir, path, content):
    """True when the file in workdir holds exactly content and is a plain file (no link)."""
    rel = safe_relpath(path)
    if rel is None:
        return False
    target = os.path.join(workdir, *rel.split("/"))
    try:
        fd = os.open(target, os.O_RDONLY | os.O_NOFOLLOW)
    except OSError:
        return False
    try:
        with os.fdopen(fd, "rb") as fh:
            return fh.read() == content.encode("utf-8")
    except OSError:
        return False


def sync_files(paths, meta, load):
    """Bring the saved project files into work/: meta is path => sha256, load(paths) returns
    path => content. A file a command changed is written back to the saved state; files only
    commands created stay. Returns (written, removed, blocked)."""
    manifest = read_manifest(paths)
    write, remove = sync_plan(manifest, meta)
    unchanged = [p for p in meta if p not in write]
    contents = load(sorted(set(write) | set(unchanged))) if (write or unchanged) else {}
    written, blocked = [], []
    for path in sorted(meta):
        if path not in contents:
            continue
        if path not in write and _disk_matches(paths["work"], path, contents[path]):
            continue
        try:
            safe_write(paths["work"], path, contents[path])
            written.append(path)
            manifest[path] = meta[path]
        except ValueError:
            blocked.append(path)
            manifest.pop(path, None)
    removed = []
    for path in remove:
        if safe_remove(paths["work"], path):
            removed.append(path)
        manifest.pop(path, None)
    write_manifest(paths, manifest)
    return written, removed, blocked


def dir_size(path):
    """Bytes below path without following links."""
    total = 0
    for root, dirs, files in os.walk(path, followlinks=False):
        for name in files + dirs:
            try:
                total += os.lstat(os.path.join(root, name)).st_blocks * 512
            except OSError:
                pass
    return total


def _docker(args, timeout=60):
    try:
        return subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout)
    except FileNotFoundError:
        raise
    except subprocess.TimeoutExpired:
        return subprocess.CompletedProcess(args, 124, b"", b"timeout")


def container_state(project_id):
    """running, stopped or missing."""
    done = _docker(["docker", "inspect", "-f", "{{.State.Running}}", container_name(project_id)], timeout=20)
    if done.returncode != 0:
        return "missing"
    return "running" if done.stdout.strip() == b"true" else "stopped"


def container_size(project_id):
    """Bytes the container wrote to its own system (root mode), 0 when unknown."""
    done = _docker(["docker", "inspect", "--size", "-f", "{{.SizeRw}}", container_name(project_id)], timeout=60)
    try:
        return max(0, int(done.stdout.strip() or b"0")) if done.returncode == 0 else 0
    except ValueError:
        return 0


def ensure_container(cfg, project_id, paths, mode):
    """The environment's container running; returns "created", "started" or "running". RuntimeError
    when docker refuses."""
    state = container_state(project_id)
    if state == "running":
        return "running"
    if state == "stopped":
        done = _docker(["docker", "start", container_name(project_id)])
        if done.returncode == 0:
            return "started"
        _docker(["docker", "rm", "-f", container_name(project_id)])
    done = _docker(create_command(cfg, project_id, paths, mode))
    if done.returncode != 0:
        raise RuntimeError("env_start_failed")
    return "created"


def stop_container(project_id, grace=5):
    done = _docker(["docker", "stop", "-t", str(int(grace)), container_name(project_id)], timeout=grace + 30)
    return done.returncode == 0 or b"No such container" in done.stderr


def env_containers(project_id):
    """Ids of every container of this environment, running or not: by its name and by its label.
    None when docker does not answer (FileNotFoundError without docker)."""
    pid = valid_project_id(project_id)
    if pid is None:
        raise ValueError("bad_project")
    found = set()
    for flt in ("name=^/?%s$" % container_name(pid), "label=coreai.env=%s" % pid):
        done = _docker(["docker", "ps", "-a", "-q", "--no-trunc", "--filter", flt], timeout=30)
        if done.returncode != 0:
            return None
        found.update(line.strip() for line in done.stdout.decode("ascii", "ignore").split() if line.strip())
    return sorted(found)


def _rmtree(path):
    """rmtree that never follows links (Python's fd-based version) and reports what it could not remove."""
    failed = []

    def note(_func, failed_path, _info):
        failed.append(failed_path)
    if sys.version_info >= (3, 12):
        shutil.rmtree(path, onexc=note)
    else:  # pragma: no cover - older Python
        shutil.rmtree(path, onerror=note)
    return failed


def remove_tree(base, project_id):
    """The environment's folder <base>/envs/<id>/ gone; (True, "") or (False, reason). Only that one folder
    directly inside the envs folder: a link in its place is removed as a link, its target is never touched;
    links inside are removed, never followed."""
    pid = valid_project_id(project_id)
    if pid is None:
        return False, "bad_project"
    envs = os.path.join(base, "envs")
    root = env_paths(base, pid)["root"]
    if not os.path.lexists(root):
        return True, ""
    if os.path.islink(envs) or not os.path.isdir(envs) or os.path.dirname(root) != envs:
        return False, "unsafe_path"
    try:
        if os.path.islink(root) or not os.path.isdir(root):
            os.unlink(root)
        else:
            _rmtree(root)
    except OSError:
        pass
    return (False, "files_left") if os.path.lexists(root) else (True, "")


def erase_env(base, project_id):
    """Container and folder of one environment gone, and checked: (True, "") or (False, reason) with
    reason docker_missing, docker_unavailable, container_left, files_left, unsafe_path or bad_project.
    The folder is only removed once no container of the environment is left (it may still write there)."""
    pid = valid_project_id(project_id)
    if pid is None:
        return False, "bad_project"
    try:
        for cid in env_containers(pid) or []:
            _docker(["docker", "rm", "-f", cid], timeout=60)
        left = env_containers(pid)
    except FileNotFoundError:
        return False, "docker_missing"
    if left is None:
        return False, "docker_unavailable"
    if left:
        return False, "container_left"
    return remove_tree(base, pid)


def remove_env(base, project_id):
    """Container and folders gone, checked (see erase_env). True only when nothing is left."""
    ok, _reason = erase_env(base, project_id)
    return ok


def running_envs():
    """Project ids of the environments whose container runs now."""
    done = _docker(["docker", "ps", "--filter", "name=" + NAME_PREFIX, "--format", "{{.Names}}"], timeout=30)
    if done.returncode != 0:
        return []
    names = done.stdout.decode("ascii", "ignore").split()
    return sorted(n[len(NAME_PREFIX):] for n in names if n.startswith(NAME_PREFIX) and valid_project_id(n[len(NAME_PREFIX):]))


def pause_all(conn, log=print):
    """At a worker start, before any command: commands and processes of an earlier worker may still
    run in the environments (docker exec does not end them when the worker dies). Pausing ends them
    like the idle pause does; everything installed stays, the next command starts the container."""
    paused = []
    for pid in running_envs():
        with project_lock(pid):
            if not stop_container(pid):
                continue
            with conn.cursor() as cur:
                cur.execute("UPDATE %s SET state='paused', paused_at=NOW() WHERE project_id=%%s AND state='active'" % ENV_TABLE, (pid,))
        log("[env %s] pause (worker start)" % pid[:8])
        paused.append(pid)
    return paused


def end_group(project_id, mode, tag, grace=3):
    """TERM to a command's process group, KILL after grace seconds."""
    _docker(kill_command(project_id, mode, tag, "TERM"), timeout=20)
    time.sleep(max(0, grace))
    _docker(kill_command(project_id, mode, tag, "KILL"), timeout=20)


# ----------------------------------------------------------------------------- database

def table_ready(conn):
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT project_id, mode, state, reset_requested_at FROM %s LIMIT 0" % ENV_TABLE)
        return True
    except Exception:
        return False


def account_mode(conn, user_id):
    with conn.cursor() as cur:
        cur.execute("SELECT permission_level, is_guest FROM stu_users WHERE id=%s", (user_id,))
        row = cur.fetchone()
    if not row:
        return "user"
    return mode_for_level(row.get("permission_level"), bool(row.get("is_guest")))


def others_active(conn, project_id, caller=None):
    """True while another run or process of the workspace runs; caller ("run" or "proc", id) is not counted."""
    kind, own = caller if caller else (None, None)
    with conn.cursor() as cur:
        cur.execute("SELECT id FROM stu_console_project_runs WHERE project_id=%s AND status='running'", (project_id,))
        runs = [int(r["id"]) for r in cur.fetchall()]
        cur.execute("SELECT id FROM stu_console_project_procs WHERE project_id=%s AND status='running'", (project_id,))
        procs = [int(r["id"]) for r in cur.fetchall()]
    runs = [i for i in runs if not (kind == "run" and i == int(own))]
    procs = [i for i in procs if not (kind == "proc" and i == int(own))]
    return bool(runs or procs)


def env_row(conn, project_id):
    with conn.cursor() as cur:
        cur.execute("SELECT * FROM %s WHERE project_id=%%s" % ENV_TABLE, (project_id,))
        return cur.fetchone()


def prepare(conn, cfg, base, project_id, user_id, load_meta, load_content, caller=None):
    """Everything a command needs: the row, the folders, the saved files and a running container.
    caller is ("run" or "proc", id) of the command asking. A requested reset, or a mode that no longer
    fits the account, is carried out first when nothing else of the workspace runs; otherwise it waits
    for the worker's tend. Returns a dict with mode, paths, sync result and container step, or raises
    ValueError/RuntimeError."""
    pid = valid_project_id(project_id)
    if pid is None:
        raise ValueError("bad_project")
    row = env_row(conn, pid)
    if row is not None and str(row.get("user_id")) != str(user_id):
        raise ValueError("env_owner_mismatch")
    wanted = account_mode(conn, user_id)
    paths = env_paths(base, pid)
    with project_lock(pid):
        # 0.8.98 (#457): a workspace deleted meanwhile gets no new container or folder. Its erasure runs
        # under this lock too, so it either comes after this check or this check sees the deletion.
        if not project_exists(conn, pid):
            raise ValueError("project_gone")
        if row is not None and (row.get("reset_requested_at") or row.get("mode") != wanted) and not others_active(conn, pid, caller):
            if not remove_env(base, pid):
                raise RuntimeError("env_reset_failed")
            with conn.cursor() as cur:
                cur.execute("DELETE FROM %s WHERE project_id=%%s" % ENV_TABLE, (pid,))
            row = None
        mode = row["mode"] if row else wanted
        if row is not None and int(row.get("size_bytes") or 0) > settings(cfg)["max_bytes"]:
            raise ValueError("env_full")
        ensure_dirs(paths)
        written, removed, blocked = sync_files(paths, load_meta(), load_content)
        step = ensure_container(cfg, pid, paths, mode)
    with conn.cursor() as cur:
        cur.execute("INSERT INTO %s (project_id, user_id, mode, state, created_at, last_used_at) "
                    "VALUES (%%s, %%s, %%s, 'active', NOW(), NOW()) "
                    "ON DUPLICATE KEY UPDATE state='active', last_used_at=NOW(), paused_at=NULL" % ENV_TABLE,
                    (pid, user_id, mode))
    return {"mode": mode, "paths": paths, "written": written, "removed": removed, "blocked": blocked, "step": step}


def touch(conn, project_id):
    with conn.cursor() as cur:
        cur.execute("UPDATE %s SET last_used_at=NOW() WHERE project_id=%%s" % ENV_TABLE, (project_id,))


def measure(conn, base, project_id, mode):
    paths = env_paths(base, project_id)
    size = dir_size(paths["work"]) + dir_size(paths["home"]) + (container_size(project_id) if mode == "root" else 0)
    with conn.cursor() as cur:
        cur.execute("UPDATE %s SET size_bytes=%%s WHERE project_id=%%s" % ENV_TABLE, (size, project_id))
    return size


def busy_projects(conn):
    out = set()
    with conn.cursor() as cur:
        cur.execute("SELECT DISTINCT project_id FROM stu_console_project_runs WHERE status IN ('queued','running')")
        out.update(str(r["project_id"]) for r in cur.fetchall())
        cur.execute("SELECT DISTINCT project_id FROM stu_console_project_procs WHERE status IN ('queued','running')")
        out.update(str(r["project_id"]) for r in cur.fetchall())
    return out


def tend(conn, cfg, base, log=print):
    """Pause, delete or reset environments as their time and requests say. Called by the worker
    about every 30 seconds. Returns the actions taken (project id, action)."""
    with conn.cursor() as cur:
        cur.execute("SELECT e.project_id, e.mode, e.state, UNIX_TIMESTAMP(e.last_used_at) AS last_used, "
                    "e.reset_requested_at, u.permission_level, u.is_guest FROM %s e "
                    "LEFT JOIN stu_users u ON u.id = e.user_id" % ENV_TABLE)
        rows = cur.fetchall()
    if not rows:
        return []
    busy = busy_projects(conn)
    now = time.time()
    with conn.cursor() as cur:
        cur.execute("SELECT UNIX_TIMESTAMP(NOW()) AS now")
        db_now = cur.fetchone()
    if db_now and db_now.get("now"):
        now = float(db_now["now"])
    done = []
    for row in rows:
        pid = str(row["project_id"])
        account = mode_for_level(row.get("permission_level"), bool(row.get("is_guest"))) if row.get("permission_level") is not None else None
        action = lifecycle_action({"state": row["state"], "last_used": row["last_used"], "mode": row.get("mode"),
                                   "account_mode": account, "reset_requested": bool(row.get("reset_requested_at"))},
                                  pid in busy, now, cfg)
        if action is None:
            continue
        with project_lock(pid):
            # The process manager runs in its own thread: a process claimed since the snapshot wins.
            if pid in busy_projects(conn):
                continue
            if action in ("reset", "delete"):
                # 0.8.98 (#457): the row goes only when container and folder are gone; otherwise it stays
                # and the removal is tried again after a pause (the log says what was left, never contents).
                if time.monotonic() < _REMOVE_RETRY.get(pid, 0):
                    continue
                ok, why = erase_env(base, pid)
                if not ok:
                    _REMOVE_RETRY[pid] = time.monotonic() + 300
                    log("[env %s] %s failed: %s, next attempt in 5 minutes" % (pid[:8], action, why))
                    done.append((pid, action + "_failed"))
                    continue
                _REMOVE_RETRY.pop(pid, None)
                with conn.cursor() as cur:
                    cur.execute("DELETE FROM %s WHERE project_id=%%s" % ENV_TABLE, (pid,))
            elif action == "pause":
                if stop_container(pid):
                    with conn.cursor() as cur:
                        cur.execute("UPDATE %s SET state='paused', paused_at=NOW() WHERE project_id=%%s AND state='active'"
                                    % ENV_TABLE, (pid,))
        log("[env %s] %s" % (pid[:8], action))
        done.append((pid, action))
    return done


# ----------------------------------------------------------------------------- erasure (0.8.98, #457)

def project_exists(conn, project_id):
    """True while the workspace (a project or a chat's hidden workspace) has its row."""
    with conn.cursor() as cur:
        cur.execute("SELECT 1 AS one FROM stu_console_projects WHERE id=%s LIMIT 1", (project_id,))
        return cur.fetchone() is not None


def erasure_ready(conn):
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT project_id, reason, attempts, next_attempt_at, last_error FROM %s LIMIT 0" % ERASE_TABLE)
        return True
    except Exception:
        return False


def process_erasures(conn, base, log=print, limit=10):
    """Carry out the due erasure requests. A request whose workspace still exists (its deletion was
    rolled back) is dropped without touching anything. Returns (project id, outcome) with outcome
    "erased", "kept", "invalid" or "failed:<reason>"."""
    with conn.cursor() as cur:
        cur.execute("SELECT project_id, attempts FROM %s WHERE next_attempt_at <= NOW() "
                    "ORDER BY next_attempt_at, project_id LIMIT %%s" % ERASE_TABLE, (int(limit),))
        rows = cur.fetchall()
    done = []
    for row in rows:
        raw = str(row["project_id"] or "")
        pid = valid_project_id(raw)
        if pid is None:
            with conn.cursor() as cur:
                cur.execute("DELETE FROM %s WHERE project_id=%%s" % ERASE_TABLE, (raw,))
            log("[env ?] erasure request without a valid workspace id dropped")
            done.append((raw, "invalid"))
            continue
        with project_lock(pid):
            if project_exists(conn, pid):
                with conn.cursor() as cur:
                    cur.execute("DELETE FROM %s WHERE project_id=%%s" % ERASE_TABLE, (pid,))
                log("[env %s] erasure dropped: the workspace still exists" % pid[:8])
                done.append((pid, "kept"))
                continue
            ok, why = erase_env(base, pid)
            if ok:
                with conn.cursor() as cur:
                    cur.execute("DELETE FROM %s WHERE project_id=%%s" % ERASE_TABLE, (pid,))
                _REMOVE_RETRY.pop(pid, None)
                log("[env %s] erased (container and folder gone)" % pid[:8])
                done.append((pid, "erased"))
                continue
            wait = erase_backoff(row.get("attempts"))
            with conn.cursor() as cur:
                cur.execute("UPDATE %s SET attempts=attempts+1, last_error=%%s, "
                            "next_attempt_at=DATE_ADD(NOW(), INTERVAL %%s SECOND) WHERE project_id=%%s" % ERASE_TABLE,
                            (why[:32], int(wait), pid))
            log("[env %s] erasure failed: %s, next attempt in %d s" % (pid[:8], why, wait))
            done.append((pid, "failed:" + why))
    return done


def leftover_ids(base):
    """Workspace ids that have a folder under <base>/envs/ or a CoreAI environment container (by name or
    label). Only CoreAI's own envs folder and containers are looked at. None when docker does not answer."""
    ids = set()
    envs = os.path.join(base, "envs")
    if os.path.isdir(envs) and not os.path.islink(envs):
        ids.update(name for name in os.listdir(envs) if valid_project_id(name))
    try:
        names = _docker(["docker", "ps", "-a", "--filter", "name=" + NAME_PREFIX, "--format", "{{.Names}}"], timeout=30)
        labels = _docker(["docker", "ps", "-a", "--filter", "label=coreai.env", "--format", '{{.Label "coreai.env"}}'], timeout=30)
    except FileNotFoundError:
        return sorted(ids)
    if names.returncode != 0 or labels.returncode != 0:
        return None
    for name in names.stdout.decode("ascii", "ignore").split():
        if name.startswith(NAME_PREFIX) and valid_project_id(name[len(NAME_PREFIX):]):
            ids.add(name[len(NAME_PREFIX):])
    ids.update(v for v in labels.stdout.decode("ascii", "ignore").split() if valid_project_id(v))
    return sorted(ids)


def orphans(conn, base):
    """Environments left over from workspaces that no longer exist and that no request covers yet, for an
    operator's review. Returns (ids, projects_in_database); ids is None when docker does not answer."""
    ids = leftover_ids(base)
    with conn.cursor() as cur:
        cur.execute("SELECT COUNT(*) AS n FROM stu_console_projects")
        total = int((cur.fetchone() or {}).get("n") or 0)
    if ids is None:
        return None, total
    left = []
    for pid in ids:
        if project_exists(conn, pid):
            continue
        with conn.cursor() as cur:
            cur.execute("SELECT 1 AS one FROM %s WHERE project_id=%%s" % ERASE_TABLE, (pid,))
            if cur.fetchone() is not None:
                continue
        left.append(pid)
    return left, total


def queue_orphans(conn, ids):
    """Requests for reviewed leftovers (reason orphan). The worker checks again that each workspace is gone."""
    queued = 0
    for pid in ids:
        if valid_project_id(pid) is None or project_exists(conn, pid):
            continue
        with conn.cursor() as cur:
            cur.execute("INSERT INTO %s (project_id, reason) VALUES (%%s, 'orphan') "
                        "ON DUPLICATE KEY UPDATE project_id=project_id" % ERASE_TABLE, (pid,))
            queued += cur.rowcount == 1
    return queued
