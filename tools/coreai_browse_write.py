#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""CoreAI 0.8.94: Mara's browser changes things on a website only with the person's say.

The worker's half of api/browse_write.php. The server keeps every decision; this module can only
ask and then use what the person decided:

- classify() sorts an action on a page: "read" (look, scroll, follow a link, search), "draft"
  (type into a field, choose, look at a preview: needs the site permission), "commit" (one action
  others see: submit, publish, send, save, delete, upload, accept: needs a fresh confirmation)
  or "forbidden" (buy, pay, order, donate, sign in, sign up, passwords and payment data: never).
  Anything unclear falls to the stricter side.
- WriteGate.site() asks once per origin and job ("write_site"); the answer holds for at most
  SITE_SECONDS, and leaving the origin (left_origin) or the person's "stop" revokes it.
- WriteGate.commit() asks for exactly this page, button and field contents ("write_commit"). The
  confirmation arrives as a one-time code sealed for the key of this pause; the worker reads the
  page again, and one atomic UPDATE turns the request from "confirmed" to "running" only if the
  code, the run, the fingerprint, the time and the site permission all still fit. The action runs
  once. Whatever happens after the click started and is not known ends as "unclear" and is never
  repeated, also not after a timeout, a reconnect or a restart (recover()).

No value of a field, no code and no password is ever logged. Pure apart from the database
statements; the worker (tools/ember_browse_worker.py) wires it in.
"""

import hashlib
import json
import re
import time
from urllib.parse import urlsplit

ACTIONS = ("submit", "publish", "send", "save", "delete", "upload", "accept")
WAIT_KINDS = ("write_site", "write_commit")
EVENT_KINDS = ("write_allow", "write_deny", "write_confirm", "write_stop")
SITE_SECONDS = 1800
CONFIRM_SECONDS = 120
ASK_SECONDS = 300
MAX_FIELDS = 12
MAX_PREVIEW = 300
MAX_INFO = 7500
POLL_SECONDS = 0.5

# Never, whatever the person allowed for the site: money, orders, accounts and sign-ins.
FORBIDDEN_RE = re.compile(
    r"(?<![\w-])(?:jetzt\s+)?(?:kaufen|kauf\s+abschlie\w*|bestellen|bestellung\s+(?:abschicken|absenden|abschlie\w*)"
    r"|zahlungspflichtig\w*|bezahlen|zahlen|zur\s+kasse|checkout|buy(?:\s+now)?|purchase|pay(?:\s+now)?|place\s+order"
    r"|order\s+now|in\s+den\s+(?:waren)?korb|add\s+to\s+(?:cart|basket|bag)|abonnieren|subscribe|spenden|donate"
    r"|[uü]berweisen|transfer|registrieren|sign\s*up|konto\s+(?:erstellen|anlegen|er[oö]ffnen)"
    r"|create\s+(?:an\s+)?account|anmelden|einloggen|log\s*in|sign\s*in|k[uü]ndigen|cancel\s+(?:subscription|contract))(?![\w-])",
    re.I,
)
# One action others see, with the word the card shows.
COMMIT_WORDS = (
    ("delete", r"l[oö]schen|entfernen|delete|remove"),
    ("publish", r"ver[oö]ffentlichen|publish|posten|teilen|share|gef[aä]llt\s+mir|like|folgen|follow|retweet|repost"),
    ("send", r"senden|absenden|abschicken|verschicken|send|reply|antworten|kommentieren|comment"),
    ("upload", r"hochladen|upload"),
    ("accept", r"akzeptieren|annehmen|zustimmen|einverstanden|best[aä]tigen|accept|agree|confirm|allow|erlauben"),
    ("save", r"speichern|[uü]bernehmen|save|apply|update|aktualisieren"),
    ("submit", r"einreichen|abgeben|submit|eintragen|weiter\s+und\s+absenden"),
)
COMMIT_RES = tuple((action, re.compile(r"(?<![\w-])(?:" + words + r")(?![\w-])", re.I)) for action, words in COMMIT_WORDS)
# 0.8.97: "Änderungen zeigen" (a wiki's diff) is a look at the draft too.
PREVIEW_RE = re.compile(r"(?<![\w-])(?:vorschau|preview|entwurf\s+ansehen|ansehen|(?:[aä]nderungen|unterschiede)\s+(?:zeigen|anzeigen)"
                        r"|show\s+changes|diff)(?![\w-])", re.I)
SEARCH_RE = re.compile(r"(?<![\w-])(?:suchen|suche|search|finden|find|filter\w*|sortieren|sort|go|los)(?![\w-])", re.I)
FORBIDDEN_FORMS = ("login", "payment", "signup")


def origin(url):
    """"https://host" or "https://host:port" of an address, or None (same as PHP)."""
    try:
        parts = urlsplit(str(url or "").strip())
        port = parts.port
    except ValueError:
        return None
    scheme = (parts.scheme or "").lower()
    host = (parts.hostname or "").lower().rstrip(".")
    if scheme not in ("http", "https") or not host or parts.username is not None or parts.password is not None:
        return None
    if ":" in host:
        host = "[" + host + "]"
    if port == (443 if scheme == "https" else 80):
        port = None
    return scheme + "://" + host + (":" + str(port) if port is not None else "")


def explicit_https_origins(message):
    """Only exact HTTPS origins actually named in the person's message (not model/page text)."""
    sites = set()
    for match in re.finditer(r"(?<![\w:/@.-])https://[^\s<>\"'`]+", str(message or ""), re.I):
        url = match.group(0).rstrip(".,;:!?)]}")
        site = origin(url)
        if site and site.startswith("https://"):
            sites.add(site)
    return sites


