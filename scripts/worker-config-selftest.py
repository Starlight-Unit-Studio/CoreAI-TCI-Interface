"""CoreAI 0.9.13: both workers read every setting their code uses from api/config.local.php.

tools/ember_browse_worker.py and tools/ember_py_worker.py read only the keys they know (DEFAULTS
and READ_WHEN_SET). Until 0.9.13 the Deep Research tuning settings, the role Cores, the MCP
discovery, the browser takeover times and the lasting work environment settings were used in the
code and documented, but never read, so every installation ran with the built-in values. This
test scans the worker modules for settings, parses a real configuration file with both workers'
parsers and checks that the values reach the code that uses them. No request leaves this test.
"""
import importlib.util
import os
import re
import sys
import subprocess
import tempfile
import types
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / "tools"
sys.path.insert(0, str(TOOLS))
sys.dont_write_bytecode = True


def check(ok, why):
    if not ok:
        print(f"Worker config FAIL: {why}", file=sys.stderr)
        sys.exit(1)


def have(module):
    try:
        return importlib.util.find_spec(module) is not None
    except (ImportError, ValueError):
        return False


# The workers need their dependencies only at run time; placeholders do for these parts.
if not have("pymysql"):
    sys.modules["pymysql"] = types.ModuleType("pymysql")
if not have("requests"):
    req = types.ModuleType("requests")
    errors = {name: type(name, (Exception,), {}) for name in
              ("ReadTimeout", "ConnectTimeout", "ConnectionError", "RequestException")}
    errors["HTTPError"] = type("HTTPError", (Exception,), {
        "__init__": lambda self, *a, response=None, **k: (Exception.__init__(self, *a), setattr(self, "response", response))[0]})
    req.exceptions = types.SimpleNamespace(**errors)
    req.get = req.post = None
    sys.modules["requests"] = req
if not have("playwright"):
    pw = types.ModuleType("playwright")
    sync = types.ModuleType("playwright.sync_api")
    sync.sync_playwright = None
    sync.TimeoutError = type("TimeoutError", (Exception,), {})
    sys.modules["playwright"] = pw
    sys.modules["playwright.sync_api"] = sync

import requests  # noqa: E402


