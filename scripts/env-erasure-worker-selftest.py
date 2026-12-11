# -*- coding: utf-8 -*-
"""
CoreAI 0.8.98 (issue #457): the worker side of the erasure of a deleted workspace's environment.
    python3 scripts/env-erasure-worker-selftest.py

Offline, with a SQLite stand-in for the database and a stand-in for the docker command line:
- the folder removal never follows a link (inside the folder, in place of the folder, or in place of the
  envs folder) and reports what it could not remove;
- the folder goes only after every container of the environment (by name and by label) is gone and
  checked; without docker, with docker not answering or with a container left, nothing is removed and
  the reason is kept;
- erasure requests: a request whose workspace still exists is dropped without touching anything, a done
  one goes, a failed one stays with its attempt count, reason and a growing pause, survives a worker
  restart and is carried out on a later attempt; an invalid id is dropped; the batch limit holds;
- a command of a deleted workspace gets no new folder or container; a reset that cannot remove the old
  environment refuses instead of reusing it; the idle round keeps the row of an environment it could not
  remove and pauses before the next attempt;
- leftover environments of workspaces deleted before 0.8.98 are only listed, queued after review, and
  the command line refuses to queue against an empty database;
- logs name a short id and the reason, never file names or contents.
With Docker and ember-py:2 (as in both preflights): a real container by name and one by label only are
removed, then the folder; a foreign container is untouched.
"""
import contextlib
import io
import os
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))
import ember_project_env as env  # noqa: E402


def check(ok, why):
    if not ok:
        print("Env erasure (worker) FAIL: " + why, file=sys.stderr)
        sys.exit(1)


SECRET = "GEHEIM-Inhalt-457"
PA, PB, PC, PD, PE, PF = ("a" * 32, "b" * 32, "c" * 32, "d" * 32, "e" * 32, "f" * 32)


def make_env(base, pid, secret=SECRET):
    p = env.env_paths(base, pid)
    os.makedirs(os.path.join(p["work"], "deep", "deeper"), exist_ok=True)
    os.makedirs(p["home"], exist_ok=True)
    with open(os.path.join(p["work"], "deep", "deeper", secret + ".txt"), "w") as fh:
        fh.write(secret)
    with open(os.path.join(p["home"], ".bash_history"), "w") as fh:
        fh.write("echo " + secret + "\n")
    with open(p["manifest"], "w") as fh:
        fh.write("{}")
    return p


# --- Pure: the pause between attempts -----------------------------------------------------------------
check([env.erase_backoff(n) for n in range(8)] == [60, 120, 240, 480, 960, 1920, 3600, 3600],
      "1, 2, 4 ... minutes, at most one hour: %r" % [env.erase_backoff(n) for n in range(8)])
check(env.erase_backoff(None) == 60 and env.erase_backoff("x") == 60 and env.erase_backoff(-3) == 60 and env.erase_backoff(10 ** 6) == 3600,
      "odd attempt counts give a sane pause")
check(env.ERASE_TABLE == "stu_console_env_erasures" and env.ERASE_REASONS == ("project", "chat", "account", "orphan"), "table and reasons")


