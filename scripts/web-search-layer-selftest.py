"""CoreAI 0.8.59: the search layer of the browser worker and Deep Research, offline.

tools/coreai_web_search.py names the engines that refused a search, keeps a minimum distance
between SearXNG requests, answers repeat requests from memory and asks Wikipedia directly when
SearXNG finds nothing or cannot be reached. The worker reports all of it on the browser card
and in its preflight check. No request leaves this test.
"""
import importlib.util
import sys
import types
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools"))
sys.dont_write_bytecode = True


def check(ok, why):
    if not ok:
        print(f"Web search layer FAIL: {why}", file=sys.stderr)
        sys.exit(1)


def have(module):
    try:
        return importlib.util.find_spec(module) is not None
    except (ImportError, ValueError):
        return False


# The worker needs its dependencies only at run time; placeholders do for these parts.
for name in ("pymysql",):
    if not have(name):
        sys.modules[name] = types.ModuleType(name)
if not have("requests"):
    req = types.ModuleType("requests")
    req.exceptions = types.SimpleNamespace(ReadTimeout=type("ReadTimeout", (Exception,), {}),
                                           ConnectTimeout=type("ConnectTimeout", (Exception,), {}),
                                           ConnectionError=type("ConnectionError", (Exception,), {}))
    req.get = None
    sys.modules["requests"] = req
if not have("playwright"):
    pw = types.ModuleType("playwright")
    sync = types.ModuleType("playwright.sync_api")
    sync.sync_playwright = None
    sync.TimeoutError = type("TimeoutError", (Exception,), {})
    sys.modules["playwright"] = pw
    sys.modules["playwright.sync_api"] = sync

import coreai_web_search as ws  # noqa: E402

spec = importlib.util.spec_from_file_location("ember_browse_worker", ROOT / "tools" / "ember_browse_worker.py")
w = importlib.util.module_from_spec(spec)
spec.loader.exec_module(w)

# The operator's two measurements of 04.12.2026.
PROBE_8888 = {"results": [], "unresponsive_engines": [
    ["brave", "too many requests"], ["duckduckgo", "CAPTCHA"], ["google cse", "too many requests"],
    ["startpage", "Suspended: CAPTCHA"]]}
PROBE_ENGINES = {"qwant": "access denied", "yahoo": "HTTP protocol error", "yep": "HTTP error",
                 "brave": "Suspended: too many requests"}

# 1. Reasons and engines.
for reason, code in (("too many requests", "too_many_requests"), ("CAPTCHA", "captcha"),
                     ("Suspended: CAPTCHA", "suspended"), ("Suspended: too many requests", "suspended"),
                     ("access denied", "access_denied"), ("HTTP protocol error", "error"), ("HTTP error", "error"),
                     ("timeout", "timeout"), ("HTTP error 429", "too_many_requests"), ("", "error"), (None, "error")):
    check(ws.block_code(reason) == code, f"reason {reason!r} is {code}")
for engine, reason in PROBE_ENGINES.items():
    check(ws.blocked_engines({"unresponsive_engines": [[engine, reason]]})[0]["code"] == ws.block_code(reason),
          f"measured engine {engine}")
blocked = ws.blocked_engines(PROBE_8888)
check(blocked == [{"engine": "brave", "code": "too_many_requests"}, {"engine": "duckduckgo", "code": "captcha"},
                  {"engine": "google_cse", "code": "too_many_requests"}, {"engine": "startpage", "code": "suspended"}],
      f"probe parsed: {blocked}")
check(ws.blocked_engines({"unresponsive_engines": [[7, "x"], ["x" * 40, "CAPTCHA"], [], "brave",
                                                   {"engine": "Qwant", "error": "access denied"}]})
      == [{"engine": "qwant", "code": "access_denied"}], "odd entries dropped, object form read")
check(ws.blocked_engines(None) == [] and ws.blocked_engines({"results": []}) == [], "no list")
check(ws.blocked_text(blocked) == "Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA), Google CSE (zu viele Anfragen), "
      "Startpage (nach CAPTCHA pausiert)", ws.blocked_text(blocked))
check(ws.blocked_text(blocked[:2], english=True) == "Brave (too many requests), DuckDuckGo (CAPTCHA)", "English text")
check(ws.merge_blocked(blocked[:1], [{"engine": "brave", "code": "captcha"}]) == [{"engine": "brave", "code": "captcha"}],
      "one entry per engine")

