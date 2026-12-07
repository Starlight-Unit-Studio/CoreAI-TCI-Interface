# -*- coding: utf-8 -*-
"""0.8.79: the free web search fallbacks for the browser worker and Deep Research, the twin of
api/web_search_providers.php (same rows in stu_app_settings, same limits, same pauses).

Order after SearXNG: Tavily, then Ollama's web search; Wikipedia comes after them in the
callers. A provider is asked only when the Inhaber switched it on in Admin Core and entered its
key there.

Never paid:
- Tavily only with search_depth "basic" (1 credit), auto_parameters off, no answer, no raw
  content, no images, no live fetch; an account with pay-as-you-go is refused in Admin Core and
  HTTP 433 pauses Tavily until a key is saved again.
- A hard limit per provider over a rolling 31 days (Tavily at most 1000). A request is counted
  before it is sent and never given back. The counter row is changed only by compare-and-swap
  on its whole value with a growing revision, so PHP and every worker process share it.
- 432 pauses for a day, 429 for Retry-After (30 s to 1 h), 401 and 403 until a new key.

Keys are opened with the server's database password (coreai_browse_sessions.open_sealed) only
when a request is built; they are never logged. Only the search words leave the server.
"""
import html
import json
import random
import re
import threading
import time
from datetime import datetime, timezone
from urllib.parse import urlsplit

WINDOW_DAYS = 31
ORDER = ("tavily", "ollama")
PROVIDERS = {
    "tavily": {"label": "Tavily", "cap_default": 900, "cap_max": 1000,
               "search_url": "https://api.tavily.com/search"},
    "ollama": {"label": "Ollama-Websuche", "cap_default": 300, "cap_max": 1000,
               "search_url": "https://ollama.com/api/web_search"},
}
PAUSES = ("key", "limit", "paygo", "rate")
MAX_RESULTS = 10
CONTENT_CHARS = 2000
USER_AGENT = "CoreAI-TCI-Interface (+https://github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface)"


class Budget:
    """A small allowance shared by threads (Deep Research: free fallbacks per run)."""

    def __init__(self, count):
        self._left = max(0, int(count))
        self._lock = threading.Lock()

    def take(self):
        with self._lock:
            if self._left <= 0:
                return False
            self._left -= 1
            return True


def setting(provider, part):
    return f"websearch_{provider}_{part}"


def purpose(provider):
    return f"websearch-{provider}"


def key_valid(provider, value):
    """A key as stored (pure): Tavily "tvly-...", Ollama printable without spaces; "" when not."""
    key = str(value or "").strip()
    if provider == "tavily":
        return key if re.fullmatch(r"tvly-[A-Za-z0-9_-]{8,200}", key) else ""
    if provider == "ollama":
        return key if re.fullmatch(r"[\x21-\x7e]{16,400}", key) else ""
    return ""


def cap(value, provider):
    spec = PROVIDERS[provider]
    if isinstance(value, bool) or not (isinstance(value, int) or (isinstance(value, str) and re.fullmatch(r"\s*\d{1,6}\s*", value))):
        return spec["cap_default"]
    return max(1, min(spec["cap_max"], int(value)))


def day(ts):
    return datetime.fromtimestamp(int(ts), tz=timezone.utc).strftime("%Y-%m-%d")


def usage_decode(raw):
    """The usage row as stored, cleaned (pure)."""
    out = {"rev": 0, "days": {}, "pause": "", "paused_until": 0}
    try:
        data = json.loads(raw) if isinstance(raw, str) and raw else None
    except ValueError:
        data = None
    if not isinstance(data, dict):
        return out
    try:
        out["rev"] = max(0, int(data.get("rev") or 0))
    except (TypeError, ValueError):
        out["rev"] = 0
    days = data.get("days")
    if isinstance(days, dict):
        for key, count in days.items():
            if isinstance(key, str) and re.fullmatch(r"\d{4}-\d{2}-\d{2}", key):
                try:
                    out["days"][key] = max(0, int(count))
                except (TypeError, ValueError):
                    continue
    pause = str(data.get("pause") or "")
    if pause in PAUSES:
        out["pause"] = pause
        try:
            out["paused_until"] = max(0, int(data.get("paused_until") or 0))
        except (TypeError, ValueError):
            out["paused_until"] = 0
    return out


def used(usage, now):
    """Requests in the last 31 days, today included (pure)."""
    first, last = day(now - (WINDOW_DAYS - 1) * 86400), day(now)
    return sum(int(n) for d, n in (usage.get("days") or {}).items() if first <= d <= last)


def prune(usage, now):
    first = day(now - (WINDOW_DAYS - 1) * 86400)
    out = dict(usage)
    out["days"] = {d: int(n) for d, n in sorted((usage.get("days") or {}).items()) if d >= first}
    return out


