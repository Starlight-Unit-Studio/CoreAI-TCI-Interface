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
    return Answer('{"jsonrpc":"2.0","id":2,"result":{"content":[{"type":"text","text":'
                  '"[{\\"url\\": \\"https://public.example/a\\", \\"title\\": \\"A\\"}]"}]}}')


found = research_mcp.search_public_mcp(tuned, "Mira Solberg", lambda url, cfg: None, post=fake_post)
check([f["url"] for f in found] == ["https://public.example/a"], "the configured MCP tool answers")
check(sent[-1] == ("https://mcp.example/rpc", "tools/call", {"q": "Mira Solberg"}),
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

print("CoreAI worker configuration 0.9.13: both workers read every setting their modules use; Deep Research "
      "limits, local role Cores, MCP discovery, takeover times and work environment settings reach the code OK")