# 2. Memory: cache with a lifetime and a size, pacing with a measured wait.
now = [100.0]
slept = []
mem = ws.SearchMemory(clock=lambda: now[0], sleep=lambda s: (slept.append(round(s, 3)), now.__setitem__(0, now[0] + s)),
                      size=2)
mem.put("a", 1, 600)
check(mem.get("a", 600) == 1, "fresh entry")
now[0] += 601
check(mem.get("a", 600) is None, "old entry gone")
mem.put("a", 1, 600)
mem.put("b", 2, 600)
mem.put("c", 3, 600)
check(mem.get("a", 600) is None and mem.get("c", 600) == 3, "size bound drops the oldest")
mem.put("d", 4, 0)
check(mem.get("d", 600) is None, "ttl 0 stores nothing")
mem.pace(1500)
check(slept == [], "first request waits for nothing")
now[0] += 0.5
mem.pace(1500)
check(slept == [1.0], f"second request waits the rest of the distance: {slept}")
now[0] += 5
mem.pace(1500)
check(slept == [1.0], "a later request does not wait")
mem.pace(0)
check(slept == [1.0], "distance 0 never waits")


class Resp:
    def __init__(self, data, status=200):
        self.data, self.status_code = data, status

    def raise_for_status(self):
        if self.status_code >= 400:
            raise OSError(f"HTTP {self.status_code}")

    def json(self):
        return self.data


calls = []


def fake_get(answers):
    def get(url, params=None, timeout=None, headers=None):
        calls.append({"url": url, "params": dict(params or {}), "ua": (headers or {}).get("User-Agent", "")})
        if "wikipedia.org" in url:
            key = url.split("//")[1].split(".")[0] + ":" + params.get("gsrsearch", "")
        else:
            key = params.get("q", "")
        answer = answers.get(key, {"results": []} if "wikipedia" not in url else {"batchcomplete": True})
        if isinstance(answer, Exception):
            raise answer
        return Resp(answer)
    return get


# 3. SearXNG requests: memory only for pages with hits, errors raise.
cfg = {"STU_EMBER_WEB_CACHE_TTL": "600", "STU_EMBER_WEB_MIN_INTERVAL_MS": "0"}
mem = ws.SearchMemory()
hits = {"results": [{"title": "Gemma", "url": "https://ollama.com/library/gemma4", "content": "x"}]}
get = fake_get({"Gemma": hits, "blockiert": PROBE_8888, "kaputt": OSError("refused")})
calls.clear()
check(ws.searxng_fetch(cfg, "http://s/search", "Gemma", 5, get, "UA", mem)["results"] == hits["results"]
      and ws.searxng_fetch(cfg, "http://s/search", "Gemma", 5, get, "UA", mem)["results"] == hits["results"]
      and len(calls) == 1, "repeat request from memory")
ws.searxng_fetch(cfg, "http://s/search", "blockiert", 5, get, "UA", mem)
ws.searxng_fetch(cfg, "http://s/search", "blockiert", 5, get, "UA", mem)
check(len(calls) == 3, "a blocked empty page is never kept")
try:
    ws.searxng_fetch(cfg, "http://s/search", "kaputt", 5, get, "UA", mem)
    check(False, "an unreachable SearXNG raises")
except OSError:
    pass
check(calls[0]["params"] == {"q": "Gemma", "format": "json", "language": "de", "safesearch": "1"}, "production parameters")

# 4. Wikipedia rows and search.
pages = {"query": {"pages": {
    "2": {"index": 2, "title": "Stargate – Kommando SG-1", "extract": "Eine <b>Serie</b> &amp; mehr.",
          "fullurl": "https://de.wikipedia.org/wiki/Stargate_%E2%80%93_Kommando_SG-1"},
    "1": {"index": 1, "title": "Daniel Jackson (Stargate)", "extract": "Dr. Daniel Jackson\nist eine Figur.",
          "fullurl": "https://evil.example/wiki/x"},
    "-1": {"index": 3, "title": "Fehlt", "missing": True}}}}
rows = ws.wikipedia_rows(pages, "de", 5)
check([r["title"] for r in rows] == ["Daniel Jackson (Stargate) (Wikipedia)", "Stargate – Kommando SG-1 (Wikipedia)"],
      f"order and missing pages: {rows}")
