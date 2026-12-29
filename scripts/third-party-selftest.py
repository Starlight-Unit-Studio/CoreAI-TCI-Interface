#!/usr/bin/env python3
"""CoreAI 0.9.57: offline check of the maintained libraries kept in third_party/.

    python3 scripts/third-party-selftest.py

No network, no Composer. Checks that third_party/packages holds exactly the files
third_party/MANIFEST.json lists, each with its SHA-256 checksum (nothing changed, added or left out);
that every kept package has its licence file, a licence CoreAI accepts and the version and commit
third_party/composer.lock names; that composer.json, composer.lock and autoload_map.php are the ones the
manifest was written for; that the namespace map matches the packages' own composer.json; that
NOTICE.md names every kept package with its licence; that there is no symbolic link, no executable file
and nothing but PHP, licence and composer.json files; and that the web server never serves the
directory. 0.9.58 (the MCP access): a package's NOTICE file is kept and named in NOTICE.md, the files a
package's "autoload.files" names are kept and listed in autoload_files.php (and nothing else is), a file a
package keeps out of its class map is not kept, and the MCP SDK and what it needs are there. A deliberate library update goes through scripts/third-party-refresh.py and a new version.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import stat
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THIRD = ROOT / "third_party"
PACKAGES = THIRD / "packages"
LICENCE_NAMES = {"LICENSE", "LICENSE.md", "LICENSE.txt", "COPYING"}
NOTICE_NAMES = {"NOTICE", "NOTICE.md", "NOTICE.txt"}
ALLOWED_LICENCES = {"MIT", "BSD-3-Clause", "Apache-2.0"}
# The libraries the team bridge's OAuth authorization server needs (api/team_bridge_oauth_server.php).
REQUIRED = {"league/oauth2-server", "lcobucci/jwt", "defuse/php-encryption", "nyholm/psr7", "league/uri", "league/event",
            # 0.9.58: the MCP access of the team bridge (api/team_bridge_mcp_server.php)
            "mcp/sdk", "opis/json-schema", "symfony/uid", "psr/log", "psr/container", "php-http/discovery"}
TOP_FILES = {"autoload.php", "autoload_map.php", "autoload_files.php", "composer.json", "composer.lock", "MANIFEST.json", "NOTICE.md"}

failures: list[str] = []
passed = 0


def check(ok: bool, label: str) -> None:
    global passed
    if ok:
        passed += 1
    else:
        failures.append(label)


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main() -> int:
    manifest = json.loads((THIRD / "MANIFEST.json").read_text(encoding="utf-8"))
    lock = json.loads((THIRD / "composer.lock").read_text(encoding="utf-8"))
    check(manifest.get("format") == 1, "manifest format 1")
    check(manifest.get("composer_json_sha256") == sha256(THIRD / "composer.json"), "composer.json is the one the manifest was written for")
    check(manifest.get("composer_lock_sha256") == sha256(THIRD / "composer.lock"), "composer.lock is the one the manifest was written for")
    check(manifest.get("autoload_map_sha256") == sha256(THIRD / "autoload_map.php"), "autoload_map.php is the one the manifest was written for")
    check(manifest.get("autoload_files_sha256") == sha256(THIRD / "autoload_files.php"), "autoload_files.php is the one the manifest was written for")
    check(lock.get("packages-dev") in ([], None), "no development packages in the lock")

    top = {p.name for p in THIRD.iterdir()}
    check(top == TOP_FILES | {"packages"}, f"third_party holds only its known files (found: {sorted(top)})")

    locked = {p["name"]: p for p in lock.get("packages", [])}
    listed = {p["name"]: p for p in manifest.get("packages", [])}
    check(set(locked) == set(listed), "manifest and lock name the same packages")
    check(REQUIRED <= {n for n, p in listed.items() if p.get("shipped")}, "every library the OAuth server and the MCP access need is kept")

    expected_files: set[str] = set()
    autoload: dict[str, list[str]] = {}
    include_files: list[str] = []
    notice_files: dict[str, str] = {}
    for name, entry in sorted(listed.items()):
        pkg = locked.get(name, {})
        check(entry.get("version") == pkg.get("version"), f"{name}: version as locked")
        check(entry.get("commit") == (pkg.get("source") or {}).get("reference") and re.fullmatch(r"[0-9a-f]{40}", entry.get("commit", "")) is not None,
              f"{name}: commit as locked (40 hex digits)")
        licences = entry.get("license") or []
        check(bool(licences) and all(lic in ALLOWED_LICENCES for lic in licences) and licences == (pkg.get("license") or []),
              f"{name}: licence accepted and as locked")
        files = entry.get("files") or {}
        if not entry.get("shipped"):
            check(files == {} and not (PACKAGES / name).exists(), f"{name}: not kept, nothing on disk")
            continue
        check(any(Path(f).name in LICENCE_NAMES for f in files), f"{name}: licence file kept")
        check("composer.json" in files, f"{name}: composer.json kept")
        for rel, digest in files.items():
            path = PACKAGES / name / rel
            expected_files.add(f"{name}/{rel}")
            check(path.is_file() and not path.is_symlink() and sha256(path) == digest, f"{name}/{rel}: unchanged")
        meta = json.loads((PACKAGES / name / "composer.json").read_text(encoding="utf-8"))
        check(not meta.get("autoload", {}).get("classmap"), f"{name}: no class map")
        for rel in meta.get("autoload", {}).get("files") or []:
            include_files.append(f"{name}/{Path(rel).as_posix()}")
            check(Path(rel).as_posix() in files and rel.endswith(".php"), f"{name}/{rel}: the file to load is kept")
        for rel in meta.get("autoload", {}).get("exclude-from-classmap") or []:
            if not rel.strip("/").endswith("Tests"):
                check(rel.strip("/") not in files, f"{name}/{rel}: kept out of the class map, so not kept")
        notice = next((f for f in files if Path(f).name in NOTICE_NAMES and "/" not in f), None)
        if notice:
            notice_files[name] = notice
        for prefix, dirs in (meta.get("autoload", {}).get("psr-4") or {}).items():
            for rel in ([dirs] if isinstance(dirs, str) else dirs):
                autoload.setdefault(prefix, []).append(f"{name}/{rel.strip('/')}".rstrip("/"))

    on_disk: set[str] = set()
    bad_kind = []
    for current, dirs, names in os.walk(PACKAGES):
        for d in dirs:
            if (Path(current) / d).is_symlink():
                bad_kind.append(str(Path(current) / d))
        for n in names:
            path = Path(current) / n
            rel = path.relative_to(PACKAGES).as_posix()
            on_disk.add(rel)
            mode = path.lstat().st_mode
            if path.is_symlink() or mode & (stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH):
                bad_kind.append(rel)
            if not (n.endswith(".php") or n in LICENCE_NAMES or n in NOTICE_NAMES or n == "composer.json"):
                bad_kind.append(rel)
    check(on_disk == expected_files, f"exactly the listed files on disk (extra: {sorted(on_disk - expected_files)[:5]}, "
                                     f"missing: {sorted(expected_files - on_disk)[:5]})")
    check(bad_kind == [], f"no link, no executable, only PHP, licence, notice and composer.json files ({bad_kind[:5]})")

    map_text = (THIRD / "autoload_map.php").read_text(encoding="utf-8")
    found = {m.group(1).replace("\\\\", "\\"): re.findall(r"'([^']+)'", m.group(2))
             for m in re.finditer(r"^  '([^']+)' => \[([^\]]*)\],$", map_text, re.M)}
    check(found == autoload, "namespace map matches the packages' composer.json")
    files_text = (THIRD / "autoload_files.php").read_text(encoding="utf-8")
    listed_files = re.findall(r"^  '([^']+)',$", files_text, re.M)
    check(sorted(listed_files) == sorted(include_files) and all(".." not in f for f in listed_files),
          f"autoload_files.php lists exactly the packages' files to load ({listed_files})")

    loader = (THIRD / "autoload.php").read_text(encoding="utf-8")
    check("autoload_map.php" in loader and "/packages/" in loader and "str_contains($class, '..')" in loader,
          "loader reads only the map, only below packages/, never a name with ..")
    check("autoload_files.php" in loader and "str_contains($relative, '..')" in loader and "require_once $base . $relative" in loader,
          "loader includes only the listed files, only below packages/, never a path with ..")
    check(re.search(r"\b(eval|exec|shell_exec|system|passthru|proc_open|popen)\s*\(", loader) is None, "loader runs nothing")

    notice = (THIRD / "NOTICE.md").read_text(encoding="utf-8")
    for name, entry in listed.items():
        if entry.get("shipped"):
            check(f"| {name} | {entry['version']} | {', '.join(entry['license'])} |" in notice, f"NOTICE.md names {name}")
    for name, rel in notice_files.items():
        check(f"`third_party/packages/{name}/{rel}` |" in notice, f"NOTICE.md names the notice of {name}")

    for template in ("config/nginx.conf.template", "config/runtime/nginx.conf.template"):
        text = (ROOT / template).read_text(encoding="utf-8")
        deny = re.search(r"location ~ \^/\(\?:([a-z_|]+)\)\(\?:/\|\$\) \{\s*return 404;", text)
        check(deny is not None and "third_party" in deny.group(1).split("|"), f"{template}: third_party is never served")

    readme = (ROOT / "README.md").read_text(encoding="utf-8")
    check("third_party/NOTICE.md" in readme, "README names the third-party licences")

    if failures:
        for label in failures:
            print(f"FAIL {label}")
        print(f"third-party selftest: {len(failures)} failed, {passed} passed")
        return 1
    shipped = sum(1 for p in listed.values() if p.get("shipped"))
    print(f"third-party selftest: OK ({passed} checks; {shipped} packages, {len(expected_files)} files unchanged)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