def blocked_reason(usage, limit, now):
    """'' when the provider may be asked; 'cap', 'paused_key', 'paused_paygo', 'paused_limit', 'paused_rate'."""
    pause = usage.get("pause") or ""
    if pause in ("key", "paygo"):
        return "paused_" + pause
    if pause in ("limit", "rate") and int(usage.get("paused_until") or 0) > now:
        return "paused_" + pause
    return "cap" if used(usage, now) >= limit else ""


def pause_until(pause, now, retry_after=0):
    if pause == "limit":
        return now + 86400
    if pause == "rate":
        return now + max(30, min(3600, retry_after if retry_after > 0 else 300))
    return 0


def pause_for_status(provider, status):
    if status in (401, 403):
        return "key"
    if status == 429:
        return "rate"
    # 402 Payment Required (Ollama: no free web search allowance left): never pay, wait a day.
    if status == 402:
        return "limit"
    if provider == "tavily" and status == 432:
        return "limit"
    if provider == "tavily" and status == 433:
        return "paygo"
    return ""


def _clean(value, maximum):
    text = html.unescape(re.sub(r"<[^>]+>", " ", str(value or "")))
    text = re.sub(r"\s+", " ", text).strip()
    return text[:maximum - 1] + "…" if len(text) > maximum else text


def rows(data, limit):
    """Rows {title,url,content} from a Tavily or Ollama answer (pure): http(s) only, no duplicates."""
    items = data.get("results") if isinstance(data, dict) else None
    if not isinstance(items, list):
        return []
    limit = max(1, min(MAX_RESULTS, int(limit)))
    out, seen = [], set()
    for item in items:
        if not isinstance(item, dict):
            continue
        url = str(item.get("url") or "").strip()
        if not re.fullmatch(r"https?://\S+", url, re.I) or len(url) > 2048:
            continue
        try:
            parts = urlsplit(url)
        except ValueError:
            continue
        if not parts.hostname or parts.username or parts.password:
            continue
        title = _clean(item.get("title"), 300)
        content = _clean(item.get("content"), CONTENT_CHARS)
        if not (title or content):
            continue
        key = url.lower().rstrip("/")
        if key in seen:
            continue
        seen.add(key)
        out.append({"title": title, "url": url, "content": content})
        if len(out) >= limit:
            break
    return out


def request_body(provider, query, limit):
    """Tavily: only what costs one credit (pure)."""
    limit = max(1, min(MAX_RESULTS, int(limit)))
    query = re.sub(r"\s+", " ", str(query or "")).strip()[:400]
    if provider == "tavily":
        return {"query": query, "search_depth": "basic", "topic": "general", "max_results": limit,
                "auto_parameters": False, "include_answer": False, "include_raw_content": False,
                "include_images": False, "include_image_descriptions": False, "include_favicon": False}
    return {"query": query, "max_results": limit}


def _open_key(sealed, provider, db_pass):
    if not sealed:
        return ""
    try:
        import coreai_browse_sessions as boxes
    except ImportError:  # pragma: no cover - the worker image ships it
        return ""
    if not getattr(boxes, "AVAILABLE", False):
        return ""
    plain = boxes.open_sealed(sealed, purpose(provider), db_pass)
    if not isinstance(plain, (bytes, bytearray)):
        return ""
    try:
        return key_valid(provider, plain.decode("utf-8"))
    except UnicodeDecodeError:
        return ""