check(rows[0]["url"] == "https://de.wikipedia.org/wiki/Daniel_Jackson_(Stargate)"
      and rows[0]["content"] == "Dr. Daniel Jackson ist eine Figur." and rows[1]["content"] == "Eine Serie & mehr.",
      "article URL on Wikipedia itself, plain text")
check(ws.wikipedia_rows(pages, "fr", 5) == [] and ws.wikipedia_rows({"error": 1}, "de", 5) == [], "only de/en, bad answers")
mem = ws.SearchMemory()
calls.clear()
get = fake_get({"en:Nebelfalke": {"query": {"pages": [{"index": 1, "title": "Nebelfalke", "extract": "A hawk."}]}}})
found = ws.wikipedia_search(cfg, "Nebelfalke", 4, 12, get, version="0.8.59", memory=mem)
check([c["url"] for c in calls] == ["https://de.wikipedia.org/w/api.php", "https://en.wikipedia.org/w/api.php"]
      and found[0]["url"] == "https://en.wikipedia.org/wiki/Nebelfalke", "German first, then English")
check(calls[0]["ua"] == "CoreAI-TCI-Interface/0.8.59 (+https://github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface)",
      f"named client: {calls[0]['ua']}")
check(calls[0]["params"]["gsrsearch"] == "Nebelfalke" and calls[0]["params"]["exintro"] == "1"
      and calls[0]["params"]["gsrlimit"] == "4" and calls[0]["params"]["generator"] == "search", "search parameters")
calls.clear()
ws.wikipedia_search(cfg, "Nebelfalke", 4, 12, get, memory=mem)
check([c["url"] for c in calls] == ["https://de.wikipedia.org/w/api.php"],
      "the English article comes from memory the second time; an empty answer is never kept")
logged = []
check(ws.wikipedia_search(cfg, "Fehler", 4, 12, fake_get({"de:Fehler": OSError("x"), "en:Fehler": OSError("y")}),
                          memory=ws.SearchMemory(), log=logged.append) == []
      and len(logged) == 2 and "nicht erreichbar" in logged[0], "an unreachable Wikipedia gives nothing, logged")
calls.clear()
check(ws.wikipedia_search(dict(cfg, STU_EMBER_WEB_WIKIPEDIA="0"), "Nebelfalke", 4, 12, get, memory=ws.SearchMemory()) == []
      and calls == [], "switched off: no request")

# 5. The worker's search: blocked engines in meta, Wikipedia directly, SearXNG alone for the check.
w.web_search.MEMORY = ws.SearchMemory()
wcfg = {"STU_EMBER_WEB_URL": "http://127.0.0.1:18889/search", "STU_EMBER_WEB_LIMIT": "4",
        "STU_EMBER_WEB_CACHE_TTL": "0", "STU_EMBER_WEB_MIN_INTERVAL_MS": "0"}
answers = {"stargate sg1 daniel jackson": PROBE_8888, "de:stargate sg1 daniel jackson": pages}
w.requests.get = fake_get(answers)
calls.clear()
meta = {}
log = []
rows = w.searxng_search(wcfg, "stargate sg1 daniel jackson", log=log.append, meta=meta)
check(len(rows) == 2 and meta["search_provider"] == "wikipedia" and meta["backend_available"] is True
      and len(meta["blocked"]) == 4, f"blocked search answered by Wikipedia: {meta}")
check(any("abgewiesen von Brave (zu viele Anfragen)" in line for line in log)
      and any("wikipedia: 2 artikel" in line for line in log), f"worker log names it: {log}")
check(w.search_tell("Mara", rows, meta) == "Die Suchmaschinen haben abgewiesen (Brave (zu viele Anfragen), "
      "DuckDuckGo (CAPTCHA), Google CSE (zu viele Anfragen), Startpage (nach CAPTCHA pausiert)); 2 Artikel direkt aus Wikipedia",
      w.search_tell("Mara", rows, meta))
check(w.search_tell("Mara", [], meta).startswith("Die Suchmaschinen haben abgewiesen (Brave")
      and w.search_tell("Mara", [], meta).endswith("Mara schaut direkt auf Webseiten"), "no hits anywhere")
check(w.search_tell("Mara", [], {}) == "Keine Suchtreffer, Mara schaut direkt auf Webseiten"
      and w.search_tell("Mara", rows[:1], {"search_provider": "searxng"}) == "1 Treffer gefunden", "ordinary lines stay")
