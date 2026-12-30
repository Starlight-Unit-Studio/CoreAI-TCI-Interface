#!/usr/bin/env python3
"""Offline guard: keep both shipping Preflights wired to actual regression tests.

This check can run in CI without Docker, Ollama, MariaDB or production data.
Passing it is NOT a substitute for running the real preflight on each host.
The default checks installed runtime files. --ci additionally requires the
repository workflows that setup.sh intentionally excludes from installations.
"""
from __future__ import annotations

import argparse
import ast
from contextlib import nullcontext
from pathlib import Path
import re
from unittest.mock import Mock

PREFLIGHTS = ("scripts/preflight.sh", "scripts/preflight-native.sh")
# Safety-critical cross-mode contracts. The two plan tests caught the 0.7.94
# release regression: obsolete 12k rejection assertions after lifting that cap.
CONTEXT_CONSUMER_TESTS = (
    "scripts/voice-input-selftest.php",
    "scripts/reread-after-compaction-selftest.php",
    "scripts/feedback-core-selftest.php",
    "scripts/stabilize-backend-selftest.php",
    "scripts/stabilize-loop-selftest.php",

)
REQUIRED_TESTS = CONTEXT_CONSUMER_TESTS + (
    "scripts/ollama-errors-selftest.php",
    "scripts/huggingface-library-selftest.php",
    "scripts/image-gen-selftest.php",
    "scripts/pgen-selftest.py",
    "scripts/reasoning-effort-ui-selftest.cjs",
    "scripts/reasoning-slider-browser-selftest.cjs",
    "scripts/content-origin-selftest.py",
    "scripts/content-origin-runtime-check.php",
    "scripts/content-origin-images-selftest.php",
    "scripts/content-origin-text-selftest.php",
    "scripts/composer-intent-selftest.php",
    "scripts/mail-settings-selftest.php",
    "scripts/task-jobs-selftest.php",
    "scripts/task-jobs-worker-selftest.py",
    "scripts/task-jobs-mariadb-selftest.py",
    "scripts/task-goals-selftest.php",
    "scripts/context-capabilities-selftest.php",
    "scripts/core-context-memory-selftest.php",
    "scripts/appearance-selftest.php",
    "scripts/owner-appearance-ui-selftest.cjs",
    "scripts/operations-selftest.php",
    "scripts/privacy-notice-selftest.php",
    "scripts/release-verification-selftest.py",
    "scripts/legal-notice-selftest.php",
    "scripts/legal-notice-http-selftest.py",
    "scripts/document-tools-selftest.php",
    "scripts/document-protocol-selftest.php",
    "scripts/document-followup-selftest.php",
    "scripts/project-document-tools-selftest.php",
    "scripts/operations-ui-selftest.cjs",
    "scripts/model-project-intent-selftest.php",
    "scripts/contextual-project-selftest.php",
    "scripts/native-tools-selftest.php",
    "scripts/plan-autocontinue-selftest.php",
    "scripts/agent-loop-selftest.php",
    "scripts/task-journal-selftest.php",
    "scripts/project-files-selftest.php",
    "scripts/chat-workspace-selftest.php",
    "scripts/project-env-selftest.php",
    "scripts/worker-provider-selftest.py",
    "scripts/web-search-providers-selftest.php",
    "scripts/web-search-providers-selftest.py",
    "scripts/admin-websearch-ui-selftest.cjs",
    "scripts/failed-turn-history-ui-selftest.cjs",
    "scripts/ui-language-en-ui-selftest.cjs",
    "scripts/ui-language-work-selftest.cjs",
    "scripts/ui-language-work-ui-selftest.cjs",
    "scripts/ui-language-core-selftest.cjs",
    "scripts/ui-language-core-ui-selftest.cjs",
    "scripts/ui-language-chat-selftest.cjs",
    "scripts/ui-language-chat-ui-selftest.cjs",
    "scripts/ui-language-settings-selftest.cjs",
    "scripts/ui-language-settings-ui-selftest.cjs",
    "scripts/ui-language-settings2-selftest.cjs",
    "scripts/ui-language-settings2-ui-selftest.cjs",
    "scripts/ui-language-admin-selftest.cjs",
    "scripts/ui-language-admin-ui-selftest.cjs",
    "scripts/ui-language-login-selftest.cjs",
    "scripts/ui-language-login-ui-selftest.cjs",
    "scripts/browse-write-selftest.php",
    "scripts/browse-write-selftest.py",
    "scripts/browse-write-ui-selftest.cjs",
    "scripts/browse-task-selftest.py",
    "scripts/browse-acceptance-selftest.py",
    # 0.8.99 (#25): uploads of the files the person attached to a browser task.
    "scripts/browse-upload-selftest.py",
    # 0.8.98 (#457): erasure of a deleted workspace's environment (PHP handoff and worker).
    "scripts/env-erasure-selftest.php",
    "scripts/env-erasure-worker-selftest.py",
    # 0.9.0 (#453): the data map, the complete copy and the complete deletion of an account.
    "scripts/account-data-map-selftest.php",
    # 0.9.8 (#453): leftovers of deleted accounts, report and owner-confirmed clean-up.
    "scripts/account-orphans-selftest.php",
    # 0.9.9 (#453): the restore ledger outside the database and the repeated deletion of returned accounts.
    "scripts/account-erasure-ledger-selftest.php",
    # 0.9.52: the team bridge's message service (rights, idempotent sending, receipts, limits, kill switch, isolation).
    "scripts/team-bridge-selftest.php",
    # 0.9.53: the team bridge's REST access and the keys of its TCIs.
    "scripts/team-bridge-api-selftest.php",
    # 0.9.55: the bridge's acceptance list with two synthetic participants, over real HTTP in a test database.
    "scripts/team-bridge-acceptance-selftest.php",
    # 0.9.56: the access from outside after the security check, and the external test client.
    "scripts/team-bridge-external-selftest.php",
    "scripts/team-bridge-test-client-selftest.py",
    # 0.9.57: the OAuth 2.1 sign-in of an MCP client, and the vendored libraries it uses.
    "scripts/team-bridge-oauth-selftest.php",
    "scripts/third-party-selftest.py",
    # 0.9.58: the MCP access with its five tools and the optional client certificate, and the MCP test client.
    "scripts/team-bridge-mcp-selftest.php",
    "scripts/team-bridge-mcp-test-client-selftest.py",
    # 0.9.10 (#452): cookies and browser storage against docs/DEVICE_STORAGE.md.
    "scripts/device-storage-selftest.cjs",
    # 0.9.10 (#452): website icons fetched by the server, never by the visitor's browser.
    "scripts/site-icon-selftest.php",
    "scripts/account-lifecycle-selftest.php",
    "scripts/account-file-erasure-selftest.php",
    "scripts/audit-retention-selftest.php",
    "scripts/account-file-erasure-worker-selftest.py",
    "scripts/voice-read-selftest.php",
    "scripts/preflight-summary-selftest.py",
    # 0.9.13: both workers read every setting their modules use (config.local.php).
    "scripts/worker-config-selftest.py",
    # 0.9.15: the Deep Research settings in Admin Core (server rules and the owner card).
    "scripts/deep-research-settings-selftest.php",
    "scripts/admin-deep-research-ui-selftest.cjs",
    # 0.9.17: the browser task settings in Admin Core (server rules and the owner card).
    "scripts/browser-task-settings-selftest.php",
    "scripts/admin-browser-task-ui-selftest.cjs",
    # 0.9.54: the team bridge page and its Admin Core card in a browser.
    "scripts/team-bridge-ui-selftest.cjs",
    # 0.9.60: one layout for the chat and the team bridge in a browser.
    "scripts/coreui-frame-ui-selftest.cjs",
    # 0.9.63: the input box on the phone (one box, thinking bar, Core list from the bottom edge) in a browser.
    "scripts/composer-phone-ui-selftest.cjs",
    # 0.9.64: the personal TCI (store, endpoint, its own chat and memories, deletion) and its page in a browser.
    "scripts/personal-tci-selftest.php",
    "scripts/personal-tci-ui-selftest.cjs",
    # 0.9.69: the personal TCI follows a request until every part has a verified result (fake tools, no Core).
    "scripts/tci-orchestration-selftest.php",
    # 0.9.21: the update guard (a running update stops a preflight, changes during a run are named).
    "scripts/preflight-update-guard-selftest.py",
    # 0.9.25 (#374): the classes of a Core call without answer text, local and external.
    "scripts/provider-transport-selftest.php",
    # 0.9.26 (#374): how a question's latest run ended, after a reload, and one waiting window.
    "scripts/run-state-history-selftest.php",
    # 0.9.27 (#374): an image step that says what it left behind, its receipt and the reuse after a resume.
    "scripts/image-step-artifacts-selftest.php",
    # 0.9.28 (#374): the plan and build steps in the task journal, their receipts, the reuse and the restore.
    "scripts/plan-step-journal-selftest.php",
    # 0.9.29 (#374): a run continues after the verified report of its own browser task, server and chat page.
    "scripts/async-continuation-selftest.php",
    "scripts/async-continuation-ui-selftest.cjs",
    # 0.9.46 (#374): the end of a lost run while the chat waits, and the three-dot menu of a project.
    "scripts/lost-run-wait-selftest.cjs",
    "scripts/project-menu-ui-selftest.cjs",
)
# Run by the offline CI job as well (no database, no Docker image there).
CI_ERASURE_TESTS = ("php scripts/env-erasure-selftest.php", "python3 scripts/env-erasure-worker-selftest.py")
# 0.9.0 (#453): the offline part of the account data map (every table mapped, copy without secrets).
CI_PRIVACY_TESTS = ("php scripts/legal-notice-selftest.php", "python3 scripts/legal-notice-http-selftest.py",
    "COREUI_SELFTEST_DB=0 php scripts/audit-retention-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/account-data-map-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/account-orphans-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/account-erasure-ledger-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-api-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-acceptance-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-external-selftest.php",
    "python3 scripts/team-bridge-test-client-selftest.py",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-oauth-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/personal-tci-selftest.php",
    "php scripts/tci-orchestration-selftest.php",
    "python3 scripts/third-party-selftest.py",
    "COREUI_SELFTEST_DB=0 php scripts/team-bridge-mcp-selftest.php",
    "python3 scripts/team-bridge-mcp-test-client-selftest.py",
    "node scripts/device-storage-selftest.cjs",
    "php scripts/site-icon-selftest.php",
    "COREUI_SELFTEST_DB=0 php scripts/account-file-erasure-selftest.php",
    "python3 scripts/account-file-erasure-worker-selftest.py")
