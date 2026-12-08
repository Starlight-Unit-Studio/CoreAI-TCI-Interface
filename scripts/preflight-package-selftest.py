#!/usr/bin/env python3
"""CI-only acceptance of the setup.sh installation export, without .git/.github.

This builds a real temporary archive using tracked working-tree files and the
installer's exclusion list. It runs the shipped contract CLI and the five PHP
context consumers inside that extracted layout. A deployed host does not need
Git or repository workflow metadata to run its ordinary preflight.
"""
from pathlib import Path
import os
import re
import shlex
import shutil
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
CONSUMERS = ("voice-input", "reread-after-compaction", "feedback-core", "stabilize-backend", "stabilize-loop")
WORKFLOW = Path(".github/workflows/preflight-sync-gate.yml")


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def installation_exclusions():
    setup = (ROOT / "setup.sh").read_text(encoding="utf-8")
    start = setup.index('\nrsync -a \\\n') + 1
    end_mark = '"$SOURCE_DIR/" "$TARGET_DIR/"'
    end = setup.index(end_mark, start) + len(end_mark)
    argv = shlex.split(setup[start:end].replace('\\\n', ' '))
    require(argv[:2] == ["rsync", "-a"] and argv[-2:] == ["$SOURCE_DIR/", "$TARGET_DIR/"],
            "installer export command changed; assess the package contract")
    require(all(arg.startswith("--exclude=") for arg in argv[2:-2]), "unsupported installer export option")
    excluded = [arg.split("=", 1)[1].rstrip("/") for arg in argv[2:-2]]
    require(all(not re.search(r"[?*\[\]]", value) for value in excluded), "assess new installer glob exclusions explicitly")
    require(".github" in excluded and ".git" in excluded, "installer must keep repository metadata out of the installation")
    return excluded


def run_cli(root, *args):
    proc = subprocess.run([sys.executable, str(root / "scripts/preflight-sync-selftest.py"),
                           "--root", str(root), *args], cwd=root, text=True,
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, check=False)
    require("Traceback" not in proc.stdout, "contract CLI raised an uncontrolled traceback: " + proc.stdout[-2000:])
    return proc


def expect_failure(root, marker, *args):
    result = run_cli(root, *args)
    require(result.returncode == 1 and marker in result.stdout,
            "required negative contract did not fail: " + marker + "\n" + result.stdout[-2000:])


def run_shipping_gate(root, name):
    """Run the actual synchronization section, without unrelated host probes."""
    text = (root / name).read_text(encoding="utf-8")
    start = text.index("preflight_sync_report=''")
    end = text.index("# TERMINAL_ENGLISH_GATE", start)
    diagnostics = "ok() { printf '[OK] %s\\n' \"$*\"; }; fail() { printf '[FAIL] %s\\n' \"$*\"; exit 1; };\n"
    result = subprocess.run(["bash", "-eu", "-c", diagnostics + text[start:end]], cwd=root,
                            env=dict(os.environ, PROJECT_ROOT=str(root)), text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, check=False)
    require(result.returncode == 0 and "Preflight synchronization rules verified." in result.stdout,
            name + " synchronization section failed in the package:\n" + result.stdout[-2000:])