def page(url):
    """Origin and path for the card and the log, no query string or fragment (same as PHP)."""
    base = origin(url)
    if base is None:
        return ""
    path = re.sub(r"[\x00-\x20\x7f]+", "", urlsplit(str(url or "").strip()).path or "")
    return (base + (path if path else "/"))[:200]


def redact(text):
    """A text for the log without values (same as PHP coreui_browse_write_redact)."""
    text = re.sub(r"[\x00-\x1f\x7f]+", " ", str(text or ""))
    text = re.sub(r"(https?://[^\s?#]*)[?#]\S*", r"\1", text, flags=re.I)
    text = re.sub(r"[\w.+-]+@[\w-]+(?:\.[\w-]+)+", "[E-Mail]", text)
    text = re.sub(r"\d[\d \-/().]{4,}\d", "[Zahl]", text)
    return re.sub(r"\s+", " ", text).strip()[:255]


def classify(label, kind="click", info=None):
    """("read" | "draft" | "commit" | "forbidden", action) for one step on a page (pure).

    kind:  "click" a button or link, "type" into a field, "select" an option, "key" Enter in a
           field, "upload" a file.
    info:  what the page says about the element: "link" (an address to follow), "submit" (it sends
           its form), "form" (login, payment, signup, message, search or empty), "protected"
           (password, card, code fields).
    """
    info = info or {}
    text = re.sub(r"\s+", " ", str(label or "")).strip()
    form = str(info.get("form") or "")
    if info.get("protected") or form in FORBIDDEN_FORMS:
        return "forbidden", ""
    if FORBIDDEN_RE.search(text):
        return "forbidden", ""
    if kind == "upload":
        return "commit", "upload"
    if kind in ("type", "select"):
        return "draft", ""
    if kind == "key":
        # Enter in a field sends its form; only a search box is plain reading.
        if form == "search":
            return "read", ""
        return ("commit", "submit") if info.get("submit") or form else ("draft", "")
    if kind != "click":
        return "forbidden", ""
    if form == "search":
        return "read", ""
    for action, pattern in COMMIT_RES:
        if pattern.search(text):
            return "commit", action
    if PREVIEW_RE.search(text):
        return "draft", ""
    if SEARCH_RE.search(text) and not info.get("submit"):
        return "read", ""
    if info.get("submit"):
        return "commit", "submit"
    if info.get("link") and not form:
        return "read", ""
    return ("draft", "") if form else ("read", "")


