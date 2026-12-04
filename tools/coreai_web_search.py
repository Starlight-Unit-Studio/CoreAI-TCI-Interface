# -*- coding: utf-8 -*-
"""0.8.59: the search layer of the browser worker and Deep Research, the same rules as
api/console_web_search.php for the chat.

- SearXNG names the engines that refused a query ("unresponsive_engines": CAPTCHA, too many
  requests, suspended). An empty page with such engines is a blocked search, not "nothing
  found"; callers get the engines in ``meta["blocked"]``.
- Requests to SearXNG keep a minimum distance (STU_EMBER_WEB_MIN_INTERVAL_MS) within this
  worker process, and the same request within STU_EMBER_WEB_CACHE_TTL seconds is answered
  from memory (only pages with hits), so a research run does not trip rate limits.
- Wikipedia's public API (free, no key, no account) answers directly when SearXNG finds
  nothing or is not reachable: German first, then English.

The browser container mounts the project read-only, so cache and pacing live in this
process, never on disk. Nothing is sent anywhere except the search words themselves.
"""
import html
import re
import threading
import time
from collections import OrderedDict
from urllib.parse import quote

BLOCK_CODES = ("captcha", "too_many_requests", "access_denied", "timeout", "suspended", "error")
ENGINE_NAMES = {
    "brave": "Brave", "duckduckgo": "DuckDuckGo", "google": "Google", "google_cse": "Google CSE",
    "startpage": "Startpage", "bing": "Bing", "qwant": "Qwant", "mojeek": "Mojeek", "yahoo": "Yahoo",
    "presearch": "Presearch", "wikipedia": "Wikipedia", "wikidata": "Wikidata", "yandex": "Yandex",
    "seznam": "Seznam", "yep": "Yep", "mwmbl": "Mwmbl", "wiby": "Wiby", "ecosia": "Ecosia",
}
REASONS_DE = {
    "captcha": "CAPTCHA", "too_many_requests": "zu viele Anfragen", "access_denied": "Zugriff verweigert",
    "timeout": "keine Antwort", "suspended": "nach CAPTCHA pausiert", "error": "Fehler",
}
REASONS_EN = {
    "captcha": "CAPTCHA", "too_many_requests": "too many requests", "access_denied": "access denied",
    "timeout": "no answer", "suspended": "suspended after a CAPTCHA", "error": "error",
}
USER_AGENT = "CoreAI-TCI-Interface/{version} (+https://github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface)"


def block_code(reason):
    """SearXNG's reason for an unresponsive engine as a short code (pure)."""
    r = str(reason or "").strip().lower()
    if r.startswith("suspended"):
        return "suspended"
    if "captcha" in r:
        return "captcha"
    if "too many requests" in r or re.search(r"\b429\b", r):
        return "too_many_requests"
    if "access denied" in r or re.search(r"\b403\b", r):
        return "access_denied"
    if "timeout" in r or "timed out" in r:
        return "timeout"
    return "error"


def blocked_engines(data):
    """[{"engine": ..., "code": ...}] for the engines SearXNG lists as unresponsive (pure)."""
    items = data.get("unresponsive_engines") if isinstance(data, dict) else None
    if not isinstance(items, list):
        return []
    out = OrderedDict()
    for item in items:
        if isinstance(item, dict) and "engine" in item:
            item = [item.get("engine"), item.get("error") or item.get("reason") or ""]
        if not isinstance(item, (list, tuple)) or not item or not isinstance(item[0], str):
            continue
        name = re.sub(r"[^a-z0-9]+", "_", item[0].lower()).strip("_")
        if not name or len(name) > 30:
            continue
        reason = item[1] if len(item) > 1 and isinstance(item[1], str) else ""
        out[name] = {"engine": name, "code": block_code(reason)}
        if len(out) >= 12:
            break
    return list(out.values())


def merge_blocked(known, more):
    out = OrderedDict()
    for row in list(known or []) + list(more or []):
        if isinstance(row, dict) and isinstance(row.get("engine"), str):
            out[row["engine"]] = row
    return list(out.values())[:12]


def blocked_text(blocked, english=False):
    """"Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA)" (pure); English for terminal output."""
    reasons = REASONS_EN if english else REASONS_DE
    parts = []
    for row in blocked or []:
        engine = str(row.get("engine") or "")
        if not engine:
            continue
        name = ENGINE_NAMES.get(engine) or engine.replace("_", " ").capitalize()
        parts.append(f"{name} ({reasons.get(row.get('code'), reasons['error'])})")
    return ", ".join(parts)


def _int(cfg, key, default, minimum, maximum):
    try:
        value = int(str(cfg.get(key, default)).strip())
    except (TypeError, ValueError):
        value = int(default)
    return max(minimum, min(maximum, value))


def wikipedia_enabled(cfg):
    value = str(cfg.get("STU_EMBER_WEB_WIKIPEDIA", "1")).strip().lower()
    return value not in ("0", "false", "no", "off", "nein", "")


