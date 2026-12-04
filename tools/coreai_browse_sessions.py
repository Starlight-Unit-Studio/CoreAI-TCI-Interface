#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""CoreAI 0.8.57: saved sign-ins of Mara's browser (encrypted, per person, site and account).

After the person signed in for Mara and chose "Angemeldet bleiben", the browser worker keeps the
cookies and the local storage of that site (and of the sign-in pages the site led through) in
stu_ember_browse_sessions. One row per person, site and account, sealed exactly like
api/secret_box.php ("s1:", AES-256-GCM, a key derived with HKDF-SHA256 from the database password
of the server configuration, a random salt per row). The purpose names person, site and account
and is the associated data as well, so a row copied to another person, site or account does not
open. A copy of the database alone shows ciphertext.

A saved sign-in is loaded only when Mara reaches its site, and only the account the person chose
for that site. Guests never keep one. Nothing here logs a value; the worker never puts a cookie
or a stored value into what the Core reads.

Pure module apart from SessionStore, which takes a database connection (MariaDB in the worker,
SQLite in the selftest).
"""

import hashlib
import hmac
import ipaddress
import json
import os
import re
import zlib
from urllib.parse import urlsplit

try:
    from cryptography.hazmat.primitives import hashes
    from cryptography.hazmat.primitives.ciphers.aead import AESGCM
    from cryptography.hazmat.primitives.kdf.hkdf import HKDF
    AVAILABLE = True
except ImportError:  # pragma: no cover - the preflight reports it
    AVAILABLE = False

SEAL_PREFIX = "s1:"
FORMAT = 1
# The whole state of one sign-in before compression. A larger one is not saved at all (never cut).
MAX_STATE_BYTES = 4 * 1024 * 1024
MAX_COOKIES = 600
MAX_ORIGINS = 24
MAX_SITES = 6
MAX_ACCOUNTS_PER_SITE = 5
MAX_SESSIONS_PER_PERSON = 60
SELF_ACCOUNT = "\x00self"

# Registrable domains of two or more labels, and hosting platforms where every name is a site of
# its own. A shortened public suffix list: unknown cases fall back to the last two labels, which
# only groups more names under one saved sign-in; Chromium itself still scopes every cookie.
MULTI_SUFFIXES = frozenset("""
co.uk org.uk me.uk ltd.uk plc.uk net.uk ac.uk gov.uk sch.uk nhs.uk police.uk
com.au net.au org.au edu.au gov.au asn.au id.au co.nz net.nz org.nz govt.nz ac.nz
co.jp ne.jp or.jp ac.jp go.jp gr.jp co.kr or.kr ne.kr re.kr
com.br net.br org.br gov.br com.cn net.cn org.cn gov.cn edu.cn com.mx org.mx gob.mx
co.in net.in org.in firm.in gen.in ind.in ac.in gov.in co.za org.za gov.za ac.za
com.tr org.tr net.tr gov.tr com.ar com.co com.pe com.ve com.ec com.uy com.py com.bo
com.sg edu.sg gov.sg com.my com.ph com.vn com.tw com.hk org.hk co.th in.th co.id or.id ac.id
co.il org.il ac.il gov.il com.eg com.sa com.pk com.ng co.ke com.ua org.ua
co.at or.at gv.at ac.at com.pl net.pl org.pl com.es org.es com.gr com.cy com.mt co.hu com.ro com.pt
github.io gitlab.io herokuapp.com vercel.app netlify.app pages.dev workers.dev web.app
firebaseapp.com appspot.com azurewebsites.net blogspot.com cloudfront.net onrender.com fly.dev
""".split())

_LABEL = re.compile(r"[a-z0-9-]{1,63}")


def site_of(host):
    """The site a host belongs to (its registrable domain), or "" for anything else."""
    host = str(host or "").strip().lower().rstrip(".")
    if host.startswith("[") and host.endswith("]"):
        host = host[1:-1]
    if not host or len(host) > 253:
        return ""
    try:
        return str(ipaddress.ip_address(host))
    except ValueError:
        pass
    labels = host.split(".")
    if any(not _LABEL.fullmatch(label) or label.startswith("-") or label.endswith("-") for label in labels):
        return ""
    if len(labels) == 1:
        return host
    if len(labels) >= 3 and ".".join(labels[-2:]) in MULTI_SUFFIXES:
        return ".".join(labels[-3:])
    if ".".join(labels[-2:]) in MULTI_SUFFIXES:
        return ""  # a bare public suffix is no site
    return ".".join(labels[-2:])


def site_of_url(url):
    try:
        parts = urlsplit(str(url or ""))
    except ValueError:
        return ""
    if parts.scheme not in ("http", "https"):
        return ""
    return site_of(parts.hostname or "")


# --- Sealing (the same format as api/secret_box.php) -------------------------


def _key(db_pass, purpose, salt):
    return HKDF(algorithm=hashes.SHA256(), length=32, salt=salt,
                info=f"coreai-{purpose}-v1".encode("utf-8")).derive(f"coreai-secret|{db_pass}".encode("utf-8"))


def seal(plain, purpose, db_pass):
    """plain (bytes) sealed for purpose: "s1:" + base64(salt 16 | nonce 12 | tag 16 | cipher)."""
    import base64
    salt, nonce = os.urandom(16), os.urandom(12)
    sealed = AESGCM(_key(db_pass, purpose, salt)).encrypt(nonce, bytes(plain), purpose.encode("utf-8"))
    cipher, tag = sealed[:-16], sealed[-16:]
    return SEAL_PREFIX + base64.b64encode(salt + nonce + tag + cipher).decode("ascii")


def open_sealed(text, purpose, db_pass):
    """The plain bytes, or None for another purpose, another server key or damage."""
    import base64
    text = str(text or "")
    if not text.startswith(SEAL_PREFIX):
        return None
    try:
        raw = base64.b64decode(text[len(SEAL_PREFIX):], validate=True)
    except ValueError:
        return None
    if len(raw) < 45:
        return None
    salt, nonce, tag, cipher = raw[:16], raw[16:28], raw[28:44], raw[44:]
    try:
        return AESGCM(_key(db_pass, purpose, salt)).decrypt(nonce, cipher + tag, purpose.encode("utf-8"))
    except Exception:
        return None


def purpose_for(uid, site, account_key):
    """Binds a sealed state to its person, site and account (key derivation and associated data)."""
    return f"browse-session|{int(uid)}|{site}|{account_key}"


def account_key(db_pass, uid, site, account):
    """A stable name for an account without keeping it: HMAC over person, site and account."""
    secret = HKDF(algorithm=hashes.SHA256(), length=32, salt=b"",
                  info=b"coreai-browse-account-v1").derive(f"coreai-secret|{db_pass}".encode("utf-8"))
    name = SELF_ACCOUNT if account is None else str(account).strip().lower()
    return hmac.new(secret, f"{int(uid)}|{site}|{name}".encode("utf-8"), hashlib.sha256).hexdigest()


def account_label(account):
    """What the settings show of an account: the start of its name, never all of it."""
    if account is None:
        return ""
    name = str(account).strip()
    if not name:
        return ""
    local, at, domain = name.partition("@")
    if at and local and domain:
        return (local[:2] if len(local) > 3 else local[:1]) + "•••@" + domain[:80]
    if len(name) <= 3:
        return name[:1] + "•••"
    return name[:2] + "•••" + name[-1:]


# --- The state of a site ------------------------------------------------------


def _cookie_site(cookie):
    return site_of(str(cookie.get("domain") or "").lstrip("."))


def _origin_site(origin):
    return site_of_url(origin)


def pick_state(storage_state, sites):
    """Only the cookies and local storage of these sites from a Playwright storage state."""
    sites = {s for s in sites if s}
    cookies = []
    for cookie in (storage_state or {}).get("cookies") or []:
        if isinstance(cookie, dict) and _cookie_site(cookie) in sites and cookie.get("name"):
            cookies.append({k: cookie[k] for k in ("name", "value", "domain", "path", "expires", "httpOnly",
                                                    "secure", "sameSite") if k in cookie})
    origins = []
    for entry in (storage_state or {}).get("origins") or []:
        if not isinstance(entry, dict) or _origin_site(entry.get("origin")) not in sites:
            continue
        items = [{"name": str(i.get("name")), "value": str(i.get("value"))}
                 for i in entry.get("localStorage") or [] if isinstance(i, dict) and i.get("name") is not None]
        if items:
            origins.append({"origin": str(entry.get("origin")), "localStorage": items})
    return {"v": FORMAT, "sites": sorted(sites), "cookies": cookies, "origins": origins}


class StateTooLarge(ValueError):
    pass


def pack(state):
    """The state as compressed bytes. Refuses (never cuts) a state above the limits."""
    if len(state.get("cookies") or []) > MAX_COOKIES or len(state.get("origins") or []) > MAX_ORIGINS \
            or len(state.get("sites") or []) > MAX_SITES:
        raise StateTooLarge("too_many_entries")
    raw = json.dumps(state, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    if len(raw) > MAX_STATE_BYTES:
        raise StateTooLarge("too_large")
    return zlib.compress(raw, 6)


def unpack(blob):
    """The state back from pack(), checked; None for anything else."""
    try:
        inflater = zlib.decompressobj()
        raw = inflater.decompress(bytes(blob), MAX_STATE_BYTES + 1)
        if len(raw) > MAX_STATE_BYTES or inflater.unconsumed_tail:
            return None
        state = json.loads(raw.decode("utf-8"))
    except (zlib.error, ValueError, UnicodeDecodeError):
        return None
    if not isinstance(state, dict) or state.get("v") != FORMAT:
        return None
    if not isinstance(state.get("cookies"), list) or not isinstance(state.get("origins"), list):
        return None
    sites = [str(s) for s in state.get("sites") or [] if isinstance(s, str)]
    cookies = [c for c in state["cookies"] if isinstance(c, dict) and _cookie_site(c) in sites
               and isinstance(c.get("name"), str) and isinstance(c.get("value"), str)]
    origins = [o for o in state["origins"] if isinstance(o, dict) and _origin_site(o.get("origin")) in sites]
    return {"v": FORMAT, "sites": sites, "cookies": cookies, "origins": origins}


def latest_expiry(state):
    """The last moment a cookie of the state lives (epoch seconds), or None for session cookies only."""
    values = [float(c.get("expires")) for c in state.get("cookies") or []
              if isinstance(c.get("expires"), (int, float)) and float(c.get("expires")) > 0]
    return max(values) if values else None


def local_storage_for(state, origin):
    for entry in state.get("origins") or []:
        if entry.get("origin") == origin:
            return [(i["name"], i["value"]) for i in entry.get("localStorage") or []]
    return []


# --- In the database -----------------------------------------------------------


class SessionStore:
    """The saved sign-ins of ONE person for the browser worker. Lists metadata without opening
    anything; opens a state only for the site Mara has reached; saves after a sign-in the person
    asked to keep. Never for a guest, never for another person."""

    def __init__(self, conn, db_pass, uid, log=None):
        self.conn = conn
        self.db_pass = db_pass if db_pass is not None else ""
        self.uid = int(uid or 0)
        self.log = log if callable(log) else (lambda _msg: None)
        self.ready = None
        self.guest = True
        self.active = {}

    def available(self):
        """True when the table exists, the cryptography is there and the person is no guest."""
        if self.ready is None:
            self.ready = False
            if AVAILABLE and self.uid > 0:
                try:
                    with self.conn.cursor() as cur:
                        cur.execute("SELECT id FROM stu_ember_browse_sessions LIMIT 0")
                        cur.execute("SELECT is_guest FROM stu_users WHERE id=%s", (self.uid,))
                        row = cur.fetchone() or {}
                    self.guest = int(row.get("is_guest", 1) if row else 1) != 0
                    self.ready = True
                except Exception:
                    self.ready = False
        return self.ready

    def can_save(self):
        return bool(self.available() and not self.guest)

    def load_index(self):
        """Which sites have a sign-in chosen for Mara (metadata only, nothing is opened)."""
        self.active = {}
        if not self.available() or self.guest:
            return self.active
        with self.conn.cursor() as cur:
            cur.execute("SELECT id, site, account_key FROM stu_ember_browse_sessions "
                        "WHERE user_id=%s AND active=1 ORDER BY updated_at ASC, id ASC", (self.uid,))
            for row in cur.fetchall() or []:
                self.active[str(row["site"])] = {"id": int(row["id"]), "account_key": str(row["account_key"])}
        return self.active

    def open_for(self, site):
        """The saved state of the chosen account of this site, or None. A row that does not open
        (another server key, damage) is removed, so it is not tried again."""
        meta = self.active.get(site)
        if not meta:
            return None
        with self.conn.cursor() as cur:
            cur.execute("SELECT state FROM stu_ember_browse_sessions WHERE id=%s AND user_id=%s AND site=%s AND active=1",
                        (meta["id"], self.uid, site))
            row = cur.fetchone()
        if not row:
            self.active.pop(site, None)
            return None
        plain = open_sealed(row.get("state"), purpose_for(self.uid, site, meta["account_key"]), self.db_pass)
        state = unpack(plain) if plain is not None else None
        if state is None:
            with self.conn.cursor() as cur:
                cur.execute("DELETE FROM stu_ember_browse_sessions WHERE id=%s AND user_id=%s", (meta["id"], self.uid))
            self.active.pop(site, None)
            self.log(f"[sessions] saved sign-in {meta['id']} did not open and was removed")
            return "broken"
        with self.conn.cursor() as cur:
            cur.execute("UPDATE stu_ember_browse_sessions SET last_used_at=NOW() WHERE id=%s", (meta["id"],))
        return state

    def save(self, site, account, storage_state, sites):
        """Keeps the sign-in of this site for this account and makes it the one Mara uses there.
        Returns "saved", "guest", "too_large", "full" or "unavailable"."""
        if not self.available():
            return "unavailable"
        if self.guest:
            return "guest"
        sites = [s for s in dict.fromkeys([site, *sites]) if s][:MAX_SITES]
        state = pick_state(storage_state, sites)
        try:
            blob = pack(state)
        except StateTooLarge:
            return "too_large"
        key = account_key(self.db_pass, self.uid, site, account)
        sealed = seal(blob, purpose_for(self.uid, site, key), self.db_pass)
        expiry = latest_expiry(state)
        with self.conn.cursor() as cur:
            cur.execute("SELECT id FROM stu_ember_browse_sessions WHERE user_id=%s AND site=%s AND account_key=%s",
                        (self.uid, site, key))
            row = cur.fetchone()
            if not row:
                cur.execute("SELECT COUNT(*) AS n FROM stu_ember_browse_sessions WHERE user_id=%s", (self.uid,))
                total = int((cur.fetchone() or {}).get("n") or 0)
                cur.execute("SELECT COUNT(*) AS n FROM stu_ember_browse_sessions WHERE user_id=%s AND site=%s",
                            (self.uid, site))
                here = int((cur.fetchone() or {}).get("n") or 0)
                if total >= MAX_SESSIONS_PER_PERSON or here >= MAX_ACCOUNTS_PER_SITE:
                    return "full"
            cur.execute("UPDATE stu_ember_browse_sessions SET active=0 WHERE user_id=%s AND site=%s", (self.uid, site))
            values = (",".join(sites)[:1000], sealed, len(sealed), len(state["cookies"]),
                      int(expiry) if expiry else None)
            if row:
                cur.execute("UPDATE stu_ember_browse_sessions SET active=1, domains=%s, state=%s, state_bytes=%s, "
                            "cookie_count=%s, expires_at=FROM_UNIXTIME(%s), updated_at=NOW(), last_used_at=NOW() "
                            "WHERE id=%s AND user_id=%s", (*values, int(row["id"]), self.uid))
                session_id = int(row["id"])
            else:
                cur.execute("INSERT INTO stu_ember_browse_sessions (user_id, site, account_key, account_label, active, "
                            "domains, state, state_bytes, cookie_count, expires_at, last_used_at) "
                            "VALUES (%s,%s,%s,%s,1,%s,%s,%s,%s,FROM_UNIXTIME(%s),NOW())",
                            (self.uid, site, key, account_label(account), *values))
                session_id = int(getattr(cur, "lastrowid", 0) or 0)
        self.active[site] = {"id": session_id, "account_key": key}
        return "saved"

    def refresh(self, site, storage_state):
        """Writes the newer cookies of a sign-in Mara used back to its row (same account)."""
        meta = self.active.get(site)
        if not meta or not self.can_save():
            return "unavailable"
        with self.conn.cursor() as cur:
            cur.execute("SELECT domains FROM stu_ember_browse_sessions WHERE id=%s AND user_id=%s", (meta["id"], self.uid))
            row = cur.fetchone()
        if not row:
            return "gone"
        sites = [s for s in str(row.get("domains") or site).split(",") if s] or [site]
        state = pick_state(storage_state, sites)
        try:
            blob = pack(state)
        except StateTooLarge:
            return "too_large"
        sealed = seal(blob, purpose_for(self.uid, site, meta["account_key"]), self.db_pass)
        expiry = latest_expiry(state)
        with self.conn.cursor() as cur:
            cur.execute("UPDATE stu_ember_browse_sessions SET state=%s, state_bytes=%s, cookie_count=%s, "
                        "expires_at=FROM_UNIXTIME(%s), updated_at=NOW() WHERE id=%s AND user_id=%s",
                        (sealed, len(sealed), len(state["cookies"]), int(expiry) if expiry else None, meta["id"], self.uid))
        return "saved"