def load(name):
    spec = importlib.util.spec_from_file_location(name, TOOLS / f"{name}.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


browse = load("ember_browse_worker")
pyw = load("ember_py_worker")
import coreai_deep_research as deep_research  # noqa: E402
import coreai_research_mcp as research_mcp  # noqa: E402
import ember_project_env  # noqa: E402

# --- 1. Every setting a worker module uses is one the worker reads -----------------------------

IMPORT_RE = re.compile(r"(?m)^\s*(?:from|import)\s+((?:coreai|ember)_\w+)")
KEY_RE = re.compile(r"""["'](STU_[A-Z0-9_]+)["']""")
# Not settings in config.local.php: the environment variable that names the file itself.
NOT_SETTINGS = {"STU_CONFIG": "environment variable with the path of config.local.php"}


def family(entry):
    """The worker file and every tools module it imports, directly or through another one."""
    seen, todo = set(), [entry]
    while todo:
        name = todo.pop()
        if name in seen or not (TOOLS / f"{name}.py").is_file():
            continue
        seen.add(name)
        todo.extend(IMPORT_RE.findall((TOOLS / f"{name}.py").read_text(encoding="utf-8")))
    return seen


READ_LIST_RE = re.compile(r"^READ_WHEN_SET = \(.*?^\)", re.S | re.M)


def used_keys(modules):
    """Quoted STU_* names per module; the READ_WHEN_SET list itself does not count as a use."""
    keys = {}
    for name in modules:
        text = (TOOLS / f"{name}.py").read_text(encoding="utf-8")
        for key in KEY_RE.findall(READ_LIST_RE.sub("", text)):
            keys.setdefault(key, set()).add(name)
    return keys


for label, worker, entry in (("browser worker", browse, "ember_browse_worker"),
                             ("Python worker", pyw, "ember_py_worker")):
    modules = family(entry)
    check(len(modules) > 3, f"the {label}'s modules are found ({sorted(modules)})")
    check(len(READ_LIST_RE.findall((TOOLS / f"{entry}.py").read_text(encoding="utf-8"))) == 1,
          f"the {label}'s READ_WHEN_SET list is found once")
    readable = set(worker.DEFAULTS) | set(worker.READ_WHEN_SET) | {"STU_DB_PORT"}
    used = used_keys(modules)
    unread = {k: sorted(v) for k, v in used.items() if k not in readable and k not in NOT_SETTINGS}
    check(not unread, f"the {label} uses settings it never reads from config.local.php: {unread}")
    stale = sorted(k for k in worker.READ_WHEN_SET if k not in used)
    check(not stale, f"the {label} reads settings no module uses (typo?): {stale}")
    check(not set(worker.READ_WHEN_SET) & set(worker.DEFAULTS),
          f"the {label} lists a setting twice (DEFAULTS and READ_WHEN_SET)")

# The documented settings are ones the workers read.
architecture = (ROOT / "docs" / "DEEP_RESEARCH_HYBRID_ARCHITECTURE.md").read_text(encoding="utf-8")
table = architecture[architecture.index("## Operator settings"):architecture.index("## Security and limitations")]
documented = set(re.findall(r"`(STU_[A-Z0-9_]+)`", table))
check(len(documented) >= 14, "the architecture document lists its operator settings")
browse_readable = set(browse.DEFAULTS) | set(browse.READ_WHEN_SET)
check(documented <= browse_readable,
      f"docs/DEEP_RESEARCH_HYBRID_ARCHITECTURE.md lists settings the worker does not read: {sorted(documented - browse_readable)}")
readme = (ROOT / "README.md").read_text(encoding="utf-8")
for prefix, readable, label in (("STU_DEEP_RESEARCH_", browse_readable, "browser"),
                                ("STU_EMBER_ENV_", set(pyw.DEFAULTS) | set(pyw.READ_WHEN_SET), "Python")):
    named = set(re.findall(r"`(" + prefix + r"[A-Z0-9_]+)`", readme))
    check(named, f"the README names {prefix}* settings")
    check(named <= readable, f"the README names settings the {label} worker does not read: {sorted(named - readable)}")

# --- 2. A real configuration file reaches the browser worker's code ----------------------------


def parsed(parser, text):
    with tempfile.TemporaryDirectory() as tmp:
        path = os.path.join(tmp, "config.local.php")
        with open(path, "w", encoding="utf-8") as fh:
            fh.write("<?php\n" + text)
        return parser(path)


plain = parsed(browse.parse_php_config, "define('STU_DB_NAME', 'coreai');\n")
check(not set(browse.READ_WHEN_SET) & set(plain), "a setting the operator did not write stays out of the configuration")
check(deep_research.budget_from(plain) == deep_research.budget_from({}),
      "without lines Deep Research keeps its built-in limits")
# 0.9.16: the search and browser settings left DEFAULTS; without a line their readers keep the old
# values (10 results, 6 free fallbacks, the backup search on with 4 searches, 2 browser pages,
# the image analysis on with 2 screenshots per page).
check((deep_research.budget_from(plain)["results_per_query"], deep_research.budget_from(plain)["browser_pages_per_step"],
       browse.cfg_int(plain, "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50),
       browse.cfg_bool(plain, "STU_DEEP_RESEARCH_BACKUP_SEARCH", True),
       browse.cfg_int(plain, "STU_DEEP_RESEARCH_BACKUP_SEARCHES", 4, 0, 12),
       browse.cfg_bool(plain, "STU_DEEP_RESEARCH_VISUAL_ENABLED", True),
       browse.cfg_int(plain, "STU_DEEP_RESEARCH_BROWSER_ACTIONS", 2, 1, 4)) == (10, 2, 6, True, 4, True, 2),
      "without lines the search and browser settings keep the values they had in DEFAULTS")

tuned = parsed(browse.parse_php_config, """
define('STU_DEEP_RESEARCH_HYBRID', false);
define('STU_DEEP_RESEARCH_IO_WORKERS', 5);
define('STU_DEEP_RESEARCH_DEPTH_ROUNDS', 4);
define('STU_DEEP_RESEARCH_EXTRA_WORKERS', 99);
define('STU_DEEP_RESEARCH_REPORT_CHARS', 20000);
define('STU_DEEP_RESEARCH_MAX_MINUTES', 45);
define('STU_DEEP_RESEARCH_PAGES_PER_STEP', '6');
define('STU_DEEP_RESEARCH_QUERIES_PER_STEP', 2);
define('STU_DEEP_RESEARCH_CORE_TIMEOUT', getenv('COREAI_TEST_UNSET_TIMEOUT') ?: 900);
define('STU_DEEP_RESEARCH_LEAD_MODEL', 'qwen3:32b');
define('STU_DEEP_RESEARCH_WORKER_MODEL', 'gpt-oss:120b-cloud');
define('STU_DEEP_RESEARCH_CITATION_MODEL', 'extern:gpt-test');
define('STU_DEEP_RESEARCH_PYTHON_ENABLED', FALSE);
define('STU_DEEP_RESEARCH_PYTHON_WAIT', 60);
define('STU_DEEP_RESEARCH_MCP_ENABLED', true);
define('STU_DEEP_RESEARCH_MCP_URL', 'https://mcp.example/rpc');
define('STU_DEEP_RESEARCH_MCP_READ_TOOL', 'search_articles');
define('STU_DEEP_RESEARCH_MCP_QUERY_FIELD', 'q');
define('STU_EMBER_BROWSE_TAKEOVER_TIMEOUT', 300);
define('STU_EMBER_BROWSE_TAKEOVER_TOTAL', 1200);
define('STU_EMBER_BROWSE_TAKEOVER_FRAME_MS', 800);
define('STU_EMBER_BROWSE_CHECK_WAIT_MS', 0);
define('STU_DEEP_RESEARCH_RESULTS_PER_QUERY', 4);
define('STU_DEEP_RESEARCH_FREE_FALLBACKS', 0);
define('STU_DEEP_RESEARCH_BACKUP_SEARCH', false);
define('STU_DEEP_RESEARCH_BACKUP_SEARCHES', 20);
define('STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP', '0');
define('STU_DEEP_RESEARCH_VISUAL_ENABLED', 'off');
define('STU_DEEP_RESEARCH_BROWSER_ACTIONS', 3);
""")
budget = deep_research.budget_from(tuned)
check((budget["hybrid_enabled"], budget["io_workers"], budget["depth_rounds"], budget["extra_workers"],
       budget["report_chars"], budget["max_minutes"], budget["pages_per_step"], budget["queries_per_step"],
       budget["core_timeout"]) == (0, 5, 4, 8, 20000, 45, 6, 2, 900),
      f"the Deep Research limits reach the run, a value out of range at its bound ({budget})")
os.environ["COREAI_TEST_SET_MINUTES"] = "50"
try:
    for parser in (browse.parse_php_config, pyw.parse_php_config):
        env_cfg = parsed(parser, "define('STU_DB_NAME', getenv('COREAI_TEST_UNSET_NAME') ?: 'fallback_db');\n"
                                 "define('STU_DB_USER', getenv('COREAI_TEST_UNSET_USER'));\n"
                                 "define('STU_DB_PORT', (int)(getenv('COREAI_TEST_UNSET_PORT') ?: 3307));\n"
                                 "define('STU_DB_HOST', getenv('COREAI_TEST_SET_MINUTES') ?: 'db');\n")
        check((env_cfg["STU_DB_NAME"], env_cfg["STU_DB_USER"], env_cfg["STU_DB_PORT"], env_cfg["STU_DB_HOST"])
              == ("fallback_db", "ember_coreui", "3307", "50"),
              "getenv(): a set variable wins, otherwise the fallback after ?: counts, never the variable's name")
finally:
    del os.environ["COREAI_TEST_SET_MINUTES"]
check(not browse.cfg_bool(tuned, "STU_DEEP_RESEARCH_PYTHON_ENABLED", True)
      and browse.cfg_int(tuned, "STU_DEEP_RESEARCH_PYTHON_WAIT", 35, 5, 90) == 60,
      "the numeric analysis switch and its wait reach the worker")
check([browse.cfg_int(tuned, k, d, lo, hi) for k, d, lo, hi in (
    ("STU_EMBER_BROWSE_TAKEOVER_TIMEOUT", 600, 10, 900), ("STU_EMBER_BROWSE_TAKEOVER_TOTAL", 900, 10, 1500),
    ("STU_EMBER_BROWSE_TAKEOVER_FRAME_MS", 450, 250, 2000), ("STU_EMBER_BROWSE_CHECK_WAIT_MS", 5000, 0, 15000))]
      == [300, 1200, 800, 0], "the takeover times reach the browser")
check((budget["results_per_query"], budget["browser_pages_per_step"],
       browse.cfg_int(tuned, "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50),
       browse.cfg_bool(tuned, "STU_DEEP_RESEARCH_BACKUP_SEARCH", True),
       browse.cfg_int(tuned, "STU_DEEP_RESEARCH_BACKUP_SEARCHES", 4, 0, 12),
       browse.cfg_bool(tuned, "STU_DEEP_RESEARCH_VISUAL_ENABLED", True),
       browse.cfg_int(tuned, "STU_DEEP_RESEARCH_BROWSER_ACTIONS", 2, 1, 4)) == (4, 0, 0, False, 12, False, 3),
      "the search and browser settings reach the run from the file, a value out of range at its bound")

# Role Cores: only local Cores, never cloud or external ones.
check(browse.research_role_model(tuned, "lead") == "qwen3:32b", "a local Lead Core is used")
check(browse.research_role_model(tuned, "worker") == "", "a cloud Core is refused as a role Core")
check(browse.research_role_model(tuned, "citation") == "", "an external Core is refused as a role Core")
for bad in ("llama3:cloud", "deepseek-v3.1:671b-cloud", "a b", "-x", "x" * 161, "q;rm", ""):
    check(browse.research_role_model({"STU_DEEP_RESEARCH_LEAD_MODEL": bad}, "lead") == "", f"role Core {bad[:20]!r} refused")
for good in ("gemma3:12b", "hf.co/user/repo:Q4_K_M", "ember-coreui:latest"):
    check(browse.research_role_model({"STU_DEEP_RESEARCH_LEAD_MODEL": good}, "lead") == good, f"role Core {good} accepted")
check(browse.research_role_model(tuned, "other") == "", "an unknown role has no Core")


class Recorder:
    def __init__(self):
        self.calls, self.lines, self.fail = [], [], {}

    def core(self, system, user, want_json, timeout, model_override=None):
        self.calls.append(model_override)
        error = self.fail.get(model_override)
        if error:
            raise error
        return "ok"


def http_error(status):
    response = requests.Response() if hasattr(requests, "Response") else types.SimpleNamespace()
    response.status_code = status
    return requests.exceptions.HTTPError(f"{status}", response=response)


rec = Recorder()
io = object.__new__(browse.DbResearchIO)
io.cfg, io.log, io.core = tuned, rec.lines.append, rec.core
check(io.research_core("lead", "s", "u", False, 60) == "ok" and rec.calls == ["qwen3:32b"],
      "the Lead role asks its own local Core")
rec.calls.clear()
io.research_core("worker", "s", "u", False, 60)
io.research_core("worker", "s", "u", False, 60)
check(rec.calls == [None, None], "a refused cloud role Core: the run's own Core answers")
check(sum("worker Core setting ignored" in line for line in rec.lines) == 1, "the refused setting is noted once")
rec.calls.clear()
rec.fail["qwen3:32b"] = http_error(404)
check(io.research_core("lead", "s", "u", False, 60) == "ok" and rec.calls == ["qwen3:32b", None],
      "a role Core Ollama does not have: the run's own Core answers")
io.research_core("lead", "s", "u", False, 60)
check(rec.calls == ["qwen3:32b", None, None], "a missing role Core is not asked again in the same run")
check(any("lead Core qwen3:32b is not installed" in line for line in rec.lines), "the missing role Core is noted")
rec2 = Recorder()
io2 = object.__new__(browse.DbResearchIO)
io2.cfg, io2.log, io2.core = tuned, rec2.lines.append, rec2.core
rec2.fail["qwen3:32b"] = http_error(500)
try:
    io2.research_core("lead", "s", "u", False, 60)
    check(False, "an Ollama error other than a missing Core is not hidden")
except requests.exceptions.HTTPError:
    pass
rec3 = Recorder()
io3 = object.__new__(browse.DbResearchIO)
io3.cfg, io3.log, io3.core = dict(tuned, STU_EMBER_MODEL="extern:provider-core"), rec3.lines.append, rec3.core
rec3.fail["qwen3:32b"] = http_error(404)
io3.research_core("lead", "s", "u", False, 60)
io3.research_core("worker", "s", "u", False, 60)
check(rec3.calls == [None, None] and not rec3.lines,
      "a run on an external Core keeps it for every role, without role Core notes")

# The + menu leaves an MCP server out only when the worker surely refuses it without DNS
# (coreui_composer_host_surely_local() in api/console_composer_intent.php, same lists as in
# scripts/composer-intent-selftest.php): every such host must be one host_is_private() refuses,
# and none of the others, or the line would name less than the worker sends.
SURELY_LOCAL = ["", "localhost", "LOCALHOST.", "api.localhost", "mcp.local", "MCP.Local.", "mcp.internal", "mcp.lan",
                "mcp.home.arpa", "0.0.0.0", "10.1.2.3", "127.0.0.1", "172.16.0.1", "172.31.255.255", "192.168.1.10",
                "169.254.169.254", "::1", "[::1]", "::", "fd00::1", "fc12:3456::1", "fe80::1", "febf::1"]
ASKED_BY_DNS = ["mcp.example.org", "mcp.corp", "mcp", "mcp.home", "local.example.org", "mcp.localdomain", "8.8.8.8",
                "100.64.0.1", "172.15.0.1", "172.32.0.1", "192.169.0.1", "169.255.0.1", "11.0.0.1"]
for host in SURELY_LOCAL:
    check(browse.host_is_private(host), f"the worker refuses {host!r} without DNS, as the + menu assumes")
for host in ASKED_BY_DNS:
    check(not browse.host_is_private(host), f"the worker asks DNS for {host!r}, so the + menu names it")

# MCP discovery: the settings reach the adapter, and Deep Research asks it only when switched on.
check(browse.cfg_bool(tuned, "STU_DEEP_RESEARCH_MCP_ENABLED", False), "the MCP switch reaches the worker")
sent = []


class Answer:
    def __init__(self, body, status=200):
        self.text, self.status_code, self.headers = body, status, {}


def fake_post(url, json=None, **_kw):
    sent.append((url, json["method"], (json.get("params") or {}).get("arguments")))
    if json["method"] == "initialize":
        return Answer('{"jsonrpc":"2.0","id":1,"result":{}}')
    if json["method"] == "notifications/initialized":
        return Answer("", 202)
    if json["method"] == "tools/list":
        # 0.9.32: the adapter calls only a tool its server lists, with the fields of its input schema.
        return Answer('{"jsonrpc":"2.0","id":10,"result":{"tools":[{"name":"search_articles","inputSchema":'
                      '{"type":"object","properties":{"q":{"type":"string"}},"required":["q"]}}]}}')
    return Answer('{"jsonrpc":"2.0","id":2,"result":{"content":[{"type":"text","text":'
                  '"[{\\"url\\": \\"https://public.example/a\\", \\"title\\": \\"A\\"}]"}]}}')


found = research_mcp.search_public_mcp(tuned, "Mira Solberg", lambda url, cfg: None, post=fake_post)
check([f["url"] for f in found] == ["https://public.example/a"], "the configured MCP tool answers")
check(sent[-1] == ("https://mcp.example/rpc", "tools/call", {"q": "Mira Solberg"})
      and [entry[1] for entry in sent] == ["initialize", "notifications/initialized", "tools/list", "tools/call"],
      "the configured address, tool argument name and search words are used")

asked = []
real_searxng, real_mcp = browse.searxng_search, browse.research_mcp.search_public_mcp
browse.searxng_search = lambda cfg, query, log=None, raise_errors=False: [{"url": "https://hit.example/1", "title": "", "content": ""}]
browse.research_mcp.search_public_mcp = lambda cfg, query, guard, post=None: asked.append(query) or []
try:
    for cfg, expect in ((tuned, ["Thema"]), (plain, [])):
        asked.clear()
        run_io = browse.DbResearchIO(None, cfg, {"id": 7}, lambda _m: None)
        hits = run_io.search("Thema")
        check(asked == expect and hits[0]["url"] == "https://hit.example/1",
              "Deep Research asks the MCP tool with every search only when the owner switched it on")
finally:
    browse.searxng_search, browse.research_mcp.search_public_mcp = real_searxng, real_mcp

# --- 3. The lasting work environment settings reach the Python worker --------------------------

base = ember_project_env.settings(parsed(pyw.parse_php_config, "define('STU_DB_NAME', 'coreai');\n"))
check(base["enabled"] and base["pause_s"] == 30 * 60 and base["delete_s"] == 7 * 86400
      and base["max_bytes"] == 8192 * 1024 * 1024 and base["memory"] == pyw.DEFAULTS["STU_EMBER_PY_MEMORY"],
      f"without lines the environments keep their defaults, memory as the Python sandbox ({base})")
env = ember_project_env.settings(parsed(pyw.parse_php_config, """
define('STU_EMBER_ENV_ENABLED', false);
define('STU_EMBER_ENV_PAUSE_MINUTES', 10);
define('STU_EMBER_ENV_DELETE_DAYS', 1);
define('STU_EMBER_ENV_MAX_MB', 2048);
define('STU_EMBER_ENV_MEMORY', '2g');
define('STU_EMBER_ENV_CPUS', 1.5);
define('STU_EMBER_ENV_PIDS', '256');
define('STU_EMBER_ENV_TMPFS_SIZE', '128m');
"""))
check((env["enabled"], env["pause_s"], env["delete_s"], env["max_bytes"], env["memory"], env["cpus"], env["pids"], env["tmpfs"])
      == (False, 600, 86400, 2048 * 1024 * 1024, "2g", "1.5", "256", "128m"),
      f"the operator's environment settings reach the worker, as Settings shows them ({env})")
keep = ember_project_env.settings(parsed(pyw.parse_php_config, "define('STU_EMBER_ENV_DELETE_DAYS', 0);\n"))
check(keep["delete_s"] == 0, "0 days keeps the environments, as the README says")

# --- 4. The preflights check the role Cores by the worker's own rules (0.9.14) -----------------


class Reply:
    def __init__(self, status):
        self.status_code = status


def fake_ollama(installed, calls, status=None, error=None):
    def post(url, json=None, timeout=None):
        calls.append((url, dict(json or {})))
        if error:
            raise error
        return Reply(status if status is not None else (200 if (json or {}).get("model") in installed else 404))
    return post


LOCAL_OLLAMA = {"STU_EMBER_OLLAMA_URL": "http://127.0.0.1:11434/api/chat"}
check(browse.ollama_show_url(LOCAL_OLLAMA) == "http://127.0.0.1:11434/api/show"
      and browse.ollama_show_url({"STU_EMBER_OLLAMA_URL": "https://u:p@ai.example:8443/ollama/api/chat"})
      == "https://u:p@ai.example:8443/ollama/api/show"
      and browse.ollama_show_url({"STU_EMBER_OLLAMA_URL": "http://ollama:11434"}) == "http://ollama:11434/api/show"
      and browse.ollama_show_url({"STU_EMBER_OLLAMA_URL": "http://[::1]:11434/"}) == "http://[::1]:11434/api/show",
      "the role check asks /api/show next to the configured chat endpoint")
for bad in ("", "ftp://host/api/chat", "/api/chat"):
    try:
        browse.ollama_show_url({"STU_EMBER_OLLAMA_URL": bad})
        check(False, f"an invalid Ollama endpoint is refused: {bad!r}")
    except ValueError:
        pass
check(browse.ollama_endpoint_shown({"STU_EMBER_OLLAMA_URL": "https://u:secret@ai.example:8443/ollama/api/chat?k=v"})
      == "https://ai.example:8443", "a shown Ollama endpoint has no credentials, path or query")

calls = []
check(browse.research_cores_preflight(dict(LOCAL_OLLAMA), fake_ollama(set(), calls)) == (3, "") and not calls,
      "no role Core set: nothing is asked and the preflight says every role uses the run's own Core")
roles = dict(LOCAL_OLLAMA, STU_DEEP_RESEARCH_LEAD_MODEL="qwen3:32b", STU_DEEP_RESEARCH_WORKER_MODEL="qwen3:32b",
             STU_DEEP_RESEARCH_CITATION_MODEL=" gemma3:12b ")
calls = []
check(browse.research_cores_preflight(roles, fake_ollama({"qwen3:32b", "gemma3:12b"}, calls)) == (0, ""),
      "every role Core set is installed: the preflight passes")
check(calls == [("http://127.0.0.1:11434/api/show", {"model": "qwen3:32b"}),
                ("http://127.0.0.1:11434/api/show", {"model": "gemma3:12b"})],
      f"each named Core is asked once by its trimmed name ({calls})")
calls = []
code, text = browse.research_cores_preflight(roles, fake_ollama({"qwen3:32b"}, calls))
check(code == 1 and text.startswith("Deep Research role Cores: ")
      and "STU_DEEP_RESEARCH_CITATION_MODEL names gemma3:12b, which Ollama does not have" in text
      and "ollama pull gemma3:12b" in text and "LEAD" not in text and "\n" not in text,
      f"a role Core Ollama does not have is named with its setting, in one line ({text})")
remote = dict(LOCAL_OLLAMA, STU_DEEP_RESEARCH_LEAD_MODEL="qwen3-coder:480b-cloud",
              STU_DEEP_RESEARCH_WORKER_MODEL="extern:provider-core", STU_DEEP_RESEARCH_CITATION_MODEL="bad name;\n rm")
calls = []
code, text = browse.research_cores_preflight(remote, fake_ollama({"qwen3-coder:480b-cloud"}, calls))
check(code == 1 and not calls
      and "STU_DEEP_RESEARCH_LEAD_MODEL 'qwen3-coder:480b-cloud' is ignored (a cloud Core or an extern: provider" in text
      and "STU_DEEP_RESEARCH_WORKER_MODEL 'extern:provider-core' is ignored (a cloud Core" in text
      and "STU_DEEP_RESEARCH_CITATION_MODEL 'bad?name;??rm' is ignored (not a valid Ollama Core name" in text
      and text.count("the run's own Core answers for that role") == 3 and "\n" not in text,
      f"settings the worker ignores are named, never sent to Ollama, and shown without control characters ({text})")
for case, post, expect in (
        ("unreachable", fake_ollama(set(), [], error=OSError("down")),
         "could not be checked: Ollama at http://127.0.0.1:11434 did not answer the browser worker (OSError)"),
        ("HTTP 500", fake_ollama(set(), [], status=500), "Ollama at http://127.0.0.1:11434 answered HTTP 500")):
    code, text = browse.research_cores_preflight(dict(LOCAL_OLLAMA, STU_DEEP_RESEARCH_LEAD_MODEL="qwen3:32b"), post)
    check(code == 1 and expect in text, f"Ollama {case}: the preflight warns that it could not check ({text})")
calls = []
code, text = browse.research_cores_preflight({"STU_EMBER_OLLAMA_URL": "ftp://ai.example/api/chat",
                                              "STU_DEEP_RESEARCH_LEAD_MODEL": "qwen3:32b"}, fake_ollama(set(), calls))
check(code == 1 and not calls and "STU_EMBER_OLLAMA_URL is not a valid http or https address" in text,
      f"an invalid Ollama endpoint is named as such and nothing is sent ({text})")
code, text = browse.research_cores_preflight(
    {"STU_EMBER_OLLAMA_URL": "https://admin:secret@ai.example/api/chat", "STU_DEEP_RESEARCH_LEAD_MODEL": "qwen3:32b"},
    fake_ollama(set(), [], error=OSError("down")))
check(code == 1 and "secret" not in text and "admin" not in text, "a warning never shows the endpoint's credentials")

# The real command line, end to end: config file, the worker's parser and a local Ollama stand-in.
if callable(getattr(requests, "post", None)) and hasattr(requests, "Session"):
    import contextlib
    import http.server
    import io
    import json as jsonlib
    import threading

    class Show(http.server.BaseHTTPRequestHandler):
        seen = []

        def do_POST(self):
            body = jsonlib.loads(self.rfile.read(int(self.headers.get("Content-Length") or 0)) or b"{}")
            Show.seen.append((self.path, body.get("model")))
            ok = self.path == "/api/show" and body.get("model") == "qwen3:32b"
            self.send_response(200 if ok else 404)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(b"{}" if ok else b'{"error":"model not found"}')

        def log_message(self, *_):
            pass

    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Show)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        def run_cli(lines, saved=None):
            """0.9.15: saved is what Admin Core holds ({} for nothing, an exception for an unreadable database)."""
            def from_db(cfg):
                if isinstance(saved, Exception):
                    raise saved
                return dict(saved or {})
            real_from_db, browse.research_settings_from_db = browse.research_settings_from_db, from_db
            try:
                return run_cli_file(lines)
            finally:
                browse.research_settings_from_db = real_from_db

        def run_cli_file(lines):
            with tempfile.TemporaryDirectory() as tmp:
                path = os.path.join(tmp, "config.local.php")
                with open(path, "w", encoding="utf-8") as fh:
                    fh.write("<?php\ndefine('STU_EMBER_OLLAMA_URL', 'http://127.0.0.1:%d/api/chat');\n%s"
                             % (server.server_address[1], lines))
                err, argv = io.StringIO(), sys.argv
                sys.argv = ["ember_browse_worker.py", "--config", path, "--check-research-cores"]
                try:
                    with contextlib.redirect_stderr(err):
                        code = browse.main()
                finally:
                    sys.argv = argv
                return code, err.getvalue().strip()

        check(run_cli("") == (3, "") and not Show.seen, "command line: no role Core set")
        check(run_cli("define('STU_DEEP_RESEARCH_LEAD_MODEL', getenv('COREAI_NO_SUCH_VAR') ?: 'qwen3:32b');\n") == (0, "")
              and Show.seen == [("/api/show", "qwen3:32b")], f"command line: an installed role Core passes ({Show.seen})")
        code, text = run_cli("define('STU_DEEP_RESEARCH_WORKER_MODEL', 'gemma3:12b');\n"
                             "define('STU_DEEP_RESEARCH_CITATION_MODEL', 'gpt-oss:120b-cloud');\n")
        check(code == 1 and "STU_DEEP_RESEARCH_WORKER_MODEL names gemma3:12b, which Ollama does not have" in text
              and "STU_DEEP_RESEARCH_CITATION_MODEL 'gpt-oss:120b-cloud' is ignored" in text
              and ("/api/show", "gpt-oss:120b-cloud") not in Show.seen and text.count("\n") == 0,
              f"command line: a missing and a cloud role Core give one warning line ({text})")
        # 0.9.15: the role Cores saved in Admin Core are checked too, and named as such.
        Show.seen.clear()
        check(run_cli("", {"STU_DEEP_RESEARCH_LEAD_MODEL": "qwen3:32b"}) == (0, "")
              and Show.seen == [("/api/show", "qwen3:32b")], f"command line: a role Core saved in Admin Core is checked ({Show.seen})")
        code, text = run_cli("", {"STU_DEEP_RESEARCH_WORKER_MODEL": "gemma3:12b"})
        check(code == 1 and "STU_DEEP_RESEARCH_WORKER_MODEL (set in Admin Core) names gemma3:12b, which Ollama does not have" in text
              and text.count("\n") == 0, f"command line: a missing Core saved in Admin Core is named as set there ({text})")
        Show.seen.clear()
        check(run_cli("define('STU_DEEP_RESEARCH_LEAD_MODEL', 'qwen3:32b');\n", {"STU_DEEP_RESEARCH_LEAD_MODEL": "gemma3:12b"})
              == (0, "") and Show.seen == [("/api/show", "qwen3:32b")],
              f"command line: api/config.local.php wins over Admin Core ({Show.seen})")
        unread = ("The role Cores saved in Admin Core could not be read (OSError), so only api/config.local.php "
                  "was checked.")
        check(run_cli("", OSError("database down")) == (1, "Deep Research role Cores: " + unread),
              "command line: an unreadable database is a warning, even with no role Core in the file")
        check(run_cli("define('STU_DEEP_RESEARCH_LEAD_MODEL', 'qwen3:32b');\n", OSError("down"))
              == (1, "Deep Research role Cores: " + unread), "command line: an unreadable database warns after a passing file")
        code, text = run_cli("define('STU_DEEP_RESEARCH_LEAD_MODEL', 'gemma3:12b');\n", OSError("down"))
        check(code == 1 and text.startswith("Deep Research role Cores: STU_DEEP_RESEARCH_LEAD_MODEL names gemma3:12b")
              and text.endswith(" " + unread) and "database down" not in text and text.count("\n") == 0,
              f"command line: a missing Core and an unreadable database give one line ({text})")
        real_check = browse.research_cores_preflight
        browse.research_cores_preflight = lambda cfg: (_ for _ in ()).throw(RuntimeError("boom"))
        try:
            check(run_cli("") == (1, "The Deep Research role Cores could not be checked (RuntimeError)."),
                  "command line: an unexpected error is one English line, not a traceback")
        finally:
            browse.research_cores_preflight = real_check
    finally:
        server.shutdown()
        server.server_close()

# Both preflights: the exit code picks the line, a success line never repeats worker output, and a
# warning is the worker's last line (an older worker's usage text or a config warning stays out).
for rel, runner in (("scripts/preflight.sh", "compose"), ("scripts/preflight-native.sh", "runuser")):
    lines = (ROOT / rel).read_text(encoding="utf-8").splitlines()
    start = next((i for i, line in enumerate(lines) if "# 0.9.14: Deep Research role Cores" in line), None)
    check(start is not None, f"{rel} checks the Deep Research role Cores")
    indent = lines[start][:len(lines[start]) - len(lines[start].lstrip())]
    end = next(i for i in range(start + 1, len(lines)) if lines[i] == indent + "fi")
    block = "\n".join(lines[start:end + 1])
    check("--check-research-cores" in block and 'ok "$' not in block and "ok \"${" not in block,
          f"{rel}: the role check runs the worker and prints fixed success lines")
    with tempfile.TemporaryDirectory() as tmp:
        script = os.path.join(tmp, "block.sh")
        with open(script, "w", encoding="utf-8") as fh:
            fh.write("set -Eeuo pipefail\nPROJECT_ROOT=/srv/coreai\nCONFIG_FILE=/srv/coreai/api/config.local.php\n"
                     "ok() { printf 'OK|%s\\n' \"$*\"; }\nwarn() { printf 'WARN|%s\\n' \"$*\"; }\n"
                     f"{runner}() {{ printf '%s\\n' \"$*\" >> \"$ARGS\"; printf '%b' \"$FAKE_OUT\"; return \"$FAKE_CODE\"; }}\n"
                     + block + "\n")
        for fake_code, fake_out, expect in (
                (0, "anything the worker printed",
                 "OK|Deep Research role Cores: every Core set in api/config.local.php or Admin Core is installed in Ollama."),
                (3, "", "OK|Deep Research role Cores: none is set, so every role uses the run's own Core."),
                (1, "[config] WARN something\\nDeep Research role Cores: X names y.", "WARN|Deep Research role Cores: X names y."),
                (1, "", "WARN|The browser worker could not check the Deep Research role Cores."),
                (2, "usage: ember_browse_worker.py\\nerror: unrecognized arguments: --check-research-cores",
                 "WARN|error: unrecognized arguments: --check-research-cores")):
            args = os.path.join(tmp, "args")
            out = subprocess.run(["bash", script], capture_output=True, text=True, timeout=30,
                                 env=dict(os.environ, FAKE_CODE=str(fake_code), FAKE_OUT=fake_out, ARGS=args))
            check(out.returncode == 0 and out.stdout.strip() == expect,
                  f"{rel}: exit {fake_code} gives {expect!r}, got {out.stdout.strip()!r} {out.stderr.strip()!r}")
            with open(args, encoding="utf-8") as fh:
                called = fh.read()
            os.unlink(args)
            check("--check-research-cores" in called and "ember_browse_worker.py" in called
                  and ("www-data" in called and "--config /srv/coreai/api/config.local.php" in called
                       if runner == "runuser" else "exec -T browse" in called),
                  f"{rel}: the worker is run the way the search check runs it ({called.strip()})")

# --- 5. The Deep Research settings saved in Admin Core reach every run (0.9.15) ----------------

# The card's settings are the worker's: the same keys and types as api/deep_research_settings.php,
# every one read when set in api/config.local.php and none with a built-in default, so a key in
# the parsed file was set there and wins.
php_spec = (ROOT / "api" / "deep_research_settings.php").read_text(encoding="utf-8")
php_block = php_spec[php_spec.index("const COREUI_DEEP_RESEARCH_SETTINGS = ["):]
php_block = php_block[:php_block.index("\n];")]
php_types = dict(re.findall(r"'(STU_DEEP_RESEARCH_[A-Z_]+)' => \['type' => '(\w+)'", php_block))
check(len(php_types) == 25, f"the card's 25 settings are found in api/deep_research_settings.php ({len(php_types)})")
kinds = {"int": "int", "bool": "bool", "core": "str", "url": "str", "tool": "str", "field": "str"}
check({k: kinds.get(v, v) for k, v in php_types.items()} == browse.ADMIN_CORE_RESEARCH_SETTINGS,
      "the worker takes the same Admin Core settings with the same types as the card stores")
check(set(browse.ADMIN_CORE_RESEARCH_SETTINGS) <= set(browse.READ_WHEN_SET)
      and not set(browse.ADMIN_CORE_RESEARCH_SETTINGS) & set(browse.DEFAULTS),
      "every Admin Core setting is read from the file only when it is set there")
check(f"'{browse.ADMIN_CORE_RESEARCH_ROW}'" in php_spec, "the worker reads the row the card writes")

overlay = browse.research_settings_overlay
saved = {"STU_DEEP_RESEARCH_MAX_MINUTES": 45, "STU_DEEP_RESEARCH_PAGES_PER_STEP": 7,
         "STU_DEEP_RESEARCH_HYBRID": False, "STU_DEEP_RESEARCH_PYTHON_ENABLED": True,
         "STU_DEEP_RESEARCH_LEAD_MODEL": " qwen3:32b ", "STU_DEEP_RESEARCH_MCP_URL": "https://mcp.example.com/mcp",
         "STU_DEEP_RESEARCH_QUERIES_PER_STEP": 6, "STU_NOT_A_CARD_SETTING": "1"}
file_cfg = {"STU_DEEP_RESEARCH_QUERIES_PER_STEP": "2", "STU_EMBER_MODEL": "qwen3:8b"}
run_cfg = overlay(file_cfg, saved)
check(run_cfg["STU_DEEP_RESEARCH_QUERIES_PER_STEP"] == "2" and file_cfg == {
          "STU_DEEP_RESEARCH_QUERIES_PER_STEP": "2", "STU_EMBER_MODEL": "qwen3:8b"},
      "a value from api/config.local.php wins over Admin Core, and the file's configuration is not changed")
check((run_cfg["STU_DEEP_RESEARCH_MAX_MINUTES"], run_cfg["STU_DEEP_RESEARCH_PAGES_PER_STEP"],
       run_cfg["STU_DEEP_RESEARCH_HYBRID"], run_cfg["STU_DEEP_RESEARCH_PYTHON_ENABLED"],
       run_cfg["STU_DEEP_RESEARCH_LEAD_MODEL"]) == ("45", "7", "0", "1", "qwen3:32b")
      and "STU_NOT_A_CARD_SETTING" not in run_cfg,
      "saved values are written like file values; a key the card does not have is not taken")
check(run_cfg["_ADMIN_CORE_KEYS"].split(",") == [k for k in browse.ADMIN_CORE_RESEARCH_SETTINGS
                                                   if k in saved and k != "STU_DEEP_RESEARCH_QUERIES_PER_STEP"],
      f"the run names the settings it took from Admin Core ({run_cfg['_ADMIN_CORE_KEYS']})")
budget = deep_research.budget_from(run_cfg)
check((budget["max_minutes"], budget["pages_per_step"], budget["queries_per_step"], budget["hybrid_enabled"])
      == (45, 7, 2, 0), f"the run's limits are the saved ones where the file sets nothing ({budget})")
check(browse.research_role_model(run_cfg, "lead") == "qwen3:32b", "a saved role Core is the run's lead Core")
wrong = overlay({}, {"STU_DEEP_RESEARCH_MAX_MINUTES": "45", "STU_DEEP_RESEARCH_IO_WORKERS": True,
                     "STU_DEEP_RESEARCH_HYBRID": 1, "STU_DEEP_RESEARCH_LEAD_MODEL": "qwen3:32b\nrm -rf",
                     "STU_DEEP_RESEARCH_MCP_URL": "https://" + "a" * 500, "STU_DEEP_RESEARCH_WORKER_MODEL": 7})
check(set(wrong) == {"_ADMIN_CORE_KEYS"} and wrong["_ADMIN_CORE_KEYS"] == "",
      f"a saved value of the wrong type, with a control character or too long is never taken ({wrong})")
check(overlay({}, {})["_ADMIN_CORE_KEYS"] == "" and overlay({}, None)["_ADMIN_CORE_KEYS"] == "", "nothing saved: nothing taken")
huge = overlay({}, {"STU_DEEP_RESEARCH_MAX_MINUTES": 9999, "STU_DEEP_RESEARCH_EXTRA_WORKERS": -4})
check(deep_research.budget_from(huge)["max_minutes"] == 120 and deep_research.budget_from(huge)["extra_workers"] == 0,
      "a saved value out of bounds is held to the worker's bounds, like a file value")

# 0.9.16: the search and browser settings, saved in Admin Core; a switch set in the file wins.
searching = overlay({"STU_DEEP_RESEARCH_BACKUP_SEARCH": "1"},
                    {"STU_DEEP_RESEARCH_RESULTS_PER_QUERY": 5, "STU_DEEP_RESEARCH_FREE_FALLBACKS": 0,
                     "STU_DEEP_RESEARCH_BACKUP_SEARCH": False, "STU_DEEP_RESEARCH_BACKUP_SEARCHES": 2,
                     "STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP": 0, "STU_DEEP_RESEARCH_VISUAL_ENABLED": False,
                     "STU_DEEP_RESEARCH_BROWSER_ACTIONS": 3})
check((deep_research.budget_from(searching)["results_per_query"], deep_research.budget_from(searching)["browser_pages_per_step"],
       browse.cfg_int(searching, "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50),
       browse.cfg_bool(searching, "STU_DEEP_RESEARCH_BACKUP_SEARCH", True),
       browse.cfg_int(searching, "STU_DEEP_RESEARCH_BACKUP_SEARCHES", 4, 0, 12),
       browse.cfg_bool(searching, "STU_DEEP_RESEARCH_VISUAL_ENABLED", True),
       browse.cfg_int(searching, "STU_DEEP_RESEARCH_BROWSER_ACTIONS", 2, 1, 4)) == (5, 0, 0, True, 2, False, 3)
      and "STU_DEEP_RESEARCH_BACKUP_SEARCH" not in searching["_ADMIN_CORE_KEYS"].split(","),
      f"the search and browser settings saved in Admin Core reach the run, the file's switch first ({searching})")
check(overlay({}, {"STU_DEEP_RESEARCH_FREE_FALLBACKS": False, "STU_DEEP_RESEARCH_VISUAL_ENABLED": 0})["_ADMIN_CORE_KEYS"] == "",
      "a switch saved as a number or a number saved as a switch is never taken")

# What the database gives: the row as the card writes it, nothing, a missing table, a broken row.
if not hasattr(sys.modules["pymysql"], "err"):
    sys.modules["pymysql"].err = types.SimpleNamespace(ProgrammingError=type("ProgrammingError", (Exception,), {}))


class Cursor:
    def __init__(self, conn):
        self.conn = conn

    def __enter__(self):
        return self

    def __exit__(self, *_):
        return False

    def execute(self, sql, args=None):
        self.conn.queries.append((sql, args))
        if self.conn.error:
            raise self.conn.error

    def fetchone(self):
        return self.conn.row


class Conn:
    def __init__(self, row=None, error=None):
        self.row, self.error, self.queries = row, error, []

    def cursor(self):
        return Cursor(self)


row = {"value": '{"values":{"STU_DEEP_RESEARCH_DEPTH_ROUNDS":4},"updated_at":"2026-12-18T09:15:00Z"}'}
conn = Conn(row)
check(browse.research_settings_saved(conn) == {"STU_DEEP_RESEARCH_DEPTH_ROUNDS": 4}
      and conn.queries == [("SELECT `value` FROM stu_app_settings WHERE `k`=%s LIMIT 1", ("deep_research_settings",))],
      "the saved values are read from the card's row")
for label, conn in (("no row", Conn(None)), ("a missing table", Conn(error=sys.modules["pymysql"].err.ProgrammingError("1146"))),
                    ("a broken row", Conn({"value": "{not json"})), ("no values", Conn({"value": '{"values":[1]}'}))):
    check(browse.research_settings_saved(conn) == {}, f"{label} counts as nothing saved")
try:
    browse.research_settings_saved(Conn(error=OSError("gone")))
    check(False, "any other database error is raised for the caller")
except OSError:
    pass
logged = []
check(browse.research_settings_for_run(Conn(error=OSError("gone")), {"STU_DEEP_RESEARCH_MAX_MINUTES": "9"}, logged.append)
      == {"STU_DEEP_RESEARCH_MAX_MINUTES": "9", "_ADMIN_CORE_KEYS": ""}
      and len(logged) == 1 and "OSError" in logged[0] and "gone" not in logged[0],
      f"a run whose database read fails starts with the file's values and logs it once ({logged})")
logged = []
browse.research_settings_for_run(Conn(row), {}, logged.append)
check(logged == ["  research: aus Admin Core: STU_DEEP_RESEARCH_DEPTH_ROUNDS"], f"a run logs the keys it took, never values ({logged})")

# Every run reads them anew: process_research() overlays before the job configuration and the budget.
seen = {}


class FakeIO:
    def __init__(self, conn, job_cfg, run, log):
        seen["job_cfg"] = job_cfg

    def close_research_browser(self):
        seen["closed"] = True


real = (browse.DbResearchIO, browse.worker_provider.bind_job, browse.deep_research.run_deep_research,
        browse.research_settings_saved)
browse.DbResearchIO = FakeIO
browse.worker_provider.bind_job = lambda *a, **k: None
browse.deep_research.run_deep_research = lambda payload, io, budget, log=None: seen.setdefault("budget", budget) and "done"
try:
    for minutes in (12, 50):
        seen.clear()
        browse.research_settings_saved = lambda conn, m=minutes: {"STU_DEEP_RESEARCH_MAX_MINUTES": m,
                                                                 "STU_DEEP_RESEARCH_LEAD_MODEL": "gemma3:12b",
                                                                 "STU_DEEP_RESEARCH_RESULTS_PER_QUERY": m // 10,
                                                                 "STU_DEEP_RESEARCH_FREE_FALLBACKS": m,
                                                                 "STU_DEEP_RESEARCH_VISUAL_ENABLED": m > 20}
        browse.process_research(object(), {"STU_EMBER_MODEL": "qwen3:8b"},
                                {"id": 1, "query": "q", "title": "t", "plan_json": "[]"}, lambda *_: None)
        check(seen["budget"]["max_minutes"] == minutes and seen.get("closed")
              and browse.research_role_model(seen["job_cfg"], "lead") == "gemma3:12b",
              f"run {minutes}: the values saved when it starts are its limits and role Cores, without a restart ({seen})")
        check(seen["budget"]["results_per_query"] == minutes // 10
              and browse.cfg_int(seen["job_cfg"], "STU_DEEP_RESEARCH_FREE_FALLBACKS", 6, 0, 50) == minutes
              and browse.cfg_bool(seen["job_cfg"], "STU_DEEP_RESEARCH_VISUAL_ENABLED", True) == (minutes > 20),
              f"run {minutes}: its search and browser settings are the ones saved when it starts")
finally:
    (browse.DbResearchIO, browse.worker_provider.bind_job, browse.deep_research.run_deep_research,
     browse.research_settings_saved) = real

# --- 6. The browser task settings saved in Admin Core reach every browser task (0.9.17) ------------

# The card's settings are the worker's: the same keys as api/browser_task_settings.php, whole
# numbers, read when set in api/config.local.php and without a built-in default, so a file value wins.
bt_spec = (ROOT / "api" / "browser_task_settings.php").read_text(encoding="utf-8")
bt_block = bt_spec[bt_spec.index("const COREUI_BROWSER_TASK_SETTINGS = ["):]
bt_block = bt_block[:bt_block.index("\n];")]
bt_types = dict(re.findall(r"'(STU_EMBER_BROWSE_[A-Z_]+)' => \['type' => '(\w+)'", bt_block))
check(bt_types == browse.ADMIN_CORE_BROWSER_TASK_SETTINGS == {"STU_EMBER_BROWSE_TAKEOVER_TIMEOUT": "int",
                                                              "STU_EMBER_BROWSE_TAKEOVER_TOTAL": "int"},
      f"the worker takes the same browser task settings as the card stores ({bt_types})")
check(set(browse.ADMIN_CORE_BROWSER_TASK_SETTINGS) <= set(browse.READ_WHEN_SET)
      and not set(browse.ADMIN_CORE_BROWSER_TASK_SETTINGS) & set(browse.DEFAULTS),
      "both waiting times are read from the file only when they are set there")
check(f"'{browse.ADMIN_CORE_BROWSER_TASK_ROW}'" in bt_spec and browse.ADMIN_CORE_BROWSER_TASK_ROW != browse.ADMIN_CORE_RESEARCH_ROW,
      "the worker reads the row the browser task card writes, not the Deep Research row")
check(not set(browse.ADMIN_CORE_BROWSER_TASK_SETTINGS) & set(browse.ADMIN_CORE_RESEARCH_SETTINGS),
      "a Deep Research run never takes the waiting times")

TIMEOUT, TOTAL = "STU_EMBER_BROWSE_TAKEOVER_TIMEOUT", "STU_EMBER_BROWSE_TAKEOVER_TOTAL"
bt_row = {"value": '{"values":{"STU_EMBER_BROWSE_TAKEOVER_TIMEOUT":120,"STU_EMBER_BROWSE_TAKEOVER_TOTAL":1200,'
                   '"STU_DEEP_RESEARCH_MAX_MINUTES":9},"updated_at":"2026-12-18T10:00:00Z"}'}
conn = Conn(bt_row)
logged = []
task_cfg = browse.browser_task_settings_for_job(conn, {TOTAL: "300", "STU_EMBER_MODEL": "qwen3:8b"}, logged.append)
check(conn.queries == [("SELECT `value` FROM stu_app_settings WHERE `k`=%s LIMIT 1", ("browser_task_settings",))],
      f"a browser task reads the card's row ({conn.queries})")
check((browse.cfg_int(task_cfg, TIMEOUT, 600, 10, 900), browse.cfg_int(task_cfg, TOTAL, 900, 10, 1500)) == (120, 300)
      and "STU_DEEP_RESEARCH_MAX_MINUTES" not in task_cfg and task_cfg["_ADMIN_CORE_KEYS"] == TIMEOUT,
      f"a saved waiting time reaches the task, a file value wins, nothing else is taken ({task_cfg})")
check(logged == ["  browser-aufgabe: aus Admin Core: " + TIMEOUT], f"a task logs the keys it took, never values ({logged})")
logged = []
check(browse.browser_task_settings_for_job(Conn(error=OSError("gone")), {TIMEOUT: "60"}, logged.append)
      == {TIMEOUT: "60", "_ADMIN_CORE_KEYS": ""} and len(logged) == 1 and "OSError" in logged[0] and "gone" not in logged[0],
      f"a task whose database read fails starts with the file's values and logs it once ({logged})")
logged = []
check(browse.browser_task_settings_for_job(Conn(error=sys.modules["pymysql"].err.ProgrammingError("1146")), {}, logged.append)
      == {"_ADMIN_CORE_KEYS": ""} and logged == [], "a missing table counts as nothing saved")
wrong = browse.admin_core_overlay({}, {TIMEOUT: "120", TOTAL: True}, browse.ADMIN_CORE_BROWSER_TASK_SETTINGS)
check(wrong == {"_ADMIN_CORE_KEYS": ""}, f"a saved waiting time of the wrong type is never taken ({wrong})")
huge = browse.admin_core_overlay({}, {TIMEOUT: 5000, TOTAL: 1}, browse.ADMIN_CORE_BROWSER_TASK_SETTINGS)
check((browse.cfg_int(huge, TIMEOUT, 600, 10, 900), browse.cfg_int(huge, TOTAL, 900, 10, 1500)) == (900, 10),
      "a saved waiting time out of bounds is held to the worker's bounds, like a file value")

# Every browser task reads them anew: process_job() overlays before the task's configuration.
seen = []


def fake_run_browse(cfg, job, log, **kwargs):
    seen.append((browse.cfg_int(cfg, TIMEOUT, 600, 10, 900), browse.cfg_int(cfg, TOTAL, 900, 10, 1500), cfg["STU_EMBER_MODEL"]))
    raise RuntimeError("stop after run_browse")


real = (browse.run_browse, browse.finish_job, browse.worker_provider.bind_job, browse.task_jobs.active,
        browse.browse_original_user_message, browse.admin_core_saved, browse.browse_write.finish_job)
finished = []
browse.run_browse = fake_run_browse
browse.finish_job = lambda conn, job_id, status, **kw: finished.append((job_id, status))
browse.worker_provider.bind_job = lambda *a, **k: None
browse.task_jobs.active = lambda *a, **k: True
browse.browse_original_user_message = lambda conn, job: "bitte anmelden"
browse.browse_write.finish_job = lambda conn, job_id: None
try:
    for n, (pause, total) in enumerate(((30, 400), (700, 1500)), 1):
        browse.admin_core_saved = lambda conn, key, p=pause, t=total: (
            {TIMEOUT: p, TOTAL: t} if key == "browser_task_settings" else {})
        browse.process_job(Conn(None), {"STU_EMBER_MODEL": "qwen3:8b"},
                           {"id": n, "goal": "anmelden", "channel": "global"}, lambda *_: None)
        check(seen[-1] == (pause, total, "qwen3:8b") and finished[-1] == (n, "error"),
              f"task {n}: the waiting times saved when it starts are its own, without a restart ({seen}, {finished})")
    browse.admin_core_saved = lambda conn, key: {TIMEOUT: 30}
    browse.process_job(Conn(None), {"STU_EMBER_MODEL": "qwen3:8b", TIMEOUT: "200"},
                       {"id": 3, "goal": "anmelden", "channel": "global"}, lambda *_: None)
    check(seen[-1][0] == 200, f"a waiting time set in api/config.local.php wins over Admin Core in a task ({seen[-1]})")
finally:
    (browse.run_browse, browse.finish_job, browse.worker_provider.bind_job, browse.task_jobs.active,
     browse.browse_original_user_message, browse.admin_core_saved, browse.browse_write.finish_job) = real

print("CoreAI worker configuration 0.9.17: both workers read every setting their modules use; Deep Research "
      "limits, search and browser settings, local role Cores, MCP discovery, takeover times and work environment "
      "settings reach the code; the values saved in Admin Core reach every run and every browser task, the file's "
      "values first; both preflights check the role Cores by the worker's rules OK")
