# -*- coding: utf-8 -*-
"""
CoreAI 0.8.45 (issue #274): the lasting work environment of a workspace.
    python3 scripts/project-env-worker-selftest.py

Pure: names, settings, the mode per role, the docker lines (user: unprivileged and read-only; root:
writable system with a fixed set of capabilities, never privileged; only work and home mounted), the
exec and kill lines, the lifecycle (pause, delete, reset, never while busy), the sync plan.
On disk: saved files go in link-safe, files commands made stay, a tracked file a command changed is
written back, removed files go, the manifest follows.
With Docker and ember-py:2 (as in both preflights): a command's venv, home files and build output stay
for the next command and across a pause; the system is read-only in user mode and writable in root mode
(a system change survives a pause, a service user can be added, apt installs a locally built package
with its post-install step and a service started with `service` runs under its own user); commands
create nothing world-writable; a development server started as a process is reached by a command over
localhost; timeout, cancel and process stop end the whole process group with the real exit code; a
worker start pauses what an earlier worker left running; a reset removes container and folders.
Stand-ins: a pending reset or a changed role is carried out before the next command unless another
command of the workspace runs; tend re-checks under the lock. No network is needed (apt downloads are
not covered here).
0.8.46: a workspace without saved files (a fresh chat) runs commands and processes in its environment
(stand-ins for the run and the process start, and a real empty environment); without the environment it
is still refused with no_files.
"""
import os
import shutil
import subprocess
import sys
import contextlib
import io
import tempfile
import time

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))
import ember_project_env as env  # noqa: E402
import ember_project_runs as runs  # noqa: E402
import ember_project_procs as procs  # noqa: E402


def check(ok, why):
    if not ok:
        print("Project env FAIL: " + why, file=sys.stderr)
        sys.exit(1)


PA = "a" * 32
PB = "b" * 32

# --- Pure ----------------------------------------------------------------------------------------
check(env.valid_project_id(PA) == PA and env.valid_project_id("A" * 32) is None and env.valid_project_id("../x") is None
      and env.valid_project_id("a" * 31) is None, "project ids are 32 lower-case hex characters")
check(env.container_name(PA) == "ember-env-" + PA, "container name")
s = env.settings({})
check(s["enabled"] and s["pause_s"] == 1800 and s["delete_s"] == 7 * 86400 and s["max_bytes"] == 8192 * 1048576,
      "defaults: on, 30 minutes pause, 7 days, 8 GB: %r" % s)
check(env.settings({"STU_EMBER_ENV_ENABLED": "false"})["enabled"] is False and env.settings({"STU_EMBER_ENV_PAUSE_MINUTES": "0"})["pause_s"] == 60
      and env.settings({"STU_EMBER_ENV_DELETE_DAYS": "0"})["delete_s"] == 0, "switch off, lower bounds, never delete")
check(env.mode_for_level(0, False) == "root" and env.mode_for_level(1, False) == "root" and env.mode_for_level(4, False) == "user"
      and env.mode_for_level(0, True) == "user" and env.mode_for_level("x", False) == "user", "root for Inhaber and Admin only, never a guest")
paths = env.env_paths("/var/b", PA)
check(paths == {"root": "/var/b/envs/" + PA, "work": "/var/b/envs/%s/work" % PA, "home": "/var/b/envs/%s/home" % PA,
                "manifest": "/var/b/envs/%s/manifest.json" % PA}, "paths")
user = env.create_command({}, PA, paths, "user")
root = env.create_command({}, PA, paths, "root")
for line in (user, root):
    check(line[:6] == ["docker", "run", "-d", "--init", "--name", "ember-env-" + PA] and line[-3:] == ["ember-py:2", "sleep", "infinity"],
          "a sleeping container per workspace: %r" % line[:6])
    mounts = [line[i + 1] for i, x in enumerate(line) if x == "-v"]
    check(mounts == ["%s:/work:rw" % paths["work"], "%s:/home/sandbox:rw" % paths["home"]], "only work and home are mounted: %r" % mounts)
    check("--privileged" not in line and not any("docker.sock" in x or ":/opt" in x for x in line)
          and "no-new-privileges" in line and line[line.index("--cap-drop") + 1] == "ALL", "never privileged, no socket, no new privileges")
    check("HOME=/home/sandbox" in line and any(x.startswith("PATH=/home/sandbox/.local/bin:") for x in line), "home and path")
check(user[user.index("--user") + 1] == "65534:65534" and "--read-only" in user and "--cap-add" not in user, "user mode: unprivileged, read-only")
caps = [root[i + 1] for i, x in enumerate(root) if x == "--cap-add"]
check(root[root.index("--user") + 1] == "0:0" and "--read-only" not in root
      and caps == ["CHOWN", "DAC_OVERRIDE", "FOWNER", "FSETID", "KILL", "SETGID", "SETUID", "NET_BIND_SERVICE"],
      "root mode: writable system and exactly the capabilities apt and services need: %r" % caps)
ex = env.exec_command(PA, "user", "npm test", "r5")
check(ex[:7] == ["docker", "exec", "-u", "65534:65534", "-w", "/work", "ember-env-" + PA] and ex[7:9] == ["setsid", "-w"]
      and ex[-2:] == ["coreai", "npm test"] and "/tmp/.coreai-r5.pgid" in ex[-3], "exec line: own session, process group noted")