class Store:
    """The shared rows. ``connect`` returns a DB-API connection (pymysql: %s, autocommit)."""

    def __init__(self, connect, db_pass, post=None, clock=time.time, memory=None, log=None,
                 placeholder="%s", insert_ignore="INSERT IGNORE INTO stu_app_settings (`k`, `value`) VALUES ({p}, {p})"):
        self._connect = connect
        self._db_pass = str(db_pass or "")
        self._post = post
        self._clock = clock
        self._memory = memory
        self._log = log
        self._p = placeholder
        self._insert_ignore = insert_ignore.format(p=placeholder)

    def _get(self, cur, key):
        cur.execute(f"SELECT `value` FROM stu_app_settings WHERE `k` = {self._p} LIMIT 1", (key,))
        row = cur.fetchone()
        if row is None:
            return None
        value = row.get("value") if isinstance(row, dict) else row[0]
        return None if value is None else str(value)

    def active(self):
        """{provider: {"cap": int, "key": str}} for the providers that may be used, in order."""
        out = {}
        conn = self._connect()
        try:
            with conn.cursor() as cur:
                for provider in ORDER:
                    try:
                        config = json.loads(self._get(cur, setting(provider, "config")) or "{}")
                    except ValueError:
                        continue
                    if not isinstance(config, dict) or config.get("enabled") is not True:
                        continue
                    account = config.get("account") if isinstance(config.get("account"), dict) else {}
                    if provider == "tavily" and account.get("paygo") is True:
                        continue
                    key = _open_key(self._get(cur, setting(provider, "key")), provider, self._db_pass)
                    if key:
                        out[provider] = {"cap": cap(config.get("cap"), provider), "key": key}
        finally:
            conn.close()
        return out

    def usage_update(self, provider, change):
        """Compare-and-swap on the usage row; returns the stored row, or None when change refused."""
        key = setting(provider, "usage")
        conn = self._connect()
        try:
            for _ in range(12):
                with conn.cursor() as cur:
                    raw = self._get(cur, key)
                    current = usage_decode(raw)
                    nxt = change(current)
                    if nxt is None:
                        return None
                    nxt = dict(nxt)
                    nxt["rev"] = current["rev"] + 1
                    text = json.dumps(nxt, separators=(",", ":"))
                    if raw is None:
                        cur.execute(self._insert_ignore, (key, text))
                    else:
                        cur.execute(f"UPDATE stu_app_settings SET `value` = {self._p} WHERE `k` = {self._p} AND `value` = {self._p}",
                                    (text, key, raw))
                    changed = cur.rowcount
                try:
                    conn.commit()  # harmless with autocommit; needed without it
                except Exception:
                    pass
                if changed == 1:
                    return nxt
                time.sleep(random.uniform(0.002, 0.02))
        finally:
            conn.close()
        raise RuntimeError("websearch_usage_busy")

    def reserve(self, provider, limit, now):
        """Counts one request if the provider may be asked now; '' or the reason it may not."""
        reason = {"v": ""}

        def change(usage):
            reason["v"] = blocked_reason(usage, limit, now)
            if reason["v"]:
                return None
            usage = prune(usage, now)
            today = day(now)
            usage["days"][today] = int(usage["days"].get(today, 0)) + 1
            if usage["pause"] and int(usage["paused_until"]) <= now:
                usage["pause"], usage["paused_until"] = "", 0
            return usage

        stored = self.usage_update(provider, change)
        return "" if stored is not None else (reason["v"] or "cap")

    def pause(self, provider, pause, now, retry_after=0):
        if pause not in PAUSES:
            return

        def change(usage):
            usage["pause"] = pause
            usage["paused_until"] = pause_until(pause, now, retry_after)
            return usage

        self.usage_update(provider, change)

    def ask(self, provider, key, limit_cap, query, limit, timeout):
        """One search, counted first. Returns (rows, outcome)."""
        now = int(self._clock())
        try:
            refused = self.reserve(provider, limit_cap, now)
        except Exception:
            return [], "error"
        if refused:
            return [], refused
        status, data, retry_after = 0, None, 0
        try:
            resp = self._post(PROVIDERS[provider]["search_url"], json=request_body(provider, query, limit),
                              headers={"Authorization": f"Bearer {key}", "Accept": "application/json",
                                       "User-Agent": USER_AGENT},
                              timeout=max(3, min(20, int(timeout))), allow_redirects=False)
            status = int(getattr(resp, "status_code", 0) or 0)
            try:
                retry_after = int(str((getattr(resp, "headers", None) or {}).get("Retry-After") or "0").strip() or 0)
            except ValueError:
                retry_after = 0
            if 200 <= status < 300:
                data = resp.json()
        except Exception as exc:
            if self._log:
                self._log(f"  {provider}: not reachable ({type(exc).__name__})")
            return [], "error"
        if 200 <= status < 300:
            found = rows(data, limit)
            return found, ("ok" if found else "empty")
        pause = pause_for_status(provider, status)
        if pause:
            try:
                self.pause(provider, pause, now, retry_after)
            except Exception:
                pass
        if self._log:
            self._log(f"  {provider}: HTTP {status}" + (f", paused ({pause})" if pause else ""))
        return [], f"http_{status}" if status else "error"

    def fallback(self, query, limit, timeout, ttl=0):
        """The free fallbacks in order: (rows, provider, tried)."""
        query = re.sub(r"\s+", " ", str(query or "")).strip()
        tried = {}
        if not query or self._post is None:
            return [], "", tried
        limit = max(1, min(MAX_RESULTS, int(limit)))
        try:
            providers = self.active()
        except Exception as exc:
            if self._log:
                self._log(f"  free fallbacks unavailable ({type(exc).__name__})")
            return [], "", tried
        for provider, entry in providers.items():
            cache_key = (provider, limit, query.lower())
            if self._memory is not None:
                cached = self._memory.get(cache_key, ttl)
                if cached:
                    tried[provider] = "cache"
                    return [dict(r) for r in cached], provider, tried
            found, outcome = self.ask(provider, entry["key"], entry["cap"], query, limit, timeout)
            tried[provider] = outcome
            if found:
                if self._memory is not None:
                    self._memory.put(cache_key, found, ttl)
                return found, provider, tried
        return [], "", tried
