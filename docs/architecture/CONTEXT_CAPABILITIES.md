# Context capabilities

`config/context-windows.json` defines numeric validation shared by PHP and the browser/research worker. The upper bound is the existing signed database INT storage format, not a model or product capacity. The thirteen accepted default slider steps remain available unless an explicit operator/account limit removes them. Exact trained/configured sizes from the selected model can add steps; metadata never selects the maximum automatically.

The pure contract in `api/context_capabilities.php` records model/provider identity and independent facts:

| Field | Meaning |
| --- | --- |
| `trained_tokens` | Architecture training maximum from `model_info`; never assumed to be the serving window. |
| `configured_tokens` | Local `num_ctx` declared in the selected model's parameters. |
| `loaded_tokens` | Context of this exact model currently reported by `/api/ps`. |
| `selected_tokens` | Validated local profile override for this model/run. |
| `effective_tokens` | Explicit request/profile size, declared local configuration, serving metadata or currently loaded local window. Null when unknown. |
| `planning_tokens` | Effective size when known, otherwise a clearly separate planning assumption or remembered planning hint. |

`api/context_runtime.php` reads metadata without changing Ollama or the operator Modelfile. The source of a fact is retained. Provider identity includes a hash of the external adapter's base URL; no API key or private text enters a context snapshot. Cloud/external profiles, loaded local Cores and local defaults cannot supply a remote serving capacity. An external model may use an explicit owner declaration in Admin Core; an Ollama Cloud stub may use `STU_EMBER_PROVIDER_CONTEXTS` if serving metadata is absent. Blank/absent declarations mean unknown. These numbers must be maintained against the provider's actual documentation.

Prompt/skill/RAG, native attachment and compaction callers use `ember_context_budget_window()`. Public capacity uses `ember_ollama_context_window()` or the complete fact contract and never substitutes an assumption. Call events record `context_window` and `context_identity` separately from the older `context_tokens` fullness signal. A previous response's consumption is never divided by a different currently selected model's window.

Migration 063 stores a fact snapshot with browser/Deep Research jobs. The worker validates the saved model, provider, selection and numeric bounds. Account changes after enqueue do not replace the snapshot. A change to an external adapter origin rejects an old job before credential use. Existing jobs without snapshots retain explicit choices, otherwise use an honestly unknown capacity and a planning assumption. A Core menu change restores the new Core's default; an active request pins Core/provider identity and window together.

The optional legacy tuning paths apply only when explicitly enabled and do not affect parameter-free Gemma defaults. Their two old 64K clamps are removed; the shared numeric/operator bounds apply, and a call-specific option is reflected in that call's facts. No maximum is chosen merely because a model supports it. The global inference queue, Modelfile/SYSTEM and complete Markdown chat archive are unchanged.

## Upstream comparison

The relevant upstream for this change is [Ollama API types at commit 5823000cfc7ce4f4d30b291503eeedd0441a9510](https://github.com/ollama/ollama/blob/5823000cfc7ce4f4d30b291503eeedd0441a9510/api/types.go). `ShowResponse` distinguishes architecture metadata from optional `serving_context_length`; zero/absence is unknown. `ProcessModelResponse.context_length` reports the loaded process. Older installations without the optional serving field remain supported. No upstream implementation was copied. The decision is to preserve these distinctions in CoreAI rather than equate trained maximum with a loaded or selected window.

## Acceptance

`context-capabilities-selftest.php` uses exact/synthetic metadata and a real isolated HTTP stand-in, including non-power maxima, windows above 10M, malformed/overflow values, explicit limits, remote-host stubs, unknown/declared providers and changed provider identities. Existing AI profile tests exercise persistence, a real translated upsert and run fixation. Worker tests validate snapshots and remote request omission. Slider/info-panel tests cover exact choices, no auto-maximum and usage isolation after model switches. The external adapter browser test includes phone layout and exact owner declarations. Both release preflights register these checks and verify migration 063 against the real host database. Compaction tests continue to verify the complete original archive and retrieval.

Source tests and CI do not establish host RAM feasibility, actual provider limits or successful deployment. The owner must run the matching full Compose/Native preflight and confirm the live scenarios after updating.
