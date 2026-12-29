#!/usr/bin/env python3
"""CoreAI 0.9.57: place the maintained libraries of third_party/composer.json in CoreAI's own source.

    python3 scripts/third-party-refresh.py                    # install exactly what third_party/composer.lock names
    python3 scripts/third-party-refresh.py --update           # resolve everything again (a deliberate library update)
    python3 scripts/third-party-refresh.py --update mcp/sdk   # 0.9.58: resolve only these packages and what they need

A maintainer tool, never run by the installer, the updater or a preflight: it needs Composer and the
network. Composer runs in a temporary directory without plugins and without package scripts, for the
PHP version CoreAI supports at the least (config.platform in third_party/composer.json). From each
package only its licence files, its composer.json and the PHP files below its PSR-4 directories are
kept, unchanged, in third_party/packages/<vendor>/<name>/ (0.9.58: also a NOTICE file, which the Apache
licence asks to pass on, and the files a package's "autoload.files" names, which define functions only).
The script then writes third_party/autoload_map.php (the directories of each namespace, read by
third_party/autoload.php), third_party/autoload_files.php (0.9.58: the files the loader includes once),
third_party/MANIFEST.json (version, commit, licence and the SHA-256 checksum of every kept file) and
third_party/NOTICE.md (the licences). scripts/third-party-selftest.py checks all of it offline on every
preflight. A package without PHP code to load (an empty polyfill) is listed in the manifest and not kept.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THIRD = ROOT / "third_party"
PACKAGES = THIRD / "packages"
LICENCE_NAMES = ("LICENSE", "LICENSE.md", "LICENSE.txt", "COPYING")
NOTICE_NAMES = ("NOTICE", "NOTICE.md", "NOTICE.txt")
ALLOWED_LICENCES = {"MIT", "BSD-3-Clause", "Apache-2.0"}


def fail(message: str) -> None:
    print(f"third-party refresh: {message}", file=sys.stderr)
    sys.exit(1)


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def psr4_dirs(meta: dict) -> dict[str, list[str]]:
    out: dict[str, list[str]] = {}
    for prefix, dirs in (meta.get("autoload", {}).get("psr-4") or {}).items():
        out[prefix] = [dirs] if isinstance(dirs, str) else list(dirs)
    return out


def keep_files(src: Path, meta: dict) -> list[Path]:
    """The files of one package that CoreAI keeps (paths relative to the package)."""
    kept: set[Path] = set()
    for name in LICENCE_NAMES + NOTICE_NAMES:
        if (src / name).is_file():
            kept.add(Path(name))
    kept.add(Path("composer.json"))
    excluded = {Path(rel.strip("/")) for rel in meta.get("autoload", {}).get("exclude-from-classmap") or []}
    for rel in autoload_files(meta):
        path = (src / rel).resolve()
        if not path.is_relative_to(src.resolve()) or not path.is_file() or path.is_symlink() or path.suffix != ".php":
            fail(f"autoload file outside the package or not a PHP file: {rel}")
        kept.add(Path(rel))
    for dirs in psr4_dirs(meta).values():
        for rel in dirs:
            base = (src / rel).resolve()
            if not base.is_relative_to(src.resolve()):
                fail(f"PSR-4 directory outside the package: {rel}")
            for path in sorted(base.rglob("*.php")):
                relative = path.relative_to(src)
                parts = relative.parts
                # Tests, tools and build helpers of a package are not part of what CoreAI loads.
                if any(part.lower() in {"tests", "test", "bin", "build", "vendor", "docs", "dist"} for part in parts[:-1]):
                    continue
                if path.is_symlink():
                    fail(f"symbolic link in a package: {relative}")
                # A file the package itself keeps out of its class map (a Composer plugin, for instance).
                if relative in excluded:
                    continue
                kept.add(relative)
    return sorted(kept)


def autoload_files(meta: dict) -> list[str]:
    """The files a package's "autoload.files" names (paths relative to the package)."""
    return [str(rel) for rel in meta.get("autoload", {}).get("files") or []]


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--update", nargs="*", metavar="PACKAGE", default=None,
                        help="resolve the versions again instead of using composer.lock (all, or only the packages named and what they need)")
    args = parser.parse_args()
    if shutil.which("composer") is None:
        fail("Composer is not installed")
    if not (THIRD / "composer.json").is_file():
        fail("third_party/composer.json is missing")
    lock_path = THIRD / "composer.lock"
    updating = args.update is not None
    if not updating and not lock_path.is_file():
        fail("third_party/composer.lock is missing; run with --update for the first resolution")

    with tempfile.TemporaryDirectory(prefix="coreai-third-party-") as tmp:
        work = Path(tmp)
        shutil.copy2(THIRD / "composer.json", work / "composer.json")
        if lock_path.is_file() and (not updating or args.update):
            shutil.copy2(lock_path, work / "composer.lock")
        command = ["composer", "update" if updating else "install", "--no-dev", "--no-plugins", "--no-scripts",
                   "--no-interaction", "--no-progress", "--prefer-dist", "--no-autoloader"]
        if args.update:
            # Only the packages named and the ones they need that no other package holds back.
            command += [*args.update, "--with-dependencies"]
        env = dict(os.environ, COMPOSER_NO_AUDIT="0")
        subprocess.run(command, cwd=work, env=env, check=True)
        subprocess.run(["composer", "audit", "--no-dev", "--no-interaction", "--locked"], cwd=work, env=env, check=True)
        lock = json.loads((work / "composer.lock").read_text(encoding="utf-8"))

        staged = work / "staged"
        manifest_packages = []
        autoload: dict[str, list[str]] = {}
        files_to_include: list[str] = []
        notices = []
        for pkg in sorted(lock["packages"], key=lambda p: p["name"]):
            name = pkg["name"]
            licences = pkg.get("license") or []
            if not licences or any(lic not in ALLOWED_LICENCES for lic in licences):
                fail(f"{name}: licence {licences} is not on the list CoreAI accepts")
            src = work / "vendor" / name
            meta = json.loads((src / "composer.json").read_text(encoding="utf-8"))
            if meta.get("autoload", {}).get("classmap"):
                fail(f"{name}: an autoload classmap is not supported by third_party/autoload.php")
            dirs = psr4_dirs(meta)
            entry = {"name": name, "version": pkg["version"], "commit": (pkg.get("source") or {}).get("reference", ""),
                     "dist": (pkg.get("dist") or {}).get("url", ""), "license": licences,
                     "shipped": bool(dirs or autoload_files(meta)), "files": {}}
            if entry["shipped"]:
                target = staged / name
                for rel in keep_files(src, meta):
                    (target / rel).parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(src / rel, target / rel)
                    os.chmod(target / rel, 0o644)
                    entry["files"][rel.as_posix()] = sha256(target / rel)
                if not any(Path(f).name in LICENCE_NAMES for f in entry["files"]):
                    fail(f"{name}: no licence file")
                for prefix, rels in dirs.items():
                    for rel in rels:
                        autoload.setdefault(prefix, []).append(f"{name}/{rel.strip('/')}".rstrip("/"))
                for rel in autoload_files(meta):
                    files_to_include.append(f"{name}/{Path(rel).as_posix()}")
                licence_file = next(f for f in entry["files"] if Path(f).name in LICENCE_NAMES)
                notice_file = next((f for f in entry["files"] if Path(f).name in NOTICE_NAMES), None)
                notices.append((name, pkg["version"], ", ".join(licences), f"packages/{name}/{licence_file}",
                                f"packages/{name}/{notice_file}" if notice_file else None))
            else:
                entry["note"] = "No PHP code to load (autoload is empty); not kept."
            manifest_packages.append(entry)

        if PACKAGES.exists():
            shutil.rmtree(PACKAGES)
        if staged.exists():
            shutil.copytree(staged, PACKAGES)
        else:
            PACKAGES.mkdir(parents=True)
        shutil.copy2(work / "composer.lock", lock_path)

    lines = ["<?php", "declare(strict_types=1);", "",
             "// Written by scripts/third-party-refresh.py from the packages' composer.json; do not edit by hand.",
             "// Namespace prefix => directories below third_party/packages, in the order they are tried.",
             "return ["]
    for prefix in sorted(autoload):
        dirs = ", ".join("'" + d.replace("'", "\\'") + "'" for d in autoload[prefix])
        lines.append("  '" + prefix.replace("\\", "\\\\") + "' => [" + dirs + "],")
    lines += ["];", ""]
    (THIRD / "autoload_map.php").write_text("\n".join(lines), encoding="utf-8")

    lines = ["<?php", "declare(strict_types=1);", "",
             "// Written by scripts/third-party-refresh.py from the packages' composer.json; do not edit by hand.",
             "// The files a package asks to be loaded once (they define functions only), below third_party/packages.",
             "return ["]
    for rel in sorted(files_to_include):
        lines.append("  '" + rel.replace("'", "\\'") + "',")
    lines += ["];", ""]
    (THIRD / "autoload_files.php").write_text("\n".join(lines), encoding="utf-8")

    manifest = {"format": 1, "written_by": "scripts/third-party-refresh.py",
                "composer_json_sha256": sha256(THIRD / "composer.json"), "composer_lock_sha256": sha256(lock_path),
                "autoload_map_sha256": sha256(THIRD / "autoload_map.php"),
                "autoload_files_sha256": sha256(THIRD / "autoload_files.php"), "packages": manifest_packages}
    (THIRD / "MANIFEST.json").write_text(json.dumps(manifest, indent=2, sort_keys=False) + "\n", encoding="utf-8")

    notice = ["# Third-party libraries in CoreAI", "",
              "CoreAI keeps these maintained libraries unchanged in `third_party/packages/`. Each keeps its own",
              "licence; the licence text is in the file named below, and a package's own notice beside it. They are",
              "used by the team bridge's OAuth authorization server and its MCP access.",
              "`third_party/MANIFEST.json` lists version, commit and the checksum of every file.",
              "", "| Package | Version | Licence | Licence text | Notice |", "| --- | --- | --- | --- | --- |"]
    for name, version, licence, path, notice_path in notices:
        notice.append(f"| {name} | {version} | {licence} | `third_party/{path}` | " + (f"`third_party/{notice_path}`" if notice_path else "none") + " |")
    skipped = [p["name"] for p in manifest_packages if not p["shipped"]]
    if skipped:
        notice += ["", "Required by a package but not kept, because it has no PHP code to load: " + ", ".join(skipped) + "."]
    (THIRD / "NOTICE.md").write_text("\n".join(notice) + "\n", encoding="utf-8")
    print(f"third-party refresh: {sum(1 for p in manifest_packages if p['shipped'])} packages kept, "
          f"{sum(len(p['files']) for p in manifest_packages)} files")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