calls.clear()
check(w.searxng_search(wcfg, "stargate sg1 daniel jackson", meta=meta, wikipedia=False) == []
      and all("wikipedia" not in c["url"] for c in calls), "wikipedia=False asks SearXNG alone")
answers["Daniel Jackson"] = OSError("connection refused")
answers["de:Daniel Jackson"] = pages
meta = {}
rows = w.searxng_search(wcfg, "Daniel Jackson", meta=meta)
check(len(rows) == 2 and meta["backend_available"] is False and meta["search_provider"] == "wikipedia",
      "SearXNG down: Wikipedia answers, the outage is kept")
check(w.search_tell("Mara", rows, meta) == "Die Suche ist gerade nicht erreichbar; 2 Artikel direkt aus Wikipedia",
      w.search_tell("Mara", rows, meta))
try:
    w.searxng_search(wcfg, "Daniel Jackson", raise_errors=True)
    check(False, "raise_errors still raises for Deep Research")
except OSError:
    pass

# 6. Preflight: the blocked engines by name, in English; Wikipedia as its own check.
answers["Wikipedia"] = PROBE_8888
status, message = w.searxng_preflight(wcfg)
check(status == 1 and "returned no usable links" in message
      and "engines that refused it: Brave (too many requests), DuckDuckGo (CAPTCHA)" in message
      and "from Wikipedia" in message and message.isascii(), f"preflight names the engines: {message}")
answers["Wikipedia"] = {"results": [{"title": "Wikipedia", "url": "https://wikipedia.org/"}]}
check(w.searxng_preflight(dict(wcfg, STU_EMBER_WEB_CACHE_TTL="600")) == (0, ""), "usable links pass")
answers["Wikipedia"] = {"results": []}
check(w.searxng_preflight(dict(wcfg, STU_EMBER_WEB_CACHE_TTL="600"))[0] == 1, "the check never answers from memory")
answers["de:Wikipedia"] = {"query": {"pages": [{"index": 1, "title": "Wikipedia", "extract": "Enzyklopaedie"}]}}
check(w.wikipedia_preflight(wcfg) == (0, ""), "Wikipedia check passes")
answers["de:Wikipedia"] = OSError("blocked")
answers["en:Wikipedia"] = OSError("blocked")
status, message = w.wikipedia_preflight(wcfg)
check(status == 1 and message.startswith("Wikipedia's public search did not answer") and message.isascii(), message)
check(w.wikipedia_preflight(dict(wcfg, STU_EMBER_WEB_WIKIPEDIA="0")) == (3, ""), "switched off: its own code")

# 7. CoreAI's own SearXNG keeps only the engines that answered from a real server (04.12.2026),
# switches them on (newer SearXNG releases ship them off) and restarts when its settings change.
import re  # noqa: E402

MEASURED = ["google", "bing", "mwmbl", "seznam"]
REFUSED = ["duckduckgo", "brave", "startpage", "qwant", "yahoo", "yep"]
for template in ("config/runtime/searxng-settings.yml.template", "config/searxng-settings.yml.template"):
    text = (ROOT / template).read_text(encoding="utf-8")
    body = "\n".join(line for line in text.splitlines() if not line.lstrip().startswith("#"))
    keep = re.search(r"^use_default_settings:\n  engines:\n    keep_only:\n((?:      - [a-z_]+\n)+)", body + "\n", re.M)
    check(keep is not None, f"{template}: keep_only list")
    check(re.findall(r"- ([a-z_]+)", keep.group(1)) == MEASURED, f"{template}: only the measured engines")
    switched_on = re.findall(r"^  - name: ([a-z_]+)\n    disabled: false$", body, re.M)
    check(switched_on == MEASURED, f"{template}: each measured engine switched on: {switched_on}")
    check(not any(re.search(rf"^\s*- (?:name: )?{name}$", body, re.M) for name in REFUSED),
          f"{template}: no engine that refused the server")
    check("limiter: false" in body and "- json" in body, f"{template}: JSON for CoreAI, no limiter")
install = (ROOT / "scripts" / "install.sh").read_text(encoding="utf-8")
check('cmp -s "$searxng_tmp" "$PROJECT_ROOT/var/searxng/config/settings.yml"' in install
      and "SEARXNG_SETTINGS_CHANGED=1" in install and "compose up -d --force-recreate searxng" in install,
      "the Compose installer restarts SearXNG when its settings change")
