#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""CoreAI 0.8.57: saved sign-ins of Mara's browser.

Part 1 (offline): the site of a host (the same in PHP), sealing exactly like api/secret_box.php
(PHP seals, Python opens and the other way round, with a copy of secret_box.php and a test
password), binding to person, site and account, the account name kept only as an HMAC and the
start of its name, only the cookies and the local storage of the site, the size limit (a state
just below it comes back complete, one above it is refused, never cut).

Part 2 (offline): SessionStore on a SQLite stand-in for MariaDB: never for a guest, only the
person's own rows, only the chosen account of a site, a row that does not open is removed, the
limits per site and person.

Part 3 (Chromium, COREAI_BROWSE_LIVE=1 or when Playwright is there): real runs of the browser
worker against local test pages: "Angemeldet bleiben" on the card keeps the sign-in, the next task
is signed in without a card (cookies and local storage), the sign-in pages a site led through (a
second host) come along, nothing without "Angemeldet bleiben", nothing for a guest, a second
account becomes the chosen one, a revoked sign-in asks again, a signed-out one is not written back,
a damaged one is removed, a takeover can be kept too. Cookie values never reach the Core, the
status lines, the steps or the log, and the database holds them sealed only.
"""

import base64
import importlib.util
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import threading
import http.server
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools"))


def fail(message):
    print(f"Browse sessions FAIL: {message}", file=sys.stderr)
    sys.exit(1)


def check(ok, message):
    if not ok:
        fail(message)


def have(name):
    return importlib.util.find_spec(name) is not None


if not have("cryptography"):
    if os.environ.get("COREAI_BROWSE_LIVE", "").strip() == "1":
        fail("COREAI_BROWSE_LIVE=1 but the Python package cryptography is missing (tools/requirements-browse.txt)")
    print("CoreAI browse sessions: skipped here (the Python package cryptography is missing; the browser image has it)")
    sys.exit(0)

import coreai_browse_sessions as bs  # noqa: E402

# ----------------------------------------------------------------------------- Part 1
SITES = {
    "example.org": "example.org", "www.example.org": "example.org", "accounts.example.org": "example.org",
    "EXAMPLE.org.": "example.org", "a.b.c.example.co.uk": "example.co.uk", "example.co.uk": "example.co.uk",
    "co.uk": "", "github.io": "", "max.github.io": "max.github.io", "x.max.github.io": "max.github.io",
    "localhost": "localhost", "127.0.0.1": "127.0.0.1", "[::1]": "::1", "10.0.0.7": "10.0.0.7",
    "shop.example.com.au": "example.com.au", "": "", "bad host": "", "-x.example.org": "", "a..b": "",
    "xn--mnchen-3ya.de": "xn--mnchen-3ya.de", "login.live.com": "live.com", "app.vercel.app": "app.vercel.app",
}
for host, site in SITES.items():
    check(bs.site_of(host) == site, f"site of {host!r}: {bs.site_of(host)!r} instead of {site!r}")
check(bs.site_of_url("https://accounts.example.org/login?x=1") == "example.org" and bs.site_of_url("file:///etc/passwd") == ""
      and bs.site_of_url("javascript:alert(1)") == "", "site of an address, only http(s)")

php = shutil.which("php")
php_line = "PHP comparison skipped (no PHP here)"
if php:
    code = ("require $argv[1]; $out = []; foreach (json_decode($argv[2], true) as $h) $out[$h] = coreui_browse_site_of((string)$h);"
            " echo json_encode($out);")
    out = subprocess.run([php, "-r", code, str(ROOT / "api" / "browse_sessions.php"), json.dumps(list(SITES))],
                         capture_output=True, text=True, timeout=30)
    check(out.returncode == 0, f"PHP site_of: {out.stderr[-300:]}")
    check(json.loads(out.stdout) == {h: bs.site_of(h) for h in SITES}, f"PHP and Python agree on every site: {out.stdout}")
    # The same suffix list on both sides.
    php_list = subprocess.run([php, "-r", "require $argv[1]; echo json_encode(COREUI_BROWSE_MULTI_SUFFIXES);",
                               str(ROOT / "api" / "browse_sessions.php")], capture_output=True, text=True, timeout=30)
    check(set(json.loads(php_list.stdout)) == set(bs.MULTI_SUFFIXES), "the list of multi-part suffixes is the same in PHP")
    labels = ["max.mustermann@example.org", "ab@example.org", "maxmuster", "abc", "", "Jörg-Ünal"]
    out = subprocess.run([php, "-r", "define('STU_DB_PASS', 'x'); $_ENV = []; require $argv[1];"
                          " echo json_encode(array_map('coreui_browse_account_label', json_decode($argv[2], true)), JSON_UNESCAPED_UNICODE);",
                          str(ROOT / "api" / "browse_pwm.php"), json.dumps(labels)],
                         capture_output=True, text=True, timeout=30, env=dict(os.environ, COREUI_DB_PASS="x"))
    check(out.returncode == 0 and json.loads(out.stdout) == [bs.account_label(x) for x in labels],
          f"PHP and Python show the same start of an account name: {out.stdout} {out.stderr[-200:]}")

check(bs.account_label("max.mustermann@example.org") == "ma•••@example.org" and bs.account_label("maxmuster") == "ma•••r"
      and bs.account_label("abc") == "a•••" and bs.account_label(None) == "" and "mustermann" not in bs.account_label("max.mustermann@x.de"),
      "only the start of an account name")

PASS = "test-db-pass-0857"
purpose = bs.purpose_for(5, "example.org", "a" * 64)
sealed = bs.seal(b"cookie-wert-geheim", purpose, PASS)
raw = base64.b64decode(sealed[3:])
check(sealed.startswith("s1:") and len(raw) == 44 + len(b"cookie-wert-geheim") and b"geheim" not in raw, "s1: salt, nonce, tag, cipher")
check(bs.open_sealed(sealed, purpose, PASS) == b"cookie-wert-geheim", "opens with its purpose")
for other in (bs.purpose_for(6, "example.org", "a" * 64), bs.purpose_for(5, "example.com", "a" * 64),
              bs.purpose_for(5, "example.org", "b" * 64)):
    check(bs.open_sealed(sealed, other, PASS) is None, "another person, site or account cannot open it: " + other)
check(bs.open_sealed(sealed, purpose, "another-pass") is None, "another server key cannot open it")
bent = bytearray(raw)
bent[30] ^= 1
check(bs.open_sealed("s1:" + base64.b64encode(bytes(bent)).decode(), purpose, PASS) is None and bs.open_sealed("h1:x", purpose, PASS) is None
      and bs.open_sealed("s1:###", purpose, PASS) is None and bs.open_sealed(None, purpose, PASS) is None, "damage is refused")

if php:
    tmp = Path(tempfile.mkdtemp(prefix="coreai-sessions-php-"))
    try:
        (tmp / "api").mkdir()
        shutil.copy(ROOT / "api" / "secret_box.php", tmp / "api" / "secret_box.php")
        (tmp / "api" / "config.php").write_text("<?php\ndefine('STU_DB_PASS', " + json.dumps(PASS) + ");\n")
        code = ("require $argv[1]; $mode = $argv[2];"
                " if ($mode === 'seal') echo coreui_secret_seal(base64_decode($argv[3]), $argv[4]);"
                " else { $p = coreui_secret_open($argv[3], $argv[4]); echo $p === null ? 'NULL' : base64_encode($p); }")
        box = str(tmp / "api" / "secret_box.php")
        plain = "Sitzung ✓ 42".encode("utf-8")
        out = subprocess.run([php, "-r", code, box, "seal", base64.b64encode(plain).decode(), purpose], capture_output=True, text=True, timeout=30)
        check(out.returncode == 0 and bs.open_sealed(out.stdout, purpose, PASS) == plain, f"PHP secret_box seals, Python opens: {out.stderr[-200:]}")
        mine = bs.seal(plain, purpose, PASS)
        out = subprocess.run([php, "-r", code, box, "open", mine, purpose], capture_output=True, text=True, timeout=30)
        check(out.returncode == 0 and base64.b64decode(out.stdout) == plain, "Python seals, PHP secret_box opens")
        out = subprocess.run([php, "-r", code, box, "open", mine, bs.purpose_for(6, "example.org", "a" * 64)], capture_output=True, text=True, timeout=30)
        check(out.stdout == "NULL", "PHP refuses another purpose as well")
    finally:
        shutil.rmtree(tmp, ignore_errors=True)
    php_line = "PHP comparison and secret_box round trip"

k1 = bs.account_key(PASS, 5, "example.org", "Max@Example.org ")
check(k1 == bs.account_key(PASS, 5, "example.org", "max@example.org") and len(k1) == 64 and "max" not in k1,
      "the account key is stable, ignores case and blanks, and is no name")
check(len({k1, bs.account_key(PASS, 6, "example.org", "max@example.org"), bs.account_key(PASS, 5, "example.com", "max@example.org"),
           bs.account_key(PASS, 5, "example.org", "eva@example.org"), bs.account_key(PASS, 5, "example.org", None),
           bs.account_key("other", 5, "example.org", "max@example.org")}) == 6, "separate per person, site, account and server")

state = {"cookies": [
    {"name": "sid", "value": "A", "domain": "example.org", "path": "/", "expires": 2000000000, "httpOnly": True, "secure": True, "sameSite": "Lax"},
    {"name": "sso", "value": "B", "domain": ".accounts.example.org", "path": "/", "expires": -1, "httpOnly": True, "secure": True, "sameSite": "None"},
    {"name": "idp", "value": "C", "domain": "login.idp.example", "path": "/", "expires": 1900000000, "httpOnly": False, "secure": True, "sameSite": "None"},
    {"name": "track", "value": "D", "domain": ".tracker.example", "path": "/", "expires": 2100000000, "httpOnly": False, "secure": False, "sameSite": "None"},
], "origins": [
    {"origin": "https://app.example.org", "localStorage": [{"name": "token", "value": "T"}]},
    {"origin": "https://tracker.example", "localStorage": [{"name": "id", "value": "X"}]},
    {"origin": "https://empty.example.org", "localStorage": []},
]}
picked = bs.pick_state(state, ["example.org", "idp.example"])
check([c["name"] for c in picked["cookies"]] == ["sid", "sso", "idp"] and [o["origin"] for o in picked["origins"]] == ["https://app.example.org"],
      f"only the cookies and the local storage of the site and its sign-in pages: {picked}")
check(bs.latest_expiry(picked) == 2000000000 and bs.latest_expiry({"cookies": [{"expires": -1}]}) is None, "the last cookie expiry")
check(bs.local_storage_for(picked, "https://app.example.org") == [("token", "T")] and bs.local_storage_for(picked, "https://x.org") == [],
      "local storage of one address")
back = bs.unpack(bs.pack(picked))
check(back == picked, "pack and unpack give the same state")
big = {"v": 1, "sites": ["example.org"], "cookies": [], "origins": [{"origin": "https://example.org",
       "localStorage": [{"name": f"k{i}", "value": os.urandom(30000).hex()} for i in range(65)]}]}
raw_size = len(json.dumps(big, separators=(",", ":")).encode())
check(bs.MAX_STATE_BYTES - 300000 < raw_size < bs.MAX_STATE_BYTES, f"test state just below the limit: {raw_size}")
check(bs.unpack(bs.pack(big)) == big, "a state just below the limit comes back complete")
big["origins"][0]["localStorage"].append({"name": "more", "value": os.urandom(200000).hex()})
refused = False
try:
    bs.pack(big)
except bs.StateTooLarge:
    refused = True
check(refused, "a state above the limit is refused, not cut")
check(bs.unpack(b"not zlib") is None and bs.unpack(__import__("zlib").compress(b'{"v":2,"cookies":[],"origins":[]}')) is None
      and bs.unpack(__import__("zlib").compress(b"x" * (bs.MAX_STATE_BYTES + 10))) is None, "garbage, another format, a zip bomb")
forged = bs.unpack(__import__("zlib").compress(json.dumps({"v": 1, "sites": ["example.org"], "cookies": [
    {"name": "a", "value": "1", "domain": "evil.example", "path": "/"}], "origins": [{"origin": "https://evil.example", "localStorage": []}]}).encode()))
check(forged["cookies"] == [] and forged["origins"] == [], "unpack keeps only the sites the state names")

# ----------------------------------------------------------------------------- Part 2


class FakeDb:
    """MariaDB stand-in on SQLite for the statements of SessionStore."""

    def __init__(self):
        self.db = sqlite3.connect(":memory:", isolation_level=None, check_same_thread=False)
        self.db.row_factory = sqlite3.Row
        self.db.executescript(
            "CREATE TABLE stu_users (id INTEGER PRIMARY KEY, is_guest INTEGER NOT NULL DEFAULT 1);"
            "CREATE TABLE stu_ember_browse_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, site TEXT NOT NULL,"
            " account_key TEXT NOT NULL, account_label TEXT NOT NULL DEFAULT '', active INTEGER NOT NULL DEFAULT 1,"
            " domains TEXT NOT NULL DEFAULT '', state TEXT NOT NULL, state_bytes INTEGER NOT NULL DEFAULT 0,"
            " cookie_count INTEGER NOT NULL DEFAULT 0, expires_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,"
            " updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_used_at TEXT NULL, UNIQUE (user_id, site, account_key));"
            "INSERT INTO stu_users (id, is_guest) VALUES (5, 0), (6, 0), (7, 1);")

    def cursor(self):
        return FakeCursor(self)

    def rows(self, sql, *args):
        return [dict(r) for r in self.db.execute(sql, args).fetchall()]


class FakeCursor:
    def __init__(self, owner):
        self.owner = owner
        self.rows = []
        self.lastrowid = 0

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def execute(self, sql, params=()):
        sql = sql.replace("NOW()", "datetime('now')").replace("FROM_UNIXTIME(%s)", "datetime(%s, 'unixepoch')").replace("%s", "?")
        cur = self.owner.db.execute(sql, params)
        self.lastrowid = cur.lastrowid
        self.rows = [dict(r) for r in cur.fetchall()] if cur.description else []

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return list(self.rows)


db = FakeDb()
lines = []
guest = bs.SessionStore(db, PASS, 7, lines.append)
check(guest.available() and guest.guest and not guest.can_save() and guest.load_index() == {}, "a guest keeps nothing")
check(guest.save("example.org", "g@example.org", state, []) == "guest" and db.rows("SELECT id FROM stu_ember_browse_sessions") == [],
      "a guest's sign-in is never written")
check(not bs.SessionStore(db, PASS, 0).available() and not bs.SessionStore(db, PASS, 99).can_save(), "no person, unknown person: nothing")
store = bs.SessionStore(db, PASS, 5, lines.append)
check(store.can_save(), "a person who is no guest may keep sign-ins")
check(store.save("example.org", "max@example.org", state, ["idp.example"]) == "saved", "saved")
row = db.rows("SELECT * FROM stu_ember_browse_sessions")[0]
check(row["user_id"] == 5 and row["site"] == "example.org" and row["active"] == 1 and row["account_label"] == "m•••@example.org"
      and row["domains"] == "example.org,idp.example" and row["cookie_count"] == 3 and row["expires_at"] == "2033-05-18 03:33:20",
      f"one row with site, label, sign-in pages, count and expiry: {row}")
check(row["state"].startswith("s1:") and all(v not in row["state"] for v in ("sid", "token", "max@example.org")), "the state is sealed")
check(row["account_key"] == bs.account_key(PASS, 5, "example.org", "max@example.org"), "the account is kept only as its HMAC")
again = bs.SessionStore(db, PASS, 5)
check(again.load_index() == {"example.org": {"id": row["id"], "account_key": row["account_key"]}}, "the index names site and account only")
opened = again.open_for("example.org")
check(opened["cookies"] == bs.pick_state(state, ["example.org", "idp.example"])["cookies"], "the person's sign-in opens completely")
check(db.rows("SELECT last_used_at FROM stu_ember_browse_sessions")[0]["last_used_at"], "using it is noted")
other = bs.SessionStore(db, PASS, 6)
check(other.load_index() == {} and other.open_for("example.org") is None, "another person sees nothing of it")
other.active = {"example.org": {"id": row["id"], "account_key": row["account_key"]}}
check(other.open_for("example.org") is None and len(db.rows("SELECT id FROM stu_ember_browse_sessions")) == 1,
      "even with its number another person cannot open or remove it")
check(store.save("example.org", "eva@example.org", state, []) == "saved", "a second account of the same site")
rows = db.rows("SELECT account_label, active FROM stu_ember_browse_sessions ORDER BY id")
check(rows == [{"account_label": "m•••@example.org", "active": 0}, {"account_label": "e•••@example.org", "active": 1}],
      f"the newest account is the one Mara uses: {rows}")
check(store.save("example.org", "MAX@example.org", state, []) == "saved"
      and db.rows("SELECT active FROM stu_ember_browse_sessions ORDER BY id") == [{"active": 1}, {"active": 0}],
      "the same account again updates its row and becomes the chosen one")
check(store.save("example.org", None, state, []) == "saved"
      and db.rows("SELECT account_label FROM stu_ember_browse_sessions WHERE active=1") == [{"account_label": ""}],
      "a sign-in made by the person in the takeover is one account of its own")
for n in range(2):
    store.save("example.org", f"user{n}@example.org", state, [])
check(store.save("example.org", "sechs@example.org", state, []) == "full", "at most five accounts per site")
db.db.execute("UPDATE stu_ember_browse_sessions SET state='s1:AAAA' WHERE active=1")
broken = bs.SessionStore(db, PASS, 5, lines.append)
broken.load_index()
check(broken.open_for("example.org") == "broken" and len(db.rows("SELECT id FROM stu_ember_browse_sessions")) == 4
      and any("did not open and was removed" in line for line in lines), "a row that does not open is removed")
fresh = bs.SessionStore(db, "another-server-key", 5, lines.append)
fresh.load_index()
check(fresh.active == {}, "after it the site has no chosen account")
store.load_index()
db.db.execute("UPDATE stu_ember_browse_sessions SET active=1 WHERE id=(SELECT MIN(id) FROM stu_ember_browse_sessions)")
store.load_index()
newer = dict(state, cookies=[dict(state["cookies"][0], value="A2")])
check(store.refresh("example.org", newer) == "saved", "refresh")
check(store.open_for("example.org")["cookies"][0]["value"] == "A2", "newer cookies are written back to the same account")
huge = {"cookies": [], "origins": [{"origin": "https://example.org", "localStorage": [{"name": "x", "value": "y" * (bs.MAX_STATE_BYTES + 1)}]}]}
check(store.save("example.org", "max@example.org", huge, []) == "too_large", "a too large sign-in is not saved")
check(all(PASS not in line and "A2" not in line for line in lines), "the log has no key and no value")
offline = "site, sealing like secret_box, accounts, the state of a site, limits, the store in the database"

# ----------------------------------------------------------------------------- Part 3
LIVE_MODE = os.environ.get("COREAI_BROWSE_LIVE", "").strip()
LIVE = have("playwright") and have("requests") and have("pymysql")
if LIVE_MODE == "1" and not LIVE:
    fail("COREAI_BROWSE_LIVE=1 but Playwright, requests or PyMySQL is missing")
if LIVE_MODE == "0":
    LIVE = False
if not LIVE:
    print(f"CoreAI browse sessions (rules): {offline}, {php_line} OK; live part skipped (no Playwright or COREAI_BROWSE_LIVE=0)")
    sys.exit(0)

import coreai_browse_handoff as h  # noqa: E402
import ember_browse_worker as w  # noqa: E402

EMAIL, PASSWORD = "max@example.org", "Geheim-Passwort-57"
SERVER = {"tokens": set(), "posts": []}


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, body, status=200, headers=None):
        data = body.encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        for name, value in (headers or []):
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(data)

    def cookie(self, name):
        for part in (self.headers.get("Cookie") or "").split(";"):
            key, _, value = part.strip().partition("=")
            if key == name:
                return value
        return ""

    def do_GET(self):
        path, _, query = self.path.partition("?")
        host = (self.headers.get("Host") or "").split(":")[0]
        if path == "/konto":
            if self.cookie("sid") in SERVER["tokens"]:
                return self.reply("<!doctype html><title>Konto</title><main><h1>Willkommen zurück</h1><p>Dein Punktestand: 23 Punkte.</p></main>")
            return self.reply("", 303, [("Location", "/login")])
        if path == "/login":
            return self.reply("""<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Anmeldung</title></head><body><main>
