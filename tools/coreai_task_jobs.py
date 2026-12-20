"""Producer-owned read evidence and notification of the existing PHP journal."""
import hashlib
import json
import subprocess
import threading
from pathlib import Path
from urllib.parse import urlsplit

BRIDGE = Path(__file__).resolve().with_suffix(".php")


class ReadEvidence:
    """Hash observed documents, never model notes, credentials or raw page text."""

    def __init__(self, previous=None):
        self._reads = set()
        self._lock = threading.Lock()
        previous = previous if isinstance(previous, dict) else {}
        count, digest = previous.get("read_count"), previous.get("read_sha256")
        self._previous = (count, digest) if (type(count) is int and count >= 0
            and isinstance(digest, str) and len(digest) == 64
            and all(c in "0123456789abcdef" for c in digest)) else (0, "")

    def observe(self, url, text):
        if not isinstance(text, str) or not text.strip():
            return
        try:
            parts = urlsplit(str(url or ""))
            if parts.scheme not in ("http", "https") or not parts.hostname:
                return
        except ValueError:
            return
        digest = hashlib.sha256((str(url) + "\n" + text).encode("utf-8")).hexdigest()
        with self._lock:
            self._reads.add(digest)

    def receipt(self, artifact):
        with self._lock:
            reads = sorted(self._reads)
        count, digest = self._previous
        chain = "\n".join([digest, *reads]) if reads else digest
        return {"version": 1, "read_count": count + len(reads),
                "read_sha256": hashlib.sha256(chain.encode("ascii")).hexdigest() if reads else digest or hashlib.sha256(b"").hexdigest(),
                "artifact_sha256": hashlib.sha256(str(artifact or "").encode("utf-8")).hexdigest()}


def notify(kind, job_id):
    """A missed notification is recovered by scoped reconciliation, never rerun."""
    if kind not in ("browse", "research") or type(job_id) is not int or job_id <= 0:
        return False
    try:
        result = subprocess.run(["php", str(BRIDGE)],
                                input=json.dumps({"kind": kind, "id": job_id}),
                                text=True, encoding="utf-8", stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL, timeout=15, check=False)
        answer = json.loads(result.stdout)
        return result.returncode == 0 and isinstance(answer, dict) and answer.get("ok") is True
    except (OSError, ValueError, subprocess.TimeoutExpired):
        return False


def active(conn, kind, job_id):
    """Only a bound task's owned run can stop it; legacy jobs keep their contract."""
    # SHA2() answers in the connection collation, the stored digest is
    # CHAR(64) ascii_bin. MariaDB refuses '=' between the two (error 1267),
    # so the digest is converted to the column's own charset first.
    with conn.cursor() as cur:
        cur.execute("SELECT r.status,r.cancel_requested_at,m.id AS source_id "
                    "FROM stu_console_task_jobs b "
                    "JOIN stu_console_agent_runs r ON r.run_id=b.run_id "
                    "AND r.user_id=b.user_id AND r.session_id=b.session_id "
                    "LEFT JOIN stu_chat_messages m ON m.id=r.turn_id AND m.user_id=r.user_id "
                    "AND m.session_id=r.session_id AND m.channel='console' AND m.deleted_at IS NULL "
                    "AND CONVERT(SHA2(m.message,256) USING ascii) COLLATE ascii_bin=b.source_sha256 "
                    "WHERE b.job_kind=%s AND b.job_id=%s", (kind, job_id))
        row = cur.fetchone()
    if row is not None:
        return (row.get("status") in ("running", "waiting_tool")
                and not row.get("cancel_requested_at") and bool(row.get("source_id")))
    # A deleted task/session must not become a legacy grant. Validate the
    # producer's own scope even when no binding exists (pre-upgrade jobs).
    with conn.cursor() as cur:
        sql = ("SELECT m.id AS source_id FROM stu_ember_browse_jobs j "
               "JOIN stu_chat_messages m ON m.id=j.trigger_message_id "
               "AND m.user_id=j.recipient_uid AND m.session_id=j.session_id "
               "AND m.channel='console' AND m.deleted_at IS NULL "
               "WHERE j.id=%s AND j.channel='console' AND j.status='running'"
               if kind == "browse" else
               "SELECT s.id AS source_id FROM stu_deep_research_runs j "
               "JOIN stu_console_sessions s ON s.id=j.session_id AND s.user_id=j.user_id "
               "WHERE j.id=%s AND j.status IN ('running','writing') AND j.cancel_requested=0")
        cur.execute(sql, (job_id,))
        return bool((cur.fetchone() or {}).get("source_id"))