# --- The folder: link-safe removal ---------------------------------------------------------------------
tmp = tempfile.mkdtemp(prefix="coreai-erase-")
try:
    base = os.path.join(tmp, "base")
    outside = os.path.join(tmp, "outside")
    os.makedirs(outside)
    with open(os.path.join(outside, "keep.txt"), "w") as fh:
        fh.write("keep")
    pa = make_env(base, PA)
    sibling = make_env(base, PB)
    os.symlink(outside, os.path.join(pa["work"], "link-dir"))
    os.symlink(os.path.join(outside, "keep.txt"), os.path.join(pa["home"], "link-file"))
    os.symlink("/nonexistent/" + SECRET, os.path.join(pa["work"], "dangling"))
    check(env.remove_tree(base, PA) == (True, ""), "a nested folder with links inside is removed")
    check(not os.path.lexists(pa["root"]) and os.path.isfile(os.path.join(outside, "keep.txt")) and os.listdir(outside) == ["keep.txt"],
          "links inside are removed, never followed: the targets stay")
    check(os.path.isfile(os.path.join(sibling["work"], "deep", "deeper", SECRET + ".txt")), "another workspace's folder stays")
    check(env.remove_tree(base, PA) == (True, ""), "an environment without a folder counts as removed")
    check(env.remove_tree(base, "../" + PB) == (False, "bad_project") and env.remove_tree(base, "") == (False, "bad_project")
          and os.path.isdir(sibling["root"]), "no path from a bad id")

    os.symlink(outside, os.path.join(base, "envs", PC))
    check(env.remove_tree(base, PC) == (True, "") and not os.path.lexists(os.path.join(base, "envs", PC))
          and os.path.isfile(os.path.join(outside, "keep.txt")), "a link in place of the folder is removed as a link, its target stays")
    with open(os.path.join(base, "envs", PD), "w") as fh:
        fh.write(SECRET)
    check(env.remove_tree(base, PD) == (True, "") and not os.path.lexists(os.path.join(base, "envs", PD)), "a file in place of the folder is removed")

    base2 = os.path.join(tmp, "base2")
    os.makedirs(base2)
    real_envs = os.path.join(tmp, "real-envs")
    make_env(os.path.join(tmp, "real"), PE)
    os.rename(os.path.join(tmp, "real", "envs"), real_envs)
    os.symlink(real_envs, os.path.join(base2, "envs"))
    check(env.remove_tree(base2, PE) == (False, "unsafe_path") and os.path.isdir(os.path.join(real_envs, PE, "work", "deep")),
          "an envs folder that is a link is refused: nothing behind it is removed")

    pf = make_env(base, PF)
    real_rmtree = env._rmtree
    env._rmtree = lambda path: [path]
    try:
        check(env.remove_tree(base, PF) == (False, "files_left") and os.path.isdir(pf["root"]), "a folder that is still there is reported, not hidden")
    finally:
        env._rmtree = real_rmtree
    check(env._rmtree(os.path.join(tmp, "does-not-exist")) != [], "_rmtree reports what it could not remove")
finally:
    shutil.rmtree(tmp, ignore_errors=True)


# --- A stand-in for the docker command line ------------------------------------------------------------
class FakeDocker(object):
    """Containers as id => (name, label value). mode: ok, down (exit 1) or missing (no docker binary)."""

    def __init__(self):
        self.containers, self.stuck, self.mode, self.calls, self.on_rm = {}, set(), "ok", [], None

    def add(self, cid, name, label=None):
        self.containers[cid] = (name, label)

    def ids_of(self, pid):
        return sorted(c for c, (n, l) in self.containers.items() if n == env.container_name(pid) or l == pid)

    def __call__(self, args, timeout=60):
        self.calls.append(list(args))
        if self.mode == "missing":
            raise FileNotFoundError("docker")
        if self.mode == "down":
            return subprocess.CompletedProcess(args, 1, b"", b"Cannot connect to the Docker daemon")
        if args[:3] == ["docker", "ps", "-a"] and "-q" in args:
            flt = args[args.index("--filter") + 1]
            if flt.startswith("name="):
                rx = re.compile(flt[5:])
                out = [c for c, (n, _l) in self.containers.items() if rx.search("/" + n)]
            else:
                want = flt[len("label=coreai.env="):]
                out = [c for c, (_n, l) in self.containers.items() if l == want]
            return subprocess.CompletedProcess(args, 0, ("\n".join(out) + "\n").encode(), b"")
        if args[:3] == ["docker", "ps", "-a"] and "--format" in args:
            fmt = args[args.index("--format") + 1]
            flt = args[args.index("--filter") + 1]
            if fmt == "{{.Names}}":
                out = [n for n, _l in self.containers.values() if flt[5:] in n]
            else:
                out = [l for _n, l in self.containers.values() if l]
            return subprocess.CompletedProcess(args, 0, ("\n".join(out) + "\n").encode(), b"")
        if args[:3] == ["docker", "rm", "-f"]:
            cid = args[3]
            if self.on_rm:
                self.on_rm(cid)
            if cid in self.stuck or cid not in self.containers:
                return subprocess.CompletedProcess(args, 1, b"", b"removal failed")
            del self.containers[cid]
            return subprocess.CompletedProcess(args, 0, b"", b"")
        return subprocess.CompletedProcess(args, 1, b"", b"refused in this test: " + " ".join(args).encode())


real_docker = env._docker
fake = FakeDocker()
env._docker = fake

