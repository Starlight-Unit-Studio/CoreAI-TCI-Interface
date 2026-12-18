# CoreAI Deep Research 0.7.42: Hybrid Lead/Worker Architecture

The new hybrid mode integrates the existing asynchronous Deep Research jobs with
one shared Lead Reasoning trajectory and isolated research workers. It is
**model-agnostic** and designed for a CPU-only server first. All local Ollama
requests, including native screenshot Vision and Citation Agent requests, use
the established single global model lock. Only independent web I/O overlaps.

## Architecture and source reference map

| Research principle | CoreAI implementation |
| --- | --- |
| OpenAI-style extended, iterative single-agent reasoning | One Lead repeatedly plans, reviews summarized worker evidence, identifies gaps and pivots before final synthesis. No private chain-of-thought is stored. |
| End-to-end RL-trained model | **Not reproduced by code.** This is model training, requiring a suitable dataset, training pipeline and compute; inference-time orchestration cannot claim RL-trained weights. |
| Depth-first browsing, backtracking and pivots | Follow-up decisions, per-worker evidence coverage, alternative sources, up to the operator-configured depth budget, plus existing Playwright/Vision navigation. |
| Long-context work and compaction | Context allocation in the existing report builder; bounded per-worker notes and external, resumable JSON memory. The Lead never receives all raw HTML as a single giant context. |
| Anthropic-style Lead/Worker orchestration | Independent worker tasks with their own specific goals and page contexts. The Lead synthesizes a map of source-backed findings. New subtasks can be added after reflection. |
| Parallel breadth-first research | Threaded public search/document requests overlap; model calls remain serial for CPU-only and global model-lock correctness. |
| Map/Reduce context isolation | Each Worker builds notes from its own verified documents only. The Lead receives compressed notes and citation references. |
| Interleaved reasoning and tool use | Plan -> parallel search/read -> worker evidence reasoning -> Lead reflect/pivot -> additional search -> synthesis. Private reasoning tokens are never surfaced or persisted. |
| External memory / checkpoints | Migration 041 creates run-scoped durable memory and source-excerpt tables. State is updated after research phases and reads. Expired workers can resume on the next claim instead of automatically discarding the run. |
| Explicit evidence and independent Citation Agent | A separate citation-review role checks the final report against cached extracts. Deterministic postprocessing rejects unregistered citations and low-overlap claims. Lexical checks cannot guarantee semantic truth by themselves. |
| Search and web browser tools | Existing SearXNG, guarded HTTP fetching and conditional Playwright with native image input. Captchas/access controls are recognized and alternate public sources are searched without user intervention. |
| PDF and structured data | Public PDF via pypdf in the browse container, CSV and JSON parsing with redirect/private-network checks, plus existing HTML and plain-text support. |
| Python sandbox for data analysis and visualization | The existing isolated `ember_py_worker` container accepts fixed, CoreAI-generated numerical computation jobs. Inputs must appear in cached source excerpts. Output includes a result and a compact sparkline, not arbitrary model-generated code. |
| MCP connector/tool layer | An optional public, read-only Streamable HTTP MCP search adapter with explicit operator tool allowlist, initialized handshake and URL verification. It is OFF unless configured. Authenticated, user-scoped enterprise connectors require their own permission bridge and are not silently enabled. |
| Background execution | Database-backed jobs continue without an open browser. Completion and a report card are persisted to the same chat. There is no new Android push service in this version. |
| Quality / stopping policies | Configurable rounds, web parallelism, source coverage, time limit, citation audit, honest gap reporting, progress and observable activity events. |

## Files and deployment

