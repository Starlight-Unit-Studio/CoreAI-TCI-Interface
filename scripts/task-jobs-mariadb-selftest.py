#!/usr/bin/env python3
"""CoreAI: TCI Interface 0.9.19: the Python workers' own SQL against a real MariaDB.

Every console browser task and every Deep Research run asks tools/coreai_task_jobs.active()
whether its task still owns the job. Since 0.8.73 that query compared SHA2() (connection
collation) with a CHAR(64) ascii_bin column. MariaDB 10.11 and 11.4 refuse this with error 1267,
so every such job ended at once. The Python tests used SQLite stand-ins and never noticed.

Without a database this checks the query's form and that the fixed statements can still be found
("no isolated database here"). With an isolated database it runs against the real MariaDB:
  * preflight: COREUI_SELFTEST_DB=1, COREUI_SELFTEST_DB_NAME ending in _selftest (the CoreAI
    database is refused), COREUI_SELFTEST_DB_USER and the password on the first line of stdin with
    COREUI_SELFTEST_DB_PASS_STDIN=1. Host and port come from the browser worker's own config
    reader, and the connection is the worker's own db_connect().
  * CI: GITHUB_ACTIONS=true and COREUI_DB_NAME=coreai_context_test, the workflow's throwaway DB.
Then 1. every fixed SQL statement of the Python workers in tools/ runs once on this MariaDB, after
the workers' own idempotent schema statements, inside a transaction that is rolled back, and
2. active() answers right for bound and legacy browser and Deep Research jobs. The fixtures are
removed again; the preflight drops the whole *_selftest database afterwards.
"""
import ast
import hashlib
import importlib.util
import os
from pathlib import Path
import random
import re
import sys
import types
import uuid

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / "tools"
WORKER = TOOLS / "ember_browse_worker.py"
sys.dont_write_bytecode = True

FIXED_DIGEST = "CONVERT(SHA2(m.message,256) USING ascii) COLLATE ascii_bin=b.source_sha256"
BINDING_NEEDLE = "FROM stu_console_task_jobs b"
# Only these schema statements are run: the workers' own idempotent ones.
SAFE_DDL = re.compile(r"\s*(CREATE TABLE IF NOT EXISTS|ALTER TABLE\s+\w+\s+ADD COLUMN IF NOT EXISTS)\b", re.I)
ANY_DDL = re.compile(r"\s*(CREATE|ALTER|DROP|TRUNCATE|RENAME)\b", re.I)
# Errors that mean the statement reached the data (NULL test values), not a broken statement.
DATA_ERRORS = {1048, 1062, 1265, 1292, 1364, 1366, 1406, 1451, 1452, 1690}


def fail(why):
    print(f"FAIL: {why}", file=sys.stderr)
    sys.exit(1)


def check(ok, why):
    if not ok:
        fail(why)


def strings(node, env):
    """Every value a string expression can have, or None when it is built at run time."""
    if isinstance(node, ast.Constant) and isinstance(node.value, str):
        return [node.value]
    if isinstance(node, ast.Name):
        return env.get(node.id)
    if isinstance(node, ast.BinOp) and isinstance(node.op, ast.Add):
        left, right = strings(node.left, env), strings(node.right, env)
        return None if left is None or right is None else [a + b for a in left for b in right]
    if isinstance(node, ast.IfExp):
        body, other = strings(node.body, env), strings(node.orelse, env)
        return None if body is None or other is None else body + other
    if isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute) and node.func.attr == "join":
        return ["%s"]  # ','.join(['%s'] * n): one placeholder stands for the list
    if isinstance(node, ast.BinOp) and isinstance(node.op, ast.Mod):
        left = strings(node.left, env)
        parts = node.right.elts if isinstance(node.right, ast.Tuple) else [node.right]
        values = [strings(part, env) for part in parts]
        if left is None or any(v is None for v in values):
            return None
        try:
            return [text % tuple(v[0] for v in values) for text in left]
        except (TypeError, ValueError):
            return None
    return None


