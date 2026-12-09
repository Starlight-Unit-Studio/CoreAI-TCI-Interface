#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""CoreAI 0.8.99: the files a person gave a browser task, and no other file.

"Im Browser erledigen" may put a file into a website's file field only when the person attached it
to the very message that started the task. JobFiles lists exactly those attachments:

- the job is this worker's running write job (write_scope 'write', worker_pid), the private chat
  job of one person;
- the trigger message is that person's own message in that chat, not deleted, and the chat is not
  locked (a locked chat's files stay hidden, as in api/console_media.php); a database that cannot
  answer this (an old schema) refuses everything;
- the attachments come from stu_console_message_attachments (the legacy file_uuid as fallback),
  each a stu_console_media row of the same person, at most MAX_FILES.

read() takes the bytes from var/console_media or assets/chat_media below the project root only: a
plain stored name, the last step no symlink, a regular file of exactly the stored size, at most
MAX_FILE_BYTES. The worker reads the list again for every upload and before the confirmed action,
so a file removed or a chat locked in the meantime is never sent. Nothing here logs a file name or
a file's content.
"""

import os
import re
import stat

MAX_FILES = 10
MAX_FILE_BYTES = 32 * 1024 * 1024
MAX_TOTAL_BYTES = 64 * 1024 * 1024
MAX_NAME = 120
MEDIA_DIRS = ("var/console_media", "assets/chat_media")
REL_PATH_RE = re.compile(r"^(var/console_media|assets/chat_media)/([A-Za-z0-9][A-Za-z0-9._-]{0,200})$")
MIME_RE = re.compile(r"^[a-z0-9][a-z0-9.+-]{0,60}/[a-z0-9][a-z0-9.+-]{0,80}$")
UUID_RE = re.compile(r"^[a-f0-9]{32}$")
SESSION_RE = re.compile(r"^[A-Za-z0-9_-]{8,40}$")

TURN_SQL = (
    "SELECT m.file_uuid FROM stu_chat_messages m "
    "JOIN stu_console_sessions s ON s.id=m.session_id AND s.user_id=m.user_id "
    "JOIN stu_ember_browse_jobs j ON j.trigger_message_id=m.id AND j.recipient_uid=m.user_id "
    "AND j.session_id=m.session_id "
    "WHERE j.id=%s AND j.status='running' AND j.worker_pid=%s AND j.channel='console' AND j.write_scope='write' "
    "AND m.id=%s AND m.user_id=%s AND m.session_id=%s AND m.channel='console' AND m.alliance_id IS NULL "
    "AND m.deleted_at IS NULL AND s.locked_at IS NULL LIMIT 1"
)


class FileRefused(ValueError):
    """A file that is not sent. The message is safe to show: no path, no content."""


def size_label(size):
    """"812 B", "240 KB", "12 MB": whole numbers only, the same in every language (same as the page)."""
    size = max(0, int(size or 0))
    if size < 1024:
        return f"{size} B"
    if size < 10 * 1024 * 1024:
        return f"{max(1, round(size / 1024))} KB"
    return f"{round(size / (1024 * 1024))} MB"


def safe_name(name, fallback="datei"):
    """The file name the website gets: no folders, no control characters, at most MAX_NAME characters
    with the extension kept (pure)."""
    text = re.split(r"[\\/]", str(name or ""))[-1]
    text = re.sub(r"[\x00-\x1f\x7f]+", "", text).strip().strip(".").strip()
    if not text:
        text = str(fallback or "datei")
    if len(text) > MAX_NAME:
        stem, dot, ext = text.rpartition(".")
        if dot and 0 < len(ext) <= 12 and stem:
            text = stem[:MAX_NAME - len(ext) - 1].rstrip() + "." + ext
        else:
            text = text[:MAX_NAME]
    return text


def safe_mime(mime):
    mime = str(mime or "").strip().lower()
    return mime if MIME_RE.match(mime) else "application/octet-stream"


def accept_ok(accept, name, mime):
    """Does a file fit a field's accept attribute (".pdf,image/*")? An empty accept takes anything (pure)."""
    tokens = [t.strip().lower() for t in str(accept or "").split(",") if t.strip()]
    if not tokens:
        return True
    name = str(name or "").lower()
    mime = safe_mime(mime)
    for token in tokens:
        if token.startswith("."):
            if name.endswith(token):
                return True
        elif token.endswith("/*"):
            if mime.startswith(token[:-1]):
                return True
        elif token == mime:
            return True
    return False


def prompt_lines(entries):
    """The files for the Core: number, name, size and type, nothing else (pure)."""
    return "\n".join(f'{e["index"]}) „{e["name"]}“ ({size_label(e["size"])}, {e["mime"]})' for e in entries or [])


def card_value(entry):
    """What the confirmation card shows for one file (pure)."""
    return f'{entry["name"]} ({size_label(entry["size"])})'


class JobFiles:
    """The attachments of one running browser task. root: the project folder."""

    def __init__(self, conn, job, root, pid=None, log=None):
        self.conn = conn
        self.job_id = int(job.get("id") or 0)
        self.uid = int(job.get("recipient_uid") or 0)
        self.message_id = int(job.get("trigger_message_id") or 0)
        self.session_id = str(job.get("session_id") or "")
        self.pid = int(pid if pid is not None else os.getpid())
        self.root = os.path.abspath(str(root))
        self.log = log if callable(log) else (lambda _text: None)
        self.usable = bool(
            str(job.get("write_scope") or "") == "write" and (job.get("channel") or "global") == "console"
            and self.job_id > 0 and self.uid > 0 and self.message_id > 0 and SESSION_RE.match(self.session_id)
        )

    def list(self):
        """[{index, uuid, name, mime, size, rel_path}] in the order the person attached them; [] when
        the job may not upload (anything unclear counts as no)."""
        if not self.usable:
            return []
        try:
            with self.conn.cursor() as cur:
                cur.execute(TURN_SQL, (self.job_id, self.pid, self.message_id, self.uid, self.session_id))
                turn = cur.fetchone()
                if not turn:
                    return []
                cur.execute(
                    "SELECT media_uuid FROM stu_console_message_attachments WHERE message_id=%s AND user_id=%s "
                    "ORDER BY position ASC, media_uuid ASC",
                    (self.message_id, self.uid),
                )
                ids = [str(row.get("media_uuid") or "") for row in (cur.fetchall() or [])]
                if not ids and turn.get("file_uuid"):
                    ids = [str(turn["file_uuid"])]
                seen, entries = set(), []
                for uuid in ids:
                    if uuid in seen or not UUID_RE.match(uuid):
                        continue
                    seen.add(uuid)
                    if len(entries) >= MAX_FILES:
                        break
                    cur.execute(
                        "SELECT uuid, orig_name, stored_name, mime_type, file_size, rel_path FROM stu_console_media "
                        "WHERE uuid=%s AND user_id=%s LIMIT 1",
                        (uuid, self.uid),
                    )
                    row = cur.fetchone()
                    if not row or not REL_PATH_RE.match(str(row.get("rel_path") or "")):
                        continue
                    entries.append({
                        "index": len(entries) + 1,
                        "uuid": uuid,
                        "name": safe_name(row.get("orig_name"), row.get("stored_name") or "datei"),
                        "mime": safe_mime(row.get("mime_type")),
                        "size": max(0, int(row.get("file_size") or 0)),
                        "rel_path": str(row["rel_path"]),
                    })
        except Exception as exc:
            self.log(f"  task files not available ({type(exc).__name__})")
            return []
        return entries

    def read(self, entry):
        """The bytes of one listed file, checked against the store (FileRefused otherwise)."""
        match = REL_PATH_RE.match(str((entry or {}).get("rel_path") or ""))
        if not match:
            raise FileRefused("Diese Datei liegt nicht im Medienordner")
        size = int(entry.get("size") or 0)
        if size <= 0:
            raise FileRefused("Diese Datei ist leer")
        if size > MAX_FILE_BYTES:
            raise FileRefused(f"Diese Datei ist größer als {size_label(MAX_FILE_BYTES)}")
        base = os.path.realpath(os.path.join(self.root, match.group(1)))
        fd = None
        try:
            # O_NONBLOCK: a FIFO planted under the name must not hang the worker (it is refused below).
            fd = os.open(os.path.join(base, match.group(2)), os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0)
                         | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NONBLOCK", 0))
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode) or info.st_size != size:
                raise FileRefused("Diese Datei stimmt nicht mehr mit dem Anhang überein")
            chunks, left = [], size + 1
            while left > 0:
                chunk = os.read(fd, min(left, 1024 * 1024))
                if not chunk:
                    break
                chunks.append(chunk)
                left -= len(chunk)
            data = b"".join(chunks)
        except FileRefused:
            raise
        except OSError:
            raise FileRefused("Diese Datei lässt sich nicht lesen") from None
        finally:
            if fd is not None:
                os.close(fd)
        if len(data) != size:
            raise FileRefused("Diese Datei stimmt nicht mehr mit dem Anhang überein")
        return data
