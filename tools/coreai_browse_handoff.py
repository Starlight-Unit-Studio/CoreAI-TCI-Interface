#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""CoreAI 0.8.56: the person takes over Mara's browser (login card and verification).

What the person types for a page (login values, text during a takeover) travels from PHP to
the browser worker sealed for ONE pause: the worker makes an X25519 key pair when it stops and
keeps the private half only in its memory. PHP derives a key with its own one-off pair
(HKDF-SHA256, bound to job and pause) and seals with AES-256-GCM. A copy of the database or of
its binary log shows ciphertext that nobody can open once the pause has ended.

The vault keeps the values the person gave for the rest of the job, only to black them out:
in what the Core reads, in Mara's status lines, steps, notes, addresses and the report, and as
masked fields in the pictures. Nothing here is ever logged.

Pure module: no database, no browser. The worker (tools/ember_browse_worker.py) wires it in.
"""

import base64
import json
import re

try:
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric.x25519 import X25519PrivateKey, X25519PublicKey
    from cryptography.hazmat.primitives.ciphers.aead import AESGCM
    from cryptography.hazmat.primitives.kdf.hkdf import HKDF
    AVAILABLE = True
except ImportError:  # pragma: no cover - the preflight reports it
    AVAILABLE = False

SEAL_PREFIX = "h1:"
WAIT_KINDS = ("login", "verify", "takeover")
EVENT_KINDS = ("login", "text", "key", "click", "scroll", "takeover", "done", "skip")
SEALED_KINDS = ("login", "text")
# Keys a person may press in the page during a takeover. Everything else arrives as text.
ALLOWED_KEYS = (
    "Enter", "Tab", "Backspace", "Delete", "Escape", "ArrowUp", "ArrowDown", "ArrowLeft",
    "ArrowRight", "Home", "End", "PageUp", "PageDown", "Space",
)
MAX_TEXT = 200
MAX_FIELD = 512
MAX_FIELDS = 6
MAX_SCROLL = 2400
MASK = "•••"


def b64url(raw):
    return base64.urlsafe_b64encode(bytes(raw)).rstrip(b"=").decode("ascii")


def b64url_decode(text):
    text = str(text or "")
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,200}", text):
        raise ValueError("bad base64url")
    return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))


def seal_info(job_id, seq):
    """Binds a sealed value to its job and its pause (also checked as associated data)."""
    return f"coreai-browse-handoff-v1|{int(job_id)}|{int(seq)}".encode("ascii")


class PauseKey:
    """The worker's key pair for one pause. close() forgets the private half."""

    def __init__(self, job_id, seq):
        if not AVAILABLE:
            raise RuntimeError("handoff_unavailable")
        self.job_id = int(job_id)
        self.seq = int(seq)
        self._sk = X25519PrivateKey.generate()
        self._pk = self._sk.public_key().public_bytes(
            serialization.Encoding.Raw, serialization.PublicFormat.Raw)
        self.public = b64url(self._pk)

    def open(self, sealed):
        """The plain text, or None for another pause, another job, a closed key or damage."""
        if self._sk is None or not isinstance(sealed, str) or not sealed.startswith(SEAL_PREFIX):
            return None
        try:
            raw = base64.b64decode(sealed[len(SEAL_PREFIX):], validate=True)
        except Exception:
            return None
        if len(raw) < 32 + 12 + 16 + 1:
            return None
        epk, nonce, tag, cipher = raw[:32], raw[32:44], raw[44:60], raw[60:]
        info = seal_info(self.job_id, self.seq)
        try:
            shared = self._sk.exchange(X25519PublicKey.from_public_bytes(epk))
            key = HKDF(algorithm=hashes.SHA256(), length=32, salt=epk + self._pk, info=info).derive(shared)
            return AESGCM(key).decrypt(nonce, cipher + tag, info).decode("utf-8")
        except Exception:
            return None

    def close(self):
        self._sk = None


