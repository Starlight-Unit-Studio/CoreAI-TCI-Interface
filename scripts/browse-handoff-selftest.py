#!/usr/bin/env python3
"""CoreAI 0.8.56: the person takes over Mara's browser (login card, "Aktion erforderlich").

Part 1 (always): sealing between PHP and the worker (a real round trip through PHP when PHP with
sodium is installed), what an input may be, the vault that blacks out the person's values, the
Core's login action and the patterns for login links and login pages.

Part 2 (when Playwright is installed): real runs in Chromium against local test pages with a
simulated Core and a simulated person. Mara opens the login herself, the login card shows the
site's fields, the person's values go only into the page (the Core, the status lines, the steps
and the result show them blacked out, the pictures cover the fields), a CAPTCHA and a code are
solved by the person with clicks, text and keys, a skipped login is not asked again, a sign-up is
not a login, a login box on an ordinary page does not stop Mara, a pause that nobody answers ends.
"""

import http.server
import importlib.util
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import threading
import time
import types
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / "tools"


def fail(why):
    print(f"Browse handoff FAIL: {why}", file=sys.stderr)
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
if not have("cryptography"):
    if os.environ.get("COREAI_BROWSE_LIVE", "").strip() == "1":
        fail("COREAI_BROWSE_LIVE=1 but the Python package cryptography is missing (tools/requirements-browse.txt)")
    print("CoreAI browse handoff: skipped here (Python package cryptography is not installed)")
    sys.exit(0)

sys.path.insert(0, str(TOOLS))
import coreai_browse_handoff as h  # noqa: E402

# ----------------------------------------------------------------------------- Teil 1

key = h.PauseKey(41, 3)
check(len(h.b64url_decode(key.public)) == 32, "a 32 byte X25519 public key")
sealed = h.seal_for_test(key.public, json.dumps({"text": "Geheim 42 €"}), 41, 3)
check(sealed.startswith("h1:") and "Geheim" not in sealed, "sealed value carries no plain text")
check(key.open(sealed) == json.dumps({"text": "Geheim 42 €"}), "the worker opens a value sealed for its pause")
check(h.PauseKey(41, 3).open(sealed) is None, "another key (a later pause, a restarted worker) cannot open it")
check(key.open(h.seal_for_test(key.public, "x", 41, 4)) is None and key.open(h.seal_for_test(key.public, "x", 42, 3)) is None,
      "bound to its job and its pause")
raw = bytearray(__import__("base64").b64decode(sealed[3:]))
raw[-1] ^= 1
check(key.open("h1:" + __import__("base64").b64encode(bytes(raw)).decode()) is None, "a changed byte is refused")
check(key.open("s1:abc") is None and key.open("h1:!!") is None and key.open(None) is None, "garbage")
key.close()
check(key.open(sealed) is None, "a closed key opens nothing")

# PHP seals, Python opens (the real pair). Skipped only where PHP or sodium is missing.
php = shutil.which("php")
php_ok = False
if php:
    probe = subprocess.run([php, "-r", "exit(function_exists('sodium_crypto_scalarmult') ? 0 : 1);"], capture_output=True)
    php_ok = probe.returncode == 0
if php_ok:
    key = h.PauseKey(7, 2)
    code = ("require $argv[1]; echo coreui_browse_handoff_seal($argv[2], $argv[3], 7, 2);")
    plain = json.dumps({"fields": {"1": "max@example.org", "2": "Pässwört ✓ 42"}}, ensure_ascii=False)
    out = subprocess.run([php, "-r", code, str(ROOT / "api" / "browse_handoff.php"), plain, key.public],
                         capture_output=True, text=True, timeout=30)
    check(out.returncode == 0 and out.stdout.startswith("h1:"), f"PHP seals: {out.stderr[-300:]}")
    check(key.open(out.stdout) == plain, "PHP seals with sodium and OpenSSL, the worker opens with cryptography")
    event = h.parse_event("login", out.stdout, key)
    check(event == {"kind": "login", "fields": {"1": "max@example.org", "2": "Pässwört ✓ 42"}, "remember": False}, f"login event: {event}")
    check(h.parse_event("login", out.stdout, h.PauseKey(7, 3)) is None, "PHP value for pause 2 is useless in pause 3")
    bad = subprocess.run([php, "-r", code, str(ROOT / "api" / "browse_handoff.php"), "x", "AAAA"],
                         capture_output=True, text=True, timeout=30)
    check(bad.returncode != 0 and "browse_handoff_key" in bad.stderr + bad.stdout, "PHP refuses a broken worker key")
    key.close()
    php_line = "PHP round trip"