CI_RELEASE_TESTS = ("python3 scripts/release-verification-selftest.py",)
# 0.9.15: the Deep Research settings in Admin Core, offline and in a browser; 0.9.17: the browser task settings;
# 0.9.54: the team bridge page and its Admin Core card; 0.9.60: one layout for the chat and the team bridge.
CI_SETTINGS_TESTS = ("php scripts/deep-research-settings-selftest.php", "node scripts/admin-deep-research-ui-selftest.cjs",
                     "php scripts/browser-task-settings-selftest.php", "node scripts/admin-browser-task-ui-selftest.cjs",
                     "node scripts/team-bridge-ui-selftest.cjs", "node scripts/coreui-frame-ui-selftest.cjs")
RULE_FILES = ("AGENTS.md", "CLAUDE.md", "docs/VERSIONING_POLICY.md")
# 0.9.20: native installs use the distribution's MariaDB: 10.11 on Debian 12 and Ubuntu 24.04, 11.8 on Debian 13.
NATIVE_MARIADB = ("10.11", "11.8")
# compose.yaml flags that only place the container on the host network; the CI job maps its own port.
COMPOSE_NETWORK_FLAGS = ("--port=", "--bind-address=")


def verify_ci_mariadb(root: Path, job: str) -> list[str]:
    """The database job must run on native installs' MariaDB and on the image compose.yaml ships."""
    try:
        compose = (root / "compose.yaml").read_text(encoding="utf-8")
        native = (root / "scripts/install-native.sh").read_text(encoding="utf-8")
    except (OSError, UnicodeError):
        return ["compose.yaml or scripts/install-native.sh unreadable: the shipped MariaDB cannot be compared with CI"]
    created = re.search(r"CREATE DATABASE IF NOT EXISTS \S+ CHARACTER SET (\w+) COLLATE (\w+);", native)
    if not created:
        return ["scripts/install-native.sh: the character set and collation of the CoreAI database are not readable"]
    service = re.search(r"(?ms)^  database:\n(.*?)(?=^  [A-Za-z0-9_-]+:\n|\Z)", compose)
    image = re.search(r"(?m)^    image: mariadb:(\S+)\s*$", service.group(1)) if service else None
    command = re.search(r"(?ms)^    command:\n((?:      - \S+\n)+)", service.group(1)) if service else None
    if not image or not command:
        return ["compose.yaml: database service has no readable MariaDB image and server options"]
    shipped = image.group(1)
    options = sorted(flag for flag in re.findall(r"(?m)^      - (\S+)$", command.group(1))
                     if not flag.startswith(COMPOSE_NETWORK_FLAGS))
    # A list, not a dict: one version can run twice, natively and with the Compose options.
    entries = [(version, sorted(value.strip("'").split())) for version, value in
               re.findall(r"(?m)^          - mariadb: '([^']+)'\n            server_options: (.*?)\s*$", job)]
    failures = []
    if not re.search(r"(?m)^      fail-fast: false\s*$", job):
        failures.append("CI: one MariaDB version failing must not cancel the other database runs (fail-fast: false)")
    if '"mariadb:${{ matrix.mariadb }}" ${{ matrix.server_options }}' not in job:
        failures.append("CI: the database job does not start the MariaDB version and server options of its matrix entry")
    # The images' server defaults match the distribution packages, so a native run passes no options.
    for version in NATIVE_MARIADB:
        if (version, []) not in entries:
            failures.append(f"CI: the database job does not run on MariaDB {version} of native installs (image defaults, no server options)")
    alter = (f'-e "ALTER DATABASE $MARIADB_DATABASE CHARACTER SET {created.group(1)} COLLATE {created.group(2)}"')
    if alter not in job:
        failures.append(f"CI: the test database is not set to {created.group(1)} {created.group(2)} as scripts/install-native.sh creates it")
    if (shipped, options) not in entries:
        failures.append(f"CI: the database job does not run on MariaDB {shipped}, the image compose.yaml ships, "
                        f"with its server options: {' '.join(options)}")
    return failures



def verify_browser_job_recovery(root: Path) -> list[str]:
    worker = root / "tools/ember_browse_worker.py"
    source = ast.parse(worker.read_text(encoding="utf-8"))
    # The worker imports Playwright and PyMySQL. The claim path can be run
    # independently against fakes during the dependency-free preflight.
    names = {"claim_available_browser_job", "fail_orphaned_browser_jobs"}
    functions = [node for node in source.body
                 if isinstance(node, ast.FunctionDef) and node.name in names]
    if len(functions) != len(names):
        return ["Browser job recovery functions missing"]
    database = Mock()
    cursor = Mock()
    database.cursor.return_value = nullcontext(cursor)
    cursor.rowcount = 1
    acquire = Mock(return_value=False)
    release = Mock()
    claim = Mock(return_value=None)
    namespace = {"lock_acquire": acquire, "lock_release": release, "claim_next_job": claim}
    exec(compile(ast.Module(body=functions, type_ignores=[]), str(worker), "exec"), namespace)
    next_job = namespace["claim_available_browser_job"]

    next_job(database, {}, Mock())
    if database.cursor.called or claim.called or release.called:
        return ["Browser job recovery touched a job owned by another worker"]
    acquire.return_value = True
    next_job(database, {}, Mock())
    if not cursor.execute.called or "WHERE status='running'" not in cursor.execute.call_args.args[0]:
        return ["Browser job recovery must only close previously running jobs"]
    if claim.call_count != 1 or release.call_count != 1:
        return ["Browser job recovery must release the model lock when the queue is empty"]
    claim.return_value = {"id": 2}
    if next_job(database, {}, Mock()) != {"id": 2} or release.call_count != 1:
        return ["Browser job processing must retain the model lock after its claim"]
    return []