<h1>Anmeldung</h1><form action="/session" method="post">
<label for="u">E-Mail-Adresse</label><input id="u" name="u" type="email" autocomplete="username" style="width:300px;height:36px">
<label for="p">Passwort</label><input id="p" name="p" type="password" autocomplete="current-password" style="width:300px;height:36px">
<button type="submit">Einloggen</button></form></main></body></html>""")
        if path == "/app":
            return self.reply("""<!doctype html><title>App</title><main><h1 id="h">App</h1><script>
document.getElementById('h').textContent = localStorage.getItem('app-token') === 'tok-57' ? 'App angemeldet' : 'App abgemeldet';
</script></main>""")
        if path == "/sso-start":
            return self.reply("", 303, [("Location", f"http://localhost:{PORT}/sso/login")])
        if path == "/sso/login" and host == "localhost":
            if self.cookie("idp") in SERVER["tokens"]:
                return self.reply("", 303, [("Location", f"http://127.0.0.1:{PORT}/sso-back?t={self.cookie('idp')}")])
            return self.reply("""<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Anmeldung beim Kontodienst</title></head><body><main>
<h1>Anmeldung</h1><form action="/sso/session" method="post">
<label for="u">E-Mail-Adresse</label><input id="u" name="u" type="email" autocomplete="username">
<label for="p">Passwort</label><input id="p" name="p" type="password" autocomplete="current-password">
<button type="submit">Weiter</button></form></main></body></html>""")
        if path == "/sso-back":
            token = query.partition("t=")[2]
            if token in SERVER["tokens"]:
                return self.reply("", 303, [("Location", "/konto"), ("Set-Cookie", f"sid={token}; Path=/; Max-Age=86400; HttpOnly")])
            return self.reply("", 303, [("Location", "/login")])
        self.reply("<!doctype html><title>404</title><p>nicht da</p>")

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length).decode("utf-8")
        SERVER["posts"].append(body)
        token = "tok" + os.urandom(8).hex()
        SERVER["tokens"].add(token)
        if self.path == "/session":
            return self.reply(f"""<!doctype html><title>Angemeldet</title><main><h1>Angemeldet</h1><script>