else:
    php_line = "PHP round trip skipped (no PHP with sodium here)"

# What an input may be.
key = h.PauseKey(1, 1)
seal = lambda value: h.seal_for_test(key.public, json.dumps(value), 1, 1)  # noqa: E731
check(h.parse_event("click", '{"x":0.5,"y":0.25}', key) == {"kind": "click", "x": 0.5, "y": 0.25}, "click")
check(h.parse_event("click", '{"x":1.2,"y":0.25}', key) is None and h.parse_event("click", '{"x":"a"}', key) is None
      and h.parse_event("click", '{"x":NaN,"y":0}', key) is None, "click outside the picture or no number")
check(h.parse_event("scroll", '{"dy":-600}', key) == {"kind": "scroll", "dy": -600}
      and h.parse_event("scroll", '{"dy":99999}', key) is None, "scroll within bounds")
check(h.parse_event("key", '{"key":"Enter"}', key) == {"kind": "key", "key": "Enter"}
      and h.parse_event("key", '{"key":"Control+A"}', key) is None and h.parse_event("key", '{"key":"F12"}', key) is None,
      "only listed keys")
check(h.parse_event("text", seal({"text": "123456"}), key) == {"kind": "text", "text": "123456"}, "sealed text")
check(h.parse_event("text", '{"text":"123456"}', key) is None, "text that is not sealed is refused")
check(h.parse_event("text", seal({"text": "x" * 201}), key) is None and h.parse_event("text", seal({"text": ""}), key) is None,
      "text length")
check(h.parse_event("login", seal({"fields": {"1": "a", "2": "b"}}), key) == {"kind": "login", "fields": {"1": "a", "2": "b"}, "remember": False},
      "sealed login")
# 0.8.57: "Angemeldet bleiben" travels inside the sealed login and plainly with the end of a takeover; only true counts.
check(h.parse_event("login", seal({"fields": {"1": "a"}, "remember": True}), key) == {"kind": "login", "fields": {"1": "a"}, "remember": True}
      and h.parse_event("login", seal({"fields": {"1": "a"}, "remember": "true"}), key)["remember"] is False
      and h.parse_event("login", seal({"fields": {"1": "a"}, "remember": 1}), key)["remember"] is False, "keeping a login")
check(h.parse_event("login", seal({"fields": {"0": "a"}}), key) is None
      and h.parse_event("login", seal({"fields": {str(i): "a" for i in range(1, 8)}}), key) is None
      and h.parse_event("login", seal({"fields": {"1": "x" * 513}}), key) is None
      and h.parse_event("login", seal({"fields": {"1": 5}}), key) is None, "login field names, count, length, type")
check(h.parse_event("done", "", key) == {"kind": "done", "remember": False} and h.parse_event("skip", None, key) == {"kind": "skip"}
      and h.parse_event("takeover", "{}", key) == {"kind": "takeover"}, "done, skip, takeover")
check(h.parse_event("done", '{"remember":true}', key) == {"kind": "done", "remember": True}
      and h.parse_event("done", '{"remember":"yes"}', key) == {"kind": "done", "remember": False}
      and h.parse_event("done", "not json", key) == {"kind": "done", "remember": False}
      and h.parse_event("done", "[true]", key) == {"kind": "done", "remember": False}
      and h.parse_event("takeover", '{"remember":true}', key) == {"kind": "takeover"}, "keeping the end of a takeover")
check(h.parse_event("eval", "{}", key) is None and h.parse_event("", "{}", key) is None, "unknown kinds")

# The vault.
vault = h.SecretVault()
vault.add("Max@Example.org")
vault.add("Geheim-Passwort-42")
vault.add("ab")
check(vault.active and vault.redact("Willkommen max@example.org! Passwort: Geheim-Passwort-42.")
      == "Willkommen •••! Passwort: •••.", "values are blacked out, the e-mail without regard to case")
check(vault.redact("ab ist kurz") == "ab ist kurz", "very short values do not wreck ordinary words")
check(vault.contains("xx max@example.org") and not vault.contains("nichts"), "contains")
check(vault.redact(None) == "" and vault.redact(42) == "42", "any value")
vault.clear()
check(not vault.active and vault.redact("max@example.org") == "max@example.org", "cleared at the end of the job")

