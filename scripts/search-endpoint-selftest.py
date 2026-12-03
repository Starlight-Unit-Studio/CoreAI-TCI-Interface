#!/usr/bin/env python3
"""CoreAI 0.8.56: an update keeps the search endpoint of an existing installation.

    python3 scripts/search-endpoint-selftest.py

The PHP app and the browser worker read STU_EMBER_WEB_URL from api/config.local.php. An operator
who points it to another SearXNG (for example 127.0.0.1:8888) must not find it back on the
default 127.0.0.1:18889 after an update. This test runs the real functions and the real endpoint
lines of scripts/install.sh in bash against throwaway installations:

1. api/config.local.php wins over var/compose.env and is written back (both files agree).
2. Only an explicit COREUI_SEARXNG_URL replaces it; without api/config.local.php the copy in
   var/compose.env stays; a new installation gets the dedicated instance 127.0.0.1:<port>.
3. Only a plain http(s) address counts: quotes, backslashes, spaces, other schemes, a symbolic
   link or a commented-out line are ignored. The log names the endpoint without login or key.
4. The Compose preflight warns when both files name different endpoints; both preflights know
   this test.
"""
import os
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(path):
    return (ROOT / path).read_text(encoding="utf-8")


def require(condition, label):
    if not condition:
        raise AssertionError(label)


installer = read("scripts/install.sh")


def block(start, end_line="}"):
    """A function of install.sh, cut out whole."""
    lines = installer.splitlines()
    begin = next(i for i, line in enumerate(lines) if line.startswith(start))
    end = next(i for i in range(begin, len(lines)) if lines[i] == end_line)
    return "\n".join(lines[begin:end + 1])


functions = "\n".join(block(name) for name in (
    "log() {", "is_enabled() {", "read_saved_env() {", "read_config_search_url() {", "search_url_for_log() {"))
lines = installer.splitlines()
first = next(i for i, line in enumerate(lines) if line.startswith("# 0.8.56: the search endpoint an existing installation"))
last = next(i for i in range(first, len(lines)) if lines[i].startswith("SEARXNG_SECRET="))
endpoint_lines = "\n".join(lines[first:last])
require("read_config_search_url" in endpoint_lines and "SEARXNG_URL_SOURCE" in endpoint_lines,
        "the endpoint lines of the installer are cut out whole")
require(installer.index("CONFIG_SEARXNG_URL=") > installer.index('SAVED_SEARXNG_URL="$(read_saved_env COREUI_SEARXNG_URL'),
        "the installer reads both copies before it decides")
require(installer.index("write_runtime_files\n") > installer.index("CONFIG_SEARXNG_URL="),
        "the endpoint is decided before var/compose.env is written")


def run(config=None, env=None, request=None, symlink=False, install_searxng="1", port="18889"):
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        (root / "api").mkdir()
        (root / "var").mkdir()
        if config is not None:
            target = root / "api" / ("real.php" if symlink else "config.local.php")
            target.write_text(config, encoding="utf-8")
            if symlink:
                os.symlink(target, root / "api" / "config.local.php")
        if env is not None:
            (root / "var" / "compose.env").write_text(env, encoding="utf-8")
        script = "\n".join([
            "set -Eeuo pipefail",
            "PROJECT_ROOT=" + repr(str(root)),
            'ENV_FILE="$PROJECT_ROOT/var/compose.env"',
            'CONFIG_FILE="$PROJECT_ROOT/api/config.local.php"',
            functions,
            'REQUEST_SEARXNG_URL="${COREUI_SEARXNG_URL:-}"',
            'SAVED_SEARXNG_URL="$(read_saved_env COREUI_SEARXNG_URL || true)"',
            "SEARXNG_PORT=" + port,
            "INSTALL_SEARXNG=" + install_searxng,
            endpoint_lines,
            'printf "URL=%s\\n" "$SEARXNG_URL"',
        ])
        environ = {k: v for k, v in os.environ.items() if not k.startswith("COREUI_")}
        if request is not None:
            environ["COREUI_SEARXNG_URL"] = request
        done = subprocess.run(["bash", "-c", script], capture_output=True, text=True, env=environ, timeout=30)
        require(done.returncode == 0, "the endpoint lines run: " + done.stderr)
        url = [line[4:] for line in done.stdout.splitlines() if line.startswith("URL=")][-1]
        logged = "\n".join(line for line in (done.stdout + done.stderr).splitlines() if not line.startswith("URL="))
        return url, logged


def config_with(url):
    return "<?php\ndeclare(strict_types=1);\ndefine('STU_EMBER_WEB_ENABLED', true);\n" \
        f"define('STU_EMBER_WEB_URL', '{url}');\ndefine('STU_EMBER_BROWSE_ENABLED', true);\n"