tmp = tempfile.mkdtemp(prefix="coreai-erase-")
try:
    base = os.path.join(tmp, "base")
    # --- erase_env: containers first, checked, then the folder --------------------------------------------
    pa, pb = make_env(base, PA), make_env(base, PB)
    fake.add("c1", env.container_name(PA), PA)
    fake.add("c2", "renamed-by-hand", PA)
    fake.add("c3", env.container_name(PB), PB)
    fake.add("c4", "someone-elses", None)
    fake.add("c5", env.container_name(PA) + "-copy", None)
    check(env.env_containers(PA) == ["c1", "c2"], "the environment's containers by name and by label, not look-alikes: %r" % env.env_containers(PA))
    order = []
    real_remove_tree = env.remove_tree

    def watched_remove_tree(b, pid):
        order.append(("folder", list(fake.ids_of(pid))))
        return real_remove_tree(b, pid)
    env.remove_tree = watched_remove_tree
    try:
        for mode, why in (("missing", "docker_missing"), ("down", "docker_unavailable")):
            fake.mode = mode
            check(env.erase_env(base, PA) == (False, why) and os.path.isdir(pa["root"]) and order == [],
                  "%s: nothing is removed, the reason is kept" % why)
        fake.mode = "ok"
        fake.stuck = {"c2"}
        check(env.erase_env(base, PA) == (False, "container_left") and os.path.isdir(pa["root"]) and order == []
              and "c1" not in fake.containers and "c2" in fake.containers,
              "a container that does not go keeps the folder (it may still write there)")
        fake.stuck = set()
        check(env.erase_env(base, PA) == (True, "") and not os.path.lexists(pa["root"]) and order == [("folder", [])],
              "then the folder goes, only after no container of the environment is left")
        check(set(fake.containers) == {"c3", "c4", "c5"} and os.path.isdir(pb["root"]),
              "other environments and foreign containers are untouched")
        check(env.erase_env(base, "x/../" + PB) == (False, "bad_project") and os.path.isdir(pb["root"]), "a bad id removes nothing")
        check(all(c[:2] == ["docker", "ps"] or c[:3] == ["docker", "rm", "-f"] for c in fake.calls),
              "only docker ps and docker rm -f are used")
        check(not any(c[:3] == ["docker", "rm", "-f"] and c[3] in ("c3", "c4", "c5") for c in fake.calls), "never another container's rm")
        check(env.remove_env(base, PB) is True and "c3" not in fake.containers and not os.path.lexists(pb["root"]),
              "remove_env (reset and idle deletion) uses the same checked erasure")
    finally:
        env.remove_tree = real_remove_tree

    # --- The database side: SQLite stand-in for MariaDB ---------------------------------------------------
    class Clock(object):
        now = 1_800_000_000

    def ts(sec):
        return time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(sec))

    class Cur(object):
        def __init__(self, db):
            self.db, self.cur, self.rowcount = db, db.cursor(), 0

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def execute(self, sql, args=()):
            q = " ".join(sql.split())
            q = q.replace("ON DUPLICATE KEY UPDATE project_id=project_id", "ON CONFLICT(project_id) DO NOTHING")
            q = re.sub(r"DATE_ADD\(NOW\(\), INTERVAL %s SECOND\)", "datetime(NOW(), '+' || %s || ' seconds')", q)
            q = q.replace("%s", "?")
            self.cur.execute(q, tuple(args))
            self.rowcount = self.cur.rowcount

        def fetchone(self):
            row = self.cur.fetchone()
            return dict(row) if row is not None else None

        def fetchall(self):
            return [dict(r) for r in self.cur.fetchall()]

    class Conn(object):
        def __init__(self, path):
            self.db = sqlite3.connect(path, isolation_level=None, check_same_thread=False)
            self.db.row_factory = sqlite3.Row
            self.db.create_function("NOW", 0, lambda: ts(Clock.now))
            self.db.create_function("UNIX_TIMESTAMP", 0, lambda: Clock.now)
            self.db.create_function("UNIX_TIMESTAMP", 1, lambda v: None if v is None else
                                    int(time.mktime(time.strptime(v, "%Y-%m-%d %H:%M:%S"))) - time.timezone)

        def cursor(self):
            return Cur(self.db)

    dbfile = os.path.join(tmp, "db.sqlite")
    conn = Conn(dbfile)
    db = conn.db
    check(env.erasure_ready(conn) is False, "without migration 067 erasure is reported as unavailable")
    db.executescript("""
        CREATE TABLE stu_console_projects (id TEXT PRIMARY KEY);
        CREATE TABLE stu_users (id INTEGER PRIMARY KEY, permission_level INTEGER, is_guest INTEGER);
        CREATE TABLE stu_console_project_runs (id INTEGER PRIMARY KEY, project_id TEXT, status TEXT);
        CREATE TABLE stu_console_project_procs (id INTEGER PRIMARY KEY, project_id TEXT, status TEXT);
        CREATE TABLE stu_console_project_envs (project_id TEXT PRIMARY KEY, user_id INTEGER, mode TEXT, state TEXT,
            created_at TEXT, last_used_at TEXT, paused_at TEXT, reset_requested_at TEXT, size_bytes INTEGER DEFAULT 0);
        CREATE TABLE stu_console_env_erasures (project_id TEXT PRIMARY KEY,
            reason TEXT NOT NULL DEFAULT 'project' CHECK (reason IN ('project','chat','account','orphan')),
            requested_at TEXT DEFAULT CURRENT_TIMESTAMP, attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_error TEXT);
    """)
    check(env.erasure_ready(conn) is True, "with migration 067 erasure is available")
    migration = open(os.path.join(ROOT, "database", "migrations", "067_env_erasures.sql"), encoding="utf-8").read()
    for col in ("project_id CHAR(32) NOT NULL", "reason ENUM('project','chat','account','orphan') NOT NULL",
                "attempts INT UNSIGNED NOT NULL DEFAULT 0", "next_attempt_at DATETIME NOT NULL", "last_error VARCHAR(32) NULL",
                "PRIMARY KEY (project_id)", "KEY idx_env_erasures_due (next_attempt_at)", "ENGINE=InnoDB",
                "INSERT INTO stu_schema_migrations (version) VALUES ('067_env_erasures')"):
        check(col in migration, "migration 067 has " + col)
    sql_only = "\n".join(l for l in migration.splitlines() if not l.lstrip().startswith("--")).upper()
    check("FOREIGN KEY" not in sql_only and "REFERENCES" not in sql_only and "CONSTRAINT" not in sql_only,
          "the request has no foreign key: it must outlive the deleted workspace")

    def request(pid, reason="project", due=None, attempts=0):
        db.execute("INSERT INTO stu_console_env_erasures (project_id, reason, requested_at, attempts, next_attempt_at) VALUES (?,?,?,?,?)",
                   (pid, reason, ts(Clock.now), attempts, ts(Clock.now if due is None else due)))

    def requests():
        return {r["project_id"]: dict(r) for r in db.execute("SELECT * FROM stu_console_env_erasures")}

    logs = []
    log = logs.append
    fake.containers, fake.calls, fake.stuck = {}, [], set()
    for pid in (PA, PB, PC, PD):
        make_env(base, pid)
        fake.add("x" + pid[:3], env.container_name(pid), pid)
    db.execute("INSERT INTO stu_console_projects (id) VALUES (?)", (PB,))  # PB's deletion was rolled back
    request(PA, "project")
    request(PB, "chat")
    request(PC, "account")
    request(PD, "project", due=Clock.now + 600)  # not due yet
    db.execute("INSERT INTO stu_console_env_erasures (project_id, reason, requested_at, next_attempt_at) VALUES (?,?,?,?)",
               ("../" + SECRET, "project", ts(Clock.now), ts(Clock.now)))
    fake.stuck = {"x" + PC[:3]}
    out = env.process_erasures(conn, base, log=log)
    check(sorted(out) == sorted([(PA, "erased"), (PB, "kept"), (PC, "failed:container_left"), ("../" + SECRET, "invalid")]),
          "erased, kept, failed and invalid: %r" % out)
    left = requests()
    check(set(left) == {PC, PD}, "done, kept and invalid requests go; the failed and the not yet due one stay: %r" % sorted(left))
    check(not os.path.lexists(env.env_paths(base, PA)["root"]) and fake.ids_of(PA) == [], "PA: container and folder gone")
    check(os.path.isdir(env.env_paths(base, PB)["root"]) and fake.ids_of(PB) != [],
          "PB still exists (its deletion was rolled back): nothing of it is touched")
    check(not any(c[:3] == ["docker", "rm", "-f"] and c[3] == "x" + PB[:3] for c in fake.calls), "PB: no docker rm")
    check(os.path.isdir(env.env_paths(base, PC)["root"]) and left[PC]["attempts"] == 1 and left[PC]["last_error"] == "container_left"
          and left[PC]["next_attempt_at"] == ts(Clock.now + 60) and left[PC]["reason"] == "account",
          "PC: folder kept, attempt counted, reason kept, next attempt in a minute: %r" % left[PC])
    check(os.path.isdir(env.env_paths(base, PD)["root"]) and left[PD]["attempts"] == 0, "PD: not due, untouched")

    Clock.now += 30
    check(env.process_erasures(conn, base, log=log) == [], "nothing is due 30 seconds later")
    Clock.now += 31
    out = env.process_erasures(conn, base, log=log)
    left = requests()
    check(out == [(PC, "failed:container_left")] and left[PC]["attempts"] == 2 and left[PC]["next_attempt_at"] == ts(Clock.now + 120),
          "the second failure waits two minutes: %r" % left[PC])

    # A worker restart: new connection, no memory of the earlier attempts, the request is still there.
    env._REMOVE_RETRY.clear()
    conn = Conn(dbfile)
    db = conn.db
    fake.stuck = set()
    Clock.now += 121
    out = env.process_erasures(conn, base, log=log)
    check(out == [(PC, "erased")] and PC not in requests() and not os.path.lexists(env.env_paths(base, PC)["root"]) and fake.ids_of(PC) == [],
          "after a restart the kept request is carried out: %r" % out)
    Clock.now += 600
    check(env.process_erasures(conn, base, log=log) == [(PD, "erased")] and requests() == {}, "PD when it is due")

    for i in range(12):
        request("%032x" % (i + 1))
    check(len(env.process_erasures(conn, base, log=log, limit=10)) == 10 and len(requests()) == 2, "at most ten per round")
    check(len(env.process_erasures(conn, base, log=log)) == 2 and requests() == {}, "the rest in the next round")

    for line in logs:
        check(SECRET not in line and ".txt" not in line and "bash_history" not in line, "logs hold no names or contents: %r" % line)
        check(re.match(r"^\[env ([0-9a-f]{8}|\?)\] ", line) is not None, "logs name only a short id: %r" % line)
    check(any("erasure failed: container_left, next attempt in 60 s" in l for l in logs)
          and any("erased (container and folder gone)" in l for l in logs)
          and any("erasure dropped: the workspace still exists" in l for l in logs), "the log says what happened")

    # A deletion that failed in the database (the request was never committed) leaves nothing to process:
    # proven on the PHP side; here a request without a container or folder is simply done.
    request(PE)
    check(env.process_erasures(conn, base, log=log) == [(PE, "erased")], "a request with nothing left is done")

    # --- prepare: a deleted workspace gets nothing new --------------------------------------------------
    db.execute("INSERT INTO stu_users (id, permission_level, is_guest) VALUES (8, 4, 0)")
    fake.calls = []
    try:
        env.prepare(conn, {}, base, PF, 8, lambda: {"a.py": "1"}, lambda ps: {"a.py": SECRET})
        check(False, "a command of a deleted workspace must be refused")
    except Exception as exc:  # noqa: BLE001 - any other refusal means the check did not run first
        check(isinstance(exc, ValueError) and str(exc) == "project_gone", "project_gone: %r" % exc)
    check(not os.path.lexists(env.env_paths(base, PF)["root"]) and fake.calls == [],
          "no folder and no docker call for a deleted workspace")
    check(db.execute("SELECT COUNT(*) FROM stu_console_project_envs").fetchone()[0] == 0, "and no environment row")

    db.execute("INSERT INTO stu_console_projects (id) VALUES (?)", (PF,))
    make_env(base, PF)
    fake.add("yf", env.container_name(PF), PF)
    fake.stuck = {"yf"}
    db.execute("INSERT INTO stu_console_project_envs (project_id, user_id, mode, state, reset_requested_at, last_used_at) "
               "VALUES (?, 8, 'user', 'active', ?, ?)", (PF, ts(Clock.now), ts(Clock.now)))
    try:
        env.prepare(conn, {}, base, PF, 8, lambda: {}, lambda ps: {})
        check(False, "a reset that cannot remove the old environment must refuse")
    except Exception as exc:  # noqa: BLE001
        check(isinstance(exc, RuntimeError) and str(exc) == "env_reset_failed", "env_reset_failed: %r" % exc)
    check(db.execute("SELECT COUNT(*) FROM stu_console_project_envs WHERE reset_requested_at IS NOT NULL").fetchone()[0] == 1
          and os.path.isdir(env.env_paths(base, PF)["root"]), "the row and its reset request stay for the next attempt")

    # --- tend: the idle round keeps what it could not remove -------------------------------------------
    logs[:] = []
    env._REMOVE_RETRY.clear()
    out = env.tend(conn, {}, base, log=log)
    check(out == [(PF, "reset_failed")] and db.execute("SELECT COUNT(*) FROM stu_console_project_envs").fetchone()[0] == 1,
          "a failed reset keeps the row: %r" % out)
    check(logs == ["[env %s] reset failed: container_left, next attempt in 5 minutes" % PF[:8]], "and says why: %r" % logs)
    fake.calls = []
    check(env.tend(conn, {}, base, log=log) == [] and fake.calls == [], "the next round pauses instead of trying again at once")
    env._REMOVE_RETRY[PF] = time.monotonic() - 1
    fake.stuck = set()
    check(env.tend(conn, {}, base, log=log) == [(PF, "reset")] and PF not in env._REMOVE_RETRY
          and db.execute("SELECT COUNT(*) FROM stu_console_project_envs").fetchone()[0] == 0
          and not os.path.lexists(env.env_paths(base, PF)["root"]) and fake.ids_of(PF) == [],
          "after the pause it is removed and the row goes")

    # --- Leftovers from before 0.8.98: list, review, queue -----------------------------------------------
    db.execute("DELETE FROM stu_console_projects")
    db.execute("INSERT INTO stu_console_projects (id) VALUES (?)", (PB,))
    fake.containers = {}
    make_env(base, PA)                      # folder only
    fake.add("n1", env.container_name(PC), None)       # container by name only
    fake.add("n2", "hand-made", PD)                    # container by label only
    fake.add("n3", "unrelated", None)
    request(PE)                                         # already requested: not listed again
    make_env(base, PE)
    os.makedirs(os.path.join(base, "envs", "not-an-id"))
    open(os.path.join(base, "envs", "README"), "w").close()
    ids, total = env.orphans(conn, base)
    check(ids == [PA, PC, PD] and total == 1, "leftovers of deleted workspaces, not existing or requested ones: %r %r" % (ids, total))
    fake.mode = "down"
    check(env.orphans(conn, base) == (None, 1), "docker not answering: no list (containers cannot be checked)")
    fake.mode = "missing"
    check(env.orphans(conn, base)[0] == [PA], "without docker only folders can be left")
    fake.mode = "ok"
    check(env.queue_orphans(conn, [PA, PB, "../x", PC, PD]) == 3 and set(requests()) == {PA, PC, PD, PE}
          and all(r["reason"] == "orphan" for p, r in requests().items() if p != PE), "only deleted workspaces are queued, as orphan")
    check(env.queue_orphans(conn, [PA, PC]) == 0, "queuing twice adds nothing")

    import ember_py_worker as worker  # noqa: E402
    real_connect, real_base = worker.db_connect, worker.work_base
    worker.work_base = lambda cfg: base
    try:
        empty = Conn(os.path.join(tmp, "empty.sqlite"))
        worker.db_connect = lambda cfg: empty
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            rc = worker.env_orphans_cli({}, False)
        check(rc == 2 and "migration 067 is missing" in buf.getvalue(), "the command line needs migration 067: %r" % buf.getvalue())
        db.execute("DELETE FROM stu_console_env_erasures")
        worker.db_connect = lambda cfg: conn
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            rc = worker.env_orphans_cli({}, False)
        text = buf.getvalue()
        check(rc == 0 and requests() == {} and "Leftover environments of deleted workspaces: 4 (workspaces in the database: 1)." in text
              and "Nothing was changed." in text and all(("environment of a deleted workspace: " + p) in text for p in (PA, PC, PD, PE)),
              "the review lists and changes nothing: %r" % text)
        check(text.isascii() and SECRET not in text, "English, no contents")
        db.execute("DELETE FROM stu_console_projects")
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            rc = worker.env_orphans_cli({}, True)
        check(rc == 2 and requests() == {} and "refusing to queue" in buf.getvalue(), "an empty database queues nothing: %r" % buf.getvalue())
        db.execute("INSERT INTO stu_console_projects (id) VALUES (?)", (PB,))
        fake.mode = "down"
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            rc = worker.env_orphans_cli({}, True)
        check(rc == 2 and requests() == {} and "Docker did not answer" in buf.getvalue(), "docker not answering queues nothing")
        fake.mode = "ok"
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            rc = worker.env_orphans_cli({}, True)
        check(rc == 0 and set(requests()) == {PA, PC, PD, PE} and "Queued for erasure: 4." in buf.getvalue(), "after review they are queued")
        out = env.process_erasures(conn, base, log=log)
        check(sorted(out) == sorted((p, "erased") for p in (PA, PC, PD, PE)) and fake.containers == {"n3": ("unrelated", None)}
              and sorted(os.listdir(os.path.join(base, "envs"))) == ["README", PB, "not-an-id"],
              "the worker removes the reviewed leftovers and nothing else (PB still exists): %r %r %r"
              % (out, fake.containers, os.listdir(os.path.join(base, "envs"))))
    finally:
        worker.db_connect, worker.work_base = real_connect, real_base

    # --- The worker loop: erasure runs even with the environments switched off -------------------------
    src = open(os.path.join(ROOT, "tools", "ember_py_worker.py"), encoding="utf-8").read()
    loop = src[src.index("    while not _STOP:"):]
    check("erasures_ready = (not args.once) and ember_project_env.erasure_ready(conn)" in src
          and "if (envs_ready or erasures_ready or file_erasures_ready) and time.monotonic() - envs_tended >= 30:" in loop
          and loop.index("ember_project_env.process_erasures(") < loop.index("ember_project_env.tend("),
          "the worker carries out requests every 30 seconds, before the idle round, also with environments off")
    check('"--env-orphans"' in src and '"--env-orphans-queue"' in src
          and "return env_orphans_cli(cfg, args.env_orphans_queue)" in src, "the review command line")
    check("type(exc).__name__" in loop[:loop.index("ember_project_env.tend(")], "an erasure error is logged by type, never with contents")