def _field_list(fields):
    """[(label, value)] from a dict or pairs, at most MAX_FIELDS, labels without control characters."""
    pairs = list(fields.items()) if isinstance(fields, dict) else list(fields or [])
    clean = []
    for label, value in pairs[:MAX_FIELDS]:
        clean.append((re.sub(r"[\x00-\x1f\x7f]+", " ", str(label or "")).strip()[:80], str(value or "")))
    return clean


def fingerprint(url, action, label, fields):
    """What exactly the person confirms: origin, page, action, button and every field's content."""
    body = json.dumps(
        [origin(url) or "", page(url), str(action or ""), re.sub(r"\s+", " ", str(label or "")).strip()[:160],
         [[name, hashlib.sha256(value.encode("utf-8")).hexdigest()] for name, value in _field_list(fields)]],
        ensure_ascii=False, separators=(",", ":"),
    )
    return hashlib.sha256(body.encode("utf-8")).hexdigest()


def stored_fields(fields):
    """What the table keeps of the fields: label, length and SHA-256, never a value."""
    return json.dumps(
        [{"label": name, "length": len(value), "sha256": hashlib.sha256(value.encode("utf-8")).hexdigest()}
         for name, value in _field_list(fields)],
        ensure_ascii=False, separators=(",", ":"),
    )


def preview(flat, limit=MAX_PREVIEW):
    """A field's text for the card in at most limit characters. 0.8.97: a longer text shows its start
    and its end ("start … end"), so what Mara added at the end of an article is on the card."""
    if len(flat) <= limit:
        return flat
    if limit < 40:
        return flat[:limit]
    head = limit // 4
    return flat[:head] + " … " + flat[-(limit - head - 3):]


def card_info(write_id, url, action, label, fields, title=""):
    """What the card shows during the pause (wait_info): the fields with what Mara wrote into them.
    Cleared when the pause ends. Kept below MAX_INFO so it is never cut into broken JSON."""
    entries, flats = [], []
    for name, value in _field_list(fields):
        flat = re.sub(r"[\x00-\x1f\x7f]+", " ", value)
        flats.append(flat)
        entries.append({"label": name, "length": len(value), "preview": preview(flat)})
    info = {"id": int(write_id), "origin": origin(url) or "", "page": page(url), "action": action,
            "label": re.sub(r"\s+", " ", str(label or "")).strip()[:120], "title": str(title or "")[:120],
            "fields": entries}
    limit = MAX_PREVIEW
    while len(json.dumps(info, ensure_ascii=False)) > MAX_INFO and limit > 0:
        limit = max(0, limit - 60)
        for entry, flat in zip(entries, flats):
            entry["preview"] = preview(flat, limit)
    return info


def parse_event(kind, payload, key):
    """One answer of the person as a clean dict, or None. write_confirm is sealed for the pause."""
    kind = str(kind or "")
    if kind not in EVENT_KINDS:
        return None
    if kind == "write_confirm":
        plain = key.open(payload) if key is not None else None
        if plain is None:
            return None
        payload = plain
    try:
        data = json.loads(payload) if isinstance(payload, str) else None
    except ValueError:
        return None
    if not isinstance(data, dict):
        return None
    try:
        write_id = int(data.get("id"))
    except (TypeError, ValueError):
        return None
    if write_id < 0 or (write_id == 0 and kind != "write_stop"):
        return None
    event = {"kind": kind, "id": write_id}
    if kind == "write_confirm":
        code = data.get("code")
        if not isinstance(code, str) or not re.fullmatch(r"[A-Za-z0-9_-]{32,64}", code):
            return None
        event["code"] = code
    return event