def verify_ci(root: Path) -> list[str]:
    """Repository-only contract. Installations intentionally omit .github."""
    rel = ".github/workflows/preflight-sync-gate.yml"
    path = root / rel
    if not path.is_file():
        return [f"CI workflow missing: {rel}"]
    try:
        ci = path.read_text(encoding="utf-8")
    except (OSError, UnicodeError):
        return [f"CI workflow unreadable: {rel}"]
    failures = []
    for test in CONTEXT_CONSUMER_TESTS:
        if not re.search(r"(?m)^\s+php(?:\s+-d\s+\S+)*\s+" + re.escape(test) + r"\s*$", ci):
            failures.append(f"CI: context consumer regression is not executed: {test}")
    if not re.search(r"apt-get install[^\n]*\bffmpeg\b", ci):
        failures.append("CI: ffmpeg must be installed so voice/audio regression cannot skip")
    # 0.9.41: the sandbox worker self-tests run with a temporary folder that cannot run programs, as on a hardened host.
    noexec_step = ("sudo mount -t tmpfs -o rw,noexec,nosuid,nodev,size=128m tmpfs /mnt/coreai-noexec-tmp",
                   "grep -q ' /mnt/coreai-noexec-tmp tmpfs [^ ]*noexec' /proc/mounts",
                   "for test in project-runs-worker project-procs-worker project-env-worker; do",
                   'TMPDIR=/mnt/coreai-noexec-tmp python3 "scripts/$test-selftest.py"')
    if any(token not in ci for token in noexec_step):
        failures.append("CI: the sandbox worker self-tests must run with a temporary folder mounted noexec")
    if not re.search(r"(?m)^\s+python3 scripts/preflight-sync-selftest\.py --ci\s*$", ci):
        failures.append("CI: repository preflight contract must run with --ci")
    package_test = "scripts/preflight-package-selftest.py"
    if not (root / package_test).is_file() or not re.search(r"(?m)^\s+python3 " + re.escape(package_test) + r"\s*$", ci):
        failures.append("CI: packaged preflight regression is not executed")
    for line in CI_ERASURE_TESTS:
        if not re.search(r"(?m)^\s+" + re.escape(line) + r"\s*$", ci):
            failures.append(f"CI: environment erasure regression is not executed: {line}")
    for line in CI_PRIVACY_TESTS:
        if not re.search(r"(?m)^\s+" + re.escape(line) + r"\s*$", ci):
            failures.append(f"CI: account data map regression is not executed: {line}")
    for line in CI_RELEASE_TESTS:
        if not re.search(r"(?m)^\s+" + re.escape(line) + r"\s*$", ci):
            failures.append(f"CI: offline release verification regression is not executed: {line}")
    deployment_test = "scripts/content-origin-deployment-selftest.py"
    if not (root / deployment_test).is_file() or not re.search(r"(?m)^\s+python3 " + re.escape(deployment_test) + r" coreai-origin-php-test\s*$", ci):
        failures.append("CI: content origin deployment regression is not executed")
    voice_command = 'docker run --rm --user 33:33 --read-only --tmpfs /tmp:rw,noexec,nosuid,size=64m -e COREUI_SELFTEST_DB=0 -v "$GITHUB_WORKSPACE:/var/www/coreui:ro" coreai-origin-php-test php scripts/voice-read-selftest.php'
    if not re.search(r"(?m)^\s+" + re.escape(voice_command) + r"\s*$", ci):
        failures.append("CI: read-aloud regression must run in the actual signing image as the PHP service account")
    if not re.search(r"(?m)^\s+python3 scripts/preflight-summary-selftest\.py\s*$", ci):
        failures.append("CI: final preflight failure-summary regression is not executed")
    if not re.search(r"(?m)^\s+python3 scripts/worker-config-selftest\.py\s*$", ci):
        failures.append("CI: worker configuration regression is not executed")
    if not re.search(r"(?m)^\s+python3 scripts/preflight-update-guard-selftest\.py\s*$", ci):
        failures.append("CI: preflight update guard regression is not executed")
    # 0.9.25 (#374): provider transport failures, offline against the test's own stand-in server.
    if not re.search(r"(?m)^\s+php scripts/provider-transport-selftest\.php\s*$", ci):
        failures.append("CI: provider transport regression is not executed")
    # 0.9.26 (#374): the run state after a reload, offline and on the database job's real MariaDB.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB=0 php scripts/run-state-history-selftest\.php\s*$", ci):
        failures.append("CI: offline run state regression is not executed")
    # 0.9.27 (#374): the image step artifacts, offline and on the database job's real MariaDB.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB=0 php scripts/image-step-artifacts-selftest\.php\s*$", ci):
        failures.append("CI: offline image step artifacts regression is not executed")
    # 0.9.28 (#374): the plan and build steps, offline and on the database job's real MariaDB.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB=0 php scripts/plan-step-journal-selftest\.php\s*$", ci):
        failures.append("CI: offline plan step journal regression is not executed")
    # 0.9.29 (#374): the continuation after a browser report, offline, in the chat page and on the real MariaDB.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB=0 php scripts/async-continuation-selftest\.php\s*$", ci):
        failures.append("CI: offline async continuation regression is not executed")
    if not re.search(r"(?m)^\s+- run: node scripts/async-continuation-ui-selftest\.cjs\s*$", ci):
        failures.append("CI: async continuation chat page regression is not executed")
    # 0.9.46 (#374): the end of a lost run while the chat waits, and the three-dot menu of a project on a phone.
    # 0.9.63: the input box on the phone. 0.9.64: the personal TCI's page.
    for test, what in (("lost-run-wait-selftest.cjs", "lost run wait"), ("project-menu-ui-selftest.cjs", "project menu"),
                       ("composer-phone-ui-selftest.cjs", "phone input box"), ("personal-tci-ui-selftest.cjs", "personal TCI page")):
        if not re.search(r"(?m)^\s+- run: node scripts/" + re.escape(test) + r"\s*$", ci):
            failures.append(f"CI: {what} chat page regression is not executed")
    for line in CI_SETTINGS_TESTS:
        if not re.search(r"(?m)^\s+(?:- run: )?" + re.escape(line) + r"\s*$", ci):
            failures.append(f"CI: Admin Core settings regression is not executed: {line}")
    # 0.9.19: the Python workers' SQL runs against the job's real MariaDB, not only against SQLite stand-ins.
    database_job = re.search(r"(?ms)^  core-context-database:\n(.*?)(?=^  [A-Za-z0-9_-]+:\n|\Z)", ci)
    job = database_job.group(1) if database_job else ""
    if "mariadb:" not in job or not re.search(r"(?m)^\s+python3 scripts/task-jobs-mariadb-selftest\.py\s*$", job):
        failures.append("CI: browser worker SQL regression does not run against the real MariaDB")
    # 0.9.22 (#374): workers killed inside the project file store's write, on every MariaDB of the matrix.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB_NAME=coreai_crash_ci_selftest COREUI_SELFTEST_DB_USER=\S+ "
                     r"COREUI_SELFTEST_DB_PASS=\S+ php scripts/task-journal-crash-selftest\.php \| tee crash\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'isolated database\)' crash\.out\s*$", job):
        failures.append("CI: the task journal crash test does not run against the job's real MariaDB")
    # 0.9.52: the team bridge on the job's real MariaDB, with two real connections at the same moment.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-selftest\.php \| tee team-bridge\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'race: two connections verified\)\$' team-bridge\.out\s*$", job):
        failures.append("CI: the team bridge test does not run against the job's real MariaDB with two connections")
    # 0.9.53: the bridge's REST access on the job's real MariaDB, with real HTTP requests and the throttle.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-api-selftest\.php \| tee team-bridge-api\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'http: real requests verified, throttled after 20 wrong keys\)\$' team-bridge-api\.out\s*$", job):
        failures.append("CI: the team bridge REST test does not run against the job's real MariaDB with real HTTP requests")
    # 0.9.55: the bridge's acceptance flow on the job's real MariaDB (a test database), over real HTTP; 0.9.56: with
    # the external test client against that web server, which the job's runner must really run; 0.9.62: and the MCP
    # test client over HTTPS against the real /mcp, which the runner must really run too.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-acceptance-selftest\.php \| tee team-bridge-acceptance\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'steps verified over HTTP; client: check and PING, PONG and ACK verified; MCP client over HTTPS: probe, "
                             r"check and PING, PONG and ACK verified; pending: ' team-bridge-acceptance\.out\s*$", job):
        failures.append("CI: the team bridge acceptance test does not run against the job's real MariaDB over real HTTP with both test clients")
    # 0.9.56: the release of the access from outside on the job's real MariaDB (rolled back).
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-external-selftest\.php \| tee team-bridge-external\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'OK \(database, rolled back\)\$' team-bridge-external\.out\s*$", job):
        failures.append("CI: the team bridge access from outside test does not run against the job's real MariaDB")
    # 0.9.57: the OAuth sign-in of an MCP client on the job's real MariaDB (rolled back), the whole flow to the refresh.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-oauth-selftest\.php \| tee team-bridge-oauth\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'logs without secrets and the deletion OK \(database\)\$' team-bridge-oauth\.out\s*$", job):
        failures.append("CI: the team bridge OAuth test does not run against the job's real MariaDB")
    # 0.9.58: the MCP access on the job's real MariaDB, the five tools and the same over real HTTP, with the 429.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/team-bridge-mcp-selftest\.php \| tee team-bridge-mcp\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'the 429 after 20 wrong tokens and the forwarded client certificate OK \(\[0-9\]\* checks, database\)\$' "
                             r"team-bridge-mcp\.out\s*$", job):
        failures.append("CI: the team bridge MCP test does not run against the job's real MariaDB over real HTTP")
    # 0.9.64: the personal TCI on the job's real MariaDB (rolled back), the deletion with its conversations in the test database.
    # 0.9.67: and its one chat with the once-only removal of the old conversations, also in the test database.
    if not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/personal-tci-selftest\.php \| tee personal-tci\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q '\(database, rolled back; deletion with conversations: done; the one chat and the once-only "
                             r"removal: done\)\$' personal-tci\.out\s*$", job):
        failures.append("CI: the personal TCI test does not run against the job's real MariaDB with the deletion of its conversations "
                        "and its one chat")
    if not re.search(r"(?m)^\s+php scripts/run-state-history-selftest\.php \| tee run-state\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'OK \(database\)\$' run-state\.out\s*$", job) \
            or not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/run-state-history-selftest\.php", job):
        failures.append("CI: the run state test does not run against the job's real MariaDB")
    if not re.search(r"(?m)^\s+php scripts/image-step-artifacts-selftest\.php \| tee image-step\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'OK \(database\)\$' image-step\.out\s*$", job) \
            or not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/image-step-artifacts-selftest\.php", job):
        failures.append("CI: the image step artifacts test does not run against the job's real MariaDB")
    if not re.search(r"(?m)^\s+php scripts/plan-step-journal-selftest\.php \| tee plan-step\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'OK \(database\)\$' plan-step\.out\s*$", job) \
            or not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/plan-step-journal-selftest\.php", job):
        failures.append("CI: the plan step journal test does not run against the job's real MariaDB")
    if not re.search(r"(?m)^\s+php scripts/async-continuation-selftest\.php \| tee async-continuation\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q 'OK \(database\)\$' async-continuation\.out\s*$", job) \
            or not re.search(r"(?m)^\s+set -euo pipefail\n\s+php scripts/async-continuation-selftest\.php", job):
        failures.append("CI: the async continuation test does not run against the job's real MariaDB")
    # 0.9.30 (#374): the website acceptance, offline and with the sandbox worker on the job's real MariaDB.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB=0 php scripts/website-acceptance-selftest\.php\s*$", ci):
        failures.append("CI: offline website acceptance wiring is not executed")
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB_NAME=coreai_crash_ci_selftest COREUI_SELFTEST_DB_USER=\S+ "
                     r"COREUI_SELFTEST_DB_PASS=\S+ php scripts/website-acceptance-selftest\.php \| tee website\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q '\^CoreAI website acceptance \(lasting work environment\): \.\*lost worker during the "
                             r"sandbox check \(settled from the run record, resumed without running it again\); lost worker during a "
                             r"development server start \(settled from the process record, checked without a second start\); lasting "
                             r"work environment \(a tool one command set up was used by the next and never became a project file; after "
                             r"a reset the next command found only the saved page\); host restart during a long check \(the restarted "
                             r"sandbox worker ended the lost command and the lost servers and left none of their work folders behind, "
                             r"the step of the command was settled from the run record, and the resumed turn ran the check again\); "
                             r"refused plan \(the refusal names the goal and the value to fix, Mara corrects the plan and the task "
                             r"finishes\) OK \(MariaDB \.\*, isolated database\)\$' website\.out\s*$", job) \
            or not re.search(r"(?m)^\s+set -euo pipefail\n\s+COREUI_SELFTEST_DB_NAME=coreai_crash_ci_selftest \S+ \S+ "
                             r"php scripts/website-acceptance-selftest\.php", job):
        failures.append("CI: the website acceptance does not run with the sandbox worker against the job's real MariaDB")
    # 0.9.40: and a second pass with a fresh sandbox per command, which must use the sandbox worker as well.
    if not re.search(r"(?m)^\s+COREUI_SELFTEST_DB_NAME=coreai_crash_ci_selftest COREUI_SELFTEST_DB_USER=\S+ "
                     r"COREUI_SELFTEST_DB_PASS=\S+ php scripts/website-acceptance-selftest\.php --throwaway \| tee "
                     r"website-throwaway\.out\s*$", job) \
            or not re.search(r"(?m)^\s+grep -q '\^CoreAI website acceptance \(throwaway sandboxes\): \.\*lost worker during the "
                             r"sandbox check \(settled from the run record, resumed without running it again\); lost worker during a "
                             r"development server start \(settled from the process record, checked without a second start\); host "
                             r"restart during a long check \(the restarted sandbox worker ended the lost command and the lost servers "
                             r"and left none of their work folders behind, the step of the command was settled from the run record, "
                             r"and the resumed turn ran the check again\); refused plan \(the refusal names the goal and the value to "
                             r"fix, Mara corrects the plan and the task finishes\) OK \(MariaDB \.\*, isolated database\)\$' "
                             r"website-throwaway\.out\s*$", job):
        failures.append("CI: the website acceptance with throwaway sandboxes does not run with the sandbox worker on the job's MariaDB")
    lint = re.search(r"(?ms)^      - name: PHP syntax of plan build and workflow regression contracts\n(.*?)(?=^      - )", ci)
    for file in ("api/console_task_journal.php", "api/project_runs_store.php", "api/project_file_tools.php",
                 "scripts/task-journal-crash-selftest.php", "scripts/website-acceptance-selftest.php",
                 "api/project_procs_store.php"):
        if not lint or not re.search(r"(?<![\w/.-])" + re.escape(file) + r"(?![\w/.-])", lint.group(1)):
            failures.append(f"CI: PHP syntax step does not check {file}")
    failures.extend(verify_ci_mariadb(root, job))
    return failures