def seal_for_test(public_b64url, plain, job_id, seq):
    """What api/browse_handoff.php does, for the selftests only."""
    wpk = b64url_decode(public_b64url)
    esk = X25519PrivateKey.generate()
    epk = esk.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
    info = seal_info(job_id, seq)
    shared = esk.exchange(X25519PublicKey.from_public_bytes(wpk))
    key = HKDF(algorithm=hashes.SHA256(), length=32, salt=epk + wpk, info=info).derive(shared)
    import os
    nonce = os.urandom(12)
    sealed = AESGCM(key).encrypt(nonce, str(plain).encode("utf-8"), info)
    return SEAL_PREFIX + base64.b64encode(epk + nonce + sealed[-16:] + sealed[:-16]).decode("ascii")


class SecretVault:
    """Values the person gave for a page, kept for this job only to black them out."""

    def __init__(self):
        self._values = []

    def add(self, value):
        text = str(value or "")
        # Very short values would wreck ordinary words; they are still never logged or shown.
        if len(text.strip()) >= 3 and text not in self._values:
            self._values.append(text)

    @property
    def active(self):
        return bool(self._values)

    def redact(self, text):
        out = str(text if text is not None else "")
        for value in sorted(self._values, key=len, reverse=True):
            out = re.sub(re.escape(value), MASK, out, flags=re.I)
        return out

    def contains(self, text):
        low = str(text or "").lower()
        return any(value.lower() in low for value in self._values)

    def clear(self):
        self._values = []


def _number(value, low, high):
    try:
        number = float(value)
    except (TypeError, ValueError):
        return None
    if number != number or number < low or number > high:
        return None
    return number


def parse_event(kind, payload, key):
    """One input of the person as a clean dict, or None (pure apart from opening the seal).

    click  {"x": 0..1, "y": 0..1}        share of the picture, the worker scales to the window
    scroll {"dy": -2400..2400}
    key    {"key": one of ALLOWED_KEYS}
    text   sealed {"text": up to 200 characters}
    login  sealed {"fields": {"1": value, ...}} up to 6 fields of 512 characters
    takeover, skip: no payload
    done   {} or {"remember": true}       0.8.57: keep the sign-in the person made
    login  may carry "remember": true     0.8.57: "Angemeldet bleiben" on the card
    """
    kind = str(kind or "")
    if kind not in EVENT_KINDS:
        return None
    if kind in ("takeover", "skip"):
        return {"kind": kind}
    if kind == "done":
        try:
            data = json.loads(payload) if isinstance(payload, str) and payload else {}
        except ValueError:
            data = {}
        return {"kind": "done", "remember": isinstance(data, dict) and data.get("remember") is True}
    if kind in SEALED_KINDS:
        plain = key.open(payload) if key is not None else None
        if plain is None:
            return None
        try:
            data = json.loads(plain)
        except ValueError:
            return None
    else:
        try:
            data = json.loads(payload) if isinstance(payload, str) else payload
        except ValueError:
            return None
    if not isinstance(data, dict):
        return None
    if kind == "click":
        x, y = _number(data.get("x"), 0.0, 1.0), _number(data.get("y"), 0.0, 1.0)
        return None if x is None or y is None else {"kind": "click", "x": x, "y": y}
    if kind == "scroll":
        dy = _number(data.get("dy"), -MAX_SCROLL, MAX_SCROLL)
        return None if dy is None else {"kind": "scroll", "dy": int(dy)}
    if kind == "key":
        name = str(data.get("key") or "")
        return {"kind": "key", "key": name} if name in ALLOWED_KEYS else None
    if kind == "text":
        text = data.get("text")
        if not isinstance(text, str) or not text or len(text) > MAX_TEXT:
            return None
        return {"kind": "text", "text": text}
    fields = data.get("fields")
    if not isinstance(fields, dict) or not fields or len(fields) > MAX_FIELDS:
        return None
    clean = {}
    for name, value in fields.items():
        if not re.fullmatch(r"[1-9]", str(name)) or not isinstance(value, str) or len(value) > MAX_FIELD:
            return None
        clean[str(name)] = value
    return {"kind": "login", "fields": clean, "remember": data.get("remember") is True}
