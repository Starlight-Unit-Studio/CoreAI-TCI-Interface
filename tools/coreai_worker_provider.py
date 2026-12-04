"""Internal worker transport for the existing PHP external Core adapter."""
import json
import subprocess
from pathlib import Path


BRIDGE = Path(__file__).resolve().with_name("coreai_worker_provider.php")
ERRORS = {
    "external_job_invalid", "external_job_not_allowed", "external_job_lock_lost",
    "external_provider_timeout", "external_provider_key_refused",
    "external_provider_rate_limited", "external_provider_transport",
    "external_provider_response", "external_provider_empty",
    "external_worker_bridge_failed",
}


def is_external_choice(model):
    return str(model or "").strip().lower().startswith("extern:")


def bind_job(cfg, job, kind, conn):
    """Snapshot the owner connection on the worker thread, never the API key."""
    if not is_external_choice(cfg.get("STU_EMBER_MODEL")):
        return
    with conn.cursor() as cur:
        cur.execute("SELECT CONNECTION_ID() AS owner")
        owner = int((cur.fetchone() or {}).get("owner") or 0)
    cfg["_PROVIDER_JOB"] = {"kind": kind, "id": int(job["id"]), "lock_owner": owner}


def infer(cfg, payload, timeout):
    job = cfg.get("_PROVIDER_JOB")
    if not isinstance(job, dict) or not job.get("id") or not job.get("lock_owner"):
        raise RuntimeError("external_job_invalid")
    request = dict(job, payload=payload, timeout=int(timeout))
    try:
        # Fixed argv, JSON through stdin, no shell, no key in Python or argv.
        # PHP has its own HTTP timeout; a broken bridge cannot hang the worker.
        result = subprocess.run(
            ["php", str(BRIDGE)], input=json.dumps(request, ensure_ascii=False),
            text=True, encoding="utf-8", stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL, timeout=int(timeout) + 15, check=False,
        )
        answer = json.loads(result.stdout)
    except subprocess.TimeoutExpired:
        raise RuntimeError("external_provider_timeout") from None
    except (OSError, ValueError):
        raise RuntimeError("external_worker_bridge_failed") from None
    if isinstance(answer, dict) and result.returncode == 0 and answer.get("ok") is True:
        content = answer.get("content")
        if isinstance(content, str) and content.strip():
            return content.strip()
    error = answer.get("error") if isinstance(answer, dict) else None
    raise RuntimeError(error if isinstance(error, str) and error in ERRORS
                       else "external_worker_bridge_failed")