check(env.exec_command(PA, "root", "x", "p1", interactive=True)[:5] == ["docker", "exec", "-i", "-u", "0:0"], "interactive, as root in root mode")
for bad in ["", "a b", "x;y", "../t"]:
    try:
        env.exec_command(PA, "user", "x", bad)
        check(False, "a bad tag is refused")
    except ValueError:
        pass
kill = env.kill_command(PA, "user", "r5", "KILL")
check(kill[:5] == ["docker", "exec", "-u", "65534:65534", "ember-env-" + PA] and "os.killpg" in kill[-1] and "SIGKILL" in kill[-1],
      "kill line ends the process group")
cfg = {}
now = 1000000.0
check(env.lifecycle_action({"state": "active", "last_used": now - 1799}, False, now, cfg) is None, "used recently: nothing")
check(env.lifecycle_action({"state": "active", "last_used": now - 1800}, False, now, cfg) == "pause", "30 minutes unused: pause")
check(env.lifecycle_action({"state": "paused", "last_used": now - 1800}, False, now, cfg) is None, "paused stays paused")
check(env.lifecycle_action({"state": "paused", "last_used": now - 7 * 86400}, False, now, cfg) == "delete", "7 days unused: delete")
check(env.lifecycle_action({"state": "active", "last_used": now - 9 * 86400}, True, now, cfg) is None, "never while a run or process is busy")
check(env.lifecycle_action({"state": "active", "last_used": now, "reset_requested": True}, False, now, cfg) == "reset"
      and env.lifecycle_action({"state": "active", "last_used": now, "reset_requested": True}, True, now, cfg) is None, "reset waits for idle")
check(env.lifecycle_action({"state": "paused", "last_used": now - 400 * 86400}, False, now, {"STU_EMBER_ENV_DELETE_DAYS": "0"}) is None,
      "delete days 0: never removed")
check(env.lifecycle_action({"state": "active", "last_used": now, "mode": "root", "account_mode": "user"}, False, now, cfg) == "reset"
      and env.lifecycle_action({"state": "paused", "last_used": now, "mode": "user", "account_mode": "root"}, False, now, cfg) == "reset"
      and env.lifecycle_action({"state": "active", "last_used": now, "mode": "root", "account_mode": "user"}, True, now, cfg) is None
      and env.lifecycle_action({"state": "active", "last_used": now, "mode": "root", "account_mode": None}, False, now, cfg) is None
      and env.lifecycle_action({"state": "active", "last_used": now, "mode": "root", "account_mode": "root"}, False, now, cfg) is None,
      "a changed role resets the environment when idle (an unknown account changes nothing)")
check(env.sync_plan({"a": "1", "b": "2", "c": "3"}, {"a": "1", "b": "9", "d": "4"}) == (["b", "d"], ["c"]), "sync plan")

# --- On disk: link-safe sync, generated files stay, saved files win ----------------------------------
tmp = tempfile.mkdtemp()
try:
    p = env.env_paths(tmp, PA)
    env.ensure_dirs(p)
    check((os.stat(p["root"]).st_mode & 0o777) == 0o711 and (os.stat(p["work"]).st_mode & 0o777) == 0o777, "folder rights")
    content = {"main.py": "print(1)\n", "lib/util.py": "X = 1\n", "old.txt": "alt"}
    meta = dict((k, str(hash(v))) for k, v in content.items())
    w, r, b = env.sync_files(p, meta, lambda ps: dict((k, content[k]) for k in ps))
    check(sorted(w) == ["lib/util.py", "main.py", "old.txt"] and r == [] and b == [], "first sync writes everything")
    os.makedirs(os.path.join(p["work"], "node_modules", "x"))
    open(os.path.join(p["work"], "node_modules", "x", "i.js"), "w").write("1")
    open(os.path.join(p["work"], "main.py"), "w").write("changed by a command")
    host = os.path.join(tmp, "host")
    os.mkdir(host)
    os.symlink(host, os.path.join(p["work"], "lib2"))
    del content["old.txt"]
    del meta["old.txt"]
    content["lib2/evil.py"] = "boese"
    meta["lib2/evil.py"] = "e"
    w, r, b = env.sync_files(p, meta, lambda ps: dict((k, content[k]) for k in ps if k in content))
    check(open(os.path.join(p["work"], "main.py")).read() == "print(1)\n" and "main.py" in w, "a tracked file a command changed is written back")
    check(r == ["old.txt"] and not os.path.exists(os.path.join(p["work"], "old.txt")), "a removed saved file goes")
    check(os.path.exists(os.path.join(p["work"], "node_modules", "x", "i.js")), "files commands made stay")
    check(b == ["lib2/evil.py"] and os.listdir(host) == [] and "lib2/evil.py" not in env.read_manifest(p),
          "a link the command put in the way blocks that file, nothing reaches the host")
    check(env.read_manifest(p) == {"lib/util.py": meta["lib/util.py"], "main.py": meta["main.py"]}, "manifest follows the saved files")
    w, r, b = env.sync_files(p, meta, lambda ps: dict((k, content[k]) for k in ps if k in content))
    check(w == [] and r == [], "nothing to do when work matches the saved state")
    check(env.dir_size(p["work"]) > 0, "size is counted")
finally:
    shutil.rmtree(tmp, ignore_errors=True)


