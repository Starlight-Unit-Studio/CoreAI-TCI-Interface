"""CoreAI 0.8.79: the free web search fallbacks of the browser worker and Deep Research, offline.

tools/coreai_web_providers.py is the twin of api/web_search_providers.php: the same rows in
stu_app_settings (checked here with SQLite), the same 31-day limits counted before a request,
the same pauses, keys sealed by PHP open here. The worker asks Tavily and Ollama after SearXNG
and before Wikipedia, never in its preflight check, and Deep Research within a small allowance
per run. No request leaves this test.
"""
import importlib.util
import json
import os
import sqlite3
import sys
import tempfile
import types
from calendar import timegm
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools"))
sys.dont_write_bytecode = True


def check(ok, why):
    if not ok:
        print(f"Web search providers FAIL: {why}", file=sys.stderr)
        sys.exit(1)


def have(module):
    try:
        return importlib.util.find_spec(module) is not None
    except (ImportError, ValueError):
        return False


for name in ("pymysql",):
    if not have(name):
        sys.modules[name] = types.ModuleType(name)
if not have("requests"):
    req = types.ModuleType("requests")
    req.exceptions = types.SimpleNamespace(ReadTimeout=type("ReadTimeout", (Exception,), {}),
                                           ConnectTimeout=type("ConnectTimeout", (Exception,), {}),
                                           ConnectionError=type("ConnectionError", (Exception,), {}))
    req.get = None
    req.post = None
    sys.modules["requests"] = req
if not have("playwright"):
    pw = types.ModuleType("playwright")
    sync = types.ModuleType("playwright.sync_api")
    sync.sync_playwright = None
    sync.TimeoutError = type("TimeoutError", (Exception,), {})
    sys.modules["playwright"] = pw
    sys.modules["playwright.sync_api"] = sync

import coreai_browse_sessions as boxes  # noqa: E402
import coreai_web_providers as wp  # noqa: E402
import coreai_web_search as ws  # noqa: E402

DB_PASS = "websearch-selftest-pass"
TAVILY_KEY = "tvly-selftest0123456789abcdef"
OLLAMA_KEY = "ollama-selftest-key-0123456789abcdef"
# Sealed by PHP (api/secret_box.php coreui_secret_seal) with the same server password.
TAVILY_SEALED_BY_PHP = ("s1:k5EAnb6B4KsdxbZtHZ9Qo754a0sqHRQIKJdJLAUGEa+OiKTU2aWSJTMmUtypZHFycGrltPLFQlDW4BYVR1g9"
                        "Ssdmh8G8K7OgTA==")
NOW = timegm((2026, 12, 7, 12, 0, 0))

# --- Pure rules, the same as PHP ---------------------------------------------------------------
check(wp.key_valid("tavily", " " + TAVILY_KEY + " ") == TAVILY_KEY and wp.key_valid("tavily", "tvly-short") == ""
      and wp.key_valid("tavily", "sk-0123456789abcdef") == "" and wp.key_valid("ollama", OLLAMA_KEY) == OLLAMA_KEY
      and wp.key_valid("ollama", "with space 0123456789") == "" and wp.key_valid("bing", OLLAMA_KEY) == "", "key rules")
check(wp.cap(None, "tavily") == 900 and wp.cap(None, "ollama") == 300 and wp.cap(5000, "tavily") == 1000
      and wp.cap("1000", "tavily") == 1000 and wp.cap(0, "tavily") == 1 and wp.cap(True, "tavily") == 900
      and wp.cap("9e9", "tavily") == 900, "limits: default 900/300, Tavily never above 1000")
usage = wp.usage_decode(json.dumps({"rev": 4, "days": {"2026-11-06": 50, "2026-11-07": 7, "2026-12-01": 3,
                                                       "2026-12-07": 2, "kaputt": 9}, "pause": "nonsense"}))