# ----------------------------------------------------------------------------- worker

LIVE_MODE = os.environ.get("COREAI_BROWSE_LIVE", "").strip()
LIVE = have("playwright") and have("requests") and have("pymysql")
if LIVE_MODE == "1" and not LIVE:
    fail("COREAI_BROWSE_LIVE=1 but Playwright, requests or PyMySQL is missing")
if LIVE_MODE == "0":
    LIVE = False
if not LIVE:
    if not have("pymysql"):
        sys.modules["pymysql"] = types.ModuleType("pymysql")
    if not have("requests"):
        req = types.ModuleType("requests")
        req.exceptions = types.SimpleNamespace(ReadTimeout=type("ReadTimeout", (Exception,), {}),
                                               ConnectTimeout=type("ConnectTimeout", (Exception,), {}),
                                               ConnectionError=type("ConnectionError", (Exception,), {}))
        sys.modules["requests"] = req
    if not have("playwright"):
        pw = types.ModuleType("playwright")
        sync = types.ModuleType("playwright.sync_api")
        sync.sync_playwright = None
        sync.TimeoutError = type("TimeoutError", (Exception,), {})
        sys.modules["playwright"] = pw
        sys.modules["playwright.sync_api"] = sync

spec = importlib.util.spec_from_file_location("ember_browse_worker", TOOLS / "ember_browse_worker.py")
w = importlib.util.module_from_spec(spec)
spec.loader.exec_module(w)

with_login, without = w.action_system(True, login_enabled=True), w.action_system(True)
check('{"action":"login"}' in with_login and "du siehst und tippst nie Zugangsdaten" in with_login
      and "Niemals selbst anmelden (dafuer gibt es login)" in with_login, "the Core may ask for a login in the private chat")
check('"action":"login"' not in without and "Niemals anmelden, registrieren" in without, "elsewhere logins stay off")
check(all(w.LOGIN_WORD_RE.search(n) for n in ("Anmelden", "Jetzt anmelden", "Log in", "Login", "Sign in", "Einloggen"))
      and not any(w.LOGIN_WORD_RE.search(n) for n in ("Login / Registrieren", "Anmelden und kaufen", "Abmelden",
                                                      "Newsletter anmelden?", "Registrieren")),
      "a login link opens the login; combined or other words do not")
check(w.wait_label(10) == "10 Sekunden" and w.wait_label(60) == "1 Minute" and w.wait_label(600) == "10 Minuten"
      and w.wait_label(90) == "90 Sekunden", "waiting time in words")
check(all(w.LOGIN_PATH_RE.search(p) for p in ("/login", "/accounts/login/", "/signin", "/de/anmelden", "/auth/x"))
      and not any(w.LOGIN_PATH_RE.search(p) for p in ("/blog/login-tipps-artikel-xyz", "/authors", "/sessions-musik")),
      "login pages by their path")
check(w.HANDOFF_MAX_PAUSES == 4, "at most four pauses per job")

# The pause in the database (DbHandoff): card, key, Core lock, inputs of exactly this pause and person.
class FakeDb:
    """MariaDB stand-in on SQLite for the statements of DbHandoff; GET_LOCK and RELEASE_LOCK are recorded."""

    def __init__(self):
        self.db = sqlite3.connect(":memory:", isolation_level=None)
        self.db.row_factory = sqlite3.Row
        self.db.executescript(
            "CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, wait_kind TEXT, wait_info TEXT, wait_key TEXT,"
            " wait_until TEXT, wait_seq INTEGER NOT NULL DEFAULT 0);"
            "CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER, user_id INTEGER,"
            " wait_seq INTEGER, kind TEXT, payload TEXT);")
        self.locks = []
        self.busy = 0  # GET_LOCK answers 0 this many times first (the chat uses the Core)

    def cursor(self):
        return FakeCursor(self)

    def count(self, sql, *args):
        return self.db.execute(sql, args).fetchone()[0]


class FakeCursor:
    def __init__(self, owner):
        self.owner = owner
        self.rows = []

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def execute(self, sql, params=()):
        if sql.startswith("SELECT GET_LOCK("):
            self.owner.locks.append(("get", params[0]))
            self.rows = [{"got": 0 if self.owner.busy > 0 else 1}]
            self.owner.busy -= 1
            return
        if sql.startswith("SELECT RELEASE_LOCK("):
            self.owner.locks.append(("release", params[0]))
            self.rows = [{"released": 1}]
            return
        sql = sql.replace("DATE_ADD(NOW(), INTERVAL %s SECOND)", "datetime('now', '+' || %s || ' seconds')").replace("%s", "?")
        cur = self.owner.db.execute(sql, params)
        self.rows = [dict(row) for row in cur.fetchall()] if cur.description else []

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)


