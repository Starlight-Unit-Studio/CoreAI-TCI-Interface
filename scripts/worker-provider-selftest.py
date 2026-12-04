#!/usr/bin/env python3
"""Offline regression for the private PHP worker transport. No provider or DB needed."""
import json
import subprocess
import sys
from pathlib import Path
from unittest.mock import MagicMock, patch

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
import coreai_worker_provider as bridge

def check(ok, message):
    if not ok:
        raise AssertionError(message)

def rejected(call, expected):
    try:
        call()
    except RuntimeError as exc:
        check(str(exc) == expected, "Expected " + expected)
    else:
        raise AssertionError("Expected rejection: " + expected)

check(bridge.is_external_choice("extern:model@2026+test"), "external provider names")
check(bridge.is_external_choice("EXTERN:") and not bridge.is_external_choice("gemma:cloud"),
      "malformed external names still fail on the external route")
conn = MagicMock()
cursor = conn.cursor.return_value.__enter__.return_value
cursor.fetchone.return_value = {"owner": 42}
cfg = {"STU_EMBER_MODEL": "extern:model@2026+test"}
bridge.bind_job(cfg, {"id": 7}, "browse", conn)
check(cfg["_PROVIDER_JOB"] == {"kind": "browse", "id": 7, "lock_owner": 42}, "job and lock owner")
cursor.execute.assert_called_once_with("SELECT CONNECTION_ID() AS owner")
local = {"STU_EMBER_MODEL": "gemma:cloud"}
bridge.bind_job(local, {"id": 8}, "research", conn)
check("_PROVIDER_JOB" not in local, "local job unchanged")
payload = {"model": cfg["STU_EMBER_MODEL"], "messages": [{"role": "user", "content": "test"}]}
with patch.object(bridge.subprocess, "run") as call:
    call.return_value = subprocess.CompletedProcess([], 0, '{"ok":true,"content":" answer "}')
    check(bridge.infer(cfg, payload, 30) == "answer", "external answer")
    argv = call.call_args.args[0]
    kwargs = call.call_args.kwargs
    check(argv == ["php", str(bridge.BRIDGE)] and not kwargs.get("shell"), "fixed CLI argv")
    check(kwargs["timeout"] == 45 and kwargs["stderr"] == subprocess.DEVNULL, "bounded private bridge")
    check(json.loads(kwargs["input"]) == {"kind": "browse", "id": 7, "lock_owner": 42,
          "payload": payload, "timeout": 30}, "only the bound job and inference request")
    call.reset_mock()
    rejected(lambda: bridge.infer(local, payload, 30), "external_job_invalid")
    call.assert_not_called()
    for code in ("external_job_not_allowed", "external_job_lock_lost", "external_provider_rate_limited"):
        call.reset_mock()
        call.return_value = subprocess.CompletedProcess([], 1, json.dumps({"ok": False, "error": code}))
        rejected(lambda: bridge.infer(cfg, payload, 30), code)
        call.assert_called_once()
    call.return_value = subprocess.CompletedProcess([], 1, '{"error":"private diagnostic"}')
    rejected(lambda: bridge.infer(cfg, payload, 30), "external_worker_bridge_failed")
    call.return_value = subprocess.CompletedProcess([], 0, 'not json')
    rejected(lambda: bridge.infer(cfg, payload, 30), "external_worker_bridge_failed")
    call.side_effect = subprocess.TimeoutExpired("php", 45)
    rejected(lambda: bridge.infer(cfg, payload, 30), "external_provider_timeout")
print("CoreAI worker provider: job binding, private CLI, response and fail-closed errors verified")