check(usage["rev"] == 4 and "kaputt" not in usage["days"] and usage["pause"] == "", "usage row cleaned")
check(wp.used(usage, NOW) == 12, "31 days with today: 06.11. no longer counts")
check(list(wp.prune(usage, NOW)["days"]) == ["2026-11-07", "2026-12-01", "2026-12-07"], "old days pruned")
check(wp.usage_decode('{"days":[]}')["days"] == {} and wp.usage_decode(None)["rev"] == 0, "PHP's empty days ([]) read")
check(wp.blocked_reason(usage, 12, NOW) == "cap" and wp.blocked_reason(usage, 13, NOW) == ""
      and wp.blocked_reason(dict(usage, pause="key"), 900, NOW) == "paused_key"
      and wp.blocked_reason(dict(usage, pause="paygo"), 900, NOW) == "paused_paygo"
      and wp.blocked_reason(dict(usage, pause="limit", paused_until=NOW + 1), 900, NOW) == "paused_limit"
      and wp.blocked_reason(dict(usage, pause="rate", paused_until=NOW), 900, NOW) == "", "limit and pauses")
check(wp.pause_until("limit", NOW) == NOW + 86400 and wp.pause_until("rate", NOW, 7) == NOW + 30
      and wp.pause_until("rate", NOW, 99999) == NOW + 3600 and wp.pause_until("rate", NOW) == NOW + 300, "pause lengths")
check([wp.pause_for_status("tavily", s) for s in (401, 403, 429, 432, 433, 500)] == ["key", "key", "rate", "limit", "paygo", ""]
      and wp.pause_for_status("ollama", 432) == "" and wp.pause_for_status("ollama", 402) == "limit"
      and wp.pause_for_status("tavily", 402) == "limit", "HTTP status to pause (402 Payment Required: a day)")
check(wp.request_body("tavily", "  Gemma   4\nModelle  ", 50) == {
    "query": "Gemma 4 Modelle", "search_depth": "basic", "topic": "general", "max_results": 10, "auto_parameters": False,
    "include_answer": False, "include_raw_content": False, "include_images": False, "include_image_descriptions": False,
    "include_favicon": False}, "Tavily: basic depth (1 credit), nothing that costs more")
check(wp.request_body("ollama", "Gemma 4", 0) == {"query": "Gemma 4", "max_results": 1}, "Ollama body")
rows = wp.rows({"results": [
    {"title": "<b>Gemma</b> &amp; Co", "url": "https://example.com/a", "content": " Text\n mit  <i>Tags</i> "},
    {"title": "Doppelt", "url": "https://example.com/a/", "content": "x"},
    {"title": "Skript", "url": "javascript:alert(1)", "content": "x"},
    {"title": "Login", "url": "https://user:pass@example.com/", "content": "x"},
    {"title": "", "url": "https://example.com/leer", "content": ""}, "kein Treffer",
    {"title": "Lang", "url": "https://example.org/lang", "content": "a" * 5000}]}, 10)
check(len(rows) == 2 and rows[0] == {"title": "Gemma & Co", "url": "https://example.com/a", "content": "Text mit Tags"}
      and len(rows[1]["content"]) == 2000 and rows[1]["content"].endswith("…"), f"rows cleaned: {rows}")

# --- Keys: PHP's sealed key opens here, another purpose does not ------------------------------
# Keys are sealed; without the Python package cryptography the worker cannot open them, so the
# rest runs where the worker runs (browser image or the native venv, COREAI_BROWSE_LIVE=1).
if not boxes.AVAILABLE:
    check(os.environ.get("COREAI_BROWSE_LIVE", "").strip() != "1",
          "COREAI_BROWSE_LIVE=1 but the Python package cryptography is missing (tools/requirements-browse.txt)")
    print("CoreAI web search providers 0.8.79 (worker): rules OK; keys, limits store and worker part skipped here "
          "(the Python package cryptography is missing; the browser image has it)")
    sys.exit(0)
check(wp._open_key(TAVILY_SEALED_BY_PHP, "tavily", DB_PASS) == TAVILY_KEY, "PHP-sealed Tavily key opens in Python")
check(wp._open_key(TAVILY_SEALED_BY_PHP, "ollama", DB_PASS) == "" and wp._open_key(TAVILY_SEALED_BY_PHP, "tavily", "other") == ""
      and wp._open_key("", "tavily", DB_PASS) == "", "other purpose or server key: no key")


# --- The shared rows with SQLite --------------------------------------------------------------
class Cur:
    def __init__(self, db):
        self.db = db
        self.rowcount = 0
        self._cur = None

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def execute(self, sql, args=()):
        self._cur = self.db.execute(sql, args)
        self.rowcount = self._cur.rowcount

    def fetchone(self):
        row = self._cur.fetchone()
        return None if row is None else {"value": row[0]}