def fixed_statements():
    """(file, line, sql) of every execute() whose SQL is fixed in the source of tools/*.py."""
    found = {}
    for path in sorted(TOOLS.glob("*.py")):
        tree = ast.parse(path.read_text(encoding="utf-8"))
        module_env = {}
        for node in tree.body:
            if isinstance(node, ast.Assign) and len(node.targets) == 1 and isinstance(node.targets[0], ast.Name):
                value = strings(node.value, module_env)
                if value is not None:
                    module_env[node.targets[0].id] = value
        for scope in ast.walk(tree):
            if not isinstance(scope, (ast.Module, ast.FunctionDef, ast.AsyncFunctionDef)):
                continue
            env = dict(module_env)
            for node in ast.walk(scope):
                if isinstance(node, ast.Assign) and len(node.targets) == 1 and isinstance(node.targets[0], ast.Name):
                    value = strings(node.value, env)
                    if value is not None:
                        env[node.targets[0].id] = value
            for node in ast.walk(scope):
                if (isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute)
                        and node.func.attr in ("execute", "executemany", "_exec") and node.args):
                    for sql in strings(node.args[0], env) or ():
                        found[(path.name, node.lineno, sql)] = True
    return list(found)


def offline():
    source = (TOOLS / "coreai_task_jobs.py").read_text(encoding="utf-8")
    check(FIXED_DIGEST in source, "the task binding compares the message digest in the column's own collation")
    check("SHA2(m.message,256)=b.source_sha256" not in source, "no bare SHA2() comparison with the ascii_bin column")
    statements = fixed_statements()
    check(len(statements) >= 100, f"the fixed worker statements can be found ({len(statements)})")
    check(any(BINDING_NEEDLE in sql and FIXED_DIGEST in sql for _, _, sql in statements),
          "the task binding query is among the fixed statements")
    print(f"CoreAI worker SQL: {len(statements)} fixed statements found, the task binding compares its digest "
          "in the column's own collation (no isolated database here)")


def load_worker():
    """The worker module as the browser image runs it; only missing optional imports are stubbed."""
    def have(name):
        try:
            return importlib.util.find_spec(name) is not None
        except (ImportError, ValueError):
            return False
    check(have("pymysql"), "PyMySQL is required for the database test")
    if not have("requests"):
        req = types.ModuleType("requests")
        req.exceptions = types.SimpleNamespace(**{name: type(name, (Exception,), {})
                                                  for name in ("ReadTimeout", "ConnectTimeout", "ConnectionError")})
        sys.modules["requests"] = req
    if not have("playwright"):
        sync = types.ModuleType("playwright.sync_api")
        sync.sync_playwright = None
        sync.TimeoutError = type("TimeoutError", (Exception,), {})
        sys.modules["playwright"] = types.ModuleType("playwright")
        sys.modules["playwright.sync_api"] = sync
    spec = importlib.util.spec_from_file_location("ember_browse_worker", WORKER)
    worker = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(worker)
    return worker


def connect(worker):
    if os.environ.get("COREUI_SELFTEST_DB_NAME"):
        cfg = worker.parse_php_config(os.environ.get("STU_CONFIG") or str(ROOT / "api" / "config.local.php"))
        name = os.environ.get("COREUI_SELFTEST_DB_NAME", "")
        check(re.fullmatch(r"[a-zA-Z0-9_]{1,55}_selftest", name) is not None
              and name.lower() != str(cfg.get("STU_DB_NAME", "")).lower(),
              "a dedicated *_selftest database is required; the production database is refused")
        password = os.environ.get("COREUI_SELFTEST_DB_PASS")
        if password is None and os.environ.get("COREUI_SELFTEST_DB_PASS_STDIN") == "1":
            password = sys.stdin.readline().rstrip("\r\n")
        user = os.environ.get("COREUI_SELFTEST_DB_USER", "")
        check(bool(user) and bool(password), "COREUI_SELFTEST_DB_USER and a password are required")
        cfg = dict(cfg, STU_DB_NAME=name, STU_DB_USER=user, STU_DB_PASS=password)
    elif os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("COREUI_DB_NAME") == "coreai_context_test":
        name = "coreai_context_test"
        cfg = dict(worker.DEFAULTS, STU_DB_HOST=os.environ.get("COREUI_DB_HOST", "127.0.0.1"),
                   STU_DB_PORT=os.environ.get("COREUI_DB_PORT", "3306"), STU_DB_NAME=name,
                   STU_DB_USER=os.environ.get("COREUI_DB_USER", ""), STU_DB_PASS=os.environ.get("COREUI_DB_PASS", ""))
    else:
        fail("a dedicated *_selftest database (or the CI throwaway database) is required")
    try:
        conn = worker.db_connect(cfg)
    except Exception as exc:
        fail(f"the isolated database is not reachable ({type(exc).__name__} {exc.args[0] if exc.args else ''})")
    with conn.cursor() as cur:
        cur.execute("SELECT DATABASE() AS db, VERSION() AS version")
        row = cur.fetchone()
    check(row and row["db"] == name, "connected to the isolated database")
    return conn, row["version"]