# --- The database side with a stand-in connection ------------------------------------------------------
class Cur(object):
    def __init__(self, db):
        self.db = db
        self.row = None

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args=()):
        self.db.sql.append((" ".join(sql.split()), args))
        self.row = None
        self.rows = []
        if sql.startswith("SELECT id FROM stu_console_project_runs"):
            self.rows = [{"id": i} for i in self.db.running.get(("run", args[0]), [])]
        elif sql.startswith("SELECT id FROM stu_console_project_procs"):
            self.rows = [{"id": i} for i in self.db.running.get(("proc", args[0]), [])]
        elif sql.startswith("DELETE FROM stu_console_project_envs"):
            self.db.env.pop(args[0], None)
        elif sql.startswith("SELECT * FROM stu_console_project_envs"):
            self.row = self.db.env.get(args[0])
        elif sql.startswith("SELECT permission_level"):
            self.row = self.db.users.get(args[0])
        elif sql.startswith("INSERT INTO stu_console_project_envs"):
            self.db.env[args[0]] = {"project_id": args[0], "user_id": args[1], "mode": args[2], "state": "active", "size_bytes": 0}
        elif sql.startswith("SELECT 1 AS one FROM stu_console_projects WHERE id="):
            # 0.8.98: the workspace still exists unless the test deleted it.
            self.row = None if args[0] in getattr(self.db, "gone", ()) else {"one": 1}

    def fetchone(self):
        return self.row

    def fetchall(self):
        return self.rows


class Conn(object):
    def __init__(self):
        self.sql, self.env, self.running = [], {}, {}
        self.users = {7: {"permission_level": 0, "is_guest": 0}, 8: {"permission_level": 4, "is_guest": 0}}

    def cursor(self):
        return Cur(self)


conn = Conn()
tmp = tempfile.mkdtemp()
calls = []
real_ensure, real_remove = env.ensure_container, env.remove_env
removed = []
env.ensure_container = lambda cfg, pid, paths, mode: calls.append((pid, mode)) or "created"
env.remove_env = lambda base, pid: removed.append(pid) or True
try:
    info = env.prepare(conn, {}, tmp, PB, 8, lambda: {"a.py": "1"}, lambda ps: {"a.py": "x = 1\n"})
    check(info["mode"] == "user" and info["step"] == "created" and calls == [(PB, "user")]
          and open(os.path.join(tmp, "envs", PB, "work", "a.py")).read() == "x = 1\n", "a Nutzer gets a user environment with the files")
    check(conn.env[PB]["mode"] == "user", "the row records the mode")
    try:
        env.prepare(conn, {}, tmp, PB, 7, lambda: {}, lambda ps: {})
        check(False, "another account cannot use the environment")
    except ValueError as exc:
        check(str(exc) == "env_owner_mismatch", "env_owner_mismatch")
    conn.env[PB]["size_bytes"] = 9 * 1024 ** 3
    try:
        env.prepare(conn, {}, tmp, PB, 8, lambda: {}, lambda ps: {})
        check(False, "a full environment takes no more commands")
    except ValueError as exc:
        check(str(exc) == "env_full", "env_full")
    info = env.prepare(conn, {}, tmp, PA, 7, lambda: {}, lambda ps: {})
    check(info["mode"] == "root", "the Inhaber gets a root environment")
    # A reset asked for in the page happens before the next command, unless something else of the workspace runs.
    conn.env[PB].update(size_bytes=9 * 1024 ** 3, reset_requested_at="2026-12-02 10:00:00")

    def refused(*args, **kw):
        try:
            env.prepare(*args, **kw)
        except ValueError as exc:
            return str(exc)
        return None
    conn.running = {("proc", PB): [4]}
    check(refused(conn, {}, tmp, PB, 8, lambda: {}, lambda ps: {}, caller=("run", 9)) == "env_full" and removed == [] and PB in conn.env,
          "a reset waits while another process of the workspace runs (the full environment still refuses)")
    conn.running = {("proc", PB): [4], ("run", PB): [9]}
    check(refused(conn, {}, tmp, PB, 8, lambda: {}, lambda ps: {}, caller=("proc", 4)) == "env_full" and removed == [],
          "the caller is not counted, another running command is")
    conn.running = {("proc", PB): [4]}
    info = env.prepare(conn, {}, tmp, PB, 8, lambda: {"a.py": "1"}, lambda ps: {"a.py": "x = 1\n"}, caller=("proc", 4))
    check(removed == [PB] and info["mode"] == "user" and conn.env[PB].get("size_bytes") == 0 and not conn.env[PB].get("reset_requested_at")
          and open(os.path.join(tmp, "envs", PB, "work", "a.py")).read() == "x = 1\n",
          "with only the caller running, the reset happens first and a fresh environment gets the files")
    # A changed role: the Nutzer became Admin, the Inhaber was demoted.
    conn.running = {}
    conn.users[8] = {"permission_level": 1, "is_guest": 0}
    conn.users[7] = {"permission_level": 4, "is_guest": 0}
    check(env.prepare(conn, {}, tmp, PB, 8, lambda: {}, lambda ps: {}, caller=("run", 10))["mode"] == "root" and removed == [PB, PB],
          "a promoted account gets a fresh root environment")
    conn.running = {("run", PA): [11]}
    check(env.prepare(conn, {}, tmp, PA, 7, lambda: {}, lambda ps: {}, caller=("proc", 12))["mode"] == "root" and removed == [PB, PB],
          "a demoted account keeps the environment only while another command of it runs")
    conn.running = {}
    check(env.prepare(conn, {}, tmp, PA, 7, lambda: {}, lambda ps: {}, caller=("proc", 12))["mode"] == "user"
          and removed == [PB, PB, PA] and conn.env[PA]["mode"] == "user", "then it is reset to user mode")
    conn.env[PB]["reset_requested_at"] = "2026-12-02 11:00:00"
    conn.running = {("run", PB): [13]}
    env.prepare(conn, {}, tmp, PB, 8, lambda: {}, lambda ps: {}, caller=("run", 13))
    check(removed == [PB, PB, PA, PB], "a run is not counted against itself")
    check(("SELECT id FROM stu_console_project_runs WHERE project_id=%s AND status='running'", (PB,)) in conn.sql
          and ("SELECT id FROM stu_console_project_procs WHERE project_id=%s AND status='running'", (PB,)) in conn.sql,
          "only running commands hold a reset back (queued ones start in the fresh environment)")