db = FakeDb()
db.db.execute("INSERT INTO stu_ember_browse_jobs (id, wait_seq) VALUES (41, 0)")
lines = []
lock_cfg = {"STU_EMBER_LOCK_NAMESPACE": "test"}
check(not w.DbHandoff(db, lock_cfg, {"id": 41, "channel": "alliance", "recipient_uid": 5}, lines.append).available()
      and not w.DbHandoff(db, lock_cfg, {"id": 41, "channel": "console", "recipient_uid": 0}, lines.append).available(),
      "only a chat job of a person can pause")
io = w.DbHandoff(db, lock_cfg, {"id": 41, "channel": "console", "recipient_uid": 5}, lines.append)
check(io.available(), "a chat job of a person can pause")
db.db.execute("INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (41, 5, 0, 'skip', '{}')")
io.begin("login", {"host": "konto.example", "fields": [{"n": "1", "type": "email"}]}, 600)
row = dict(db.db.execute("SELECT * FROM stu_ember_browse_jobs WHERE id=41").fetchone())
check(row["wait_kind"] == "login" and row["wait_seq"] == 1 and row["wait_key"] == io.key.public and row["wait_until"]
      and json.loads(row["wait_info"])["host"] == "konto.example", "the card, the key and the end of the pause are published")
check(db.locks == [("release", "test:global_ollama")], "the Core is free while Mara waits: " + repr(db.locks))
check(db.count("SELECT COUNT(*) FROM stu_ember_browse_inputs") == 0, "a new pause starts without old inputs")


def put(uid, seq, kind, payload):
    db.db.execute("INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (41, ?, ?, ?, ?)",
                  (uid, seq, kind, payload))


put(5, 1, "login", h.seal_for_test(io.key.public, json.dumps({"fields": {"1": "max@example.org"}}), 41, 1))
put(6, 1, "skip", "{}")
put(5, 0, "skip", "{}")
put(5, 1, "login", h.seal_for_test(io.key.public, json.dumps({"fields": {"1": "x@example.org"}}), 41, 2))
put(5, 1, "text", '{"text":"plain"}')
put(5, 1, "click", '{"x":0.5,"y":0.5}')
events = io.poll()
check(events == [{"kind": "login", "fields": {"1": "max@example.org"}, "remember": False}, {"kind": "click", "x": 0.5, "y": 0.5}],
      "only this person's inputs of this pause, sealed where needed: " + repr(events))
check(db.count("SELECT COUNT(*) FROM stu_ember_browse_inputs") == 0, "every row read is deleted at once")
io.switch("takeover", {"host": "konto.example", "reason": "person"})
check(db.count("SELECT COUNT(*) FROM stu_ember_browse_jobs WHERE wait_kind='takeover'") == 1, "the card switches to steering")
put(5, 1, "skip", "{}")
waited = []
db.busy = 2
io.end(on_wait=lambda: waited.append(1))
row = dict(db.db.execute("SELECT * FROM stu_ember_browse_jobs WHERE id=41").fetchone())
check(row["wait_kind"] is None and row["wait_key"] is None and row["wait_info"] is None and row["wait_until"] is None
      and row["wait_seq"] == 1, "the card is gone, the number of the pause stays")
check(db.count("SELECT COUNT(*) FROM stu_ember_browse_inputs") == 0 and io.key is None, "inputs and key are gone")
check([kind for kind, _ in db.locks] == ["release", "get", "get", "get"] and waited == [1],
      "Mara takes her Core back and says once that she waits while a chat uses it: " + repr(db.locks))
again = w.DbHandoff(db, lock_cfg, {"id": 41, "channel": "console", "recipient_uid": 5, "wait_seq": 0}, lines.append)
check(again.available(), "a restarted job finds the table")
again.begin("verify", {}, 60)
check(again.seq == 2 and db.count("SELECT wait_seq FROM stu_ember_browse_jobs WHERE id=41") == 2,
      "a restarted job counts its pauses on, so an old value cannot fit a new pause")
again.end()
check(not any("max@example.org" in line for line in lines), "the log has no value")

