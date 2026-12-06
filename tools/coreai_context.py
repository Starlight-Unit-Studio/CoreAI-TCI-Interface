"""Validated context contract shared with PHP through config/context-windows.json."""
import json
import math
import re
from pathlib import Path

POLICY = json.loads((Path(__file__).resolve().parents[1] / "config/context-windows.json").read_text())


def tokens(value):
    if isinstance(value, bool):
        return None
    if isinstance(value, str):
        value = value.strip()
        if not re.fullmatch(r"[0-9]{1,10}", value):
            return None
        value = int(value)
    if not isinstance(value, (int, float)) or not math.isfinite(value) or int(value) != value:
        return None
    return int(value) if POLICY["min_tokens"] <= value <= POLICY["storage_max_tokens"] else None


def remote(model):
    return str(model).startswith("extern:") or bool(re.search(r"(?:^|[:._-])cloud(?:$|[:._-])", str(model), re.I))


def snapshot(job, model):
    raw = job.get("context_json")
    if raw:
        caps = json.loads(raw) if isinstance(raw, str) else raw
        expected = model.removeprefix("extern:")
        if not isinstance(caps, dict) or caps.get("schema_version") != 1 or caps.get("model") != expected:
            raise ValueError("context_snapshot_model_mismatch")
        if caps.get("runtime") not in ("local", "cloud", "external"):
            raise ValueError("context_snapshot_provider_invalid")
        if model.startswith("extern:") != (caps["runtime"] == "external"):
            raise ValueError("context_snapshot_provider_mismatch")
        if tokens(caps.get("planning_tokens")) is None:
            raise ValueError("context_snapshot_budget_invalid")
        selected = tokens(job.get("num_ctx")) if caps["runtime"] == "local" else None
        if tokens(caps.get("selected_tokens")) != selected:
            raise ValueError("context_snapshot_selection_mismatch")
        if caps.get("effective_tokens") is not None and tokens(caps["effective_tokens"]) is None:
            raise ValueError("context_snapshot_capacity_invalid")
        return dict(caps)
    # Older queued rows have no verified capacity. Preserve only their explicit request.
    selected = None if remote(model) else tokens(job.get("num_ctx"))
    return {"schema_version": 1, "model": model.removeprefix("extern:"),
            "runtime": "external" if model.startswith("extern:") else "cloud" if remote(model) else "local",
            "selected_tokens": selected, "effective_tokens": selected,
            "planning_tokens": selected or 4096, "planning_source": "profile" if selected else "assumption"}