check("docker restart ember-coreui-searxng" in (ROOT / "scripts" / "install-native.sh").read_text(encoding="utf-8"),
      "the native installer restarts SearXNG with its settings")

# 0.9.12 (#452): the worker reads the operator's search switches from config.local.php the way the
# chat does, a bare true or false included. Before, it never read STU_EMBER_WEB_WIKIPEDIA (Wikipedia
# stayed on for Recherche and Deep Research) and a bare false never reached any switch.
import os  # noqa: E402
import tempfile  # noqa: E402
with tempfile.TemporaryDirectory() as tmp:
    conf = os.path.join(tmp, "config.local.php")

    def parsed(body):
        with open(conf, "w", encoding="utf-8") as fh:
            fh.write("<?php\n" + body)
        return w.parse_php_config(conf)

    check(w.DEFAULTS.get("STU_EMBER_WEB_WIKIPEDIA") == "1" and ws.wikipedia_enabled(parsed("")),
          "Wikipedia is on without a line, as in the chat")
    off = parsed("define('STU_EMBER_WEB_WIKIPEDIA', false);\ndefine('STU_DEEP_RESEARCH_BACKUP_SEARCH', FALSE);\n"
                 "define('STU_EMBER_WEB_CACHE_TTL', 30);\ndefine('STU_EMBER_WEB_MIN_INTERVAL_MS', 4000);\n"
                 "define('STU_DEEP_RESEARCH_FREE_FALLBACKS', 0);\n")
    check(off["STU_EMBER_WEB_WIKIPEDIA"] == "0" and not ws.wikipedia_enabled(off),
          "define('STU_EMBER_WEB_WIKIPEDIA', false) switches Wikipedia off in the worker")
    check(not w.cfg_bool(off, "STU_DEEP_RESEARCH_BACKUP_SEARCH", True), "a bare FALSE switches the backup search off")
    # 0.9.16: read only when set (Admin Core can set it otherwise); without a line the allowance stays 6.
    check("STU_DEEP_RESEARCH_FREE_FALLBACKS" in w.READ_WHEN_SET and "STU_DEEP_RESEARCH_FREE_FALLBACKS" not in parsed("")
          and w.cfg_int(parsed(""), "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50) == 6
          and w.cfg_int(off, "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50) == 0,
          "an allowance of 0 keeps Tavily and Ollama's web search out of Deep Research, as the README says")
    check(off["STU_EMBER_WEB_CACHE_TTL"] == "30" and off["STU_EMBER_WEB_MIN_INTERVAL_MS"] == "4000",
          "the cache time and the distance between SearXNG requests reach the worker")
    on = parsed("define('STU_EMBER_WEB_WIKIPEDIA', true);\n"
                "define('STU_DEEP_RESEARCH_BACKUP_SEARCH', getenv('COREAI_TEST_UNSET_SWITCH') ?: false);\n"
                "define('STU_EMBER_BROWSE_ALLOW_PRIVATE', TRUE);\n")
    check(on["STU_EMBER_WEB_WIKIPEDIA"] == "1" and on["STU_DEEP_RESEARCH_BACKUP_SEARCH"] == "0",
          "a bare true, and false after an unset getenv(), are read as switches")
    check(on["STU_EMBER_BROWSE_ALLOW_PRIVATE"] == "1",
          "a bare TRUE counts too (0.9.12 behaviour change: the worker ignored it before)")
    text = parsed("define('STU_EMBER_WEB_URL', 'http://searxng:8080/search');\ndefine('STU_EMBER_WEB_WIKIPEDIA', '0');\n")
    check(text["STU_EMBER_WEB_URL"] == "http://searxng:8080/search" and text["STU_EMBER_WEB_WIKIPEDIA"] == "0",
          "quoted values are read as before")
    check("STU_EMBER_WEB_WIKIPEDIA" in (ROOT / "api" / "config.local.php.example").read_text(encoding="utf-8"),
          "the switch is in the configuration example")

print("CoreAI web search layer 0.8.59: blocked engines, memory and distance, Wikipedia, browser card, preflight and SearXNG engines; "
      "0.9.12: the worker reads the search switches (bare true and false included) OK")