- `tools/coreai_research_hybrid.py`: Lead, isolated Worker Map, independent source ledger, gap detection, coverage, Reduce and Citation Agent.
- `tools/coreai_research_documents.py`: bounded public PDF/CSV/JSON/HTML/text handling.
- `tools/coreai_research_mcp.py`: explicitly configured read-only public MCP discovery.
- `tools/coreai_deep_research.py`: opt-in hybrid dispatch with the legacy worker as fallback.
- `tools/ember_browse_worker.py`: shared DB checkpoint, resumed job recovery, role-specific Core settings, Python sandbox adapter and source caching.
- `database/migrations/041_deep_research_hybrid.sql`: per-run checkpoint and evidence storage, removed on chat deletion.
- `tools/requirements-browse.txt`: includes the PDF parser in the browse image; after updating, rebuild the browse container.
- `scripts/deep-research-hybrid-selftest.py`: isolated deterministic tests (no live external site).
- `scripts/preflight.sh` and `scripts/preflight-native.sh`: enforce migration, modules and hybrid tests.

The browser research worker must not be deployed with the hybrid code before
database migration 041 is applied. The already available installation/update
path runs migrations; the optional hybrid path checks the schema before use.

## Operator settings

| Name | Default | Use |
| --- | --- | --- |
| `STU_DEEP_RESEARCH_HYBRID` | `1` | Use hybrid mode when migration 041 is available |
| `STU_DEEP_RESEARCH_IO_WORKERS` | `3` | Concurrent network I/O, never concurrent Ollama inference |
| `STU_DEEP_RESEARCH_DEPTH_ROUNDS` | `2` | Lead Map/Reflect/Pivot passes |
| `STU_DEEP_RESEARCH_EXTRA_WORKERS` | `2` | Additional independent subtasks per run |
| `STU_DEEP_RESEARCH_REPORT_CHARS` | `14000` | Bounded synthesis context |
| `STU_DEEP_RESEARCH_LEAD_MODEL` | unset | Optional local Core for the Lead |
| `STU_DEEP_RESEARCH_WORKER_MODEL` | unset | Optional local Core for source summarization |
| `STU_DEEP_RESEARCH_CITATION_MODEL` | unset | Optional local Core for citation audit |
| `STU_DEEP_RESEARCH_PYTHON_ENABLED` | `1` | Validated numeric jobs in existing container |
| `STU_DEEP_RESEARCH_PYTHON_WAIT` | `35` | Maximum seconds for optional analysis job |
| `STU_DEEP_RESEARCH_MCP_ENABLED` | `0` | Public read-only MCP discovery |
| `STU_DEEP_RESEARCH_MCP_URL` | unset | HTTPS public MCP Streamable HTTP endpoint |
| `STU_DEEP_RESEARCH_MCP_READ_TOOL` | unset | Operator-approved read-only tool name |
| `STU_DEEP_RESEARCH_MCP_QUERY_FIELD` | `query` | Supported argument name |

**Since 0.9.13** the browser worker reads every setting in the table above
from `api/config.local.php`, together with the run limits below. A setting
that is not defined keeps its default, and a number outside its range is set to
the nearest limit:

| Name | Default | Range |
| --- | --- | --- |
| `STU_DEEP_RESEARCH_MAX_MINUTES` | `30` | 3 to 120 |
| `STU_DEEP_RESEARCH_QUERIES_PER_STEP` | `4` | 1 to 8 |
| `STU_DEEP_RESEARCH_PAGES_PER_STEP` | `4` | 1 to 10 |
| `STU_DEEP_RESEARCH_CORE_TIMEOUT` | `420` | 60 to 1800 seconds |
| `STU_DEEP_RESEARCH_HYBRID` | `1` | 0 or 1 |
| `STU_DEEP_RESEARCH_IO_WORKERS` | `3` | 1 to 8 |
| `STU_DEEP_RESEARCH_DEPTH_ROUNDS` | `2` | 1 to 5 |
| `STU_DEEP_RESEARCH_EXTRA_WORKERS` | `2` | 0 to 8 |
| `STU_DEEP_RESEARCH_REPORT_CHARS` | `14000` | 5000 to 30000 |
| `STU_DEEP_RESEARCH_PYTHON_WAIT` | `35` | 5 to 90 seconds |

The worker reads `api/config.local.php` once when it starts; restart the browser
worker after changing a value. `getenv('NAME') ?: value` counts as the variable
when it is set and as the value after `?:` otherwise. Switches may be written as
numbers or as bare `true`/`false`. The search switches the worker reads include
`STU_EMBER_WEB_WIKIPEDIA`, `STU_DEEP_RESEARCH_BACKUP_SEARCH` and
`STU_DEEP_RESEARCH_FREE_FALLBACKS`.