OWN = "http://127.0.0.1:8888/search"
DEDICATED = "http://127.0.0.1:18889/search"
ENV_DEDICATED = f"COREUI_SEARXNG_PORT=18889\nCOREUI_INSTALL_SEARXNG=1\nCOREUI_SEARXNG_URL={DEDICATED}\n"
ENV_OWN = f"COREUI_SEARXNG_PORT=18889\nCOREUI_INSTALL_SEARXNG=1\nCOREUI_SEARXNG_URL={OWN}\n"

# --- 1. api/config.local.php wins and is written back ---------------------------------------------------------
url, out = run(config=config_with(OWN), env=ENV_DEDICATED)
require(url == OWN, "the endpoint of api/config.local.php survives an update: " + url)
require("Search endpoint: http://127.0.0.1:8888/search (kept from api/config.local.php)." in out, "the log names it: " + out)
require("var/compose.env named a different search endpoint; it now follows api/config.local.php." in out,
        "the log says var/compose.env follows: " + out)
url, out = run(config=config_with(OWN), env=ENV_OWN)
require(url == OWN and "now follows" not in out, "matching files stay as they are")
url, _ = run(config=config_with(OWN), env=ENV_DEDICATED, install_searxng="0")
require(url == OWN, "without the dedicated instance the configured endpoint stays too")
url, _ = run(config="<?php\ndefine('STU_EMBER_WEB_URL', 'https://suche.example.org/search');\n", env=None)
require(url == "https://suche.example.org/search", "an external https endpoint is kept")

# --- 2. Explicit request, copy in var/compose.env, new installation -------------------------------------------
url, out = run(config=config_with(OWN), env=ENV_OWN, request="http://127.0.0.1:9999/search")
require(url == "http://127.0.0.1:9999/search" and "(COREUI_SEARXNG_URL)" in out, "an explicit COREUI_SEARXNG_URL wins")
url, out = run(config=None, env=ENV_OWN)
require(url == OWN and "(kept from var/compose.env)" in out, "without api/config.local.php the saved copy stays")
url, out = run(config=None, env=None)
require(url == DEDICATED and "(default of a new installation)" in out, "a new installation uses the dedicated instance")
url, _ = run(config=None, env=None, port="18990")
require(url == "http://127.0.0.1:18990/search", "the default follows the dedicated port")

# --- 3. Only a plain http(s) address counts; the log hides login and key --------------------------------------
for bad in ("http://127.0.0.1:8888/search\\' . 'x", 'http://a b/search', 'ftp://127.0.0.1/search',
            'javascript:alert(1)', 'http://127.0.0.1:8888/"search', ''):
    url, _ = run(config=config_with(bad), env=ENV_DEDICATED)
    require(url == DEDICATED, "ignored: " + repr(bad) + " -> " + url)
url, _ = run(config="<?php\n// define('STU_EMBER_WEB_URL', 'http://127.0.0.1:8888/search');\n", env=ENV_DEDICATED)
require(url == DEDICATED, "a commented-out line does not count")
url, _ = run(config=config_with(OWN), env=ENV_DEDICATED, symlink=True)
require(url == DEDICATED, "a symbolic link is not read")
url, _ = run(config=config_with(DEDICATED) + "define('STU_EMBER_WEB_URL', 'http://127.0.0.1:8888/search');\n",
             env=ENV_DEDICATED)
require(url == OWN, "the last definition counts, as in the file")
url, out = run(config=config_with("http://operator:geheim@127.0.0.1:8888/search?token=schluessel"), env=ENV_OWN)
require(url == "http://operator:geheim@127.0.0.1:8888/search?token=schluessel", "an address with login is kept whole")
require("geheim" not in out and "schluessel" not in out and "operator" not in out
        and "Search endpoint: http://127.0.0.1:8888/search (kept from api/config.local.php)." in out,
        "the log shows no login and no key: " + out)

# --- 4. The preflights -----------------------------------------------------------------------------------------
compose_preflight = read("scripts/preflight.sh")
native_preflight = read("scripts/preflight-native.sh")
require("api/config.local.php and var/compose.env name different search endpoints." in compose_preflight,
        "the Compose preflight warns about different endpoints")
require('warn "api/config.local.php and var/compose.env name different search endpoints.' in compose_preflight,
        "a difference is a warning, never a silent pass")
for name, text in (("scripts/preflight.sh", compose_preflight), ("scripts/preflight-native.sh", native_preflight)):
    require("  scripts/search-endpoint-selftest.py\n" in text, name + " lists this test")
    require('python3 "$PROJECT_ROOT/scripts/search-endpoint-selftest.py"' in text, name + " runs this test")
require("http://127.0.0.1:18889/search" not in endpoint_lines, "the endpoint lines never hard-code the dedicated port")

print("CoreAI search endpoint: an update keeps the endpoint of api/config.local.php and writes it back to "
      "var/compose.env; explicit COREUI_SEARXNG_URL wins; plain http(s) only; the log hides login and key; "
      "the Compose preflight warns on different endpoints OK")
