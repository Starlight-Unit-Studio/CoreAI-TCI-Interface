#!/usr/bin/env python3
"""CoreAI 0.8.94: Mara's browser changes things on a website only with the person's say (worker half).

Part 1 (always): what an action on a page is (read, draft, commit, forbidden), the fingerprint of
exactly what the person confirms, what the table and the card keep of the fields, the answers the
worker accepts, and that origin, page and log redaction are the same as in api/browse_write.php.

Part 2 (with the Python package cryptography): the WriteGate with the worker's real pause
(DbHandoff) against a SQLite stand-in of the database. A job the person did not ask to change
things never asks; a site is asked once and its permission ends with the origin; an action others
see runs once and only after a fresh confirmation whose one-time code was sealed for exactly this
pause, with the page unchanged, in time and with the site still allowed. Nobody answering, "do not
submit", "stop writing", a changed page, a wrong or late code, another person's or another pause's
answer: nothing runs. An action whose outcome is unknown is "unclear" and never repeated, also not
after a restart of the worker. The log has no value.

Part 3 (with PHP, pdo_sqlite and sodium): the same against the real api/console_browse_write.php in
a separate PHP process (scripts/browse-write-selftest.php --child): the person allows the site and
confirms the action, PHP seals the code, the worker opens it and runs the action once.
"""

import hashlib
import importlib.util
import json
import os
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import types
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / "tools"


def fail(why):
    print(f"Browse write FAIL: {why}", file=sys.stderr)
    sys.exit(1)


def check(ok, why):
    if not ok:
        fail(why)


def have(module):
    try:
        return importlib.util.find_spec(module) is not None
    except (ImportError, ValueError):
        return False


sys.dont_write_bytecode = True
sys.path.insert(0, str(TOOLS))
import coreai_browse_write as wr  # noqa: E402

# ----------------------------------------------------------------------------- Part 1

CASES = [
    # what Mara would do: (label, kind, info), (category, action)
    (("Antwort senden", "click", {"form": "message", "submit": True}), ("commit", "send")),
    (("Beitrag veröffentlichen", "click", {}), ("commit", "publish")),
    (("Speichern", "click", {"form": "profile", "submit": True}), ("commit", "save")),
    (("Löschen", "click", {"link": True}), ("commit", "delete")),
    (("Datei hochladen", "click", {}), ("commit", "upload")),
    (("Alle akzeptieren", "click", {}), ("commit", "accept")),
    (("Gefällt mir", "click", {}), ("commit", "publish")),
    (("Follow", "click", {}), ("commit", "publish")),
    (("Weiter", "click", {"form": "survey", "submit": True}), ("commit", "submit")),
    (("OK", "click", {"form": "x", "submit": True}), ("commit", "submit")),
    (("", "key", {"form": "message"}), ("commit", "submit")),
    (("cv.pdf", "upload", {}), ("commit", "upload")),
    (("Jetzt kaufen", "click", {}), ("forbidden", "")),
    (("Zur Kasse", "click", {"submit": True}), ("forbidden", "")),
    (("In den Warenkorb", "click", {}), ("forbidden", "")),
    (("Add to cart", "click", {}), ("forbidden", "")),
    (("Spenden", "click", {}), ("forbidden", "")),
    (("Newsletter abonnieren", "click", {}), ("forbidden", "")),
    (("Anmelden", "click", {"link": True}), ("forbidden", "")),
    (("Sign up", "click", {}), ("forbidden", "")),
    (("Konto erstellen", "click", {"submit": True}), ("forbidden", "")),
    (("Vertrag kündigen", "click", {}), ("forbidden", "")),
    (("Weiter", "click", {"form": "payment", "submit": True}), ("forbidden", "")),
    (("Kartennummer", "type", {"protected": True}), ("forbidden", "")),
    (("Benutzername", "type", {"form": "login"}), ("forbidden", "")),
    (("Betreff", "type", {"form": "message"}), ("draft", "")),
    (("Land", "select", {"form": "profile"}), ("draft", "")),
    (("Vorschau", "click", {"form": "message"}), ("draft", "")),
    (("Mehr Optionen", "click", {"form": "message"}), ("draft", "")),
    (("Suchen", "click", {"form": "search", "submit": True}), ("read", "")),
    (("", "key", {"form": "search"}), ("read", "")),
    (("Filter", "click", {}), ("read", "")),
    (("Mehr anzeigen", "click", {}), ("read", "")),
    (("Regeln", "click", {"link": True}), ("read", "")),
    (("Seite 2", "click", {"link": True}), ("read", "")),
    (("", "drag", {}), ("forbidden", "")),
]
for (label, kind, info), want in CASES:
    got = wr.classify(label, kind, info)
    check(got == want, f"classify {label!r} {kind} {info}: {got} instead of {want}")

URL = "https://forum.example/thema/neu?sid=SECRET#antwort"
FIELDS = {"Betreff": "Regeln", "Text": "Danke für die Regeln!"}
base = wr.fingerprint(URL, "send", "Antwort  senden", FIELDS)
check(re.fullmatch(r"[0-9a-f]{64}", base) and base == wr.fingerprint(URL.split("?")[0], "send", "Antwort senden", list(FIELDS.items())),
      "the fingerprint ignores the query string and spacing of the button")