**Role Cores are local only.** A role setting counts only for a Core installed in
this server's Ollama. A name with `cloud` as one of its parts (for example
`model:cloud` or `model-cloud`) or an `extern:` provider is ignored, once per run
and role a line goes to the worker log, and the run's own Core keeps that role.
This keeps research content away from services that the + menu's data flow
line does not name. A local Core that Ollama does not have (HTTP 404) is noted
once, the run's own Core answers for that role and the missing Core is not asked
again in the same run; any other error is handled as before. A run on an
external Core the person chose keeps that Core for every role. Since 0.9.14 both
preflights run `tools/ember_browse_worker.py --check-research-cores`, which reads
`api/config.local.php` with the worker's parser, applies the same rule and asks
Ollama's `/api/show` next to `STU_EMBER_OLLAMA_URL` once per named Core. Exit 0
(every Core set is installed) and 3 (none set) are success lines; any other result
is a one-line warning that names the setting, never a failure, because the run's
own Core answers for a role whose Core is missing or ignored.

**MCP discovery** stays off unless `STU_DEEP_RESEARCH_MCP_ENABLED` is on and the
URL starts with `https://`, the tool name matches
`(search|find|list|get|read)_[a-z0-9_]{1,70}` and the query field is `query`, `q`,
`text` or `search_query`. A server address inside the installation's network is
refused unless `STU_EMBER_BROWSE_ALLOW_PRIVATE` is on. When it is on, every
search also goes to the MCP tool; at most 10 checked public `https://` addresses
per answer become candidates and are read like any other hit. The + menu's Deep
Research line names the MCP server with the same checks
(`coreui_composer_mcp_endpoint` in `api/console_composer_intent.php`). Without
`STU_EMBER_BROWSE_ALLOW_PRIVATE` it leaves out only an address the worker refuses
without asking DNS (`coreui_composer_host_surely_local`); a name the worker
resolves itself is always named, so the line never names less than is sent.

The browser takeover times are read the same way:
`STU_EMBER_BROWSE_TAKEOVER_TIMEOUT` (600, 10 to 900 seconds per pause),
`STU_EMBER_BROWSE_TAKEOVER_TOTAL` (900, 10 to 1500 seconds per job),
`STU_EMBER_BROWSE_TAKEOVER_FRAME_MS` (450, 250 to 2000) and
`STU_EMBER_BROWSE_CHECK_WAIT_MS` (5000, 0 to 15000).
`scripts/worker-config-selftest.py` checks that every `STU_*` setting a worker
module uses can be read from the configuration and that the documented settings
reach the code.

## Security and limitations

- The system never creates or claims to fine-tune a model using OpenAI's proprietary RL training. It uses explicit inference-time controller logic instead.
- HTML/PDF/MCP content remains untrusted. A returned URL, title or snippet is not a numbered citation until the actual public document is fetched and checked.
- No direct execution of model-generated Python in the browse process. Numeric analysis programs are constructed from validated numbers and run in the existing isolated Python service.
- Global model lock is unchanged. Multi-agent tasks gain broad web coverage, not multiple simultaneous local model generations.
- A checkpoint is structured and reconstructible, not a dump of proprietary/private thinking.
- CAPTCHA/anti-bot protections are not bypassed; the unattended run pivots to other accessible public sources.
- The public MCP adapter intentionally does not accept personal connector credentials. User-scoped authenticated enterprise connector access requires a separate authorization design.
- Semantic truth still needs human evaluation on real research tasks. The citation role and lexical auditor are safeguards, not a guarantee.
- End-to-end tests on the user's production Ollama/browser/DB deployment, real PDFs, authenticated MCP and long-duration restart scenarios are not established by mocked CI tests.

## References

- OpenAI, Introducing Deep Research: https://openai.com/index/introducing-deep-research/
- Anthropic, How we built our multi-agent research system:
  https://www.anthropic.com/research/multi-agent-research-system