def verify(root: Path, *, check_ci: bool = False) -> list[str]:
    failures = verify_browser_job_recovery(root)
    for rel in RULE_FILES:
        path = root / rel
        if not path.is_file() or "PREFLIGHT_SYNC_GATE" not in path.read_text(encoding="utf-8"):
            failures.append(f"{rel}: mandatory preflight rule missing")
    for rel in PREFLIGHTS:
        path = root / rel
        if not path.is_file():
            failures.append(f"{rel}: missing")
            continue
        body = path.read_text(encoding="utf-8")
        if "PREFLIGHT_SYNC_GATE" not in body:
            failures.append(f"{rel}: release preflight sync invocation missing")
        if 'scripts/preflight-sync-selftest.py' not in body:
            failures.append(f"{rel}: preflight contract runner not called")
        if re.search(r"(?m)^[^#\n]*python3[^\n]*preflight-sync-selftest\.py[^\n]*--ci\b", body):
            failures.append(f"{rel}: installed preflight must not require CI workflow metadata")
        if 'scripts/terminal-language-selftest.py' not in body or 'terminal_language_report=' not in body:
            failures.append(f"{rel}: English-language terminal diagnostic guard not called")
        if not re.search(r"ember_browse_worker\.py[^\n]*--check-search", body):
            failures.append(f"{rel}: configured browser search probe is not executed")
        # 0.9.14: the Deep Research role Cores are checked by the worker's own rules.
        if not re.search(r"ember_browse_worker\.py[^\n]*--check-research-cores\b", body):
            failures.append(f"{rel}: Deep Research role Core probe is not executed")
        # 0.9.21: the update guard runs first and stops a run while an update runs; it is asked again at the end.
        for needle, what in (
            ('python3 "$PROJECT_ROOT/scripts/preflight-update-guard.py" start "$PROJECT_ROOT" --self "$$"', "start check"),
            ('python3 "$PROJECT_ROOT/scripts/preflight-update-guard.py" changes "$PROJECT_ROOT" "$update_guard_snapshot" --self "$$"', "end check"),
        ):
            if needle not in body:
                failures.append(f"{rel}: update guard {what} is not called")
        if not (root / "scripts/preflight-update-guard.py").is_file():
            failures.append("scripts/preflight-update-guard.py: missing")
        for test in REQUIRED_TESTS:
            if not (root / test).is_file():
                failures.append(f"{test}: missing")
            # One reference in the UI manifest and one real execution site.
            if body.count(test) < 2:
                failures.append(f"{rel}: {test} not registered AND executed")
    if check_ci:
        failures.extend(verify_ci(root))
    # A selected local Ollama Core must not be silently unloaded after 15m.
    # The common sync, SSE, and preload paths must share the numeric -1 policy.
    cfg = (root / "api/config.php").read_text(encoding="utf-8")
    chat = (root / "api/chat.php").read_text(encoding="utf-8")
    stream = (root / "api/console_stream.php").read_text(encoding="utf-8")
    preload = (root / "api/core_preload.php").read_text(encoding="utf-8")
    if "coreui_env('COREUI_EMBER_KEEP_ALIVE', '-1')" not in cfg:
        failures.append("api/config.php: active Core keep_alive default must be -1")
    if "function ember_keep_alive_value(" not in chat or (
        "return ember_keep_alive_value(ember_cfg('STU_EMBER_KEEP_ALIVE', -1));" not in chat
    ):
        failures.append("api/chat.php: keep_alive must preserve numeric Ollama -1")
    if "'keep_alive' => $keepAlive" not in chat:
        failures.append("api/chat.php: sync chat does not send keep_alive")
    if "$payload['keep_alive'] = $keepAlive" not in stream:
        failures.append("api/console_stream.php: SSE does not send keep_alive")
    if "$body['keep_alive'] = $keepAlive" not in preload:
        failures.append("api/core_preload.php: model preload does not send keep_alive")
    if "'keep_alive'=>0" not in preload:
        failures.append("api/core_preload.php: explicit old-Core unload must remain")

    # An already populated project must never be regenerated from a stale
    # earlier plan when the operator asks for a new page or modification.
    build_intent = (root / "api/console_build_intent.php").read_text(encoding="utf-8")
    file_tools = (root / "api/project_file_tools.php").read_text(encoding="utf-8")
    if "return ['status'=>'incremental_project','tool'=>null];" not in build_intent:
        failures.append("api/console_build_intent.php: old plan rebuild still captures existing projects")
    if "Der alte, abgeschlossene Projektplan ist nur historischer Kontext" not in file_tools:
        failures.append("api/project_file_tools.php: existing project changes must honor current user request")

    # A failed exact-match edit is never an endless autonomous retry.
    # Protect the existing unrestricted successful project workflow, while
    # requiring a verified reread and a same-file failure circuit breaker.
    loop_code = (root / "api/console_agent_loop.php").read_text(encoding="utf-8")
    loop_selftest = (root / "scripts/agent-loop-selftest.php").read_text(encoding="utf-8")
    for token in ("function coreui_agent_edit_failure_reason(",
                  "same_file_edit_rejected_twice",
                  "'recovery_read'=>true",
                  "file_edit_not_applicable",
                  "file_reread_failed"):
        if token not in loop_code:
            failures.append("api/console_agent_loop.php: failed-edit recovery contract missing: " + token)
    if "COREUI_AGENT_MAX_STEPS" not in loop_code or "$maxSteps = $projectWorkflow ? 0" not in loop_code:
        failures.append("api/console_agent_loop.php: confirmed project work must remain unbounded")
    for token in ("changed patch body cannot bypass no-progress guard",
                  "a valid second patch completes normally",
                  "a storage failure stops immediately"):
        if token not in loop_selftest:
            failures.append("scripts/agent-loop-selftest.php: missing repeated-edit regression: " + token)

    # The pinned section must remain a visible, independently foldable
    # navigation destination immediately beneath the single Projects link.
    # This contract is checked on CPU-only installations without Node.js.
    page = (root / "app.html").read_text(encoding="utf-8")
    projects_index = page.find('id="projectsNav"')
    pinned_index = page.find('id="pinnedZone"')
    recent_index = page.find('id="sessionZoneTitle"')
    if min(projects_index, pinned_index, recent_index) < 0 or not (
        projects_index < pinned_index < recent_index
    ):
        failures.append("app.html: required Projekte / Angeheftet / Letzte sidebar order missing")
    if re.search(r'<section class="pinned-zone"[^>]*\bhidden\b', page):
        failures.append("app.html: Angeheftet section must not be permanently hidden")
    for item in ('id="sidebarPinnedProjects"', 'id="pinnedSessionList"',
                 'id="sidebarPinnedEmpty"', 'id="sidebarPinnedToggle"'):
        if page.count(item) != 1:
            failures.append(f"app.html: missing or duplicated pinned sidebar element {item}")
    chat_js = (root / "js/console-app.js").read_text(encoding="utf-8")
    project_js = (root / "js/coreui-projects.js").read_text(encoding="utf-8")
    nav_css = (root / "css/coreui-sidebar-refresh.css").read_text(encoding="utf-8")
    if "function syncPinnedSection()" not in chat_js or (
        "var pinnedChats = state.sessions.filter(" not in chat_js
    ):
        failures.append("js/console-app.js: all pinned chats and shared count must be rendered")
    if "function renderPinnedProjects()" not in project_js or (
        "renderPinnedProjects();" not in project_js
    ):
        failures.append("js/coreui-projects.js: pinned projects must appear below Projekte")
    if ".sidebar-section-folded > .sidebar-pinned-project-list" not in nav_css:
        failures.append("css/coreui-sidebar-refresh.css: pinned projects must fold with pinned chats")
    # Every normal chat may open the real development environment without
    # becoming a visible Project. This guard runs even without Node.js.
    app_html = (root / "app.html").read_text(encoding="utf-8")
    modal_js = (root / "js/coreui-chat-dev.js").read_text(encoding="utf-8")
    insights_js = (root / "js/coreui-insights.js").read_text(encoding="utf-8")
    store_js = (root / "api/console_project_store.php").read_text(encoding="utf-8")
    tool_js = (root / "api/project_file_tools.php").read_text(encoding="utf-8")
    endpoint = (root / "api/console_sessions.php").read_text(encoding="utf-8")
    migration = (root / "database/migrations/056_chat_workspaces.sql").read_text(encoding="utf-8")
    for item in ('id="chatDevModal"', 'id="chatDevHost"', 'id="projectFilesPanel"'):
        if app_html.count(item) != 1:
            failures.append(f"app.html: missing or duplicated shared dev modal element {item}")
    if ("host.appendChild(panel)" not in modal_js
        or "marker.parentNode.insertBefore(panel,marker.nextSibling)" not in modal_js
        or "app.ensureDevWorkspace()" not in modal_js):
        failures.append("js/coreui-chat-dev.js: real editor/preview not reused for chat modal")
    if "root.CoreAIChatDev.open(dev)" not in insights_js:
        failures.append("js/coreui-insights.js: Entwicklung chat tab not connected")
    if ("workspace_session_id IS NULL" not in store_js
        or "coreui_chat_workspace_ensure(" not in store_js
        or "ON DELETE CASCADE" not in migration):
        failures.append("chat workspace: private backing store or deletion lifecycle missing")
    if ("coreui_chat_workspace_id(" not in tool_js
        or "In diesem Chat gibt es sie nicht" in tool_js):
        failures.append("api/project_file_tools.php: ordinary chat remains blocked from developer tools")
    if ("'workspace_ensure'" not in endpoint or "stu_require_csrf()" not in endpoint):
        failures.append("api/console_sessions.php: workspace creation lacks authenticated CSRF endpoint")
    if "workspace_ensure" not in (root / "js/console-app.js").read_text(encoding="utf-8"):
        failures.append("js/console-app.js: authenticated workspace request missing")
    # A project schema change must also reach the SQLite fixtures run by both
    # host preflights. The missing description column in 0.8.1 made eight
    # independent checks fail before they could exercise their target.
    project_store = (root / "api/console_project_store.php").read_text(encoding="utf-8")
    declared = re.search(
        r"SELECT\s+([a-z_,\s]+)\s+FROM stu_console_projects LIMIT 0",
        project_store, re.IGNORECASE,
    )
    if declared is None:
        failures.append("api/console_project_store.php: project readiness query missing")
    else:
        project_columns = set(re.findall(r"[a-z_]+", declared.group(1)))
        fixture_names = (
            "project-file-tools", "chat-branch", "project-runs", "project-procs",
            "project-merge", "project-vcs", "skill-packages", "skill-sharing", "skill-revisions",
        )
        for name in fixture_names:
            rel = f"scripts/{name}-selftest.php"
            body = (root / rel).read_text(encoding="utf-8")
            definitions = re.findall(
                r"CREATE TABLE stu_console_projects\s*\((.*?)\)",
                body, re.IGNORECASE | re.DOTALL,
            )
            if not definitions:
                failures.append(f"{rel}: project fixture not found")
                continue
            for index, definition in enumerate(definitions, 1):
                fixture_columns = set(re.findall(
                    r"(?:^|,)\s*([a-z_]+)\s+[a-z_]+", definition, re.IGNORECASE,
                ))
                missing = sorted(project_columns - fixture_columns)
                if missing:
                    failures.append(f"{rel}: SQLite project fixture {index} missing {', '.join(missing)}")

    # A recoverable malformed PROJECT_BUILD/PLAN_APPEND reply must retain its
    # intended tool during ONE corrective model call, not restart at PLAN_SAVE.
    # Tool execution/permissions remain guarded by the native parser.
    native_tools = (root / "api/console_native_tools.php").read_text(encoding="utf-8")
    stream_code = (root / "api/console_stream.php").read_text(encoding="utf-8")
    chat_code = (root / "api/chat.php").read_text(encoding="utf-8")
    if "function coreui_native_tool_repair_example(" not in native_tools:
        failures.append("api/console_native_tools.php: targeted same-tool repair missing")
    if "'PROJECT_BUILD' =>" not in native_tools or (
        "'PLAN_APPEND' =>" not in native_tools
    ):
        failures.append("api/console_native_tools.php: project build/append repair contracts missing")
    if "false,180);" in stream_code:
        failures.append("api/console_stream.php: tool correction still uses fixed 180-second CPU timeout")
    if "false,null,false,false);" not in stream_code:
        failures.append("api/console_stream.php: lean configured-timeout correction missing")
    if "['__skills'=>'none'],null,false,false);" not in chat_code:
        failures.append("api/chat.php: lean synchronous correction missing")
    # Autonomous projects must not finish at Markdown just because a later
    # turn contains only "Continue". Validate BOTH dispatch routes and the
    # account-owned original request lookup on every source change.
    native = (root / "api/console_native_tools.php").read_text(encoding="utf-8")
    origin = (root / "api/console_plan_store.php").read_text(encoding="utf-8")
    intent = (root / "api/console_build_intent.php").read_text(encoding="utf-8")
    if "coreui_build_intent_select_for_plan(" not in native:
        failures.append("api/console_native_tools.php: plan-to-build handoff missing")
    if "in_array($kind,['PLAN_SAVE','PLAN_APPEND'],true)\n          && $planGenerate" in native:
        failures.append("api/console_native_tools.php: PLAN_CONTINUE is excluded from approved build")
    if "function coreui_plan_origin_request(" not in origin:
        failures.append("api/console_plan_store.php: saved original intent recovery missing")
    if "function coreui_build_intent_select_for_plan(" not in intent:
        failures.append("api/console_build_intent.php: owner-bound plan intent routing missing")
    for path in ("api/chat.php", "api/console_stream.php"):
        body = (root / path).read_text(encoding="utf-8")
        if "coreui_build_intent_select_for_plan(" not in body:
            failures.append(f"{path}: returning completed plan must retain original authorization")

    # 0.8.34/0.8.35: the image folder stays PHP's. The Compose preflight runs the image and storage
    # self-tests as www-data (as root they created var/console_media/images for root, and every image
    # failed with storage_failed), and both preflights check that PHP may write the folder. These checks
    # live here because the preflights are readable for root only (chmod 0750), not for www-data,
    # which runs scripts/image-store-diagnostic-selftest.php.
    compose = (root / "scripts/preflight.sh").read_text(encoding="utf-8")
    for test in ("image-gen-selftest.php", "storage-selftest.php"):
        if f"compose exec -T -u 33:33 php php scripts/{test}" not in compose:
            failures.append(f"scripts/preflight.sh: {test} must run as www-data (33:33)")
        if f"compose exec -T php php scripts/{test}" in compose:
            failures.append(f"scripts/preflight.sh: {test} still runs as root")
    # 0.8.35: every install and update gives the image folder back to PHP-FPM (the native installer already
    # hands var/console_media to www-data recursively).
    installer = (root / "scripts/install.sh").read_text(encoding="utf-8")
    permissions = installer[installer.find("prepare_permissions() {"):]
    permissions = permissions[:permissions.find("\n}\n")]
    if ('"$PROJECT_ROOT/var/console_media/images" \\' not in permissions
            or 'chown -R 33:33 "$PROJECT_ROOT/var/console_media/images"' not in permissions):
        failures.append("scripts/install.sh: prepare_permissions must give var/console_media/images to PHP (33:33)")
    native = (root / "scripts/install-native.sh").read_text(encoding="utf-8")
    if not re.search(r'chown -R www-data:www-data \\\n(?:\s+"[^"\n]+" \\\n)*\s+"\$PROJECT_ROOT/var/console_media"', native):
        failures.append("scripts/install-native.sh: var/console_media must stay www-data's recursively")
    for rel in PREFLIGHTS:
        body = (root / rel).read_text(encoding="utf-8")
        if ("Image folder is writable for PHP: var/console_media/images" not in body
                or "Image folder var/console_media/images is not writable for PHP" not in body):
            failures.append(f"{rel}: image folder write check for PHP missing")

    # 0.8.37: self-tests that run stand-in programs take a temporary folder that allows running them
    # (a hardened host mounts /tmp noexec; five tests failed there with "Permission denied").
    for rel in ("tests/update-runner-selftest.sh", "tests/uninstall-runner-selftest.sh"):
        text = (root / rel).read_text(encoding="utf-8")
        if "mktemp -d /tmp/" in text or 'source "$' not in text or "coreai_exec_mktemp " not in text:
            failures.append(f"{rel}: stand-in programs must run from coreai_exec_mktemp, not a fixed /tmp folder")
    for rel in ("scripts/image-spike-selftest.py", "scripts/image-service-selftest.py", "scripts/sandbox-image-selftest.py"):
        text = (root / rel).read_text(encoding="utf-8")
        if "EXEC_TMP = exec_tmp_base(ROOT)" not in text or re.search(r"tempfile\.(?:TemporaryDirectory|mkdtemp)\((?![^)]*dir=EXEC_TMP)", text):
            failures.append(f"{rel}: temporary folders for stand-in programs must use exec_tmp_base")
    # 0.9.41: the 0.9.40 runs worker test put a stand-in docker from /tmp on PATH and failed on such a host; the
    # sandbox worker self-tests run in CI with a temporary folder that cannot run programs, and stand in for docker
    # inside the test process.
    # (The workflow step is checked in verify_ci: an installed release has no .github.)
    for rel in ("scripts/project-runs-worker-selftest.py", "scripts/project-procs-worker-selftest.py",
                "scripts/project-env-worker-selftest.py"):
        if re.search(r'os\.environ\["PATH"\]\s*=', (root / rel).read_text(encoding="utf-8")):
            failures.append(f"{rel}: stand-in programs on PATH must not come from a temporary folder")

    # 0.8.50 (#374): both preflights kill real workers in the middle of a task against the host's own
    # MariaDB, always in a throwaway *_selftest database that is dropped again, never the CoreAI database.
    crash_helper = "scripts/task-journal-crash-preflight.sh"
    crash_test = "scripts/task-journal-crash-selftest.php"
    for rel, mode in (("scripts/preflight.sh", "compose"), ("scripts/preflight-native.sh", "native")):
        body = (root / rel).read_text(encoding="utf-8")
        if crash_test not in body or body.count(crash_helper) < 2 or (
                f'scripts/task-journal-crash-preflight.sh" {mode} ${{task_journal_worker:+"$task_journal_worker"}} 2>&1)"; then'
                not in body):
            failures.append(f"{rel}: task journal crash test not registered AND executed in {mode} mode")
        # 0.9.19: with the browser worker installed, its own Python SQL runs in the same throwaway database.
        if "task_journal_worker='worker'" not in body or "*'Browser worker SQL verified in the throwaway database.'*" not in body:
            failures.append(f"{rel}: browser worker SQL test not requested from the crash helper in {mode} mode")
        # 0.9.30: the website acceptance runs in the same throwaway database; natively with the browser worker it
        # must have used the sandbox worker.
        website = "scripts/website-acceptance-selftest.php"
        if website not in body or ("*'Website acceptance verified in the throwaway database with the sandbox worker, in the lasting "
                                   "work environment and in throwaway sandboxes.'*") not in body \
                or "*'Website acceptance verified in the throwaway database without the sandbox worker.'*" not in body:
            failures.append(f"{rel}: website acceptance result not read from the crash helper in {mode} mode")
        if mode == "native" and ('elif [[ -z "$task_journal_worker" && "$task_journal_crash" == '
                                 "*'Website acceptance verified in the throwaway database without the sandbox worker.'* ]]; then") not in body:
            failures.append(f"{rel}: with the browser worker the website acceptance must use the sandbox worker")
        missing = ("fail 'Website acceptance test did not report a result.'" if mode == "compose" else
                   "fail 'Website acceptance test did not report a result (with the browser worker it must use the sandbox worker).'")
        if missing not in body:
            failures.append(f"{rel}: a missing website acceptance result must fail in {mode} mode")
        files = re.search(r"(?ms)^UI_FILES=\(\n(.*?)^\)", body)
        if not files or not re.search(r"(?m)^  " + re.escape(website) + r"$", files.group(1)):
            failures.append(f"{rel}: {website} is not in the required file list")
    helper = (root / crash_helper).read_text(encoding="utf-8") if (root / crash_helper).is_file() else ""
    for token in ('DB_NAME="coreai_crash_${SUFFIX}_selftest"', "trap cleanup EXIT", "DROP DATABASE IF EXISTS",
                  "DROP USER IF EXISTS", "COREUI_SELFTEST_DB_PASS_STDIN=1", "database/migrations/*.sql",
                  "*'isolated database)'*", "coreai_crash_[0-9a-f]{12}_selftest$",
                  "WORKER_TEST='scripts/task-jobs-mariadb-selftest.py'", "compose exec -T browse env COREUI_SELFTEST_DB=1",
                  '"$PROJECT_ROOT/var/venv/bin/python" "$PROJECT_ROOT/$WORKER_TEST"',
                  "printf '%s\\n' \"$DB_PASS\" | run_worker_test", "*'CoreAI worker SQL: '*'(isolated database)'*",
                  "printf 'Browser worker SQL verified in the throwaway database.\\n'",
                  # 0.9.30: the website acceptance in the same throwaway database.
                  "WEBSITE_TEST='scripts/website-acceptance-selftest.php'", "printf '%s\\n' \"$DB_PASS\" | run_website_test",
                  'COREUI_SELFTEST_WORKER_PYTHON="$python"', '[[ "$WORKER" == \'worker\' ]] && python="$PROJECT_ROOT/var/venv/bin/python"',
                  # 0.9.40: two passes, the lasting work environment and throwaway sandboxes, both with the sandbox worker.
                  "*'CoreAI website acceptance (lasting work environment): '*' OK (MariaDB '*', isolated database'*",
                  "printf '%s\\n' \"$DB_PASS\" | run_website_test --throwaway 2>&1",
                  "*'CoreAI website acceptance (throwaway sandboxes): '*' OK (MariaDB '*', isolated database'*",
                  'php -d display_errors=stderr "$WEBSITE_TEST" "$@"', 'php -d display_errors=stderr "$PROJECT_ROOT/$WEBSITE_TEST" "$@"',
                  "if [[ \"$website_output\" == *'lost worker during the sandbox check'*'; lasting work environment (a tool one command "
                  "set up'*'; host restart during a long check'*', isolated database)'* \\",
                  "&& \"$website_throwaway_output\" == *'lost worker during the sandbox check'*'; host restart during a long check'*', "
                  "isolated database)'* ]]; then",
                  "if (( website_sandbox == 1 )); then",
                  "printf 'Website acceptance verified in the throwaway database with the sandbox worker, in the lasting work environment "
                  "and in throwaway sandboxes.\\n'",
                  "printf 'Website acceptance verified in the throwaway database without the sandbox worker.\\n'"):
        if token not in helper:
            failures.append(f"{crash_helper}: throwaway database contract missing: {token}")
    worker_sql = "scripts/task-jobs-mariadb-selftest.py"
    sql_test = (root / worker_sql).read_text(encoding="utf-8") if (root / worker_sql).is_file() else ""
    for token in ('name.lower() != str(cfg.get("STU_DB_NAME", "")).lower()', r'[a-zA-Z0-9_]{1,55}_selftest',
                  'os.environ.get("COREUI_DB_NAME") == "coreai_context_test"', "conn.rollback()", "worker.db_connect(cfg)",
                  "CONVERT(SHA2(m.message,256) USING ascii) COLLATE ascii_bin=b.source_sha256"):
        if token not in sql_test:
            failures.append(f"{worker_sql}: isolated database contract missing: {token}")
    if "COREUI_DB_NAME" in helper or "STU_DB_NAME" in helper or "MARIADB_DATABASE" in helper:
        failures.append(f"{crash_helper}: must never address the CoreAI database")
    website_test = "scripts/website-acceptance-selftest.php"
    website = (root / website_test).read_text(encoding="utf-8") if (root / website_test).is_file() else ""
    for token in ("strcasecmp($dbName, (string)STU_DB_NAME) !== 0", "_selftest$/D", "register_shutdown_function(",
                  "unset($serverEnv['COREUI_SELFTEST_DB_PASS']);", "array_merge($serverEnv, ['PATH' => $dir . '/bin:'",
                  "chmod($dir . '/db.php', 0600);", "'action' => 'cancel_run'", "proc_terminate($killServer, 9);",
                  "proc_terminate($lostServer, 9);", "coreui_task_goals_progress($pdo, $uid, $a, (string)$runA[0]['run_id'])",
                  "web_test(count($sandboxRun()) === 1, 'lost check: the check ran once; the resume did not run it again');",
                  # 0.9.33: a worker lost during a development server start; the server is checked, never started twice.
                  "proc_terminate($startServer, 9);",
                  "web_test(count($procRows()) === 1 && (int)$procRows()[0]['port'] === $previewPort,",
                  # 0.9.40: the lasting work environment by default (--throwaway for a fresh sandbox per command), the
                  # stand-in's lasting containers, and a host restart that loses the sandbox worker during a check.
                  "$throwaway = in_array('--throwaway', array_slice($argv, 1), true);",
                  "define('STU_EMBER_ENV_ENABLED', \" . ($throwaway ? 'false' : 'true') . \");",
                  "'WEB_ENV_ENABLED' => $throwaway ? 'false' : 'true'",
                  "proc_terminate($worker, 9); // the sandbox worker and the chat's PHP worker die together, as in a host restart",
                  "&& ($hostRuns()[0]['error'] ?? '') === 'worker_restart' && $hostRuns()[0]['exit_code'] === null,",
                  "=== [[$long, 'error', null], [$long, 'done', 0]]"):
        if token not in website:
            failures.append(f"{website_test}: website acceptance contract missing: {token}")
    crash = (root / crash_test).read_text(encoding="utf-8") if (root / crash_test).is_file() else ""
    for token in ("strcasecmp($dbName, (string)STU_DB_NAME) !== 0", "_selftest$/D", "proc_terminate($workers[$w]['proc'], 9);",
                  "information_schema.PROCESSLIST", "register_shutdown_function(",
                  # 0.9.22: killed inside and after the project file store's own write, and a write in flight.
                  "'hang' => 'store_open'", "'hang' => 'store_done'", "'hang' => 'store_hold'",
                  "coreui_task_journal_reconcile_store($pdo, $g['uid'], $g['session'], $g['run'])",
                  # 0.9.23: killed inside and after the answer save, and the run settled from its receipt.
                  "$answerSpec($m, 'answer_open')", "$answerSpec($n, 'answer_saved')", "$answerSpec($o, 'answer_saved', true)",
                  "coreui_agent_run_settle_answers($pdo, $p['uid'], $p['session'], 0, $p['turn'])",
                  # 0.9.23: a lock wait timeout of the receipt keeps the answer, a deadlock fails the save as a whole.
                  "['steps' => [], 'lock_wait' => 1] + $answerSpec($s, 'answer_blocked')", "$result === 'THROWN 1213'",
                  # 0.9.24: killed during the real Core call against a fake Core, with a model lock namespace of its own.
                  "if (($argv[1] ?? '') === '--fake-core') {", "$namespace = 'coreai_crash_' . bin2hex(random_bytes(4));",
                  "'hang' => 'core_call'", "define('STU_EMBER_LOCK_NAMESPACE', (string)$spec['namespace']);",
                  "ember_lock_name('global_ollama') !== $spec['namespace'] . ':global_ollama'",
                  "!coreui_account_delete_busy($pdo, $t['uid']) && coreui_account_delete_busy($pdo, $u['uid'])",
                  "coreui_agent_run_request_cancel($pdo, $c['uid'], $c['session'], $c['run'])",
                  "coreui_model_queue_settle($pdo, $z['uid']) === 1",
                  # 0.9.30: a sandbox command settled from its run's own record, never run again.
                  "$w = $spawn($n, ['steps' => [$pageStep, $test + ['n' => 2]], 'hang' => 'claim']);",
                  "coreui_pruns_enqueue($pdo, $r['uid'], $rp, 'npm test', $r['session'], $fence)",
                  "'one claim never queues a second run'", "'the dead worker\\'s fence queues nothing after the settlement'",
                  # 0.9.33: process steps settled from the process record, and reads that did not finish.
                  "$w = $spawn($s2, ['steps' => [$pageStep, $serve + ['n' => 2, 'proc' => true]]]);",
                  "'one claim never starts a second process'", "'the dead worker\\'s fence starts nothing after the settlement'",
                  "'an input claim can never record a start'",
                  "'a reading step is marked when it is claimed, and a live run leaves it open'",
                  # 0.9.34: version steps settled from the version store's marker, never saved or merged twice.
                  "'hang' => 'vcs_open'", "'hang' => 'vcs_done'", "'hang' => 'vcs_hold'",
                  "'the dead worker\\'s claim saves nothing after the settlement'",
                  "'a working-state claim can never record a version, and the refused version is rolled back'",
                  "'a marker that does not fit its tool settles nothing and blocks the resume'",
                  # 0.9.35: the task's goals settled from the goals store's marker, and reads outside the project.
                  "'hang' => 'goals_open'", "'hang' => 'goals_done'", "'hang' => 'goals_hold'",
                  "'the dead worker\\'s claim saves no goals after the settlement'",
                  "'the reaper waits for the goals in flight'",
                  "'a marker that does not match the saved goals settles nothing and blocks the resume'",
                  "['tool' => 'web', 'input' => 'Oeffnungszeiten Cafe']",
                  # 0.9.36: a Python step settled from its job's own record, never queued twice.
                  "'hang' => 'py_open'", "'hang' => 'py_done'", "'hang' => 'py_hold'",
                  "'the dead worker\\'s claim queues no job after the settlement'",
                  "'the queued job of the lost worker is withdrawn and the step settled as not run'",
                  "'a job running past the limit ends without a result and settles the step as failed'",
                  "'the settlement waits for the job in flight'",
                  # 0.9.37: an image step settled from the image store's own marker, never made twice.
                  "'hang' => 'img_open'", "'hang' => 'img_done'", "'hang' => 'img_hold'",
                  "'the dead worker\\'s claim keeps no image after the settlement, and leaves no file behind'",
                  "'the marker settles the image step as done, with the proof a finished image step gets'",
                  "'a step that kept only some of its images failed and keeps those'",
                  "'the settlement waits for the image in flight'",
                  # 0.9.38: the hand-off to a browser task or a Deep Research plan, finished from its job.
                  "in_array($hang, ['browse_handed', 'research_handed'], true)", "'hang' => $kind . '_handed'",
                  "'a waiting run is no lost run, and its step is left to the browser task'",
                  "'the withdrawn plan settles its step as cancelled; nothing is left to resume'",
                  "'the step stays open while the research still runs'",
                  "'a plan whose reply was saved stays as the person sees it, and the run waits for it'",
                  "'a report the browser task saved confirms its step and is handed to the run\\'s continuation'",
                  "'a settled browser step is no hand-off: the continued run ends as lost, without the old report as its answer'",
                  # 0.9.39: a project build settled from its writer job's own record and files, never built twice.
                  "in_array($hang, ['build_open', 'build_hold'], true)", "in_array($hang, ['build_open', 'build_done'], true)",
                  "'hang' => 'build_open'", "'hang' => 'build_done'", "'hang' => 'build_hold'",
                  "'no writer job goes under the build claim for another account, as a Python step or without its names'",
                  "'the queued writer job of the lost worker is withdrawn and the build settled as not built'",
                  "'while the writer runs, its build stays open and blocks the resume'",
                  "'the confirmed build is a verified build of exactly this request, so it is reused and never built again'",
                  "'a writer job past the limit ends without a result and the build is failed'",
                  "'a build whose writer job is gone stays uncertain and blocks the resume'",
                  "'the settlement waits for the writer job in flight'"):
        if token not in crash:
            failures.append(f"{crash_test}: crash test contract missing: {token}")

    for rel in ("scripts/model-project-intent-selftest.php",
                "scripts/contextual-project-selftest.php"):
        text = (root / rel).read_text(encoding="utf-8")
        if "END_OF_APPROVED_PLAN_" not in text or "str_contains(" not in text:
            failures.append(f"{rel}: full-length approved plan regression missing")
        if "Oversized plans must not be silently truncated" in text or (
                "Oversized saved plan was silently truncated" in text):
            failures.append(f"{rel}: obsolete 12000-byte rejection expectation")
    return failures


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    parser.add_argument("--ci", action="store_true", help="also require repository CI workflow contracts; not needed in installed packages")
    args = parser.parse_args()
    errors = verify(args.root.resolve(), check_ci=args.ci)
    if errors:
        for item in errors:
            print("[FAIL] " + item)
        return 1
    print("Preflight sync gate: both variants, required tests and full-plan contracts OK")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