for name, other in {
    "another text": wr.fingerprint(URL, "send", "Antwort senden", {"Betreff": "Regeln", "Text": "Danke für die Regeln?"}),
    "another field": wr.fingerprint(URL, "send", "Antwort senden", {"Betreff": "Regeln", "Notiz": "Danke für die Regeln!"}),
    "one field less": wr.fingerprint(URL, "send", "Antwort senden", {"Betreff": "Regeln"}),
    "another action": wr.fingerprint(URL, "publish", "Antwort senden", FIELDS),
    "another button": wr.fingerprint(URL, "send", "Entwurf senden", FIELDS),
    "another page": wr.fingerprint("https://forum.example/thema/alt", "send", "Antwort senden", FIELDS),
    "another site": wr.fingerprint("https://forum.example.evil/thema/neu", "send", "Antwort senden", FIELDS),
}.items():
    check(other != base, f"the fingerprint changes with {name}")
stored = wr.stored_fields(FIELDS)
check("Danke" not in stored and json.loads(stored)[1] == {"label": "Text", "length": 21, "sha256": hashlib.sha256("Danke für die Regeln!".encode()).hexdigest()},
      "the table keeps label, length and hash of a field, never its value")
big = {f"Feld {i}": ("\"\\\n" * 400) for i in range(20)}
card = wr.card_info(7, URL, "send", "Antwort senden", big, "Neues Thema")
check(len(json.dumps(card, ensure_ascii=False)) <= wr.MAX_INFO and len(card["fields"]) == wr.MAX_FIELDS
      and all(len(f["preview"]) <= wr.MAX_PREVIEW and "\n" not in f["preview"] and f["length"] == 1200 for f in card["fields"]),
      "the card stays below its size, so it is never cut into broken JSON")
card = wr.card_info(7, URL, "send", "Antwort senden", FIELDS)
check(card == {"id": 7, "origin": "https://forum.example", "page": "https://forum.example/thema/neu", "action": "send", "label": "Antwort senden",
               "title": "", "fields": [{"label": "Betreff", "length": 6, "preview": "Regeln"},
                                       {"label": "Text", "length": 21, "preview": "Danke für die Regeln!"}]},
      "the card shows what Mara wrote into which field: " + json.dumps(card, ensure_ascii=False))

check(wr.parse_event("write_allow", '{"id":4}', None) == {"kind": "write_allow", "id": 4}
      and wr.parse_event("write_deny", '{"id":4}', None) == {"kind": "write_deny", "id": 4}
      and wr.parse_event("write_stop", '{"id":0}', None) == {"kind": "write_stop", "id": 0}, "plain answers")
check(wr.parse_event("write_allow", '{"id":0}', None) is None and wr.parse_event("write_allow", '{"id":"x"}', None) is None
      and wr.parse_event("write_allow", "[4]", None) is None and wr.parse_event("write_grant", '{"id":4}', None) is None
      and wr.parse_event("login", '{"id":4}', None) is None and wr.parse_event("write_confirm", '{"id":4,"code":"' + "a" * 43 + '"}', None) is None,
      "broken answers, unknown kinds and a confirmation that is not sealed are refused")

php = shutil.which("php")
php_ok = False
if php:
    probe = subprocess.run([php, "-r", "exit(function_exists('sodium_crypto_scalarmult') && extension_loaded('pdo_sqlite') "
                                       "&& extension_loaded('mbstring') ? 0 : 1);"], capture_output=True)
    php_ok = probe.returncode == 0
if php:
    samples = ["https://Example.ORG./konto?x=1#y", "https://shop.example:443/a/b", "http://shop.example:8080/", "https://[::1]:8443/x",
               "https://max:geheim@example.org/", "ftp://example.org/", "example.org/x", "https://a.b:99999/", "",
               "send: Antwort an max.muster@example.org https://example.org/p?token=SECRET#f Tel +49 170 1234567, Nr. 42",
               "Müller@bück.de schreibt\x00\x07 an\nzwei  Leute", "a" * 300]
    code = ("require $argv[1]; $out = []; foreach (json_decode(stream_get_contents(STDIN), true) as $u) "
            "{ $out[] = [coreui_browse_write_origin($u), coreui_browse_write_page($u), coreui_browse_write_redact($u)]; } "
            "echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);")
    out = subprocess.run([php, "-r", code, str(ROOT / "api" / "browse_write.php")], input=json.dumps(samples), capture_output=True,
                         text=True, timeout=60)
    check(out.returncode == 0, f"PHP rules: {out.stderr[-400:]}")
    for sample, (origin, page, redacted) in zip(samples, json.loads(out.stdout)):
        check((wr.origin(sample), wr.page(sample), wr.redact(sample)) == (origin, page, redacted),
              f"Python and PHP agree on {sample!r}: {(wr.origin(sample), wr.page(sample), wr.redact(sample))} / {(origin, page, redacted)}")
    parity = "same as PHP"
else:
    parity = "PHP comparison skipped (no PHP here)"

source = (TOOLS / "ember_browse_worker.py").read_text(encoding="utf-8")
check("import coreai_browse_write as browse_write" in source and "WRITE_RUN_KEY = hashlib.sha256(os.urandom(32)).hexdigest()[:32]" in source
      and "browse_write.recover(conn, WRITE_RUN_KEY, log)" in source and 'browse_write.finish_job(conn, int(job["id"]))' in source,
      "the worker voids an earlier run's requests at its start and closes a job's requests at its end")
module = (TOOLS / "coreai_browse_write.py").read_text(encoding="utf-8")
check(not re.search(r"SET\s+status\s*=\s*'(?:granted|confirmed)'", module),
      "the worker never grants or confirms anything itself")

if not have("cryptography"):
    if os.environ.get("COREAI_BROWSE_LIVE", "").strip() == "1":
        fail("COREAI_BROWSE_LIVE=1 but the Python package cryptography is missing (tools/requirements-browse.txt)")
    print(f"CoreAI browse write (rules): actions, fingerprint, card, answers, {parity}; "
          "the gate skipped here (Python package cryptography is not installed)")
    sys.exit(0)