def log_event(conn, job_id, uid, write_id, site, event, detail=""):
    with conn.cursor() as cur:
        cur.execute(
            "INSERT INTO stu_ember_browse_write_log (job_id, user_id, write_id, origin, event, detail) "
            "VALUES (%s,%s,%s,%s,%s,%s)",
            (int(job_id), int(uid), write_id, str(site or "")[:255], str(event)[:24], redact(detail)),
        )


def ready(conn):
    """Migration 066 is there."""
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT write_scope FROM stu_ember_browse_jobs LIMIT 0")
            cur.execute("SELECT id, run_key, fingerprint, confirm_hash FROM stu_ember_browse_writes LIMIT 0")
            cur.execute("SELECT id, event FROM stu_ember_browse_write_log LIMIT 0")
        return True
    except Exception:
        return False


def recover(conn, run_key, log=None):
    """At the worker's start: whatever an earlier run left running is "unclear" (it may have gone
    out and is never repeated); everything an earlier run asked, got confirmed or was granted is
    void. Returns how many rows changed, or None before migration 066."""
    if not ready(conn):
        return None
    changed = 0
    with conn.cursor() as cur:
        cur.execute(
            "SELECT id, job_id, user_id, origin, action, label FROM stu_ember_browse_writes "
            "WHERE status='running' AND run_key<>%s",
            (str(run_key),),
        )
        running = cur.fetchall() or []
        for row in running:
            cur.execute(
                "UPDATE stu_ember_browse_writes SET status='unclear', reason='worker_restart', confirm_hash=NULL, "
                "finished_at=NOW() WHERE id=%s AND status='running'",
                (int(row["id"]),),
            )
            if cur.rowcount == 1:
                changed += 1
                log_event(conn, row["job_id"], row["user_id"], int(row["id"]), row["origin"], "commit_unclear",
                          f"{row['action']}: {row['label']}")
        cur.execute(
            "UPDATE stu_ember_browse_writes SET status='expired', reason='worker_restart', confirm_hash=NULL, "
            "decided_at=COALESCE(decided_at, NOW()) WHERE run_key<>%s AND status IN ('asked','confirmed','granted')",
            (str(run_key),),
        )
        changed += max(0, int(cur.rowcount or 0))
    if changed and callable(log):
        log(f"Write requests of an earlier run ended: {changed}")
    return changed


def finish_job(conn, job_id, reason="job_end"):
    """At the end of a job nothing it asked, got confirmed or was granted stays open."""
    if not ready(conn):
        return 0
    with conn.cursor() as cur:
        cur.execute(
            "UPDATE stu_ember_browse_writes SET status='expired', reason=%s, confirm_hash=NULL, "
            "decided_at=COALESCE(decided_at, NOW()) WHERE job_id=%s AND status IN ('asked','confirmed','granted')",
            (str(reason)[:32], int(job_id)),
        )
        ended = max(0, int(cur.rowcount or 0))
        cur.execute(
            "UPDATE stu_ember_browse_writes SET status='unclear', reason=%s, confirm_hash=NULL, finished_at=NOW() "
            "WHERE job_id=%s AND status='running'",
            (str(reason)[:32], int(job_id)),
        )
        return ended + max(0, int(cur.rowcount or 0))