if not LIVE:
    print(f"CoreAI browse handoff (rules): sealing, {php_line}, inputs, vault, login action, the pause in the database OK; "
          "live part skipped (no Playwright or COREAI_BROWSE_LIVE=0)")
    sys.exit(0)

# ----------------------------------------------------------------------------- Teil 2

EMAIL, PASSWORD, CODE = "max@example.org", "Geheim-Passwort-42", "735915"
SEEN = {"session": [], "ok": [], "posts": 0}
PAGES = {
    "/konto": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Spielerkonto</title></head>
<body><header><a href="/login">Anmelden</a></header><main><h1>Dein Konto</h1>
<p>Melde dich an, um deinen Punktestand zu sehen.</p></main></body></html>""",
    "/login": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Anmeldung</title></head><body><main>
<h1>Anmeldung</h1><form action="/session" method="post">
<label for="u">E-Mail-Adresse</label><input id="u" name="u" type="email" autocomplete="username">
<label for="p">Passwort</label><input id="p" name="p" type="password" autocomplete="current-password">
<label><input type="checkbox" name="bleiben"> Angemeldet bleiben</label>
<button type="submit">Einloggen</button></form></main></body></html>""",
    "/registrieren": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Konto erstellen</title></head><body><main>
<form action="/neu" method="post"><label for="e">E-Mail</label><input id="e" type="email" autocomplete="email">
<label for="a">Passwort</label><input id="a" type="password" autocomplete="new-password">
<label for="b">Passwort wiederholen</label><input id="b" type="password" autocomplete="new-password">
<button type="submit">Konto erstellen</button></form></main></body></html>""",
    "/forum": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Forum</title></head><body>
<aside><form action="/session" method="post"><label>Name <input name="n"></label>
<label>Passwort <input type="password" name="p"></label><button>Login</button></form></aside>
<main><h1>Nebelfalke: Regeln</h1><p>Der Nebelfalke wird mit zwei bis vier Personen gespielt.</p></main></body></html>""",
    "/check": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Sicherheitsprüfung</title></head><body><main>
<h1>Bitte bestätige, dass du ein Mensch bist</h1>
<div class="h-captcha" data-sitekey="test" style="width:300px;height:80px;border:1px solid #888">
<button id="human" style="margin:20px;width:220px;height:36px" onclick="location.href='/ok?via=captcha'">Ich bin ein Mensch</button></div>
</main></body></html>""",
    "/code": """<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Bestätigung</title></head><body><main>
<h1>Gib den Code aus der SMS ein</h1><form action="/ok" method="get">
<label for="c">Bestätigungscode</label><input id="c" name="code" autocomplete="one-time-code" inputmode="numeric"
 style="width:260px;height:40px;font-size:24px"><button type="submit">Bestätigen</button></form></main></body></html>""",
}


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, body, status=200, headers=None):
        data = body.encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        path, _, query = self.path.partition("?")
        if path == "/ok":
            SEEN["ok"].append(query)
            return self.reply("<!doctype html><title>Danke</title><main><h1>Geprüft</h1><p>Weiter geht's.</p></main>")
        if path == "/innen":
            if "anmeldung=1" not in (self.headers.get("Cookie") or ""):
                return self.reply("", 303, {"Location": "/login"})
            return self.reply(f"""<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Dein Konto</title></head>
<body><main><h1>Willkommen {EMAIL}</h1><p>Dein Punktestand: 17 Punkte.</p>
<label for="s">Suche</label><input id="s" value="{EMAIL}" style="width:420px;height:40px"></main></body></html>""")
        if path == "/mitglieder":
            return self.reply("", 302, {"Location": "/login?next=/mitglieder"})
        self.reply(PAGES.get(path, "<!doctype html><title>404</title><p>nicht da</p>"))

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length).decode("utf-8")
        if self.path.startswith("/session"):
            SEEN["session"].append(body)
            return self.reply("", 303, {"Location": "/innen", "Set-Cookie": "anmeldung=1; Path=/"})
        SEEN["posts"] += 1
        self.reply("gesendet")


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
BASE = f"http://127.0.0.1:{server.server_address[1]}"


class Person:
    """Simulated person: one list of inputs per pause (empty list: nobody answers)."""

    def __init__(self, *answers):
        self.answers = [list(a) for a in answers]
        self.pauses = []
        self.ended = 0
        self.current = []

    def available(self):
        return True

    def begin(self, kind, info, seconds):
        self.pauses.append({"kind": kind, "info": json.loads(json.dumps(info)), "seconds": seconds})
        self.current = self.answers.pop(0) if self.answers else []

    def switch(self, kind, info):
        self.pauses[-1]["switched"] = kind

    def poll(self):
        if not self.current:
            return []
        item = self.current.pop(0)
        return [item(self.pauses[-1]) if callable(item) else item]

    def end(self, on_wait=None):
        self.ended += 1


def run(script, person, start, cfg_over=None, max_steps=None):
    prompts, systems, said, frames = [], [], [], []

    def fake_action(cfg_, user_msg, log=None, system=None):
        prompts.append(user_msg)
        systems.append(system or "")
        return json.dumps(script[min(len(prompts), len(script)) - 1](user_msg))

    w.browse_action_call = fake_action
    w.searxng_search = lambda cfg_, q, log=None, **_kw: []
    logs = []
    cfg = dict(w.DEFAULTS, STU_EMBER_BROWSE_ALLOW_PRIVATE="1", STU_EMBER_BROWSE_MIN_SOURCES="1",
               STU_EMBER_BROWSE_CHECK_WAIT_MS="200", STU_EMBER_BROWSE_TAKEOVER_FRAME_MS="250",
               STU_EMBER_BROWSE_SCREENSHOT_DIR=str(Path(os.environ.get("TMPDIR", "/tmp")) / "coreai-handoff-selftest"))
    cfg.update(cfg_over or {})
    vault = h.SecretVault()
    job = {"id": 9, "goal": "Wie viele Punkte habe ich im Spielerkonto?", "max_steps": max_steps or len(script),
           "start_url": start}
    result = w.run_browse(cfg, job, logs.append,
                          push_frame=lambda *a: frames.append({"b64": a[1], "url": a[6], "label": a[7]}),
                          say=lambda text, kind="step": said.append((kind, text)),
                          handoff_io=person, vault=vault)
    return result, prompts, systems, said, frames, logs, vault


def mask_share(b64):
    """Share of the picture in the mask colour (#14213a), read in Chromium (no extra package)."""
    from playwright.sync_api import sync_playwright
    with sync_playwright() as pw:
        browser = pw.chromium.launch(headless=True, args=["--no-sandbox"])
        page = browser.new_page()
        share = page.evaluate("""async (src) => {
          const img = new Image(); img.src = src; await img.decode();
          const c = document.createElement('canvas'); c.width = img.width; c.height = img.height;
          const g = c.getContext('2d'); g.drawImage(img, 0, 0);
          const d = g.getImageData(0, 0, c.width, c.height).data; let hit = 0;
          for (let i = 0; i < d.length; i += 4) {
            if (Math.abs(d[i] - 20) < 14 && Math.abs(d[i + 1] - 33) < 14 && Math.abs(d[i + 2] - 58) < 14) hit++;
          }
          return hit / (d.length / 4);
        }""", "data:image/jpeg;base64," + b64)
        browser.close()
    return share


def everything(prompts, said, logs, result, frames):
    summary, steps, _, sources, notes = result
    return "\n".join([*prompts, *(t for _, t in said), *logs, summary, *steps, *sources,
                      *(json.dumps(n, ensure_ascii=False) for n in notes), *(f["url"] + f["label"] for f in frames)])


# 1. Mara wants the account page; the person logs in with the login card.
login = {"kind": "login", "fields": {"1": EMAIL, "2": PASSWORD}}
person = Person([login])
script = [
    lambda p: {"action": "login"},
    lambda p: {"action": "done", "summary": f"Im Konto von {EMAIL}: 17 Punkte."},
]
result, prompts, systems, said, frames, logs, vault = run(script, person, BASE + "/konto", max_steps=4)
summary, steps, _, sources, _ = result
check(len(person.pauses) == 1 and person.pauses[0]["kind"] == "login" and person.ended == 1,
      f"one login pause: {person.pauses} steps={steps}")
info = person.pauses[0]["info"]
check(info["host"] == "127.0.0.1" and [(f["n"], f["type"]) for f in info["fields"]] == [("1", "email"), ("2", "password")]
      and info["fields"][0]["label"] == "E-Mail-Adresse" and info["fields"][1]["label"] == "Passwort",
      f"the card shows the site's fields with their labels: {info}")
check(len(SEEN["session"]) == 1 and "u=max%40example.org" in SEEN["session"][0] and f"p={PASSWORD}" in SEEN["session"][0],
      f"the values went into the page and the form was sent: {SEEN['session']}")
check(any("anmelde-link geoeffnet" in s for s in steps) and any("person login/login -> submitted" in s for s in steps),
      f"Mara opened the login herself, the person logged in: {steps}")
check(("step", "Anmeldeformular übermittelt ✓") in said and ("step", "Mara braucht eine Anmeldung bei 127.0.0.1") in said,
      f"status lines: {said}")
check("17 Punkte" in prompts[-1] and "Willkommen •••" in prompts[-1], "after the login the Core reads the page, values blacked out")
blob = everything(prompts, said, logs, result, frames)
check(EMAIL not in blob and PASSWORD not in blob and EMAIL.upper() not in blob.upper(),
      "no value of the person in what the Core read, the status, the log, the steps, sources or the result")
check(summary == "Im Konto von •••: 17 Punkte.", f"result blacked out: {summary!r}")
check('{"action":"login"}' in systems[0], "the Core was offered the login action")
after = [f for f in frames if f["b64"] and "/innen" in f["url"]]
check(after and mask_share(after[-1]["b64"]) > 0.004, "pictures after the login cover the field that shows the e-mail")
check(mask_share(next(f for f in frames if f["b64"])["b64"]) < 0.001, "pictures before any value are not covered")
check(vault.active, "the vault holds the values until the job ends (process_job clears it)")

# 2. A redirect to a login page stops Mara even without her asking; skipping is final for the site.
person = Person([{"kind": "skip"}])
script = [lambda p: {"action": "login"}, lambda p: {"action": "done", "summary": "Ohne Konto nichts zu sehen."}]
result, prompts, _, said, _, _, _ = run(script, person, BASE + "/mitglieder", max_steps=4)
check(len(person.pauses) == 1 and person.pauses[0]["kind"] == "login", f"login wall: {person.pauses}")
check(any("-> skip" in s for s in result[1]) and ("step", "Mara macht ohne Anmeldung weiter") in said
      and len(SEEN["session"]) == 1, f"skip: nothing sent, Mara goes on: {result[1]}")
check(any("keine anmeldung gefunden" in s or "login -> anmeldung durch die person" in s for s in result[1]),
      f"after a skip the same site is not asked again: {result[1]}")

# 3. The person switches from the card to steering and gives control back.
person = Person([{"kind": "takeover"}, {"kind": "done"}])
script = [lambda p: {"action": "done", "summary": "Seite gesehen."}]
result, _, _, said, _, _, _ = run(script, person, BASE + "/login?next=/x", max_steps=3)
check(person.pauses and person.pauses[0].get("switched") == "takeover"
      and ("step", "Du hast die Kontrolle zurückgegeben ✓") in said, f"takeover from the card: {person.pauses} {said}")

# 4. CAPTCHA: "Aktion erforderlich", the person clicks the button in the picture.
# The button's place depends on the page layout: measure it in the same window size first.
from playwright.sync_api import sync_playwright  # noqa: E402
with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, args=["--no-sandbox"])
    page = browser.new_page(viewport={"width": w.BROWSER_VIEW_W, "height": w.BROWSER_VIEW_H})
    page.goto(BASE + "/check")
    box = page.locator("#human").bounding_box()
    page.goto(BASE + "/code")
    field = page.locator("#c").bounding_box()
    browser.close()
click = {"kind": "click", "x": (box["x"] + box["width"] / 2) / w.BROWSER_VIEW_W, "y": (box["y"] + box["height"] / 2) / w.BROWSER_VIEW_H}
person = Person([click, {"kind": "done"}])
script = [lambda p: {"action": "done", "summary": "Geprüft."}]
result, prompts, _, said, frames, _, _ = run(script, person, BASE + "/check", max_steps=2)
check(person.pauses and person.pauses[0]["kind"] == "verify" and person.pauses[0]["info"]["reason"] == "captcha"
      and person.pauses[0]["info"]["fields"] == [], f"captcha pause: {person.pauses}")
check(SEEN["ok"] and SEEN["ok"][-1] == "via=captcha" and ("step", "Verifizierung ist abgeschlossen ✓") in said,
      f"the person's click went into the page: {SEEN['ok']} {said}")
check(any(f["label"] == "Du steuerst den Browser" for f in frames), "fresh pictures while the person steers")
check(any(t.startswith("127.0.0.1 möchte prüfen, ob hier ein Mensch ist") for _, t in said), "Mara says why she stops")

# 5. Code: the person clicks the field, types the code and presses Enter.
fclick = {"kind": "click", "x": (field["x"] + 20) / w.BROWSER_VIEW_W, "y": (field["y"] + field["height"] / 2) / w.BROWSER_VIEW_H}
person = Person([fclick, {"kind": "text", "text": CODE}, {"kind": "key", "key": "Enter"}, {"kind": "done"}])
script = [lambda p: {"action": "done", "summary": "Bestätigt."}]
result, prompts, _, said, frames, logs, _ = run(script, person, BASE + "/code", max_steps=2)
check(person.pauses and person.pauses[0]["info"]["reason"] == "code", f"code pause: {person.pauses}")
check(SEEN["ok"][-1] == f"code={CODE}", f"the code went into the page: {SEEN['ok']}")
check(CODE not in everything(prompts, said, logs, result, frames), "the typed code is blacked out everywhere else")

# 6. A sign-up is no login; a login box on an ordinary page does not stop Mara.
person = Person()
script = [lambda p: {"action": "login"}, lambda p: {"action": "done", "summary": "Nur Registrierung."}]
result, _, _, said, _, _, _ = run(script, person, BASE + "/registrieren", max_steps=3)
check(not person.pauses and ("warn", "Das ist eine Registrierung. Ein Konto legst nur du selbst an.") in said,
      f"sign-up: {said}")
person = Person()
script = [lambda p: {"action": "done", "summary": "Zwei bis vier Personen."}]
result, prompts, _, _, _, _, _ = run(script, person, BASE + "/forum", max_steps=2)
check(not person.pauses and "zwei bis vier Personen" in prompts[0], "an ordinary page with a login box: no pause")

# 7. The Core never types into a login form; with a person it becomes the login card (only the
# password field here: the name field of this box gives no sign of being a user name).
person = Person([{"kind": "login", "fields": {"1": PASSWORD}}])
script = [lambda p: {"action": "type", "ref": 1, "text": "Max"}, lambda p: {"action": "done", "summary": "ok"}]
result, prompts, _, _, _, _, _ = run(script, person, BASE + "/forum", max_steps=3)
check(len(person.pauses) == 1 and [(f["n"], f["type"]) for f in person.pauses[0]["info"]["fields"]] == [("1", "password")]
      and any("type -> anmeldung durch die person" in s for s in result[1]), f"typing into a login form leads to the card: {result[1]}")
check(len(SEEN["session"]) == 2 and f"p={PASSWORD}" in SEEN["session"][1] and "n=&" in SEEN["session"][1] + "&",
      f"only the person's value went into the form: {SEEN['session'][1:]}")

# 8. Nobody answers: the pause ends after its time and Mara goes on; the budget is kept.
person = Person([])
script = [lambda p: {"action": "done", "summary": "Ohne Prüfung."}]
started = time.monotonic()
result, _, _, said, _, _, _ = run(script, person, BASE + "/check", cfg_over={"STU_EMBER_BROWSE_TAKEOVER_TIMEOUT": "10"},
                                  max_steps=2)
check(10 <= time.monotonic() - started < 40 and any("-> timeout" in s for s in result[1])
      and any(k == "warn" and t == "Keine Antwort innerhalb von 10 Sekunden, Mara macht ohne dich weiter" for k, t in said),
      f"timeout: {result[1]} {said}")

# 9. Without a person (another channel) nothing changes: the login form stays blocked.
w.browse_action_call = lambda *a, **k: json.dumps({"action": "type", "ref": 1, "text": "x"})
summary, steps, _, _, _ = w.run_browse(
    dict(w.DEFAULTS, STU_EMBER_BROWSE_ALLOW_PRIVATE="1", STU_EMBER_BROWSE_MIN_SOURCES="1"),
    {"id": 10, "goal": "x", "max_steps": 1, "start_url": BASE + "/login"}, lambda m: None)
check(any("BLOCKIERT type" in s for s in steps), f"no person, no login: {steps}")
check(SEEN["posts"] == 0, "nothing else was ever posted")

print(f"CoreAI browse handoff: sealing ({php_line}), inputs, vault; login card with the site's fields, values only in the "
      "page and blacked out elsewhere, covered fields in pictures, login wall, skip, takeover, CAPTCHA and code by the "
      "person, sign-up and ordinary login boxes, timeout, no person no login OK")