# ----------------------------------------------------------------------------- Part 2

if not have("pymysql"):
    sys.modules["pymysql"] = types.ModuleType("pymysql")
if not have("requests"):
    req = types.ModuleType("requests")
    req.exceptions = types.SimpleNamespace(ReadTimeout=type("ReadTimeout", (Exception,), {}),
                                           ConnectTimeout=type("ConnectTimeout", (Exception,), {}),
                                           ConnectionError=type("ConnectionError", (Exception,), {}))
    sys.modules["requests"] = req
if not have("playwright"):
    sys.modules["playwright"] = types.ModuleType("playwright")
    sync = types.ModuleType("playwright.sync_api")
    sync.sync_playwright = None
    sync.TimeoutError = type("TimeoutError", (Exception,), {})
    sys.modules["playwright.sync_api"] = sync
import coreai_browse_handoff as h  # noqa: E402

spec = importlib.util.spec_from_file_location("ember_browse_worker", TOOLS / "ember_browse_worker.py")
w = importlib.util.module_from_spec(spec)
spec.loader.exec_module(w)
check(re.fullmatch(r"[0-9a-f]{32}", w.WRITE_RUN_KEY), "every run of the worker has its own key")

SCHEMA = """
CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, status TEXT, channel TEXT, recipient_uid INTEGER, session_id TEXT,
  write_scope TEXT NULL, wait_kind TEXT NULL, wait_info TEXT NULL, wait_key TEXT NULL, wait_until TEXT NULL, wait_seq INTEGER NOT NULL DEFAULT 0);
CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  wait_seq INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE stu_ember_browse_writes (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  kind TEXT NOT NULL, origin TEXT NOT NULL, site_id INTEGER NULL, run_key TEXT NOT NULL, wait_seq INTEGER NOT NULL DEFAULT 0,
  action TEXT NOT NULL DEFAULT '', label TEXT NOT NULL DEFAULT '', page TEXT NOT NULL DEFAULT '', fields_json TEXT NULL,
  fingerprint TEXT NOT NULL DEFAULT '', status TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', confirm_hash TEXT NULL,
  asked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, expires_at TEXT NOT NULL, decided_at TEXT NULL, started_at TEXT NULL, finished_at TEXT NULL);
CREATE TABLE stu_ember_browse_write_log (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  write_id INTEGER NULL, origin TEXT NOT NULL DEFAULT '', event TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
"""


class FakeDb:
    """MariaDB stand-in on SQLite for the statements of the gate and DbHandoff; the Core lock is recorded."""

    def __init__(self, path, schema=SCHEMA):
        self.db = sqlite3.connect(path, isolation_level=None, timeout=10)
        self.db.row_factory = sqlite3.Row
        if schema:
            self.db.executescript(schema)
        self.locks = []

    def cursor(self):
        return FakeCursor(self)

    def rows(self, sql, *args):
        return [dict(row) for row in self.db.execute(sql, args).fetchall()]

    def one(self, sql, *args):
        found = self.rows(sql, *args)
        return found[0] if found else None


class FakeCursor:
    def __init__(self, owner):
        self.owner = owner
        self.rows = []
        self.rowcount = 0
        self.lastrowid = None

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def execute(self, sql, params=()):
        if sql.startswith("SELECT GET_LOCK(") or sql.startswith("SELECT RELEASE_LOCK("):
            self.owner.locks.append("get" if "GET_LOCK" in sql else "release")
            self.rows = [{"got": 1, "released": 1}]
            return
        sql = (sql.replace("DATE_ADD(NOW(), INTERVAL %s SECOND)", "datetime('now', '+' || %s || ' seconds')")
               .replace("NOW()", "datetime('now')").replace("%s", "?"))
        cur = self.owner.db.execute(sql, params)
        self.rows = [dict(row) for row in cur.fetchall()] if cur.description else []
        self.rowcount = cur.rowcount
        self.lastrowid = cur.lastrowid

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)