localStorage.setItem('app-token', 'tok-57'); location.replace('/konto');</script></main>""", 200,
                [("Set-Cookie", f"sid={token}; Path=/; Max-Age=86400; HttpOnly")])
        if self.path == "/sso/session":
            return self.reply("", 303, [("Location", f"http://127.0.0.1:{PORT}/sso-back?t={token}"),
                                        ("Set-Cookie", f"idp={token}; Path=/; Max-Age=86400; HttpOnly")])
        self.reply("gesendet")


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
PORT = server.server_address[1]
BASE = f"http://127.0.0.1:{PORT}"


class Person:
    """Simulated person: one list of inputs per pause."""

    def __init__(self, *answers):
        self.answers = [list(a) for a in answers]
        self.pauses = []
        self.current = []

    def available(self):
        return True

    def begin(self, kind, info, seconds):
        self.pauses.append({"kind": kind, "info": json.loads(json.dumps(info))})
        self.current = self.answers.pop(0) if self.answers else []

    def switch(self, kind, info):
        self.pauses[-1]["switched"] = kind

    def poll(self):
        if not self.current:
            return []
        item = self.current.pop(0)
        return [item(self.pauses[-1]) if callable(item) else item]

    def end(self, on_wait=None):
        pass


def run(script, person, start, uid=5, max_steps=None, cfg_over=None):
    prompts, said = [], []

    def fake_action(cfg_, user_msg, log=None, system=None):
        prompts.append(user_msg)
        return json.dumps(script[min(len(prompts), len(script)) - 1](user_msg))

    w.browse_action_call = fake_action
    w.searxng_search = lambda cfg_, q, log=None, **_kw: []
    logs = []
    cfg = dict(w.DEFAULTS, STU_EMBER_BROWSE_ALLOW_PRIVATE="1", STU_EMBER_BROWSE_MIN_SOURCES="1",
               STU_EMBER_BROWSE_CHECK_WAIT_MS="200", STU_EMBER_BROWSE_TAKEOVER_FRAME_MS="250",
               STU_EMBER_BROWSE_TAKEOVER_TIMEOUT="10",
               STU_EMBER_BROWSE_SCREENSHOT_DIR=str(Path(os.environ.get("TMPDIR", "/tmp")) / "coreai-sessions-selftest"))
    cfg.update(cfg_over or {})
    store = bs.SessionStore(live_db, PASS, uid, logs.append)
    job = {"id": 57, "goal": "Wie viele Punkte habe ich?", "max_steps": max_steps or len(script) + 2, "start_url": start}
    result = w.run_browse(cfg, job, logs.append, push_frame=lambda *a: None,
                          say=lambda text, kind="step": said.append((kind, text)),
                          handoff_io=person, vault=h.SecretVault(), sessions_io=store)
    return result, prompts, said, logs


def everything(result, prompts, said, logs):
    summary, steps, _, sources, notes = result
    return "\n".join([*prompts, *(t for _, t in said), *logs, summary, *steps, *sources, json.dumps(notes, ensure_ascii=False)])


def sessions(uid=5):
    return live_db.rows("SELECT id, site, account_label, active, domains, state FROM stu_ember_browse_sessions WHERE user_id=? ORDER BY id", uid)


live_db = FakeDb()
login = {"kind": "login", "fields": {"1": EMAIL, "2": PASSWORD}, "remember": True}
done = [lambda p: {"action": "done", "summary": "23 Punkte."}]

# 1. "Angemeldet bleiben" on the card: Mara keeps the sign-in once the site no longer asks.
person = Person([login])
result, prompts, said, logs = run(done, person, BASE + "/konto")
rows = sessions()
check(len(person.pauses) == 1 and len(rows) == 1 and rows[0]["site"] == "127.0.0.1" and rows[0]["account_label"] == "m•••@example.org"
      and rows[0]["active"] == 1, f"the sign-in is kept: {rows} {result[1]}")
check(("step", "Deine Anmeldung bei 127.0.0.1 ist gespeichert ✓") in said and any("speichern -> saved" in s for s in result[1]),
      f"Mara says she kept it: {said}")
check("23 Punkte" in prompts[-1], "after the sign-in the Core reads the account page")
first_state = rows[0]["state"]
blob = everything(result, prompts, said, logs)
check(not any(t in blob for t in SERVER["tokens"]) and "tok-57" not in blob and PASSWORD not in blob and EMAIL not in blob,
      "no cookie, stored value or password in what the Core read, the status, the steps or the log")
check(not any(t in first_state for t in SERVER["tokens"]) and "tok-57" not in first_state, "the database holds the cookies sealed only")

# 2. The next task is signed in without a card: cookies and the local storage of the site.
person = Person()
script = [lambda p: {"action": "goto", "url": BASE + "/app"}, lambda p: {"action": "done", "summary": "23 Punkte, App angemeldet."}]
result, prompts, said, logs = run(script, person, BASE + "/konto")
check(not person.pauses and "Willkommen zurück" in prompts[0], f"signed in without a card: {person.pauses} {prompts[:1]}")
check(("step", "Mara nutzt deine gespeicherte Anmeldung bei 127.0.0.1") in said, f"Mara says she uses it: {said}")
check("App angemeldet" in prompts[1], f"the local storage came back too: {prompts[1][:300]}")
check(not any(t in everything(result, prompts, said, logs) for t in SERVER["tokens"]), "no cookie in anything Mara reports")
check(sessions()[0]["state"] != first_state, "newer cookies are written back after the task")

# 3. Without "Angemeldet bleiben" nothing is kept; a guest never keeps one.
before = sessions()
SERVER["tokens"].clear()
person = Person([dict(login, fields={"1": "eva@example.org", "2": PASSWORD}, remember=False)])
result, prompts, said, logs = run(done, person, BASE + "/konto")
check(len(person.pauses) == 1 and [r["id"] for r in sessions()] == [r["id"] for r in before]
      and not any("ist gespeichert" in t for _, t in said), f"nothing kept without the choice: {sessions()}")
check(not any(r["state"] != b["state"] for r, b in zip(sessions(), before)), "a sign-in that asked again is not written back")
person = Person([login])
result, prompts, said, logs = run(done, person, BASE + "/konto", uid=7)
check(len(person.pauses) == 1 and sessions(7) == [] and not any("ist gespeichert" in t for _, t in said), "a guest keeps nothing")

# 4. A second account becomes the one Mara uses; a revoked one asks again.
SERVER["tokens"].clear()
person = Person([dict(login, fields={"1": "eva@example.org", "2": PASSWORD})])
run(done, person, BASE + "/konto")
rows = sessions()
check([(r["account_label"], r["active"]) for r in rows] == [("m•••@example.org", 0), ("e•••@example.org", 1)], f"two accounts: {rows}")
live_db.db.execute("DELETE FROM stu_ember_browse_sessions WHERE active=1")
person = Person([{"kind": "skip"}])
result, prompts, said, logs = run(done, person, BASE + "/konto")
check(len(person.pauses) == 1, "a revoked sign-in is not used: the card comes again")

# 5. A damaged sign-in is removed and said so.
live_db.db.execute("UPDATE stu_ember_browse_sessions SET active=1, state='s1:AAAA'")
person = Person([{"kind": "skip"}])
result, prompts, said, logs = run(done, person, BASE + "/konto")
check(sessions() == [] and ("warn", "Die gespeicherte Anmeldung bei 127.0.0.1 ließ sich nicht öffnen und ist entfernt") in said,
      f"damaged: {said}")

# 6. Sign-in through another host (a sign-in service): both hosts come along, Mara is signed in next time.
SERVER["tokens"].clear()
person = Person([dict(login, fields={"1": EMAIL, "2": PASSWORD})])
result, prompts, said, logs = run(done, person, BASE + "/sso-start")
rows = sessions()
check(len(person.pauses) == 1 and person.pauses[0]["info"]["host"] == "localhost" and len(rows) == 1
      and rows[0]["site"] == "127.0.0.1" and rows[0]["domains"] == "127.0.0.1,localhost",
      f"kept for the site Mara returned to, with the sign-in service: {rows} {person.pauses}")
person = Person()
result, prompts, said, logs = run(done, person, BASE + "/sso-start")
check(not person.pauses and "Willkommen zurück" in prompts[0], f"the sign-in service knows the person too: {prompts[:1]}")

# 7. Kept after a takeover: the person types into the page and gives control back with the choice.
live_db.db.execute("DELETE FROM stu_ember_browse_sessions")
SERVER["tokens"].clear()
from playwright.sync_api import sync_playwright  # noqa: E402
with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, args=["--no-sandbox"])
    page = browser.new_page(viewport={"width": w.BROWSER_VIEW_W, "height": w.BROWSER_VIEW_H})
    page.goto(BASE + "/login")
    box = page.locator("#u").bounding_box()
    browser.close()
click = {"kind": "click", "x": (box["x"] + 30) / w.BROWSER_VIEW_W, "y": (box["y"] + box["height"] / 2) / w.BROWSER_VIEW_H}
person = Person([{"kind": "takeover"}, click, {"kind": "text", "text": EMAIL}, {"kind": "key", "key": "Tab"},
                 {"kind": "text", "text": PASSWORD}, {"kind": "key", "key": "Enter"},
                 lambda p: (__import__("time").sleep(1.0), {"kind": "done", "remember": True})[1]])
result, prompts, said, logs = run(done, person, BASE + "/konto")
rows = sessions()
check(len(rows) == 1 and rows[0]["account_label"] == "" and ("step", "Deine Anmeldung bei 127.0.0.1 ist gespeichert ✓") in said,
      f"a takeover can be kept, as an account of its own: {rows} {result[1]}")
check(PASSWORD not in everything(result, prompts, said, logs), "what the person typed stays blacked out")

# 8. No person (another channel): no saved sign-in is loaded.
w.browse_action_call = lambda *a, **k: json.dumps({"action": "done", "summary": "x"})
summary, steps, _, _, _ = w.run_browse(dict(w.DEFAULTS, STU_EMBER_BROWSE_ALLOW_PRIVATE="1", STU_EMBER_BROWSE_MIN_SOURCES="1"),
                                       {"id": 58, "goal": "x", "max_steps": 1, "start_url": BASE + "/konto"}, lambda m: None,
                                       sessions_io=bs.SessionStore(live_db, PASS, 5))
check(not any("gespeicherte anmeldung" in s for s in steps), f"without a person no sign-in is loaded: {steps}")

print(f"CoreAI browse sessions: {offline}, {php_line}; in Chromium: kept with \"Angemeldet bleiben\", signed in next time "
      "(cookies and local storage), sign-in service along, nothing without the choice or for a guest, second account, "
      "revoked and damaged, takeover kept, no cookie in anything Mara reports OK")