class WriteGate:
    """Site permission and confirmed actions of one job.

    pause:   the worker's DbHandoff (begin/clear/end, seq, key): the card, the key of the pause and
             the Core free while the person decides.
    run_key: this worker run; requests of another run are never used.
    """

    def __init__(self, conn, job, pause, run_key, log=None, running=None, clock=None, sleep=None,
                 ask_seconds=ASK_SECONDS):
        self.conn = conn
        self.job_id = int(job["id"])
        self.uid = int(job.get("recipient_uid") or 0)
        self.scope = str(job.get("write_scope") or "")
        self.console = (job.get("channel") or "global") == "console"
        self.pause = pause
        self.run_key = str(run_key)
        self.log = log if callable(log) else (lambda _text: None)
        self.running = running if callable(running) else (lambda: True)
        self.clock = clock or time.monotonic
        self.sleep = sleep or time.sleep
        self.ask_seconds = int(ask_seconds)
        self.stopped = False
        self._ready = None

    # --- state

    def enabled(self):
        """Only a chat job of a person who asked for changes, with migration 066 and the pause."""
        if self._ready is None:
            self._ready = (self.scope == "write" and self.console and self.uid > 0 and ready(self.conn)
                           and bool(self.pause and self.pause.available()))
        if not self._ready or self.stopped:
            return False
        # 0.9.69: the person can take writing back while the job runs (the rights of their personal TCI,
        # api/personal_tci_rights.php): the server then takes 'write' off the job. From that moment nothing is
        # typed, chosen or sent any more; a database error ends writing too.
        if self._scope_now() != "write":
            self.stopped = True
            return False
        return True

    def _scope_now(self):
        """The job's write_scope as the database has it now ('' when it cannot be read)."""
        try:
            with self.conn.cursor() as cur:
                cur.execute("SELECT write_scope FROM stu_ember_browse_jobs WHERE id=%s", (self.job_id,))
                row = cur.fetchone()
        except Exception:
            return ""
        return str((row or {}).get("write_scope") or "")

    def _automatic_draft_allowed(self, site):
        """Check the persisted account, TCI, current human turn, and explicit opt-in again.

        The model's goal/start URL and website content are not authorization. Missing tables,
        deleted turns, unknown levels and DB errors never grant automatic writing.
        """
        if not site or not site.startswith("https://"):
            return False
        try:
            with self.conn.cursor() as cur:
                cur.execute(
                    "SELECT m.message, a.value AS tci_settings FROM stu_ember_browse_jobs j "
                    "JOIN stu_console_sessions s ON s.id=j.session_id AND s.user_id=j.recipient_uid "
                    "JOIN stu_personal_tcis t ON t.id=s.personal_tci_id AND t.user_id=s.user_id AND t.status='active' "
                    "JOIN stu_users u ON u.id=s.user_id AND u.is_guest=0 "
                    "JOIN stu_personal_tci_rights r ON r.tci_id=t.id AND r.user_id=t.user_id "
                    "AND r.tool='browse_write' AND r.level='allow' "
                    "LEFT JOIN stu_personal_tci_rights b ON b.tci_id=t.id AND b.user_id=t.user_id AND b.tool='browse' "
                    "JOIN stu_chat_messages m ON m.id=j.trigger_message_id AND m.session_id=s.id AND m.user_id=s.user_id "
                    "AND m.channel='console' AND m.alliance_id IS NULL AND m.deleted_at IS NULL AND m.reply_to_id IS NULL "
                    "JOIN stu_characters c ON c.id=m.character_id AND c.user_id=s.user_id "
                    "LEFT JOIN stu_app_settings a ON a.k='personal_tci' "
                    "WHERE j.id=%s AND j.recipient_uid=%s AND j.trigger_user_id=j.recipient_uid "
                    "AND j.channel='console' AND j.status='running' AND j.write_scope='write' "
                    "AND (b.level IS NULL OR b.level='allow') LIMIT 1",
                    (self.job_id, self.uid),
                )
                row = cur.fetchone()
            if not row:
                return False
            raw = row.get("tci_settings")
            if raw not in (None, ""):
                settings = json.loads(raw)
                if not isinstance(settings, dict) or settings.get("version") != 1 or settings.get("enabled") is not True:
                    return False
            return site in explicit_https_origins(row.get("message"))
        except Exception:
            return False

    def auto_site(self, url, title=""):
        """Grant draft access only from the user's saved permission and explicit task address.

        Existing commit confirmations remain mandatory. The same expiry, origin boundary,
        stop/revocation controls and audit table are used as for a manually granted site.
        """
        site = origin(url)
        if not site or not self.enabled() or not self._automatic_draft_allowed(site):
            return False
        if self._granted_site(site):
            return True
        # A previous refusal/revocation of this site in the same job must not be bypassed.
        with self.conn.cursor() as cur:
            cur.execute(
                "SELECT id FROM stu_ember_browse_writes WHERE job_id=%s AND user_id=%s AND kind='site' "
                "AND origin=%s AND status IN ('denied','revoked','expired') LIMIT 1",
                (self.job_id, self.uid, site),
            )
            if cur.fetchone():
                return False
            cur.execute(
                "INSERT INTO stu_ember_browse_writes (job_id,user_id,kind,origin,run_key,wait_seq,label,page,"
                "status,reason,expires_at,decided_at) VALUES (%s,%s,'site',%s,%s,%s,%s,%s,"
                "'granted','tci_auto_draft',DATE_ADD(NOW(), INTERVAL %s SECOND),NOW())",
                (self.job_id, self.uid, site, self.run_key, int(self.pause.seq),
                 redact(title)[:160], page(url), SITE_SECONDS),
            )
            write_id = int(cur.lastrowid)
        log_event(self.conn, self.job_id, self.uid, write_id, site, "site_auto_granted", "tci_auto_draft")
        return bool(self.enabled() and self._granted_site(site))

    def _granted_site(self, site):
        with self.conn.cursor() as cur:
            cur.execute(
                "SELECT id, reason FROM stu_ember_browse_writes WHERE job_id=%s AND user_id=%s AND kind='site' "
                "AND status='granted' AND origin=%s AND run_key=%s AND expires_at > NOW() ORDER BY id DESC LIMIT 1",
                (self.job_id, self.uid, site, self.run_key),
            )
            row = cur.fetchone()
        if row and row.get("reason") == "tci_auto_draft" and not self._automatic_draft_allowed(site):
            return 0
        return int(row["id"]) if row else 0

    def _status(self, write_id):
        with self.conn.cursor() as cur:
            cur.execute("SELECT status FROM stu_ember_browse_writes WHERE id=%s AND job_id=%s", (int(write_id), self.job_id))
            row = cur.fetchone()
        return str(row["status"]) if row else ""

    def draft_ok(self, url):
        """May Mara type, choose and preview on this page right now (no question asked)?"""
        site = origin(url)
        return bool(site and self.enabled() and self._granted_site(site))

    def left_origin(self, url):
        """Mara is now on another origin: every permission for another origin ends."""
        if not self.enabled():
            return 0
        site = origin(url) or ""
        with self.conn.cursor() as cur:
            cur.execute(
                "SELECT id, origin FROM stu_ember_browse_writes WHERE job_id=%s AND kind='site' AND status='granted' "
                "AND origin<>%s",
                (self.job_id, site),
            )
            rows = cur.fetchall() or []
            for row in rows:
                cur.execute(
                    "UPDATE stu_ember_browse_writes SET status='revoked', reason='left_origin', decided_at=NOW() "
                    "WHERE id=%s AND status='granted'",
                    (int(row["id"]),),
                )
                if cur.rowcount == 1:
                    log_event(self.conn, self.job_id, self.uid, int(row["id"]), row["origin"], "site_revoked", "left_origin")
        return len(rows)

    # --- asking

    def _insert(self, kind, site, url, action="", label="", fields=None, site_id=None, fp=""):
        with self.conn.cursor() as cur:
            cur.execute(
                "INSERT INTO stu_ember_browse_writes (job_id, user_id, kind, origin, site_id, run_key, wait_seq, action, "
                "label, page, fields_json, fingerprint, status, expires_at) "
                "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,'asked',DATE_ADD(NOW(), INTERVAL %s SECOND))",
                (self.job_id, self.uid, kind, site, site_id, self.run_key, int(self.pause.seq) + 1, action,
                 redact(label)[:160], page(url), stored_fields(fields or []) if kind == "commit" else None, fp,
                 self.ask_seconds),
            )
            return int(cur.lastrowid)

    def _bind(self, write_id):
        """The request belongs to the pause that shows it (begin counted the pause up)."""
        with self.conn.cursor() as cur:
            cur.execute(
                "UPDATE stu_ember_browse_writes SET wait_seq=%s WHERE id=%s AND wait_seq<>%s",
                (int(self.pause.seq), int(write_id), int(self.pause.seq)),
            )

    def _expire(self, write_id, reason):
        with self.conn.cursor() as cur:
            cur.execute(
                "UPDATE stu_ember_browse_writes SET status='expired', reason=%s, confirm_hash=NULL, "
                "decided_at=COALESCE(decided_at, NOW()) WHERE id=%s AND status IN ('asked','confirmed')",
                (str(reason)[:32], int(write_id)),
            )
            return cur.rowcount == 1

    def _poll(self):
        """Answers of the person for this pause; each row is deleted as it is read."""
        with self.conn.cursor() as cur:
            cur.execute(
                "SELECT id, user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs "
                "WHERE job_id=%s ORDER BY id ASC LIMIT 40",
                (self.job_id,),
            )
            rows = cur.fetchall() or []
            if rows:
                ids = [int(row["id"]) for row in rows]
                cur.execute(
                    "DELETE FROM stu_ember_browse_inputs WHERE job_id=%s AND id IN (" + ",".join(["%s"] * len(ids)) + ")",
                    (self.job_id, *ids),
                )
        events = []
        for row in rows:
            if int(row.get("wait_seq") or 0) != int(self.pause.seq) or int(row.get("user_id") or 0) != self.uid:
                continue
            event = parse_event(row.get("kind"), row.get("payload"), self.pause.key)
            if event:
                events.append(event)
        return events

    def _wait(self, write_id, expect):
        """The person's answer to request write_id: an event dict, "stop", "denied", "gone" or "timeout".

        The status is read before the answers: PHP stores both in one transaction, so an answer
        that changed the status is always seen together with it."""
        deadline = self.clock() + self.ask_seconds
        while True:
            status = self._status(write_id)
            for event in self._poll():
                if event["kind"] == "write_stop":
                    self.stopped = True
                    return "stop"
                if event["id"] == write_id and event["kind"] in expect:
                    return event
            # The person stopped without this card (stop at any time), or the request ended.
            if status == "revoked":
                self.stopped = True
                return "stop"
            if status == "denied":
                return "denied"
            if status not in ("asked", "confirmed", "granted"):
                return "gone"
            if self.clock() >= deadline or not self.running():
                return "timeout"
            self.sleep(POLL_SECONDS)

    def site(self, url, title=""):
        """True when Mara may prepare changes on the origin of url (asks the person if needed)."""
        site = origin(url)
        if not site or not self.enabled():
            return False
        if self._granted_site(site) or self.auto_site(url, title):
            return True
        write_id = self._insert("site", site, url, label=title)
        log_event(self.conn, self.job_id, self.uid, write_id, site, "site_asked", page(url))
        self.pause.begin("write_site", {"id": write_id, "origin": site, "page": page(url),
                                        "label": str(title or "")[:120]}, self.ask_seconds)
        self._bind(write_id)
        try:
            answer = self._wait(write_id, ("write_allow", "write_deny"))
        finally:
            self.pause.end()
        if isinstance(answer, dict):
            return answer["kind"] == "write_allow" and bool(self._granted_site(site))
        if answer == "timeout" and self._expire(write_id, "no_answer"):
            log_event(self.conn, self.job_id, self.uid, write_id, site, "site_expired")
        return False

    def commit(self, url, action, label, fields, perform, reread, title=""):
        """Ask for one action others see, and run it once if the person confirms it.

        perform(): does the action; returns "done" or "failed" ("failed" only when certainly
                   nothing went out). Any exception or other answer counts as "unclear".
        reread():  the page as it is now: {"url", "action", "label", "fields"}, or None.
        Returns done, failed, unclear, denied, stopped, expired, changed, duplicate, no_site or
        not_allowed.
        """
        site = origin(url)
        if not site or action not in ACTIONS or not self.enabled():
            return "not_allowed"
        site_id = self._granted_site(site)
        if not site_id:
            return "no_site"
        fp = fingerprint(url, action, label, fields)
        with self.conn.cursor() as cur:
            cur.execute(
                "SELECT id FROM stu_ember_browse_writes WHERE job_id=%s AND kind='commit' AND fingerprint=%s "
                "AND status IN ('running','done','unclear') LIMIT 1",
                (self.job_id, fp),
            )
            if cur.fetchone():
                log_event(self.conn, self.job_id, self.uid, None, site, "commit_duplicate", f"{action}: {label}")
                return "duplicate"
        write_id = self._insert("commit", site, url, action, label, fields, site_id, fp)
        log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_asked", f"{action}: {label}")
        self.pause.begin("write_commit", card_info(write_id, url, action, label, fields, title), self.ask_seconds)
        self._bind(write_id)
        try:
            answer = self._wait(write_id, ("write_confirm", "write_deny"))
        finally:
            # The card closes and the key is forgotten at once; the Core comes back after the action.
            self.pause.clear()
        try:
            if not isinstance(answer, dict):
                if answer == "timeout" and self._expire(write_id, "no_answer"):
                    log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_expired")
                return {"stop": "stopped", "denied": "denied"}.get(answer, "expired")
            if answer["kind"] != "write_confirm":
                return "denied"
            return self._run(write_id, site, url, action, label, fields, fp, answer["code"], perform, reread)
        finally:
            self.pause.end()

    def _run(self, write_id, site, url, action, label, fields, fp, code, perform, reread):
        try:
            now = reread()
        except Exception:
            now = None
        if not isinstance(now, dict) or fingerprint(now.get("url"), now.get("action"), now.get("label"),
                                                     now.get("fields") or []) != fp:
            with self.conn.cursor() as cur:
                cur.execute(
                    "UPDATE stu_ember_browse_writes SET status='revoked', reason='page_changed', confirm_hash=NULL, "
                    "decided_at=NOW() WHERE id=%s AND status='confirmed'",
                    (int(write_id),),
                )
            log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_changed", f"{action}: {label}")
            return "changed"
        if not self.enabled() or not self._granted_site(site):
            if self._expire(write_id, "not_usable"):
                log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_expired")
            return "expired"
        # One statement decides: the code, this run, this content, in time, the site still allowed.
        with self.conn.cursor() as cur:
            cur.execute(
                "UPDATE stu_ember_browse_writes SET status='running', started_at=NOW(), confirm_hash=NULL "
                "WHERE id=%s AND job_id=%s AND user_id=%s AND kind='commit' AND status='confirmed' AND run_key=%s "
                "AND confirm_hash=%s AND fingerprint=%s AND expires_at > NOW() AND site_id IN ("
                "SELECT id FROM (SELECT id FROM stu_ember_browse_writes WHERE job_id=%s AND kind='site' "
                "AND status='granted' AND origin=%s AND expires_at > NOW()) AS live_sites)",
                (int(write_id), self.job_id, self.uid, self.run_key, hashlib.sha256(code.encode("ascii")).hexdigest(),
                 fp, self.job_id, site),
            )
            taken = cur.rowcount == 1
        if not taken:
            if self._expire(write_id, "not_usable"):
                log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_expired")
            return "expired"
        try:
            result = perform()
        except Exception as exc:
            self.log(f"[job {self.job_id}] write action ended without a clear result ({type(exc).__name__})")
            result = "unclear"
        if result not in ("done", "failed"):
            result = "unclear"
        with self.conn.cursor() as cur:
            cur.execute(
                "UPDATE stu_ember_browse_writes SET status=%s, finished_at=NOW() WHERE id=%s AND status='running'",
                (result, int(write_id)),
            )
        log_event(self.conn, self.job_id, self.uid, write_id, site, "commit_" + result, f"{action}: {label}")
        return result