tmp = Path(tempfile.mkdtemp(prefix="coreai-browse-write-"))
try:
    db = FakeDb(str(tmp / "test.sqlite"))
    LOG = []
    CFG = {"STU_EMBER_LOCK_NAMESPACE": "test"}
    RUN = "a" * 32
    URL = "https://forum.example/thema/neu?sid=SECRET"

    class Clock:
        t = 0.0

    class Person:
        """Answers when the waiting worker sleeps: each tick runs the next planned step."""

        def __init__(self):
            self.plan = []
            self.ticks = 0

        def sleep(self, seconds):
            Clock.t += seconds
            self.ticks += 1
            if self.plan:
                self.plan.pop(0)()

    person = Person()

    def make_job(job_id, scope="write", channel="console", uid=5):
        db.db.execute("INSERT INTO stu_ember_browse_jobs (id, status, channel, recipient_uid, session_id, write_scope, wait_seq) "
                      "VALUES (?, 'running', ?, ?, 'chat-0001', ?, 0)", (job_id, channel, uid, scope))
        job = db.one("SELECT * FROM stu_ember_browse_jobs WHERE id=?", job_id)
        pause = w.DbHandoff(db, CFG, job, LOG.append)
        return wr.WriteGate(db, job, pause, RUN, log=LOG.append, clock=lambda: Clock.t, sleep=person.sleep, ask_seconds=60)

    def waiting(job_id):
        job = db.one("SELECT wait_kind, wait_info, wait_key, wait_seq FROM stu_ember_browse_jobs WHERE id=?", job_id)
        return job, json.loads(job["wait_info"] or "{}")

    def put(job_id, kind, payload, uid=5, seq=None):
        job, _ = waiting(job_id)
        db.db.execute("INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (?, ?, ?, ?, ?)",
                      (job_id, uid, job["wait_seq"] if seq is None else seq, kind, payload))

    # What api/browse_write.php does, for the cases without PHP (Part 3 uses the real one).
    def sim_allow(job_id):
        _, info = waiting(job_id)
        db.db.execute("UPDATE stu_ember_browse_writes SET status='granted', decided_at=datetime('now'), "
                      "expires_at=datetime('now', '+1800 seconds') WHERE id=? AND status='asked'", (info["id"],))
        put(job_id, "write_allow", json.dumps({"id": info["id"]}))

    def sim_deny(job_id, kind="write_deny"):
        _, info = waiting(job_id)
        db.db.execute("UPDATE stu_ember_browse_writes SET status='denied', reason='person' WHERE id=? AND status='asked'", (info["id"],))
        put(job_id, kind, json.dumps({"id": info["id"]}))

    def sim_confirm(job_id, code=None, sealed_code=None, seq_shift=0, uid=5, after=None):
        job, info = waiting(job_id)
        code = code or ("C" * 43)
        db.db.execute("UPDATE stu_ember_browse_writes SET status='confirmed', confirm_hash=?, decided_at=datetime('now'), "
                      "expires_at=datetime('now', '+120 seconds') WHERE id=? AND status='asked'",
                      (hashlib.sha256(code.encode()).hexdigest(), info["id"]))
        sealed = h.seal_for_test(job["wait_key"], json.dumps({"id": info["id"], "code": sealed_code or code}), job_id,
                                 job["wait_seq"] + seq_shift)
        put(job_id, "write_confirm", sealed, uid=uid, seq=job["wait_seq"] + seq_shift)
        if callable(after):
            after(info["id"])

    def events(job_id):
        return [row["event"] for row in db.rows("SELECT event FROM stu_ember_browse_write_log WHERE job_id=? ORDER BY id", job_id)]

    def status(write_id):
        return db.one("SELECT status FROM stu_ember_browse_writes WHERE id=?", write_id)["status"]

    def closed(job_id):
        job, _ = waiting(job_id)
        return job["wait_kind"] is None and job["wait_info"] is None and job["wait_key"] is None

    ran = []

    def perform(result="done"):
        def go():
            ran.append(result)
            if isinstance(result, Exception):
                raise result
            return result
        return go

    def same_page(url=URL, action="send", label="Antwort senden", fields=None):
        return lambda: {"url": url, "action": action, "label": label, "fields": FIELDS if fields is None else fields}

    # --- only a job the person asked to change things, in a chat of a person, after migration 066
    for name, gate in {"a research job": make_job(10, scope=None), "a job outside a chat": make_job(11, channel="alliance"),
                       "a job without a person": make_job(12, uid=0)}.items():
        check(not gate.enabled() and gate.site(URL) is False and not gate.draft_ok(URL)
              and gate.commit(URL, "send", "Senden", FIELDS, perform(), same_page()) == "not_allowed", f"{name} never asks")
    bare = FakeDb(":memory:", schema="CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, wait_seq INTEGER);"
                                     "CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY);")
    check(not wr.WriteGate(bare, {"id": 1, "channel": "console", "recipient_uid": 5, "write_scope": "write"},
                           w.DbHandoff(bare, CFG, {"id": 1, "channel": "console", "recipient_uid": 5}, LOG.append), RUN).enabled()
          and wr.recover(bare, RUN) is None and wr.finish_job(bare, 1) == 0, "before migration 066 nothing asks and nothing breaks")
    check(db.rows("SELECT id FROM stu_ember_browse_writes") == [] and db.locks == [] and ran == [], "and no card, no row, no lock move")

    # --- 0.9.69: writing taken back while the job runs (the rights of the personal TCI): the server takes 'write' off
    # the job; from the next check on nothing is typed, asked or sent, and it stays so even if the column changed back.
    gate = make_job(13)
    check(gate.enabled(), "a write job may write while its scope says so")
    db.db.execute("UPDATE stu_ember_browse_jobs SET write_scope=NULL WHERE id=13")
    check(not gate.enabled() and gate.site(URL) is False and not gate.draft_ok(URL)
          and gate.commit(URL, "send", "Senden", FIELDS, perform(), same_page()) == "not_allowed",
          "writing taken back: no site asked, nothing typed, nothing sent")
    db.db.execute("UPDATE stu_ember_browse_jobs SET write_scope='write' WHERE id=13")
    check(not gate.enabled(), "once taken back, writing stays off in this job")
    check(db.rows("SELECT id FROM stu_ember_browse_writes WHERE job_id=13") == [] and ran == [], "and no card, no action")

    # --- the site: nobody answers, then "do not allow", then "allow"
    gate = make_job(20)
    check(gate.enabled() and gate.site("ftp://forum.example/") is False, "only http(s) sites")
    check(gate.site(URL, "Forum") is False and status(1) == "expired" and closed(20) and db.locks == ["release", "get"],
          "nobody answers: no permission, the card closes, Mara takes her Core back")
    check(person.ticks == 120 and events(20) == ["site_asked", "site_expired"], f"she waits the full time: {person.ticks} {events(20)}")
    row = db.one("SELECT kind, origin, page, label, run_key, wait_seq, reason FROM stu_ember_browse_writes WHERE id=1")
    check(row == {"kind": "site", "origin": "https://forum.example", "page": "https://forum.example/thema/neu", "label": "Forum",
                  "run_key": RUN, "wait_seq": 1, "reason": "no_answer"}, f"the request: {row}")
    person.plan = [lambda: check(waiting(20)[1] == {"id": 2, "origin": "https://forum.example", "page": "https://forum.example/thema/neu",
                                                     "label": "Forum"} and waiting(20)[0]["wait_kind"] == "write_site", "the site card"),
                   lambda: sim_deny(20)]
    check(gate.site(URL, "Forum") is False and status(2) == "denied" and closed(20), "the person does not allow it")
    person.plan = [lambda: put(20, "write_allow", json.dumps({"id": 3}), uid=6), lambda: put(20, "write_allow", json.dumps({"id": 3}), seq=1),
                   lambda: put(20, "write_allow", json.dumps({"id": 99})), lambda: sim_allow(20)]
    person.ticks = 0
    check(gate.site(URL, "Forum") is True and status(3) == "granted" and person.ticks == 4,
          "another person's answer, an answer for an old pause or for another request count for nothing; the person allows it")
    rows_before = len(db.rows("SELECT id FROM stu_ember_browse_writes"))
    check(gate.site("https://forum.example/andere-seite", "Forum") is True and len(db.rows("SELECT id FROM stu_ember_browse_writes")) == rows_before,
          "the permission holds for the whole origin without asking again")
    check(gate.draft_ok("https://forum.example/x") and not gate.draft_ok("https://wiki.example/") and not gate.draft_ok("http://forum.example/"),
          "Mara may type and choose on this origin only")
    check(gate.commit("https://wiki.example/seite", "save", "Speichern", {}, perform(), same_page()) == "no_site"
          and gate.commit(URL, "buy", "Kaufen", {}, perform(), same_page()) == "not_allowed" and ran == [],
          "no action without the site permission, no action outside the known ones")

    # --- an action: confirmed with a one-time code sealed for this pause, the page re-read, run once
    seen = {}

    def look():
        job, info = waiting(20)
        seen.update(kind=job["wait_kind"], info=info)

    person.plan = [look, lambda: sim_confirm(20)]
    result = gate.commit(URL, "send", "Antwort senden", FIELDS, perform(), same_page(), title="Neues Thema")
    check(result == "done" and ran == ["done"], f"the confirmed action runs once: {result} {ran}")
    check(seen["kind"] == "write_commit" and seen["info"]["fields"] == [{"label": "Betreff", "length": 6, "preview": "Regeln"},
                                                                       {"label": "Text", "length": 21, "preview": "Danke für die Regeln!"}]
          and seen["info"]["action"] == "send" and seen["info"]["page"] == "https://forum.example/thema/neu",
          "the card showed the action and what Mara wrote: " + json.dumps(seen, ensure_ascii=False))
    row = db.one("SELECT * FROM stu_ember_browse_writes WHERE id=4")
    check(row["status"] == "done" and row["confirm_hash"] is None and row["site_id"] == 3 and row["started_at"] and row["finished_at"]
          and row["fingerprint"] == wr.fingerprint(URL, "send", "Antwort senden", FIELDS) and "Danke" not in (row["fields_json"] or ""),
          "the row: done, the code's hash gone, the site named, the fingerprint kept, no value")
    check(closed(20) and db.rows("SELECT id FROM stu_ember_browse_inputs WHERE job_id=20") == [], "the card and the answers are gone")
    check(events(20) == ["site_asked", "site_expired", "site_asked", "site_asked", "commit_asked", "commit_done"],
          f"the worker's half of the log (the person's answers are logged by PHP): {events(20)}")

    # --- the same action again: never a second time
    check(gate.commit(URL, "send", "Antwort  senden", dict(FIELDS), perform(), same_page()) == "duplicate" and ran == ["done"]
          and events(20)[-1] == "commit_duplicate", "the same content on the same page is not sent twice")

    def attempt(fields, plan, result, reread=None, run=None):
        ran.clear()
        person.plan = list(plan)
        got = gate.commit(URL, "send", "Antwort senden", fields, run or perform(), reread or same_page(fields=fields))
        check(got == result, f"{fields}: {got} instead of {result}")
        return db.one("SELECT id, status, reason, confirm_hash FROM stu_ember_browse_writes ORDER BY id DESC LIMIT 1")

    row = attempt({"Text": "zwei"}, [lambda: sim_deny(20)], "denied")
    check(row["status"] == "denied" and ran == [] and closed(20), "\"do not submit\": nothing runs")
    row = attempt({"Text": "drei"}, [lambda: sim_confirm(20)], "changed", reread=same_page(fields={"Text": "drei!"}))
    check(row["status"] == "revoked" and row["reason"] == "page_changed" and row["confirm_hash"] is None and ran == [],
          "the page changed after the confirmation: nothing runs")
    row = attempt({"Text": "vier"}, [lambda: sim_confirm(20, sealed_code="D" * 43)], "expired")
    check(row["status"] == "expired" and ran == [], "a code that is not the stored one: nothing runs")
    late = lambda write_id: db.db.execute("UPDATE stu_ember_browse_writes SET expires_at=datetime('now', '-1 seconds') WHERE id=?", (write_id,))  # noqa: E731
    row = attempt({"Text": "fuenf"}, [lambda: sim_confirm(20, after=late)], "expired")
    check(row["status"] == "expired" and ran == [], "a confirmation that ran out: nothing runs")
    gone = lambda _id: db.db.execute("UPDATE stu_ember_browse_writes SET status='revoked' WHERE id=3")  # noqa: E731
    row = attempt({"Text": "sechs"}, [lambda: sim_confirm(20, after=gone)], "expired")
    check(row["status"] == "expired" and ran == [], "the site permission ended between confirmation and action: nothing runs")
    db.db.execute("UPDATE stu_ember_browse_writes SET status='granted' WHERE id=3")
    other_run = lambda write_id: db.db.execute("UPDATE stu_ember_browse_writes SET run_key=? WHERE id=?", ("b" * 32, write_id))  # noqa: E731
    row = attempt({"Text": "sechseinhalb"}, [lambda: sim_confirm(20, after=other_run)], "expired")
    check(row["status"] == "expired" and ran == [], "a request of another run of the worker: nothing runs")
    other_fp = lambda write_id: db.db.execute("UPDATE stu_ember_browse_writes SET fingerprint=? WHERE id=?", ("e" * 64, write_id))  # noqa: E731
    row = attempt({"Text": "sechsdreiviertel"}, [lambda: sim_confirm(20, after=other_fp)], "expired")
    check(row["status"] == "expired" and ran == [], "a confirmation stored for other content: nothing runs")
    row = attempt({"Text": "sieben"}, [lambda: sim_confirm(20, seq_shift=1), lambda: sim_confirm(20, uid=6)], "expired")
    check(row["status"] == "expired" and row["reason"] == "no_answer" and ran == [],
          "a code sealed for another pause, an answer of another person: never used, the request runs out")
    row = attempt({"Text": "acht"}, [lambda: sim_confirm(20)], "unclear", run=perform(TimeoutError("click")))
    check(row["status"] == "unclear" and len(ran) == 1, "a timeout during the action: unclear, tried exactly once")
    ran.clear()
    check(gate.commit(URL, "send", "Antwort senden", {"Text": "acht"}, perform(), same_page(fields={"Text": "acht"})) == "duplicate" and ran == [],
          "an unclear action is never repeated, also not after a reconnect")
    row = attempt({"Text": "neun"}, [lambda: sim_confirm(20)], "unclear", run=perform("ok"))
    check(row["status"] == "unclear", "an answer of the action that is not known counts as unclear")
    row = attempt({"Text": "zehn"}, [lambda: sim_confirm(20)], "failed", run=perform("failed"))
    check(row["status"] == "failed", "the action certainly did not go out: failed")
    row = attempt({"Text": "zehn"}, [lambda: sim_deny(20)], "denied")
    check(row["status"] == "denied", "after a sure failure Mara may ask again (the person decides again)")

    # --- leaving the site ends its permission
    check(gate.left_origin("https://forum.example/anderswo") == 0 and status(3) == "granted", "another page of the same origin keeps it")
    check(gate.left_origin("https://wiki.example/") == 1 and status(3) == "revoked" and events(20)[-1] == "site_revoked"
          and not gate.draft_ok(URL), "another origin ends it")

    # --- "stop writing" on a card, and stop at any time
    person.plan = [lambda: sim_allow(20)]
    check(gate.site(URL) is True, "the person allows the site again")
    row = attempt({"Text": "elf"}, [lambda: sim_deny(20, kind="write_stop")], "stopped")
    check(gate.stopped and not gate.enabled() and gate.site(URL) is False
          and gate.commit(URL, "send", "X", {}, perform(), same_page()) == "not_allowed" and ran == [],
          "after \"stop writing\" Mara asks nothing more in this job")
    gate = make_job(21)
    person.plan = [lambda: sim_allow(21)]
    check(gate.site(URL) is True, "a new job asks anew")
    site_id = db.one("SELECT id FROM stu_ember_browse_writes WHERE job_id=21 AND kind='site'")["id"]
    revoke = lambda: db.db.execute("UPDATE stu_ember_browse_writes SET status='revoked', reason='person' WHERE job_id=21")  # noqa: E731
    ran.clear()
    person.plan = [revoke]
    check(gate.commit(URL, "send", "Senden", {"Text": "x"}, perform(), same_page(fields={"Text": "x"})) == "stopped" and gate.stopped and ran == []
          and status(site_id) == "revoked", "the person stopped without the card: the card closes, nothing runs")

    # --- the end of a job and a restart of the worker
    gate = make_job(22)
    person.plan = [lambda: sim_allow(22)]
    gate.site(URL)
    db.db.execute("INSERT INTO stu_ember_browse_writes (job_id, user_id, kind, origin, run_key, status, expires_at) "
                  "VALUES (22, 5, 'commit', 'https://forum.example', ?, 'running', datetime('now', '+60 seconds'))", (RUN,))
    check(wr.finish_job(db, 22) == 2 and [r["status"] for r in db.rows("SELECT status FROM stu_ember_browse_writes WHERE job_id=22 ORDER BY id")]
          == ["expired", "unclear"], "at the end of a job nothing stays open, a running action is unclear")
    for job_id, kind, status_now in ((30, "site", "granted"), (30, "commit", "confirmed"), (30, "commit", "asked"), (30, "commit", "running"),
                                     (30, "commit", "done")):
        db.db.execute("INSERT INTO stu_ember_browse_writes (job_id, user_id, kind, origin, run_key, action, label, status, confirm_hash, expires_at) "
                      "VALUES (?, 5, ?, 'https://forum.example', 'old-run', 'send', 'an max@example.org', ?, 'h', datetime('now', '+60 seconds'))",
                      (job_id, kind, status_now))
    db.db.execute("INSERT INTO stu_ember_browse_writes (job_id, user_id, kind, origin, run_key, status, expires_at) "
                  "VALUES (31, 5, 'site', 'https://forum.example', ?, 'granted', datetime('now', '+60 seconds'))", (RUN,))
    check(wr.recover(db, RUN, LOG.append) == 4, "a restart ends four requests of the earlier run")
    check([r["status"] for r in db.rows("SELECT status FROM stu_ember_browse_writes WHERE job_id=30 ORDER BY id")]
          == ["expired", "expired", "expired", "unclear", "done"]
          and db.rows("SELECT confirm_hash FROM stu_ember_browse_writes WHERE job_id=30 AND confirm_hash IS NOT NULL") == [
              {"confirm_hash": "h"}]
          and status(db.one("SELECT id FROM stu_ember_browse_writes WHERE job_id=31")["id"]) == "granted",
          "after a restart: confirmed codes are void, a running action is unclear and never repeated, the current run untouched")
    check(events(30) == ["commit_unclear"] and db.one("SELECT detail FROM stu_ember_browse_write_log WHERE job_id=30")["detail"]
          == "send: an [E-Mail]", "the unclear action is in the person's log, without the address")

    everything = json.dumps(db.rows("SELECT * FROM stu_ember_browse_writes")) + json.dumps(db.rows("SELECT * FROM stu_ember_browse_write_log")) + "\n".join(LOG)
    check(not any(value in everything for value in ("Danke für", "sieben", "SECRET", "C" * 43, "D" * 43)),
          "no value, query string or code in the tables or the worker's log")

    # --- 0.9.74: only the opted-in, active personal TCI on the human turn's exact HTTPS origin.
    # This fixture is added after the original cases so their receipt IDs and assertions stay unchanged.
    db.db.executescript("""
      ALTER TABLE stu_ember_browse_jobs ADD COLUMN trigger_message_id INTEGER;
      ALTER TABLE stu_ember_browse_jobs ADD COLUMN trigger_user_id INTEGER;
      CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY,user_id INTEGER,personal_tci_id TEXT);
      CREATE TABLE stu_personal_tcis (id TEXT PRIMARY KEY,user_id INTEGER,status TEXT);
      CREATE TABLE stu_personal_tci_rights (tci_id TEXT,user_id INTEGER,tool TEXT,level TEXT);
      CREATE TABLE stu_users (id INTEGER PRIMARY KEY,is_guest INTEGER);
      CREATE TABLE stu_characters (id TEXT PRIMARY KEY,user_id INTEGER);
      CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY,session_id TEXT,user_id INTEGER,channel TEXT,
        alliance_id INTEGER,deleted_at TEXT,reply_to_id INTEGER,character_id TEXT,message TEXT);
      CREATE TABLE stu_app_settings (k TEXT PRIMARY KEY,value TEXT);
      INSERT INTO stu_console_sessions VALUES ('chat-0001',5,'tci_test');
      INSERT INTO stu_personal_tcis VALUES ('tci_test',5,'active');
      INSERT INTO stu_users VALUES (5,0);
      INSERT INTO stu_characters VALUES ('operator',5);
      INSERT INTO stu_personal_tci_rights VALUES ('tci_test',5,'browse_write','allow');
      INSERT INTO stu_chat_messages VALUES (900,'chat-0001',5,'console',NULL,NULL,NULL,'operator',
        'Fill the form at https://forum.example/form.');
    """)
    check(wr.explicit_https_origins("Fill https://forum.example/form. https://other.example:8443/path "
                                   "http://insecure.example https://user@fake.example") ==
          {"https://forum.example", "https://other.example:8443"}, "exact HTTPS origins from the actual human text")
    auto = make_job(80)
    db.db.execute("UPDATE stu_ember_browse_jobs SET trigger_message_id=900,trigger_user_id=5 WHERE id=80")
    tick_before = person.ticks
    check(auto.site(URL) and auto.draft_ok(URL) and closed(80) and person.ticks == tick_before,
          "opted-in exact origin obtains draft access without a pause")
    check(events(80) == ["site_auto_granted"] and not auto.draft_ok("https://forum.example.evil/")
          and not auto.auto_site("https://other.example/") and not auto.auto_site("http://forum.example/"),
          "audit notes the auto permission, but no other origin or scheme is authorized")
    # Even here, outgoing effects keep the actual one-time confirmation.
    before_ran = len(ran)
    person.plan = [lambda: sim_deny(80)]
    check(auto.commit(URL,"send","Antwort senden",FIELDS,perform(),same_page()) == "denied"
          and len(ran) == before_ran and "commit_asked" in events(80), "automatic draft never authorizes submission")
    db.db.execute("UPDATE stu_personal_tci_rights SET level='ask' WHERE tool='browse_write'")
    check(not auto.draft_ok(URL) and not auto.auto_site(URL), "downgrading withdraws existing automatic grant")
    db.db.execute("UPDATE stu_personal_tci_rights SET level='allow' WHERE tool='browse_write'")
    for sql, restore, why in [
        ("UPDATE stu_personal_tcis SET status='paused'", "UPDATE stu_personal_tcis SET status='active'", "paused TCI"),
        ("UPDATE stu_console_sessions SET personal_tci_id=NULL", "UPDATE stu_console_sessions SET personal_tci_id='tci_test'", "Mara chat"),
        ("UPDATE stu_chat_messages SET character_id='tci_test'", "UPDATE stu_chat_messages SET character_id='operator'", "assistant text"),
        ("UPDATE stu_chat_messages SET deleted_at='gone'", "UPDATE stu_chat_messages SET deleted_at=NULL", "deleted turn"),
        ("UPDATE stu_chat_messages SET user_id=6", "UPDATE stu_chat_messages SET user_id=5", "other account turn"),
        ("UPDATE stu_chat_messages SET session_id='different'", "UPDATE stu_chat_messages SET session_id='chat-0001'", "other chat"),
        ("UPDATE stu_ember_browse_jobs SET trigger_user_id=6 WHERE id=80", "UPDATE stu_ember_browse_jobs SET trigger_user_id=5 WHERE id=80", "other trigger account"),
        ("UPDATE stu_users SET is_guest=1", "UPDATE stu_users SET is_guest=0", "guest"),
        ("INSERT INTO stu_app_settings VALUES ('personal_tci','{\"version\":1,\"enabled\":false}')", "DELETE FROM stu_app_settings", "owner disabled"),
        ("INSERT INTO stu_personal_tci_rights VALUES ('tci_test',5,'browse','deny')", "DELETE FROM stu_personal_tci_rights WHERE tool='browse'", "browser denied"),
    ]:
        db.db.execute(sql)
        check(not auto.draft_ok(URL) and not auto.auto_site(URL), why + " must not get automatic draft access")
        db.db.execute(restore)
    db.db.execute("UPDATE stu_ember_browse_jobs SET write_scope=NULL WHERE id=80")
    check(not auto.draft_ok(URL) and not auto.auto_site(URL), "stop immediately revokes auto writing")
    check(len(ran) == before_ran, "no additional external action was performed")

    # ------------------------------------------------------------------------- Part 3
    if php_ok:
        child_db = FakeDb(str(tmp / "php.sqlite"))
        endpoint_src = (ROOT / "api" / "console_browse_write.php").read_text(encoding="utf-8")
        block = ("define('STU_CHAT_LIB', 1);\nrequire __DIR__ . '/chat.php';\nrequire_once __DIR__ . '/browse_handoff.php';\n"
                 "require_once __DIR__ . '/browse_write.php';\n")
        check(endpoint_src.count(block) == 1, "console_browse_write.php loads its libraries as expected")
        endpoint = tmp / "console_browse_write.php"
        endpoint.write_text(endpoint_src.replace(block, ""), encoding="utf-8")
        error_log = tmp / "error.log"
        error_log.write_text("", encoding="utf-8")

        def php_decide(job_id, decision):
            job = child_db.one("SELECT wait_seq, wait_info FROM stu_ember_browse_jobs WHERE id=?", job_id)
            info = json.loads(job["wait_info"])
            case = {"method": "POST", "csrf": True, "uid": 5, "allowed": [5], "db": str(tmp / "php.sqlite"), "log": str(error_log),
                    "endpoint": str(endpoint), "body": {"session_id": "chat-0001", "job_id": job_id, "seq": job["wait_seq"],
                                                       "write_id": info["id"], "decision": decision}}
            (tmp / "case.json").write_text(json.dumps(case), encoding="utf-8")
            out = subprocess.run([php, str(ROOT / "scripts" / "browse-write-selftest.php"), "--child", str(tmp / "case.json")],
                                 capture_output=True, text=True, timeout=60)
            answer = json.loads(out.stdout or "{}")
            check(out.returncode == 0 and answer.get("status") == 200, f"PHP {decision}: {out.stdout[-300:]} {out.stderr[-300:]}")

        child_db.db.execute("INSERT INTO stu_ember_browse_jobs (id, status, channel, recipient_uid, session_id, write_scope, wait_seq) "
                            "VALUES (40, 'running', 'console', 5, 'chat-0001', 'write', 0)")
        job = child_db.one("SELECT * FROM stu_ember_browse_jobs WHERE id=40")
        real = wr.WriteGate(child_db, job, w.DbHandoff(child_db, CFG, job, LOG.append), w.WRITE_RUN_KEY, log=LOG.append,
                            clock=lambda: Clock.t, sleep=person.sleep, ask_seconds=60)
        person.plan = [lambda: php_decide(40, "allow")]
        check(real.site(URL, "Forum") is True, "PHP allows the site, the worker sees it")
        ran.clear()
        person.plan = [lambda: php_decide(40, "confirm")]
        check(real.commit(URL, "send", "Antwort senden", FIELDS, perform(), same_page()) == "done" and ran == ["done"],
              "PHP seals the one-time code, the worker opens it with the key of the pause and runs the action once")
        person.plan = [lambda: php_decide(40, "deny")]
        check(real.commit(URL, "send", "Antwort senden", {"Text": "noch eine"}, perform(), same_page(fields={"Text": "noch eine"})) == "denied"
              and ran == ["done"], "PHP declines, nothing runs")
        check([r["event"] for r in child_db.rows("SELECT event FROM stu_ember_browse_write_log WHERE job_id=40 ORDER BY id")]
              == ["site_asked", "site_granted", "commit_asked", "commit_confirmed", "commit_done", "commit_asked", "commit_denied"],
              "one log from both halves")
        check(error_log.read_text(encoding="utf-8").strip() == "", "PHP logged no error")
        php_line = "real PHP endpoint round trip"
    else:
        php_line = "PHP endpoint round trip skipped (no PHP with pdo_sqlite and sodium here)"
finally:
    shutil.rmtree(tmp, ignore_errors=True)

print(f"CoreAI browse write (worker): actions, fingerprint, card, answers, {parity}; gate: write jobs only, site asked once and "
      f"revoked when Mara leaves it, action confirmed with a sealed one-time code and run once, deny, stop, changed page, wrong or late "
      f"code, other pause or person, unclear never repeated, restart and job end, log without values; {php_line} OK")