finally:
    env.ensure_container, env.remove_env = real_ensure, real_remove
    shutil.rmtree(tmp, ignore_errors=True)



# tend: the worker's 30-second round over all environments.
class TendCur(Cur):
    def execute(self, sql, args=()):
        flat = " ".join(sql.split())
        self.db.sql.append((flat, args))
        self.row, self.rows = None, []
        if flat.startswith("SELECT e.project_id, e.mode, e.state, UNIX_TIMESTAMP(e.last_used_at) AS last_used, e.reset_requested_at, "
                           "u.permission_level, u.is_guest FROM stu_console_project_envs e LEFT JOIN stu_users u ON u.id = e.user_id"):
            self.rows = [dict(r) for r in self.db.envs]
        elif flat.startswith("SELECT DISTINCT project_id FROM stu_console_project_runs WHERE status IN ('queued','running')"):
            self.rows = [{"project_id": p} for p in self.db.busy_runs]
            self.db.busy_runs = self.db.busy_runs + self.db.busy_later
            self.db.busy_later = []
        elif flat.startswith("SELECT DISTINCT project_id FROM stu_console_project_procs"):
            self.rows = []
        elif flat == "SELECT UNIX_TIMESTAMP(NOW()) AS now":
            self.row = {"now": self.db.now}
        elif flat.startswith("DELETE FROM stu_console_project_envs WHERE project_id="):
            self.db.deleted.append(args[0])
        elif flat.startswith("UPDATE stu_console_project_envs SET state='paused', paused_at=NOW() WHERE project_id="):
            self.db.paused.append(args[0])


class TendConn(object):
    def __init__(self, envs, busy_runs, now):
        self.sql, self.envs, self.busy_runs, self.now, self.deleted, self.paused = [], envs, busy_runs, now, [], []
        self.busy_later = []

    def cursor(self):
        return TendCur(self)


P = dict((k, k * 32) for k in "cdefgh")
row = lambda pid, **kw: dict({"project_id": pid, "mode": "user", "state": "active", "last_used": now - 60, "reset_requested_at": None,
                              "permission_level": 4, "is_guest": 0}, **kw)
tconn = TendConn([row(P["c"], reset_requested_at="2026-12-02 10:00:00"), row(P["d"], last_used=now - 31 * 60),
                  row(P["e"], mode="root", permission_level=4), row(P["f"], mode="root", permission_level=0, last_used=now - 31 * 60,
                                                                    reset_requested_at="x"),
                  row(P["g"], state="paused", last_used=now - 8 * 86400), row(P["h"], mode="root", permission_level=None)],
                 [P["f"]], now)
gone, stopped = [], []
real_stop, real_erase = env.stop_container, env.erase_env
env.erase_env = lambda base, pid: gone.append(pid) or (True, "")
env.stop_container = lambda pid, grace=5: stopped.append(pid) or True
try:
    done = env.tend(tconn, {}, "/nonexistent", log=lambda line: None)
finally:
    env.erase_env, env.stop_container = real_erase, real_stop
check(done == [(P["c"], "reset"), (P["d"], "pause"), (P["e"], "reset"), (P["g"], "delete")], "tend: " + repr(done))
check(gone == [P["c"], P["e"], P["g"]] and tconn.deleted == gone and stopped == [P["d"]] and tconn.paused == [P["d"]],
      "tend resets, removes and pauses; a busy workspace and an unknown account wait")
# A process claimed by the process thread after tend's first look: tend leaves that environment alone.
tconn = TendConn([row(P["c"], last_used=now - 31 * 60), row(P["d"], last_used=now - 31 * 60)], [], now)
tconn.busy_later = [P["c"]]
gone, stopped = [], []
env.erase_env = lambda base, pid: gone.append(pid) or (True, "")
env.stop_container = lambda pid, grace=5: stopped.append(pid) or True
try:
    done = env.tend(tconn, {}, "/nonexistent", log=lambda line: None)
finally:
    env.erase_env, env.stop_container = real_erase, real_stop
check(done == [(P["d"], "pause")] and stopped == [P["d"]] and tconn.paused == [P["d"]],
      "tend checks again under the lock: a workspace that became busy is not paused: " + repr(done))

check(runs.blocked_note([]) == "" and runs.blocked_note(None) == ""
      and runs.blocked_note(["src/app.py", "index.html"]) == "CoreAI: Diese gespeicherten Dateien sind nicht aktuell in der Arbeitsumgebung, "
      "weil ein Link oder Ordner im Weg ist: index.html, src/app.py. Entferne ihn mit einem Befehl (z. B. rm -rf PFAD) oder setze die "
      "Umgebung zurueck.\n" and "a0.py, a1.py, a10.py, a11.py, a2.py, a3.py, a4.py, a5.py, a6.py, a7.py und 2 weitere." in runs.blocked_note(["a%d.py" % i for i in range(12)]),
      "a run names the saved files a link or folder kept out")