class Conn:
    opened = 0

    def __init__(self, path):
        Conn.opened += 1
        self.db = sqlite3.connect(path)

    def cursor(self):
        return Cur(self.db)

    def commit(self):
        self.db.commit()

    def close(self):
        self.db.close()


tmp = tempfile.TemporaryDirectory()
path = str(Path(tmp.name) / "settings.db")
admin = sqlite3.connect(path)
admin.execute("CREATE TABLE stu_app_settings (k TEXT NOT NULL PRIMARY KEY, value TEXT NULL)")
admin.commit()


def put(key, value):
    admin.execute("INSERT INTO stu_app_settings (k, value) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET value = excluded.value",
                  (key, value))
    admin.commit()


def get(key):
    row = admin.execute("SELECT value FROM stu_app_settings WHERE k = ?", (key,)).fetchone()
    return row[0] if row else None


class Resp:
    def __init__(self, status, data=None, retry_after=None):
        self.status_code = status
        self._data = data
        self.headers = {"Retry-After": str(retry_after)} if retry_after is not None else {}

    def json(self):
        return self._data


posts = []
answers = {}


def fake_post(url, json=None, headers=None, timeout=None, allow_redirects=True):
    posts.append({"url": url, "json": json, "headers": dict(headers or {}), "redirects": allow_redirects})
    answer = (answers.get(url) or [OSError("no answer scripted")]).pop(0)
    if isinstance(answer, Exception):
        raise answer
    return answer


def hits(title):
    return Resp(200, {"results": [{"title": title, "url": "https://example.com/" + title.replace(" ", "-"),
                                   "content": "Inhalt " + title}]})


TAVILY = "https://api.tavily.com/search"
OLLAMA = "https://ollama.com/api/web_search"
clock = {"now": NOW}
store = wp.Store(lambda: Conn(path), DB_PASS, post=fake_post, clock=lambda: clock["now"], placeholder="?",
                 insert_ignore="INSERT OR IGNORE INTO stu_app_settings (`k`, `value`) VALUES ({p}, {p})")

check(store.fallback("Gemma 4", 5, 10) == ([], "", {}) and posts == [], "nothing set up: no request")
put("websearch_tavily_key", TAVILY_SEALED_BY_PHP)
put("websearch_tavily_config", json.dumps({"enabled": False, "cap": 2}))
check(store.active() == {}, "switched off: not used")
put("websearch_tavily_config", json.dumps({"enabled": True, "cap": 2, "account": {"paygo": True}}))
check(store.active() == {}, "pay-as-you-go account: not used")
put("websearch_tavily_config", json.dumps({"enabled": True, "cap": 2, "account": {"paygo": False}}))
check(store.active() == {"tavily": {"cap": 2, "key": TAVILY_KEY}}, "switched on with a readable key")

answers[TAVILY] = [hits("Eins"), OSError("timed out")]
found, provider, tried = store.fallback("Gemma 4", 4, 10)
check(provider == "tavily" and found[0]["title"] == "Eins" and tried == {"tavily": "ok"}, "Tavily answers")
check(posts[0]["url"] == TAVILY and posts[0]["json"]["search_depth"] == "basic" and posts[0]["json"]["auto_parameters"] is False
      and posts[0]["json"]["max_results"] == 4 and posts[0]["headers"]["Authorization"] == "Bearer " + TAVILY_KEY
      and posts[0]["redirects"] is False, "request: basic depth, key only as Bearer, no redirects")
check(wp.used(wp.usage_decode(get("websearch_tavily_usage")), NOW) == 1, "counted: 1")
found, provider, tried = store.fallback("Timeout", 4, 10)
check(found == [] and tried == {"tavily": "error"} and wp.used(wp.usage_decode(get("websearch_tavily_usage")), NOW) == 2,
      "a lost answer still counts")
before = len(posts)
found, provider, tried = store.fallback("Drei", 4, 10)
check(found == [] and tried == {"tavily": "cap"} and len(posts) == before, "at the limit: not asked")

# Ollama behind Tavily, with a key sealed here (PHP opens it in its own test).
put("websearch_ollama_key", boxes.seal(OLLAMA_KEY.encode(), "websearch-ollama", DB_PASS))
put("websearch_ollama_config", json.dumps({"enabled": True, "cap": 300, "account": []}))
answers[OLLAMA] = [hits("Ollama")]
found, provider, tried = store.fallback("Drei", 4, 10)
check(provider == "ollama" and tried == {"tavily": "cap", "ollama": "ok"} and posts[-1]["json"] == {"query": "Drei", "max_results": 4}
      and posts[-1]["headers"]["Authorization"] == "Bearer " + OLLAMA_KEY, "Ollama after Tavily")