finally:
    env._docker = real_docker
    shutil.rmtree(tmp, ignore_errors=True)


# --- Real containers (Docker and ember-py:2) -----------------------------------------------------------
def docker_ready():
    try:
        return subprocess.run(["docker", "image", "inspect", "ember-py:2"], stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL, timeout=20).returncode == 0
    except Exception:
        return False


live = "real containers skipped (Docker or ember-py:2 missing)"
if docker_ready():
    pid = "9" * 31 + "7"
    names = [env.container_name(pid), "coreai-selftest-erasure-label-" + pid[:6], "coreai-selftest-erasure-keep-" + pid[:6]]
    tmp = tempfile.mkdtemp(prefix="coreai-erase-live-")
    try:
        p = make_env(tmp, pid)
        for name, label in ((names[0], pid), (names[1], pid), (names[2], None)):
            cmd = ["docker", "run", "-d", "--name", name, "--network", "none"]
            if label:
                cmd += ["--label", "coreai.env=" + label]
            cmd += ["-v", "%s:/work:rw" % p["work"], "ember-py:2", "sleep", "infinity"]
            check(subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=120).returncode == 0, "start " + name)
        check(len(env.env_containers(pid)) == 2, "both containers of the environment are found")
        check(env.erase_env(tmp, pid) == (True, ""), "real erasure")
        left = subprocess.run(["docker", "ps", "-a", "--format", "{{.Names}}"], stdout=subprocess.PIPE, timeout=30).stdout.decode().split()
        check(names[0] not in left and names[1] not in left and names[2] in left and not os.path.lexists(p["root"]),
              "containers by name and by label and the folder are gone, the foreign container stays")
    finally:
        for name in names:
            subprocess.run(["docker", "rm", "-f", name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        shutil.rmtree(tmp, ignore_errors=True)
    live = "real containers in ember-py:2 (by name and by label, folder after them, foreign container untouched)"

print("CoreAI environment erasure (worker): link-safe folder removal, containers before folder, failure reasons, requests "
      "(erased, kept, retried with pause, after restart, batch limit), no new environment for a deleted workspace, "
      "reset and idle round keep what they could not remove, reviewed leftovers, English command line, logs without contents OK; " + live)