check('result["stderr"] = blocked_note(info.get("blocked")) + result["stderr"]' in open(os.path.join(ROOT, "tools", "ember_project_runs.py"), encoding="utf-8").read(),
      "the note goes in front of the run's stderr")
for name in ("ember_project_runs.py", "ember_project_procs.py", "ember_py_worker.py"):
    source = open(os.path.join(ROOT, "tools", name), encoding="utf-8").read()
    check("ember_project_env" in source, name + " uses the environment")
check('caller=("run", run_id))' in open(os.path.join(ROOT, "tools", "ember_project_runs.py"), encoding="utf-8").read()
      and 'caller=("proc", row["id"]))' in open(os.path.join(ROOT, "tools", "ember_project_procs.py"), encoding="utf-8").read(),
      "runs and processes name themselves, so a reset is not held back by the command asking")
worker = open(os.path.join(ROOT, "tools", "ember_py_worker.py"), encoding="utf-8").read()
check("ember_project_env.tend(conn, cfg, work_base(cfg)" in worker and "time.monotonic() - envs_tended >= 30" in worker,
      "the worker tends the environments every 30 seconds")
check(0 < worker.index("ember_project_env.pause_all(conn") < worker.index("ember_project_procs.ProcManager(")
      and worker.index("ember_project_env.pause_all(conn") < worker.index("while not _STOP:"),
      "the worker pauses the environments at its start, before processes and runs")

# 0.8.46: a workspace without saved files (a fresh chat, "apt-get update" first) runs in the environment.
real_runs = dict((k, getattr(runs, k)) for k in ("env_ready", "load_files", "run_in_env", "finish_run", "run_command"))
real_env = dict((k, getattr(env, k)) for k in ("prepare", "touch", "measure"))
seen, finished = [], []
try:
    runs.load_files = lambda c, run: {}
    runs.finish_run = lambda c, run_id, pid, result: finished.append(result)
    runs.run_command = lambda *a, **kw: seen.append("sandbox") or {"status": "done", "stdout": "", "stderr": "", "exit_code": 0,
                                                                     "duration_ms": 1, "error": None, "files_count": 0, "files_sha256": ""}
    env.prepare = lambda c, cfg, base, project_id, user_id, load_meta, load_content, caller=None: seen.append(
        ("prepare", project_id, load_meta(), load_content([]), caller)) or {"mode": "root", "paths": {}, "blocked": [], "step": "created"}
    runs.run_in_env = lambda cfg, run_id, info, command, cancelled=None: seen.append(("exec", info["project_id"], command)) or {
        "status": "done", "stdout": "Hit:1 deb.debian.org\n", "stderr": "", "exit_code": 0, "duration_ms": 5, "error": None}
    env.touch = lambda c, pid: None
    env.measure = lambda c, base, pid, mode: 0
    run = {"id": 21, "project_id": PA, "user_id": 7, "command": "apt-get update"}
    runs.env_ready = lambda c, cfg: True
    with contextlib.redirect_stdout(io.StringIO()):
        lasting = runs.process_run(None, {}, run, "/nonexistent", None)
    check(seen == [("prepare", PA, {}, {}, ("run", 21)), ("exec", PA, "apt-get update")] and lasting["status"] == "done"
          and lasting["exit_code"] == 0 and lasting["files_count"] == 0 and finished == [lasting],
          "a workspace without saved files runs its command in the environment: %r %r" % (seen, lasting))
    seen, finished = [], []
    runs.env_ready = lambda c, cfg: False
    with contextlib.redirect_stdout(io.StringIO()):
        refused_run = runs.process_run(None, {}, run, "/nonexistent", None)
    check(seen == [] and refused_run["status"] == "error" and refused_run["error"] == "no_files" and finished == [refused_run],
          "without the environment a workspace without files is still refused: %r" % refused_run)
    # The process start: the same in the process manager.
    started, ended = [], []
    real_start_env = procs.Proc.start_env
    procs.Proc.start_env = lambda self, info: started.append((self.id, info["project_id"])) or setattr(self, "staged", {})
    try:
        for lasting_on in (True, False):
            seen = []
            mgr = procs.ProcManager(None, {}, "/nonexistent", lambda name: True, 1, log=lambda text: None)
            mgr.files_meta = lambda c, row: {}
            mgr.files_content = lambda c, row, paths: {}
            mgr.use_env = lambda c, on=lasting_on: on
            mgr.finish = lambda c, proc, status, code, error: ended.append((proc.id, status, error))
            mgr.launch(Conn(), {"id": 31, "command": "service mariadb start && sleep infinity", "port": None, "project_id": PA, "user_id": 7})
            if lasting_on:
                check(started == [(31, PA)] and 31 in mgr.procs and ended == [] and seen == [("prepare", PA, {}, {}, ("proc", 31))],
                      "a process starts in the environment of a workspace without saved files: %r %r" % (started, ended))
            else:
                check(started == [(31, PA)] and 31 not in mgr.procs and ended == [(31, "error", "no_files")] and seen == [],
                      "without the environment a process in a workspace without files ends with no_files: %r" % ended)
    finally:
        procs.Proc.start_env = real_start_env
finally:
    for k, v in real_runs.items():
        setattr(runs, k, v)
    for k, v in real_env.items():
        setattr(env, k, v)