# The usage row as PHP writes it (days as an object, or [] when empty) counts the same.
put("websearch_tavily_usage", json.dumps({"rev": 5, "days": {wp.day(NOW): 1}, "pause": "", "paused_until": 0}))
put("websearch_tavily_config", json.dumps({"enabled": True, "cap": 900}))
check(store.reserve("tavily", 2, NOW) == "" and store.reserve("tavily", 2, NOW) == "cap", "PHP row format")
put("websearch_tavily_usage", '{"rev":1,"days":[],"pause":"","paused_until":0}')
check(store.reserve("tavily", 1, NOW) == "" and json.loads(get("websearch_tavily_usage"))["rev"] == 2, "PHP's empty row")

# Pauses.
admin.execute("DELETE FROM stu_app_settings WHERE k IN ('websearch_tavily_usage','websearch_ollama_usage')")
admin.commit()
answers[TAVILY] = [Resp(432, {"detail": {"error": "plan limit"}})]
answers[OLLAMA] = [hits("Ersatz")]
found, provider, tried = store.fallback("Pause", 4, 10)
check(provider == "ollama" and tried["tavily"] == "http_432"
      and wp.usage_decode(get("websearch_tavily_usage"))["pause"] == "limit", "432: Tavily pauses for a day")
before = len(posts)
answers[OLLAMA] = [hits("Ersatz 2")]
store.fallback("Pause 2", 4, 10)
check(len(posts) == before + 1 and posts[-1]["url"] == OLLAMA, "while paused Tavily is not asked")
clock["now"] = NOW + 86401
answers[TAVILY] = [Resp(429, None, retry_after=120)]
answers[OLLAMA] = [hits("Ersatz 3")]
store.fallback("Pause 3", 4, 10)
u = wp.usage_decode(get("websearch_tavily_usage"))
check(u["pause"] == "rate" and u["paused_until"] == NOW + 86401 + 120, "429: pause for Retry-After")
clock["now"] = NOW + 86401 + 121
answers[TAVILY] = [Resp(433)]
answers[OLLAMA] = [Resp(401)]
found, provider, tried = store.fallback("Pause 4", 4, 10)
check(found == [] and tried == {"tavily": "http_433", "ollama": "http_401"}
      and wp.usage_decode(get("websearch_tavily_usage"))["pause"] == "paygo"
      and wp.usage_decode(get("websearch_ollama_usage"))["pause"] == "key", "433 and 401 pause until a new key")
clock["now"] = NOW + 400 * 86400
before = len(posts)
check(store.fallback("Pause 5", 4, 10)[2] == {"tavily": "paused_paygo", "ollama": "paused_key"} and len(posts) == before,
      "those pauses do not end by themselves")
# 402 Payment Required (Ollama without a free allowance): a day's pause, never a paid retry.
admin.execute("DELETE FROM stu_app_settings WHERE k = 'websearch_ollama_usage'")
admin.commit()
answers[OLLAMA] = [Resp(402)]
before = len(posts)
found, provider, tried = store.fallback("Pause 6", 4, 10)
u = wp.usage_decode(get("websearch_ollama_usage"))
check(found == [] and tried.get("ollama") == "http_402" and u["pause"] == "limit" and u["paused_until"] == clock["now"] + 86400
      and len(posts) == before + 1, "402: Ollama pauses a day")
before = len(posts)
check(store.fallback("Pause 7", 4, 10)[2].get("ollama") == "paused_limit" and len(posts) == before, "402 pause: Ollama not asked again")
clock["now"] = NOW

# Compare-and-swap: exactly the limit, also when another writer counts in between.
admin.execute("DELETE FROM stu_app_settings WHERE k = 'websearch_tavily_usage'")
admin.commit()
granted = sum(1 for _ in range(1005) if store.reserve("tavily", 1000, NOW) == "")
check(granted == 1000 and wp.used(wp.usage_decode(get("websearch_tavily_usage")), NOW) == 1000, f"1000 of 1005 granted: {granted}")
state = {"done": False}


