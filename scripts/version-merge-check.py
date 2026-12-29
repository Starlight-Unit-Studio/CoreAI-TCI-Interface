#!/usr/bin/env python3
"""Mandatory offline CoreUI version increment gate before merging into main.

Usage: python3 scripts/version-merge-check.py --base-version 0.5.5
Provide the freshly fetched numeric VERSION from the target main branch.
This guard requires no Actions, GitHub API, git history or credentials.
"""
from __future__ import annotations

import argparse
import re
from pathlib import Path

TRIPLE = re.compile(r"[0-9]+\.[0-9]+\.[0-9]+\Z")
PAGES = ("index.html", "login.html", "app.html", "settings.html",
         "protocols.html", "team.html", "connect.html", "admin/index.html")
REQUIRED_ACTIVE = ("README.md", "CHANGELOG.md",
                   "docs/changelogs-txt/INDEX.txt",
                   "js/console-gate.js",
                   "scripts/branding-license-selftest.py",
                   "scripts/preflight.sh", "scripts/preflight-native.sh")


def numeric(value: str) -> tuple[int, int, int]:
    if not TRIPLE.fullmatch(value):
        raise ValueError("Version must have three numbers and no suffix: " + repr(value))
    parts = tuple(map(int, value.split(".")))
    if not (0 <= parts[0] <= 999 and 0 <= parts[1] <= 9 and 0 <= parts[2] <= 99):
        raise ValueError("Version counters must stay within 0..999 / 0..9 / 0..99")
    return parts


def validate(root: Path, base: str) -> str:
    root = root.resolve()
    previous = numeric(base)
    version = (root / "VERSION").read_text(encoding="utf-8").strip()
    current = numeric(version)
    if current <= previous:
        raise ValueError(f"Every merge needs a new numeric version: main={base}, PR={version}")
    slug = version.replace(".", "_")
    current_log = f"docs/changelogs-txt/CHANGELOG_{slug}.txt"
    current_handover = f"docs/UEBERGABEPROTOKOLL_{slug}.txt"

    for path in PAGES + REQUIRED_ACTIVE + (current_log, current_handover):
        source = (root / path).read_text(encoding="utf-8")
        if version not in source and slug not in source:
            raise ValueError(f"Current version {version} missing in {path}")
    # Documentation contract: README is a stable guide, not a release diary.
    readme = (root / "README.md").read_text(encoding="utf-8")
    # The README is a self-contained product guide, not a teaser that forces
    # users to follow other files to learn about APIs or capabilities.
    if len(readme.encode("utf-8")) > 512 * 1024:
        raise ValueError("README.md exceeds the operator's 512 KiB limit")
    if "## Integrations and API connections" not in readme:
        raise ValueError("README.md must document APIs and external integrations")
    setup_url = (
        "https://raw.githubusercontent.com/"
        "Starlight-Unit-Studio/CoreAI-TCI-Interface/main/setup.sh"
    )
    if setup_url not in readme or "Starlight-Unit-Studio/coreui/main/setup.sh" in readme:
        raise ValueError("README.md must contain the official current installation one-liner")
    if "[CHANGELOG.md](CHANGELOG.md)" not in readme:
        raise ValueError("README.md must link CHANGELOG.md")
    if not re.search(r"(?m)^## Quick start:", readme):
        raise ValueError("README.md must provide an English Quick start section near the top")
    if not re.search(r"(?m)^## Updating CoreAI$", readme):
        raise ValueError("README.md must explain the integrated update method")
    if not all(text in readme for text in ("Settings", "System", "CoreAI Update")):
        raise ValueError("README.md must identify the built-in Settings > System updater")
    version_heading = re.compile(
        r"^#{2,4}\s+(?:v?\d+\.\d+\.\d+\b|.*\(\d+\.\d+\.\d+\)|"
        r"changelog\b|release notes\b|versionshistorie\b)",
        re.IGNORECASE | re.MULTILINE,
    )
    if version_heading.search(readme):
        raise ValueError("README.md contains per-version changelog sections")

    # The changelog must have a dedicated heading, not just a stray reference.
    changelog = (root / "CHANGELOG.md").read_text(encoding="utf-8")
    if f"## {version} " not in changelog:
        raise ValueError("Missing current version heading in CHANGELOG.md")
    if f"CHANGELOG_{slug}.txt" not in (root / "docs/changelogs-txt/INDEX.txt").read_text(encoding="utf-8"):
        raise ValueError("Missing current version from changelog index")
    return version


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-version", required=True, help="Numeric VERSION from current main")
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    args = parser.parse_args()
    try:
        new_version = validate(args.root, args.base_version)
    except (ValueError, OSError) as exc:
        parser.exit(1, f"FAIL: merge version check: {exc}\n")
    print(f"PASS: merge version changed from {args.base_version} to {new_version}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