# --- Real environments (Docker and ember-py:2) -------------------------------------------------------------
def docker_ready():
    try:
        return subprocess.run(["docker", "image", "inspect", "ember-py:2"], stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL, timeout=20).returncode == 0
    except Exception:
        return False


def wait_for(cond, seconds=20):
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        if cond():
            return True
        time.sleep(0.2)
    return False


sandbox = "echte Umgebungen uebersprungen (Docker oder ember-py:2 fehlt)"
if docker_ready():
    base = tempfile.mkdtemp(prefix="coreai-env-")
    os.chmod(base, 0o755)
    cfg = {"STU_EMBER_PY_IMAGE": "ember-py:2", "STU_EMBER_PROJECT_RUN_TIMEOUT": "60"}
    ids = {"user": "c" * 32, "root": "d" * 32, "empty": "f" * 32}
    own_names = {env.container_name(p) for p in list(ids.values()) + ["e" * 32]} | {"coreai-selftest-ember-env-" + "e" * 32}

    def foreign_envs():
        # 0.8.48: the server's own work environments, which this test must never remove. Only their names: the real
        # worker may pause one or Mara may start one while the preflight runs.
        out = subprocess.run(["docker", "ps", "-a", "--filter", "name=ember-env-", "--format", "{{.Names}}"],
                             stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=30).stdout.decode().split()
        return {name for name in out if name not in own_names}

    foreign_before = foreign_envs()
    try:
        for mode, pid in sorted((m, p) for m, p in ids.items() if m != "empty"):
            p = env.env_paths(base, pid)
            env.ensure_dirs(p)
            env.sync_files(p, {"app.py": "1", "index.html": "2"},
                           lambda ps: {"app.py": "print('app')\n", "index.html": "<h1>Seite</h1>\n"})
            check(env.ensure_container(cfg, pid, p, mode) == "created", mode + ": the container starts")
            info = {"project_id": pid, "mode": mode, "paths": p}
            first = runs.run_in_env(cfg, 1, info, "id -u; python -m venv .venv && echo da > $HOME/notiz.txt && mkdir -p build && echo gebaut > build/out.txt")
            check(first["status"] == "done" and first["exit_code"] == 0 and first["stdout"].splitlines()[0] == ("0" if mode == "root" else "65534"),
                  mode + ": the first command runs as %s: %r" % ("root" if mode == "root" else "nobody", first))
            second = runs.run_in_env(cfg, 2, info, "cat $HOME/notiz.txt build/out.txt; .venv/bin/python -c 'print(\"venv\")'; which python")
            check(second["exit_code"] == 0 and second["stdout"].split() == ["da", "gebaut", "venv", "/work/.venv/bin/python"],
                  mode + ": home, build output and venv stay for the next command: %r" % second)
            system = runs.run_in_env(cfg, 3, info, "touch /usr/local/bin/coreai-marker && echo beschreibbar || echo schreibgeschuetzt")
            check(system["stdout"].strip().endswith("beschreibbar" if mode == "root" else "schreibgeschuetzt"),
                  mode + ": the system is %s: %r" % ("writable" if mode == "root" else "read-only", system))
            check(env.stop_container(pid) and env.container_state(pid) == "stopped", mode + ": pause stops the container")
            check(env.ensure_container(cfg, pid, p, mode) == "started", mode + ": the next command starts it again")
            after = runs.run_in_env(cfg, 4, info, "cat $HOME/notiz.txt; .venv/bin/python -c 'print(1)'; ls /usr/local/bin/coreai-marker 2>/dev/null || echo ohne")
            check(after["exit_code"] == 0 and after["stdout"].split()[:2] == ["da", "1"]
                  and after["stdout"].split()[2] == ("/usr/local/bin/coreai-marker" if mode == "root" else "ohne"),
                  mode + ": everything survives the pause (root: also the system change): %r" % after)
            if mode == "root":
                svc = runs.run_in_env(cfg, 5, info, "useradd -r coreaisvc && id -u coreaisvc >/dev/null && echo dienstnutzer")
                check(svc["stdout"].strip() == "dienstnutzer", "root: a service user can be added (apt and services need it): %r" % svc)
                # apt without network: a locally built package with a post-install step and a service script.
                pkg = ("set -e; mkdir -p /tmp/pkg/DEBIAN /tmp/pkg/usr/local/bin /tmp/pkg/etc/init.d; "
                       "printf 'Package: coreai-probe\\nVersion: 1.0\\nArchitecture: all\\nMaintainer: CoreAI <probe@localhost>\\nDescription: probe\\n' > /tmp/pkg/DEBIAN/control; "
                       "printf '#!/bin/sh\\nuseradd -r coreaiprobe || true\\n' > /tmp/pkg/DEBIAN/postinst; chmod 755 /tmp/pkg/DEBIAN/postinst; "
                       "printf '#!/bin/sh\\necho probe-ok\\n' > /tmp/pkg/usr/local/bin/coreai-probe; chmod 755 /tmp/pkg/usr/local/bin/coreai-probe; "
                       "printf '#!/bin/sh\\ncase \"$1\" in start) setsid su -s /bin/sh coreaiprobe -c \"python3 -m http.server 8111\" </dev/null >/dev/null 2>&1 & echo started;; esac\\n' > /tmp/pkg/etc/init.d/coreai-probe; "
                       "chmod 755 /tmp/pkg/etc/init.d/coreai-probe; dpkg-deb --build /tmp/pkg /tmp/coreai-probe.deb >/dev/null; "
                       "apt-get install -y /tmp/coreai-probe.deb >/dev/null 2>&1; coreai-probe; service coreai-probe start")
                apt = runs.run_in_env(cfg, 14, info, pkg)
                check(apt["exit_code"] == 0 and apt["stdout"].split() == ["probe-ok", "started"], "root: apt-get installs a package with its post-install step: %r" % apt)
                svc = runs.run_in_env(cfg, 15, info, "python3 -c \"import time,urllib.request\nfor i in range(50):\n  try:\n    print(urllib.request.urlopen('http://127.0.0.1:8111/').status); break\n  except OSError: time.sleep(0.2)\n\"; "
                                      "python3 -c \"import os;print(sorted({os.stat('/proc/'+d).st_uid for d in os.listdir('/proc') if d.isdigit() and open('/proc/'+d+'/cmdline','rb').read().startswith(b'python3\\x00-m\\x00http.server\\x008111')}))\"; "
                                      "id -u coreaiprobe")
                lines = svc["stdout"].split("\n")
                check(svc["exit_code"] == 0 and lines[0] == "200" and lines[1] == "[" + lines[2] + "]" and lines[2] != "0",
                      "root: the service started with service runs under its own user and answers over localhost: %r" % svc)
            # A development server as a process; a command reaches it over localhost.
            server = procs.Proc(9200 + len(mode), "python -m http.server 8000", 8000)
            server.start_env(info)
            check(wait_for(lambda: server.fetch("GET", "/index.html").get("status") == 200), mode + ": the server answers the preview")
            reach = runs.run_in_env(cfg, 6, info, "python -c \"import urllib.request;print(urllib.request.urlopen('http://127.0.0.1:8000/index.html').read().decode().strip())\"")
            check(reach["exit_code"] == 0 and reach["stdout"].strip() == "<h1>Seite</h1>", mode + ": a command reaches the server over localhost: %r" % reach)
            changed = server.sync({"app.py": "1", "index.html": "3"}, lambda ps: {"index.html": "<h1>Neu</h1>\n"})
            check(changed and server.fetch("GET", "/index.html").get("body") == b"<h1>Neu</h1>\n", mode + ": a saved change reaches the running server")
            rc, confirmed = server.stop(None, grace=2)
            check(confirmed and rc == 143, mode + ": Beenden ends the server with its real exit code: %r" % rc)
            check(env.container_state(pid) == "running", mode + ": the environment keeps running after the process")
            slow = runs.run_in_env(dict(cfg, STU_EMBER_PROJECT_RUN_TIMEOUT="2"), 7, info, "sleep 30 & sleep 30")
            check(slow["status"] == "error" and slow["error"] == "timeout" and slow["duration_ms"] < 15000, mode + ": the time limit ends a run: %r" % slow)
            t0 = time.monotonic()
            stopped = runs.run_in_env(cfg, 8, info, "sleep 30", cancelled=lambda: time.monotonic() - t0 > 1.5)
            check(stopped["status"] == "cancelled" and stopped["duration_ms"] < 15000, mode + ": cancel ends a run: %r" % stopped)
            left = runs.run_in_env(cfg, 9, info, "python3 -c \"import os;print(sum(1 for d in os.listdir('/proc') if d.isdigit() and open('/proc/'+d+'/cmdline','rb').read().startswith(b'sleep\\x0030')))\"")
            check(left["stdout"].strip() == "0", mode + ": no process of an ended run is left: %r" % left)
            mask = runs.run_in_env(cfg, 13, info, "umask; mkdir -p maskprobe && touch maskprobe/f && stat -c %a maskprobe maskprobe/f")
            check(mask["stdout"].split() == ["0022", "755", "644"], mode + ": commands create nothing world-writable (umask 022): %r" % mask)
            exit3 = runs.run_in_env(cfg, 10, info, "echo kaputt >&2; exit 3")
            check(exit3["status"] == "done" and exit3["exit_code"] == 3 and exit3["stderr"].strip() == "kaputt", mode + ": exit code and stderr")
            # A crashed worker leaves a command running (docker exec does not end it); the next worker pauses it away.
            subprocess.run(env.exec_command(pid, mode, "sleep 30", "r99")[:2] + ["-d"] + env.exec_command(pid, mode, "sleep 30", "r99")[2:],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=30)
            orphan = runs.run_in_env(cfg, 11, info, "python3 -c \"import os;print(sum(1 for d in os.listdir('/proc') if d.isdigit() and open('/proc/'+d+'/cmdline','rb').read().startswith(b'sleep\\x0030')))\"")
            check(orphan["stdout"].strip() == "1", mode + ": the left-over command runs: %r" % orphan)
            pconn = TendConn([], [], now)
            # 0.8.48: the preflight runs this on the operator's server. The worker-start pause sees only this
            # test's containers; before, it also stopped the person's real environments (and failed on them).
            was_running = pid in env.running_envs()
            real_running = env.running_envs
            env.running_envs = lambda: [p for p in real_running() if p in ids.values()]
            try:
                paused_now = env.pause_all(pconn, log=lambda line: None)
            finally:
                env.running_envs = real_running
            check(was_running and paused_now == [pid] and env.container_state(pid) == "stopped"
                  and pconn.paused == [pid], mode + ": a worker start pauses the running environment: %r" % paused_now)
            check(env.ensure_container(cfg, pid, p, mode) == "started", mode + ": and the next command starts it again")
            orphan = runs.run_in_env(cfg, 12, info, "python3 -c \"import os;print(sum(1 for d in os.listdir('/proc') if d.isdigit() and open('/proc/'+d+'/cmdline','rb').read().startswith(b'sleep\\x0030')))\"; cat $HOME/notiz.txt")
            check(orphan["stdout"].split() == ["0", "da"], mode + ": without the left-over command, with everything installed: %r" % orphan)
            check(env.remove_env(base, pid) and env.container_state(pid) == "missing" and not os.path.exists(p["root"]),
                  mode + ": a reset removes container and folders")
        # 0.8.46: a fresh chat without saved files: the environment starts empty, a command and a server run in it.
        pid = ids["empty"]
        info = env.prepare(Conn(), cfg, base, pid, 7, lambda: {}, lambda ps: {}, caller=("run", 1))
        check(info["mode"] == "root" and info["written"] == [] and os.listdir(info["paths"]["work"]) == [],
              "an environment without saved files starts empty: %r" % os.listdir(info["paths"]["work"]))
        info["project_id"] = pid
        empty = runs.run_in_env(cfg, 16, info, "id -u; ls -A /work | wc -l; mkdir -p db && echo angelegt > db/x && cat db/x")
        check(empty["exit_code"] == 0 and empty["stdout"].split() == ["0", "0", "angelegt"], "a command runs in the empty environment: %r" % empty)
        server = procs.Proc(9300, "python3 -m http.server 8000", 8000)
        server.start_env(info)
        check(wait_for(lambda: server.fetch("GET", "/db/x").get("body") == b"angelegt\n"), "a server runs in it and serves what a command made")
        rc, confirmed = server.stop(None, grace=2)
        check(confirmed and rc == 143, "and ends with its real exit code: %r" % rc)
        check(env.remove_env(base, pid), "the empty environment is removed")
        # Uninstall removes CoreAI's environments (they are not part of the Compose project) and nothing else.
        import re
        source = open(os.path.join(ROOT, "scripts", "uninstall.sh"), encoding="utf-8").read()
        func = re.search(r"^remove_work_environments\(\) \{.*?^\}", source, re.S | re.M).group(0)
        keep = "coreai-selftest-ember-env-" + "e" * 32
        test_ids = []
        for name in (env.container_name("e" * 32), keep):
            subprocess.run(["docker", "run", "-d", "--name", name, "--network", "none", "ember-py:2", "sleep", "60"],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60)
            test_ids.append(subprocess.run(["docker", "inspect", "-f", "{{.Id}}", name], stdout=subprocess.PIPE,
                                           stderr=subprocess.DEVNULL, timeout=30).stdout.decode().strip()[:12])
        check(all(len(i) == 12 for i in test_ids), "the uninstall test containers start: %r" % test_ids)
        # 0.8.48: the real filter of uninstall.sh runs against the real Docker, but only this test's two containers
        # can be listed or removed: on the operator's server it would otherwise remove every real environment.
        allowed = " ".join(test_ids)
        shim = ("docker() {\n"
                "  case \"$1\" in\n"
                "    ps) command docker \"$@\" | grep -Fx -e " + " -e ".join(test_ids) + " || true ;;\n"
                "    rm) shift; [ \"$1\" = -f ] && shift\n"
                "        for id in \"$@\"; do case \" " + allowed + " \" in *\" $id \"*) command docker rm -f \"$id\" ;;\n"
                "          *) echo \"refused: $id\" >&2; return 1 ;; esac; done ;;\n"
                "    *) echo \"refused: docker $1\" >&2; return 1 ;;\n"
                "  esac\n"
                "}\n")
        gone = subprocess.run(["bash", "-c", "die() { echo \"$1\" >&2; exit 1; }\n" + shim + func + "\nremove_work_environments"],
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=120)
        names = subprocess.run(["docker", "ps", "-a", "--format", "{{.Names}}"], stdout=subprocess.PIPE, timeout=30).stdout.decode().split()
        subprocess.run(["docker", "rm", "-f", keep], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        check(gone.returncode == 0 and env.container_name("e" * 32) not in names and keep in names,
              "uninstall removes only CoreAI's work environment containers: %r %r" % (gone.stderr, names))
        check(source.index("stop_units\nlog 'Removing only CoreAI work environment containers.'\nremove_work_environments\n") > source.index("stop_containers\n"),
              "uninstall removes them after the worker has stopped")
        check(foreign_before <= foreign_envs(), "the server's own work environments are all still there: %r -> %r"
              % (sorted(foreign_before), sorted(foreign_envs())))
    finally:
        for pid in list(ids.values()) + ["e" * 32]:
            subprocess.run(["docker", "rm", "-f", env.container_name(pid)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        shutil.rmtree(base, ignore_errors=True)
    sandbox = ("echte Umgebungen in ember-py:2 (venv, Home und Build bleiben, Pause, System schreibgeschuetzt bzw. als root beschreibbar, "
               "Dienstnutzer, apt-Paket mit Dienst ohne Netz, umask 022, Server ueber localhost, Abgleich, Beenden, Zeitlimit, Abbruch, "
               "Prozessgruppe, Exitcode, Pause beim Worker-Start, Zuruecksetzen, leerer Arbeitsbereich, Deinstallation, "
               "fremde Umgebungen unberuehrt)")

print("CoreAI Arbeitsumgebung (Worker): Namen, Einstellungen, Modus, Docker-Zeilen, Lebenszyklus, Abgleich, Datenbankseite, "
      "Befehl und Prozess ohne gespeicherte Dateien OK; " + sandbox)