def interfere(row):
    if not state["done"]:
        state["done"] = True
        put("websearch_tavily_usage", json.dumps({"rev": 99, "days": {wp.day(NOW): 7}}))
    row["days"][wp.day(NOW)] = row["days"].get(wp.day(NOW), 0) + 1
    return row


stored = store.usage_update("tavily", interfere)
check(stored["rev"] == 100 and stored["days"][wp.day(NOW)] == 8
      and wp.used(wp.usage_decode(get("websearch_tavily_usage")), NOW) == 8, "a changed row is read again, no count is lost")

# Memory: the same question again costs nothing.
admin.execute("DELETE FROM stu_app_settings WHERE k = 'websearch_tavily_usage'")
admin.commit()
memory = ws.SearchMemory()
cached_store = wp.Store(lambda: Conn(path), DB_PASS, post=fake_post, clock=lambda: NOW, memory=memory, placeholder="?",
                        insert_ignore="INSERT OR IGNORE INTO stu_app_settings (`k`, `value`) VALUES ({p}, {p})")
answers[TAVILY] = [hits("Gecacht")]
before = len(posts)
first = cached_store.fallback("Gleiche Frage", 4, 10, ttl=600)
second = cached_store.fallback("gleiche   frage", 4, 10, ttl=600)
check(first[0] == second[0] and second[2] == {"tavily": "cache"} and len(posts) == before + 1
      and wp.used(wp.usage_decode(get("websearch_tavily_usage")), NOW) == 1, "cached answer: no request, no count")

budget = wp.Budget(2)
check([budget.take() for _ in range(4)] == [True, True, False, False], "an allowance runs out")

# --- The worker -------------------------------------------------------------------------------
spec = importlib.util.spec_from_file_location("ember_browse_worker", ROOT / "tools" / "ember_browse_worker.py")
w = importlib.util.module_from_spec(spec)
spec.loader.exec_module(w)
w.web_search.MEMORY = ws.SearchMemory()
check(w.free_fallback_search({}, "Gemma", 4, 10) == ([], ""), "no database in the configuration: nothing asked")

# free_fallback_search() with the worker's own database connection, here SQLite.
db_cfg = {"STU_DB_HOST": "db", "STU_DB_NAME": "coreai", "STU_DB_PASS": DB_PASS, "STU_EMBER_WEB_CACHE_TTL": "0"}
orig_connect, orig_store = w.db_connect, w.web_providers.Store


class SqliteStore(wp.Store):
    def __init__(self, connect, db_pass, **kw):
        super().__init__(lambda: Conn(path), db_pass, placeholder="?",
                         insert_ignore="INSERT OR IGNORE INTO stu_app_settings (`k`, `value`) VALUES ({p}, {p})", **kw)


w.web_providers.Store = SqliteStore
w.requests.post = fake_post
admin.execute("DELETE FROM stu_app_settings WHERE k LIKE 'websearch_%_usage'")
admin.commit()
answers[TAVILY] = [hits("Worker")]
log = []
found, provider = w.free_fallback_search(db_cfg, "Gemma 4", 4, 10, log=log.append)
check(provider == "tavily" and found == [{"title": "Worker", "url": "https://example.com/Worker", "content": "Inhalt Worker"}]
      and any("kostenlose ausweichsuche: tavily ok" in line for line in log), f"worker asks the store: {found} {log}")
small = dict(db_cfg, _FREE_FALLBACK_BUDGET=wp.Budget(0))
before = len(posts)
check(w.free_fallback_search(small, "Gemma 4", 4, 10) == ([], "") and len(posts) == before, "an empty allowance asks nothing")
check(not any(TAVILY_KEY in line or OLLAMA_KEY in line for line in log), "keys never in the worker log")
w.web_providers.Store = orig_store

# searxng_search(): SearXNG, then the free fallbacks, then Wikipedia; the preflight never spends them.
calls = []


def fake_get(url, params=None, timeout=None, headers=None):
    calls.append(url)
    if "wikipedia.org" in url:
        return Resp(200, {"query": {"pages": [{"index": 1, "title": "Gemma", "extract": "Ein Modell.",
                                               "fullurl": "https://de.wikipedia.org/wiki/Gemma"}]}})
    return types.SimpleNamespace(status_code=200, raise_for_status=lambda: None,
                                 json=lambda: {"results": [], "unresponsive_engines": [["brave", "CAPTCHA"]]})