class SearchMemory:
    """Pacing and a small result cache for one worker process (thread-safe)."""

    def __init__(self, clock=time.monotonic, sleep=time.sleep, size=128):
        self._lock = threading.Lock()
        self._pace = threading.Lock()
        self._last = None
        self._cache = OrderedDict()
        self._clock = clock
        self._sleep = sleep
        self._size = size

    def get(self, key, ttl):
        if ttl <= 0:
            return None
        with self._lock:
            entry = self._cache.get(key)
            if not entry:
                return None
            if self._clock() - entry[0] > ttl:
                self._cache.pop(key, None)
                return None
            self._cache.move_to_end(key)
            return entry[1]

    def put(self, key, value, ttl):
        if ttl <= 0:
            return
        with self._lock:
            self._cache[key] = (self._clock(), value)
            self._cache.move_to_end(key)
            while len(self._cache) > self._size:
                self._cache.popitem(last=False)

    def pace(self, interval_ms):
        """Wait until the last request is at least interval_ms ago (at most one interval)."""
        if interval_ms <= 0:
            return
        with self._pace:
            now = self._clock()
            if self._last is not None:
                wait = min(interval_ms / 1000.0, self._last + interval_ms / 1000.0 - now)
                if wait > 0:
                    self._sleep(wait)
            self._last = self._clock()


MEMORY = SearchMemory()


def searxng_fetch(cfg, base, variant, timeout, get, user_agent, memory=None):
    """One SearXNG request, from memory when fresh. Raises on transport and HTTP errors."""
    memory = memory or MEMORY
    ttl = _int(cfg, "STU_EMBER_WEB_CACHE_TTL", 600, 0, 3600)
    key = ("searxng", base, variant)
    cached = memory.get(key, ttl)
    if cached is not None:
        return cached
    memory.pace(_int(cfg, "STU_EMBER_WEB_MIN_INTERVAL_MS", 1500, 0, 10000))
    resp = get(base, params={"q": variant, "format": "json", "language": "de", "safesearch": "1"},
               timeout=timeout, headers={"User-Agent": user_agent})
    resp.raise_for_status()
    data = resp.json()
    if isinstance(data, dict) and isinstance(data.get("results"), list) and data["results"]:
        memory.put(key, {"results": data["results"][:50]}, ttl)
    return data


def wikipedia_page_url(lang, title):
    return f"https://{lang}.wikipedia.org/wiki/" + quote(str(title).replace(" ", "_"), safe="/:(),")


def wikipedia_rows(data, lang, limit):
    """Rows {title,url,content} from a Wikipedia search answer with extracts (pure)."""
    if lang not in ("de", "en") or not isinstance(data, dict):
        return []
    pages = ((data.get("query") or {}) if isinstance(data.get("query"), dict) else {}).get("pages")
    if isinstance(pages, dict):
        pages = list(pages.values())
    if not isinstance(pages, list):
        return []
    pages = sorted((p for p in pages if isinstance(p, dict)), key=lambda p: int(p.get("index") or 0))
    out = []
    for page in pages:
        title = page.get("title")
        if page.get("missing") or not isinstance(title, str):
            continue
        title = re.sub(r"[\x00-\x1f]+", " ", title).strip()
        if not title:
            continue
        text = html.unescape(re.sub(r"<[^>]+>", " ", str(page.get("extract") or "")))
        text = re.sub(r"\s+", " ", text).strip()
        url = page.get("fullurl")
        if not (isinstance(url, str) and url.startswith(f"https://{lang}.wikipedia.org/wiki/")):
            url = wikipedia_page_url(lang, title)
        out.append({"title": title + " (Wikipedia)", "url": url, "content": text})
        if len(out) >= limit:
            break
    return out


def wikipedia_search(cfg, words, limit, timeout, get, version="1", memory=None, log=None):
    """Wikipedia's public search, German first, then English. Raises nothing; [] when unreachable."""
    memory = memory or MEMORY
    words = re.sub(r"\s+", " ", str(words or "")).strip()[:200]
    if not words or not wikipedia_enabled(cfg):
        return []
    limit = max(1, min(10, int(limit)))
    ttl = _int(cfg, "STU_EMBER_WEB_CACHE_TTL", 600, 0, 3600)
    for lang in ("de", "en"):
        key = ("wikipedia", lang, words, limit)
        rows = memory.get(key, ttl)
        if rows is None:
            try:
                resp = get(f"https://{lang}.wikipedia.org/w/api.php", params={
                    "action": "query", "format": "json", "formatversion": "2", "generator": "search",
                    "gsrsearch": words, "gsrlimit": str(limit), "prop": "extracts|info", "inprop": "url",
                    "exintro": "1", "explaintext": "1", "exsentences": "4", "exlimit": str(limit), "redirects": "1",
                }, timeout=min(int(timeout), 10), headers={"User-Agent": USER_AGENT.format(version=version)})
                resp.raise_for_status()
                rows = wikipedia_rows(resp.json(), lang, limit)
            except Exception as exc:
                if log:
                    log(f"  wikipedia ({lang}) nicht erreichbar: {type(exc).__name__}")
                rows = []
            if rows:
                memory.put(key, rows, ttl)
        if rows:
            return [dict(row) for row in rows]
    return []