def run_fixed_statements(worker, conn, statements):
    """Schema first (as the workers do at start), then every statement once, always rolled back."""
    import pymysql
    ran = 0
    for _, _, sql in statements:
        if SAFE_DDL.match(sql):
            with conn.cursor() as cur:
                cur.execute(sql.replace("%%", "%"))
    for name, line, sql in statements:
        if ANY_DDL.match(sql):
            continue
        error = None
        for value in ("NULL", "0", "'0'"):
            conn.begin()
            try:
                with conn.cursor() as cur:
                    cur.execute(sql.replace("%s", value).replace("%%", "%"))
                    cur.fetchall()
                error = None
            except pymysql.err.MySQLError as exc:
                error = exc
            finally:
                conn.rollback()
            if error is None or error.args[0] != 1064:
                break
        if error is not None and error.args[0] not in DATA_ERRORS:
            fail(f"{name}:{line} does not run on this MariaDB: {error.args[0]} {error.args[1] if len(error.args) > 1 else ''}")
        ran += 1
    return ran


def binding_checks(worker, conn):
    tj = worker.task_jobs
    sha = lambda text: hashlib.sha256(text.encode("utf-8")).hexdigest()
    token = uuid.uuid4().hex
    username = f"{token}@coreui.invalid"
    message = "Bitte fülle das Testformular aus 🙂 (CoreAI self-test)"
    sid = f"selftest{token[:24]}"
    uid = None
    with conn.cursor() as cur:
        for _ in range(20):
            candidate = random.randint(1_700_000_000, 1_900_000_000)
            cur.execute("SELECT id FROM stu_users WHERE id=%s", (candidate,))
            if cur.fetchone() is None:
                uid = candidate
                break
    check(uid is not None, "a free test account id")

    def run(sql, *args):
        with conn.cursor() as cur:
            cur.execute(sql, args)
            return cur.lastrowid

    def message_row(text):
        return run("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) "
                   "VALUES ('console',%s,%s,'user','Self-test',%s)", sid, uid, text)

    try:
        run("INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level) VALUES (%s,%s,NULL,0,4)", uid, username)
        run("INSERT INTO stu_console_sessions (id,user_id,title) VALUES (%s,%s,'Self-test')", sid, uid)
        turn = message_row(message)
        run_id = token
        run("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,status) VALUES (%s,%s,%s,%s,'running')",
            run_id, uid, sid, turn)
        run("INSERT INTO stu_console_task_journal (run_id,user_id,session_id,turn_id,status,requirements_json,evidence_json) "
            "VALUES (%s,%s,%s,%s,'running','{}','{}')", run_id, uid, sid, turn)
        for step, tool in ((1, "browse"), (2, "deep_research")):
            run("INSERT INTO stu_console_task_actions (run_id,user_id,session_id,step_no,tool_name,input_sha256) "
                "VALUES (%s,%s,%s,%s,%s,%s)", run_id, uid, sid, step, tool, sha(tool))
        browse = run("INSERT INTO stu_ember_browse_jobs (status,goal,channel,recipient_uid,session_id,trigger_message_id) "
                     "VALUES ('running','Self-test','console',%s,%s,%s)", uid, sid, turn)
        research = run("INSERT INTO stu_deep_research_runs (user_id,session_id,status,query,title,plan_json) "
                       "VALUES (%s,%s,'running','Self-test','Self-test','{}')", uid, sid)
        for kind, job, step in (("browse", browse, 1), ("research", research, 2)):
            run("INSERT INTO stu_console_task_jobs (job_kind,job_id,run_id,user_id,session_id,step_no,source_sha256,"
                "job_sha256,intent_sha256) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                kind, job, run_id, uid, sid, step, sha(message), sha(kind + " job"), sha(kind + " intent"))

        def both(expected, why):
            for kind, job in (("browse", browse), ("research", research)):
                check(tj.active(conn, kind, job) is expected, f"{kind}: {why}")

        both(True, "a bound job of a running task with its unchanged message (with umlaut and emoji) stays active")
        run("UPDATE stu_console_agent_runs SET status='waiting_tool' WHERE run_id=%s", run_id)
        both(True, "a task waiting for its tool keeps the job")
        run("UPDATE stu_console_agent_runs SET cancel_requested_at=NOW(3) WHERE run_id=%s", run_id)
        both(False, "a cancelled task stops its job")
        run("UPDATE stu_console_agent_runs SET cancel_requested_at=NULL WHERE run_id=%s", run_id)
        run("UPDATE stu_chat_messages SET message=%s WHERE id=%s", message + " (edited)", turn)
        both(False, "an edited message no longer owns the job")
        run("UPDATE stu_chat_messages SET message=%s, deleted_at=NOW() WHERE id=%s", message, turn)
        both(False, "a deleted message no longer owns the job")
        run("UPDATE stu_chat_messages SET deleted_at=NULL WHERE id=%s", turn)
        both(True, "the restored message owns the job again")
        run("UPDATE stu_console_agent_runs SET status='completed' WHERE run_id=%s", run_id)
        both(False, "a finished task stops its job")

        legacy_turn = message_row("Legacy self-test")
        legacy_browse = run("INSERT INTO stu_ember_browse_jobs (status,goal,channel,recipient_uid,session_id,trigger_message_id) "
                            "VALUES ('running','Legacy','console',%s,%s,%s)", uid, sid, legacy_turn)
        legacy_research = run("INSERT INTO stu_deep_research_runs (user_id,session_id,status,query,title,plan_json) "
                              "VALUES (%s,%s,'writing','Legacy','Legacy','{}')", uid, sid)
        check(tj.active(conn, "browse", legacy_browse) is True, "a legacy browser job of a running console message stays active")
        check(tj.active(conn, "research", legacy_research) is True, "a legacy Deep Research run while writing stays active")
        run("UPDATE stu_chat_messages SET deleted_at=NOW() WHERE id=%s", legacy_turn)
        check(tj.active(conn, "browse", legacy_browse) is False, "a legacy browser job of a deleted message stops")
        run("UPDATE stu_ember_browse_jobs SET status='done' WHERE id=%s", legacy_browse)
        run("UPDATE stu_chat_messages SET deleted_at=NULL WHERE id=%s", legacy_turn)
        check(tj.active(conn, "browse", legacy_browse) is False, "a finished legacy browser job stops")
        run("UPDATE stu_deep_research_runs SET cancel_requested=1 WHERE id=%s", legacy_research)
        check(tj.active(conn, "research", legacy_research) is False, "a cancelled legacy Deep Research run stops")
        check(tj.active(conn, "browse", 0) is False and tj.active(conn, "research", 0) is False, "an unknown job is never active")
    finally:
        cleanup = (
            "DELETE FROM stu_console_task_jobs WHERE user_id=%s",
            "DELETE FROM stu_console_task_actions WHERE user_id=%s",
            "DELETE FROM stu_console_task_journal WHERE user_id=%s",
            "DELETE FROM stu_console_agent_runs WHERE user_id=%s",
            "DELETE FROM stu_ember_browse_jobs WHERE recipient_uid=%s",
            "DELETE FROM stu_deep_research_runs WHERE user_id=%s",
            "DELETE FROM stu_chat_messages WHERE user_id=%s",
            "DELETE FROM stu_console_sessions WHERE user_id=%s",
        )
        if uid is not None:
            with conn.cursor() as cur:
                for sql in cleanup:
                    cur.execute(sql, (uid,))
                cur.execute("DELETE FROM stu_users WHERE id=%s AND username=%s", (uid, username))


def main():
    if os.environ.get("COREUI_SELFTEST_DB") != "1":
        offline()
        return
    worker = load_worker()
    check(worker.task_jobs.__file__ and Path(worker.task_jobs.__file__).resolve() == (TOOLS / "coreai_task_jobs.py").resolve(),
          "the worker's own task binding module is tested")
    statements = fixed_statements()
    check(len(statements) >= 100, f"the fixed worker statements can be found ({len(statements)})")
    conn, version = connect(worker)
    try:
        ran = run_fixed_statements(worker, conn, statements)
        binding_checks(worker, conn)
    finally:
        conn.close()
    print(f"CoreAI worker SQL: {ran} fixed statements of the Python workers ran on MariaDB {version}, and the task binding "
          "answered right for running, waiting, cancelled, edited, deleted, finished and legacy browser and Deep Research "
          "jobs (isolated database)")


if __name__ == "__main__":
    main()