def main():
    excluded = installation_exclusions()
    tracked = subprocess.check_output(["git", "-C", str(ROOT), "ls-files", "-z"]).decode("utf-8").split("\0")
    with tempfile.TemporaryDirectory(prefix="coreai-package-preflight-") as temp:
        base = Path(temp)
        archive = base / "coreai-installation.tar.gz"
        exported = base / "installed"
        exported.mkdir()
        with tarfile.open(archive, "w:gz") as output:
            for name in filter(None, tracked):
                if any(name == value or name.startswith(value + "/") for value in excluded):
                    continue
                path = ROOT / name
                require(path.is_file() or path.is_symlink(), "tracked export input missing: " + name)
                output.add(path, arcname=name, recursive=False)
        with tarfile.open(archive, "r:gz") as source:
            source.extractall(exported, filter="data")
        require(not (exported / ".github").exists() and not (exported / ".git").exists(),
                "package unexpectedly contains repository metadata")
        runtime = run_cli(exported)
        require(runtime.returncode == 0, "installed runtime contract failed: " + runtime.stdout[-2000:])
        for name in ("scripts/preflight.sh", "scripts/preflight-native.sh"):
            run_shipping_gate(exported, name)
        expect_failure(exported, "CI workflow missing:", "--ci")

        # Repository CI remains strict even though deployed preflights do not
        # require workflows. All mutations stay in the temporary export.
        original = (ROOT / WORKFLOW).read_text(encoding="utf-8")
        workflow = exported / WORKFLOW
        workflow.parent.mkdir(parents=True)
        workflow.write_text(original, encoding="utf-8")
        result = run_cli(exported, "--ci")
        require(result.returncode == 0, "repository CI contract failed: " + result.stdout[-2000:])
        for name in CONSUMERS:
            test = "scripts/" + name + "-selftest.php"
            edited = "\n".join(line for line in original.splitlines()
                               if not (test in line and "php -d display_errors=stderr " in line))
            require(edited != original, "context consumer execution not found: " + test)
            workflow.write_text(edited, encoding="utf-8")
            expect_failure(exported, "CI: context consumer regression is not executed: " + test, "--ci")
        workflow.write_text(original.replace("poppler-utils ffmpeg", "poppler-utils"), encoding="utf-8")
        expect_failure(exported, "CI: ffmpeg must be installed", "--ci")
        workflow.write_text(original.replace("python3 scripts/preflight-sync-selftest.py --ci",
                                             "python3 scripts/preflight-sync-selftest.py"), encoding="utf-8")
        expect_failure(exported, "CI: repository preflight contract must run with --ci", "--ci")
        workflow.write_text(original.replace("python3 scripts/preflight-package-selftest.py", "true"), encoding="utf-8")
        expect_failure(exported, "CI: packaged preflight regression is not executed", "--ci")
        shutil.rmtree(exported / ".github")

        # Absence of CI metadata must never suppress required runtime files.
        required = exported / "scripts/voice-input-selftest.php"
        held = required.with_suffix(".held")
        required.rename(held)
        try:
            expect_failure(exported, "scripts/voice-input-selftest.php: missing")
        finally:
            held.rename(required)

        # Both deployment entry points must keep using the runtime profile.
        for name in ("scripts/preflight.sh", "scripts/preflight-native.sh"):
            script = exported / name
            old = script.read_text(encoding="utf-8")
            edited = old.replace('preflight-sync-selftest.py" 2>&1', 'preflight-sync-selftest.py" --ci 2>&1')
            require(edited != old, "shipping contract invocation not found: " + name)
            script.write_text(edited, encoding="utf-8")
            try:
                expect_failure(exported, name + ": installed preflight must not require CI workflow metadata")
            finally:
                script.write_text(old, encoding="utf-8")

        php = shutil.which("php")
        require(php is not None, "PHP CLI is required for packaged consumer regressions")
        require(shutil.which("ffmpeg") is not None and shutil.which("ffprobe") is not None,
                "ffmpeg and ffprobe are required for real packaged audio/video fixtures")
        # A deployed config takes precedence over environment defaults. Offline
        # encryption fixtures must bind their own constant before loading it.
        local_config = exported / "api/config.local.php"
        # Match the installer's unguarded define, not a more forgiving test loader.
        installed_config = "<?php\ndefine('STU_DB_PASS', 'deployed-password-fixture');\n"
        local_config.write_text(installed_config, encoding="utf-8")
        providers = exported / "scripts/web-search-providers-selftest.php"
        original_providers = providers.read_text(encoding="utf-8")
        try:
            checked = subprocess.run([php, str(providers)], cwd=exported, text=True,
                                     stdout=subprocess.PIPE, stderr=subprocess.STDOUT, check=False)
            require(checked.returncode == 0 and "hard 31-day limits, pauses, sealed keys OK" in checked.stdout,
                    "search key fixtures use the installation password:\n" + checked.stdout[-2000:])
            edited = original_providers.replace("define('STU_DB_PASS', 'websearch-selftest-pass');", "")
            require(edited != original_providers, "search encryption fixture isolation is missing")
            providers.write_text(edited, encoding="utf-8")
            negative = subprocess.run([php, str(providers)], cwd=exported, text=True,
                                      stdout=subprocess.PIPE, stderr=subprocess.STDOUT, check=False)
            require(negative.returncode == 1 and "Python-sealed key opens in PHP" in negative.stdout,
                    "installed-config search regression must detect the original key mismatch")
            require(local_config.read_text(encoding="utf-8") == installed_config,
                    "offline key tests must not modify the installation configuration")
        finally:
            providers.write_text(original_providers, encoding="utf-8")
            local_config.unlink()
        for name in CONSUMERS:
            result = subprocess.run([php, "-d", "display_errors=stderr",
                                     str(exported / ("scripts/" + name + "-selftest.php"))],
                                    cwd=exported, text=True, stdout=subprocess.PIPE,
                                    stderr=subprocess.STDOUT, check=False)
            require(result.returncode == 0, name + " failed in the package:\n" + result.stdout[-2000:])
            require("audio not run" not in result.stdout, "packaged audio test skipped real fixtures")
        require(not (exported / ".github").exists(), "packaged consumers recreated repository metadata")
    print("CoreAI packaged preflight: installer export, strict CI negatives, isolated search key fixtures with installed configuration, required runtime files and five real PHP consumers verified")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as error:
        print("[FAIL] Packaged preflight contract: " + str(error), file=sys.stderr)
        raise SystemExit(1)