w.requests.get = fake_get
asked = []
orig_free = w.free_fallback_search
w.free_fallback_search = lambda cfg, query, limit, timeout, log=None: (
    asked.append(query) or ([{"title": "Frei", "url": "https://example.com/frei", "content": "x"}], "tavily"))
wcfg = {"STU_EMBER_WEB_URL": "http://127.0.0.1:18889/search", "STU_EMBER_WEB_LIMIT": "4",
        "STU_EMBER_WEB_CACHE_TTL": "0", "STU_EMBER_WEB_MIN_INTERVAL_MS": "0"}
meta = {}
found = w.searxng_search(wcfg, "Gemma 4 Modelle", meta=meta)
check(found[0]["title"] == "Frei" and meta["search_provider"] == "tavily" and asked == ["Gemma 4 Modelle"]
      and not any("wikipedia" in c for c in calls), "SearXNG blocked: the free fallback answers before Wikipedia")
check(w.search_tell("Mara", found, meta) == "Die Suchmaschinen haben abgewiesen (Brave (CAPTCHA)); 1 Treffer über Tavily",
      w.search_tell("Mara", found, meta))
check(w.search_tell("Mara", found, {"search_provider": "ollama", "backend_available": False})
      == "Die Suche ist gerade nicht erreichbar; 1 Treffer über die Ollama-Websuche", "Ollama on the card")
check(w.search_frame_title(meta, 1) == "Tavily - 1 Treffer" and w.search_frame_title({}, 3) == "SearXNG - 3 Treffer"
      and w.search_frame_title({"search_provider": "wikipedia"}, 2) == "Wikipedia - 2 Treffer", "search view names its source")
asked.clear()
calls.clear()
meta = {}
found = w.searxng_search(wcfg, "Gemma 4 Modelle", meta=meta, fallback=False)
check(asked == [] and meta["search_provider"] == "wikipedia" and any("wikipedia" in c for c in calls), "fallback=False: Wikipedia")
asked.clear()
status, message = w.searxng_preflight(wcfg)
check(asked == [] and status == 1 and message.isascii(), "the preflight check never asks the free fallbacks")

# Deep Research: the fallbacks within the run's allowance when SearXNG is down.
research_io = object.__new__(w.DbResearchIO)
research_io.cfg = {"STU_DEEP_RESEARCH_BACKUP_SEARCH": "0", "STU_EMBER_WEB_WIKIPEDIA": "0",
                   "STU_DEEP_RESEARCH_FREE_FALLBACKS": "1"}
research_io.run = {"query": "Mira Solberg"}
events = []
research_io.log = events.append
research_io._research_search_lock = w.threading.Lock()
research_io._research_backup_uses = 0
research_io._research_search_attempts = 0
research_io._research_primary_failures = 0
research_io._research_backup_hits = 0
orig_searx = w.searxng_search
w.searxng_search = lambda cfg, query, log=None, raise_errors=False: (_ for _ in ()).throw(OSError("connection refused"))
seen_budget = []


def budgeted(cfg, query, limit, timeout, log=None):
    seen_budget.append(cfg.get("_FREE_FALLBACK_BUDGET"))
    if not cfg["_FREE_FALLBACK_BUDGET"].take():
        return [], ""
    return [{"title": "Mira", "url": "https://example.com/mira", "content": "x"}], "ollama"


w.free_fallback_search = budgeted
found = research_io.search("Mira Solberg")
check([m["url"] for m in found] == ["https://example.com/mira"] and any("ollama answered as a free fallback" in e for e in events),
      f"SearXNG down: the free fallback answers: {found} {events}")
try:
    research_io.search("Mira Solberg")
    check(False, "the allowance of the run is used up")
except RuntimeError as exc:
    check("research_search_backend_unavailable" in str(exc) and seen_budget[0] is seen_budget[1],
          "after the allowance the outage stays an outage; one allowance per run")
check("_free_fallback_budget = web_providers.Budget(" in (ROOT / "tools" / "ember_browse_worker.py").read_text(encoding="utf-8"),
      "each run gets its own allowance")
w.searxng_search = orig_searx
w.free_fallback_search = orig_free
w.db_connect = orig_connect
admin.close()
tmp.cleanup()

print("CoreAI web search providers 0.8.79 (worker): Tavily and Ollama after SearXNG, shared 31-day limits, "
      "pauses, PHP keys, preflight and Deep Research allowance OK")
