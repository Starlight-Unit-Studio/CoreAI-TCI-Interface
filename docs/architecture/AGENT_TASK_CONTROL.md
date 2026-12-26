# CoreAI Agent Task Control

## Goal

One server-owned task contract across models, languages and long-running workflows. A model's public prose is not a task lifecycle state and never grants authorization.

## Protocol (0.8.13)

After each confirmed project-capable tool result the model must supply exactly one allowed tool, an explicit [COREUI_TASK_DONE] block or an explicit [COREUI_TASK_BLOCKED] block. A malformed decision receives at most one model-only format repair, without repeating side effects. Since 0.8.15 a single complete DONE or BLOCKED block is accepted however it is framed (after a public progress note and blank lines, with text before or after it, on one line, inside a code fence, with Windows line ends); the text outside the block is not shown. Two blocks, an unclosed block, a block together with a tool marker or an unknown COREUI_TASK marker remain invalid. An invalid reply is classified by its structure only (`empty`, `prose_only`, `block_unclosed`, `block_multiple`, `block_empty`, `block_and_tool`, `marker_unknown`); the class is named in the repair prompt and stored as `error_type` in the work timeline, never the model text. In project work the follow-up prompt no longer ends with an instruction to answer as Mara outside the control block. Since 0.8.16 the one repair shows the model its refused reply (bounded to 4000 characters, sent only to the model) and asks for exactly that text inside the DONE block, the BLOCKED block, or the next tool marker; markers written the Markdown way (escaped, bold, inline code, spaces in the brackets) count, and a COREUI_TASK marker without brackets is classified as `marker_malformed`. A declared blocker reaches the person in the model's words instead of a generic sentence. Since 0.8.17 a file or code block opened but never closed is classified as `tool_unclosed`, and a reply whose model call ended at the length limit (`done_reason`/`finish_reason`) as `output_truncated`; their repair does not echo the cut reply, states that nothing of it was saved and asks for a smaller next step (a short complete skeleton with `DATEI_NEU`, then one `DATEI_AENDERN` block per section). The protocol defines "checked" as confirmed by a tool, treats a missing check as the next tool step and reserves BLOCKED for work the allowed tools cannot do. The project prompt carries earlier tool results within a 48 KB budget counted from the newest step; older successful results above 1200 bytes are shown as size and SHA-256 only, the newest and every failed result stay complete, and the evidence and journal are unchanged. A read-only tool (web, archive, skill) returning the same result three times leaves the tool menu of the run instead of ending it; repeated identical results of other tools still stop the run (`no_progress`). Since 0.8.18 a reply that is still plain text after the one repair (`prose_only`) is the model's answer again, as it was before 0.8.13: on the same evidence as a DONE block (confirmed last tool step, no unresolved file edit, the task journal confirms the run) the run completes (`task_prose_answer`); otherwise the text is shown with a note and the run stays interrupted (`task_prose_unverified`). A resumed run applies the same rule with the task journal. Tool allowlists and owner/session/project permissions remain in the existing secure dispatchers.

## Durable journal (0.8.14)

SQL migration 057 creates:

- `stu_console_task_journal`: owned run and source turn, current phase/status, verified step, checkpoint revision, resume fence, explicit file requirements and safe evidence summary.
- `stu_console_task_actions`: unique per-run step claim, tool type, SHA-256 identity (no raw input), state and server-authored result receipt (without raw output).

CoreAI claims a project tool before executing it. An existing claim cannot execute again, even if the first worker vanished before storing its result. After a real tool result, the receipt and checkpoint are committed together. Current file hash/revision is verified by existing account-scoped project stores.

### Resuming a run

A response-less, interrupted, authenticated ordinary/project CORE CHANNEL run may be offered to the existing client reconnection route. A new worker must atomically claim the interrupted run **and** an unused verified checkpoint. A previous claimed/uncertain tool step, a cancellation, a completed run or a used checkpoint prevents automatic resume. The persisted original user request is authoritative; the resumed Core receives safe step receipts and reads fresh project files through its existing tool permission system. A fresh successful step creates the next checkpoint. The same checkpoint can never trigger an infinite chain of paid model retries.

### Completion evidence

Explicitly named user files in the original turn are recorded as structural requirements. DONE requires saved, owner-scoped file hashes for those names as well as confirmed tool steps and no unresolved tool claims. This does not yet prove that a feature works merely because the file exists. A full goal/dependency validator is still required for code, tests, responsive UI, server HTTP checks, exports and other user requirements.

### Open checks (0.8.49)

A check is a tool step with a clear pass or fail: a command (`prun`, exit code 0) or a request to the development server (`pserver_fetch`, HTTP 2xx or 3xx). In a run that changed a project file (a confirmed `pfile_write` or `pfile_edit`), every check that failed has to pass again before the run can finish, with the same identity (tool and input, the SHA-256 the journal stores as `input_sha256`). Another passing command does not close it; a failure before the change counts too ("fixed it" without running the test again). A run that changed no file keeps a failed probe as its answer (for example `mariadb --version` with exit code 127). The rule is one pure function (`coreui_task_open_checks()`), used by the loop on its steps and by `coreui_task_journal_can_finish()` on the stored receipts, so a resumed run cannot finish over a check that failed before the restart. It reads no words.

When the Core wants to finish (DONE or a plain answer) with open checks, the loop asks it once per run to run them again with their markers or to declare BLOCKED; a check is never run without the Core's marker. If the Core finishes again without passing them, the run stays interrupted and Mara's answer is shown with the note and the open checks (`coreui_task_unverified_answer()`, also for a resumed run's DONE). The work view records `task_open_checks` and `task_open_checks_rerun`. The protocol prompt states the rule and asks for a check that is expected to fail to be written so that it exits with 0 (`! grep -q TODO file`).

### Crash test on the host (0.8.50)

Both preflights run `scripts/task-journal-crash-preflight.sh` (`compose` or `native`). It creates a throwaway database `coreai_crash_<hex>_selftest` and a user that may only use it (as MariaDB root: inside the database container with Compose, over the local socket natively), applies every migration of the release with the `mariadb` client, runs `scripts/task-journal-crash-selftest.php` and always drops the database and the user again (an `EXIT` trap; leftovers of a run that was killed are removed by their exact name pattern on the next run). The test refuses any database whose name does not end in `_selftest` or that is the configured CoreAI database; its password reaches PHP on stdin, never in a command line.

The test starts real worker processes that work like the agent loop (claim, finish, heartbeat) and kills them with SIGKILL, then waits until MariaDB has ended their session:

- **during a tool** (claimed, no result): the claim stays, the reaper ends the run as `interrupted` (`worker_lost`) only after the heartbeat is stale, the journal follows, `resume_check` reports `unconfirmed_side_effect`, reopening the chat offers no resume, `resume_claim` refuses, the step is never claimed again (`existing`), an interrupted run starts no new step and cannot finish;
- **inside the checkpoint transaction**: the receipt and the checkpoint roll back together (`claimed`, checkpoint 0), so nothing is resumed or replayed;
- **between steps**: the confirmed checkpoint is offered once; two reconnect processes race for `resume_claim` and exactly one wins; another account can neither see nor take the run; the resumed worker does not repeat the confirmed write, the failed test is an open check from the stored receipts until the same test passes; new confirmed work makes the newer checkpoint resumable;
- **right after a takeover**, before new confirmed work: the same checkpoint is not taken over a second time (`checkpoint_already_resumed`);
- **after a cancel request**: the run ends as `cancelled` within the short cancel limit and is never resumed.

It also checks numeric step order (step 11 after step 10) and that no command, output or file text is stored. Offline (CI) it checks only the wiring. Its first real run found that `coreui_task_journal_get()` did not read `resume_checkpoint_version`: `resume_check` then never reported a used checkpoint, and reopening the chat offered a resume that `resume_claim` refused. The offline fake now returns only the selected columns.

### File store settlement (0.9.22)

A `pfile_write` or `pfile_edit` claim is fenced (`proof_kind='store_fence'`, `COREUI_TASK_JOURNAL_STORE_TOOLS`). Only the tool that claimed the step gets the claim (`coreui_task_journal_store_fence`: same account, chat, tool and SHA-256 of tool and input). Its write in `coreui_pfiles_write` first locks the claim (`coreui_task_journal_store_lock`, `FOR UPDATE`, open fenced claims only, otherwise `task_step_closed`). In the same transaction as the file row and its revision, it marks the claim with the store's receipt (`coreui_task_journal_store_commit`: `proof_kind='store_commit'`, path, revision, SHA-256, changed). The claim stays `claimed`. The worker's own receipt then takes the revision from that marker (`coreui_task_journal_store_receipt`), not from the file's current row.

`coreui_task_journal_reconcile_store` settles the open fenced claims of a run whose worker is gone (run and journal `interrupted`). It runs in the resume offer (`coreui_agent_run_active_snapshot`) and on a stream reconnect, before `resume_check`.

- A `store_commit` marker becomes a verified file receipt of that revision (`reconciled: store_commit`) and a new checkpoint.
- A bare fence becomes an error receipt (`reconciled: store_not_committed`). The write and the marker are one transaction; a write still in flight holds the claim lock the settlement waits for; and a later write finds the claim closed.
- The checkpoint version moves only with newly verified work, so a checkpoint is still taken over at most once. `last_step` moves on, so the resumed run does not collide with the settled step.

The resume context lists an unsaved step without its text. Unfenced claims (processes, commands, versions, claims from before 0.9.22) are not settled and keep blocking any resume. No migration: the marker uses the existing `proof_kind` and `proof_json` columns. The crash test kills workers inside the store's write transaction and after its commit, and keeps one write in flight during the settlement. CI runs it on MariaDB 10.11, 11.8 and 11.4.

### Answer receipt (0.9.23)

`ember_insert` (`api/chat.php`) saves a console answer in its own transaction and takes an optional callback that runs inside it, before the commit. The stream (`api/console_stream.php`) and the detached path of `api/chat.php` pass `coreui_agent_run_answer_receipt` there: the run's `response_message_id` is set together with the answer, and `error_code` carries the receipt of how the worker ends the run (`COREUI_AGENT_RUN_ANSWER_RECEIPTS`: `answer_saved` for `completed`, `task_incomplete` for `interrupted`/`task_incomplete`). The status stays `running`. The answer and its binding are saved together or not at all. The receipt runs in its own savepoint: a failure of its statement alone (a lock wait timeout) is rolled back to it, the answer is saved and the caller binds it as before; a failure that ended the whole transaction (a deadlock) is passed on, so the save fails as a save and never reports the id of an answer that was not saved.

The worker then ends its run as before (`coreui_agent_run_finish_answer`). If a settlement has meanwhile ended the run from this very answer's receipt, that end is accepted; an end from another answer is not.

`coreui_agent_run_settle_answers` ends the runs whose worker died after the answer and before the end:

- The reaper calls it first, with its own limits (also the short cancel limit). Only what is left ends as `worker_lost`.
- It uses the same transition as the worker, with the same checks of asynchronous jobs and the journal. `finished_at` is set to the run's last sign of life, which is the moment the answer was saved, not the moment the loss was noticed.
- A stream reconnect that holds the turn lock and finds the saved answer settles that turn's base run at once: its stream worker is gone.
- It never throws. If it fails, the reaper ends the run as lost, with the answer still bound.

The resume offer (`coreui_agent_run_active_snapshot`) never offers a turn that has a saved answer, also for runs from before 0.9.23 whose answer was saved without a binding: their reconnect would only send that answer again. No migration: the receipt uses the existing `error_code` column of a running run. The crash test kills workers inside the answer's insert transaction and right after its commit, for a finished answer and for an interruption notice, and locks the run row during the save for a lock wait timeout and a real deadlock.

### Core call of a lost worker (0.9.24)

Every Core call waits in one global FIFO queue (`api/console_model_queue.php`): a ticket row in `stu_console_model_queue` and one MariaDB named lock for the model. MariaDB frees the model lock when a killed worker's connection ends, and the Core (Ollama, or the provider's HTTP endpoint) sees the call's connection close with it. The ticket row stayed: a dead running ticket kept the account's deletion busy until the 10 s cleanup of a later call found it, and a dead waiting ticket at the head of the queue held every call behind it for up to 25 s.

- Each ticket has a named lock of its own, `coreai_model_ticket:<ticket_id>` (independent of the lock namespace). The worker takes it before it inserts the ticket and holds it until the ticket's last status: the claim keeps it, the release frees it after the ticket's status and the model lock. A worker that gives up waiting frees it after its status.
- A `queued` or `running` ticket whose lock is free has no live worker. `coreui_model_queue_settle` ends such tickets as `interrupted`: at every claim of the model, when the head of the queue is such a ticket (the next ticket in line is asked at once), and at the regular 10 s look. It never throws.
- The account deletion (`coreui_account_delete_busy`) only waits for tickets whose lock is held.
- A Core call is no side effect of the task journal: a run lost during its Core call resumes from its confirmed step. The run itself ends as before (the reaper after its limit, a reconnect with the turn lock).

The crash test runs the real Core call of `api/chat.php` (queue, transfer, cancel check, heartbeat) against a fake Core of the test, with a lock namespace and a cache folder of its own. It kills a worker during its call while another call waits, a waiting worker at the head of the queue, and a worker during its call with no call after it, and cancels a call during its transfer.

### Provider transport (0.9.25)

A Core call that brings no answer text has exactly one class (`api/core_call_outcome.php`), for local Ollama and an external OpenAI-compatible API alike. Only HTTP status codes, curl error numbers, the provider's end reason, counts and fixed words are read; no provider text is kept or shown.

| Class | Cause | Automatic repeat |
| --- | --- | --- |
| `provider_rate_limited` | HTTP 429; the wait of `Retry-After` (seconds or an HTTP date) or `retry-after-ms` is kept | never |
| `provider_auth_refused` | HTTP 401 or 403 | never |
| `provider_credentials_missing` | the turn is fixed to an external Core whose key was removed or became unreadable; nothing is sent, not to the provider and not to local Ollama | never |
| `provider_context_exceeded` | HTTP 4xx whose message says the request exceeds the context window; the limit it names is kept next to the window CoreAI planned with | never |
| `provider_http_error`, `provider_error` | another HTTP error; an error message instead of an answer (also with HTTP 200) | never |
| `core_timeout`, `transport_error` | no answer in time; no connection | never inside the work loop |
| `model_queue_timeout` | the serial model queue stayed busy for the whole wait | never |
| `output_incomplete`, `output_filtered` | the answer did not arrive completely; a content filter held it back | never |
| `output_limit_reached`, `reasoning_only`, `empty_output` | a completed answer without text | once, for an external Core after a tool step |
| `cancelled` | CoreAI's own cancel check | never |

- The work loop wraps its Core call: a call that fails with a class other than a blank answer ends the run at once, project or not, as `interrupted`. No further call follows, not even a repair. Mara's answer explains the class (HTTP status, the provider's wait, both context windows) and says that nothing was sent again; a project keeps its saved files. The work view records `Anfrage an den Core fehlgeschlagen` with the class and its numbers; a blank answer after a tool step keeps `Core-Folgeantwort nach Werkzeugschritt fehlt` and now names its kind.
- The first streamed answer and the repair of a resumed decision use the same classes and words. A stream whose connection was lost before any text is still answered once through the reply path; a provider refusal or a timeout is not.
- The run keeps the class as its error code: every class except `cancelled` is an answer receipt (`COREUI_AGENT_RUN_ANSWER_RECEIPTS`) that settles to `interrupted` with that code, and a turn that saved no answer ends with the class of its last call instead of the generic `empty_response`. A failed call never ends a run as `completed`.
- An account whose chosen external Core cannot answer a turn (key missing, adapter off or incomplete, Core no longer offered or not released) is answered by the default Core as before; the work view now says why at the start of the turn.

The test (`scripts/provider-transport-selftest.php`) runs the real synchronous call, the stream and the work loop against a stand-in server of its own, with the key stored as in Admin Core so that it can go away during a turn.

### Image step (0.9.27)

The work loop's image step is a journaled artifact adapter:

- The step is a success only when every requested image was kept for the account (`coreui_image_step_result`, `coreui_image_owned` in `api/image_gen.php`); otherwise it is an error that still names the images it made. Mara's text is unchanged.
- Its receipt is an artifact proof: the kept image ids (at most four), the made and requested counts and one hash over the images (`coreui_task_journal_proof`). The request itself is not stored.
- A resumed run attaches the images of the lost worker's finished image steps to its answer again (`coreui_task_journal_images`, `api/console_stream.php`), also those of a step that made only some. A run with an open image step is not resumed, so a worker lost inside a series never makes those images twice.
- The same request in a resumed run reuses a complete, verified step's images instead of making them again (`ember_image_step_reused`, work step `Bild bereits erstellt`); the image service is not asked and no allowance is charged.
- A question without an answer shows the images its run made before it ended (`coreui_work_kept_images`, `keptImagesFromEvents`), live and after a reload.

`image-step-artifacts-selftest.php` checks this offline and on real MariaDB rows inside a rolled-back transaction, including the work loop's image step itself.

### Plan and build steps (0.9.28)

Mara's native plan and build tools are journaled steps when the request has a running task journal (without one they work as before):

- A plan tool call is one step (tool `plan`), claimed right before its first version. The plan store writes every version under the claim's fence: in one transaction it locks the open claim (`coreui_task_journal_plan_lock`), inserts the version (`coreui_plan_insert`) and writes its own marker on the claim (`coreui_task_journal_plan_commit`: first and last version, saves, the last one's id, SHA-256, size and completeness). A claim that is no longer open refuses the write. The step is finished from that marker (`coreui_native_plan_step_finish`) before any build is decided: verified only when the last version is complete, otherwise an error receipt of the kept draft. No Markdown goes into the journal.
- A build is one step (tool `plan_build`), claimed before the project writer starts. It is verified only with the writer's files for this turn, every file the plan names among them and none partial (`coreui_native_build_files_receipt`). Its claim is never settled after a lost worker, because its Python job may outlive it: an open build blocks every resume.
- A plan that stays a draft ends the run as interrupted with `plan_incomplete`, a build without all its files with `build_incomplete` (`coreui_native_task_open`); both are answer receipts.
- The settlement of a lost run (`coreui_task_journal_reconcile_store`) also settles plan steps from the marker: confirmed when complete, otherwise an error receipt counted as `drafts`; without a marker nothing was saved. The resume context names the kept version and whether it is complete.
- A resumed run attaches the lost worker's last verified build again when its files still match the receipt (`coreui_native_build_restore`), kept apart from the request's own builds (`COREUI_RESUMED_ARTIFACTS`, `coreui_console_artifact_resumed`). The same build request is not built again (`coreui_native_build_reuse`, work step `Projektdateien bereits erstellt`).
- A question without an answer offers the plan versions its turn saved and no answer took (`coreui_work_kept_plans`) as downloads below its end.

`plan-step-journal-selftest.php` checks this offline and on real MariaDB rows inside a rolled-back transaction, including the tools themselves with fake Cores and a fake project writer; `task-journal-crash-selftest.php` kills plan and build workers at the dangerous points.

### Continuation after asynchronous results (0.9.29)

A run that handed a step to a browser task ends as interrupted (`async_obligations_open`) when the task's verified report is saved while the run's goals are still open. Such a run continues after that report, once per verified checkpoint:

- `coreui_task_jobs_continuation` offers the base run when it has no answer and no cancellation, every reply to its turn is one of its own verified reports (`coreui_task_jobs_results`), no newer message of the person follows, a lost worker's file and plan steps are settled first and `coreui_task_journal_resume_check` is safe. The active-run snapshot carries the offer (`continuation`, `resume_checkpoint`, `async_results`); only the owner's open chat takes it, never the worker's notification.
- Under the turn lock the stream does not resend such a report as the answer (`coreui_task_jobs_is_result_reply`); the takeover claims the checkpoint once and hands the Core the verified results (`coreui_task_jobs_handoff`): read from their own stores, used only while their SHA-256 matches the receipt, the latest four, each bounded, delimiters defused, marked as data that is not to be run again.
- The run continues in the same run and journal. Its answer is the report's continuation (`generation_mode` `continue`, `coreui_task_jobs_continued_map`), live and after a reload.

`async-continuation-selftest.php` checks this offline and on real MariaDB rows inside a rolled-back transaction; `async-continuation-ui-selftest.cjs` checks the chat page's recovery and polls.

### Sandbox command steps and the website acceptance (0.9.30)

A sandbox command (`prun`) outlives a lost worker in the sandbox worker, so its claim is fenced like a file or plan step:

- The claim is inserted as `run_fence`. `coreui_pruns_enqueue` queues the run under the claim's fence: in one transaction it locks the open claim (`coreui_task_journal_run_lock`), inserts the run and writes the run store's marker on the claim (`coreui_task_journal_run_commit`: `run_commit` with the project and the run's id). A claim that is no longer open queues nothing, so one claim never starts a second run.
- `coreui_task_journal_reconcile_store` settles a lost worker's command step from the run's own record (`coreui_task_journal_run_outcome`): exit code 0 is a verified `process` receipt and a new checkpoint, another end is an error receipt with its exit code, a claim without the marker started nothing, a run still queued or running keeps the claim open, and a run whose record is gone stays uncertain and blocks the resume. The command is never run again; the resumed Core learns its outcome from `coreui_task_journal_resume_context`.
- Server starts and the other process steps were not fenced in this version; since 0.9.33 they are (see below).

`website-acceptance-selftest.php` runs whole website tasks through the real chat endpoints in a throwaway `*_selftest` database, with a stand-in Core and the real sandbox worker: a normal chat and a project chat to a factual report in one turn, a cancel during a Core call, and lost workers during a Core call and during the sandbox check, resumed from the saved checkpoint without a repeated step. Both preflights run it through `task-journal-crash-preflight.sh`; CI runs it on every MariaDB of the database job.

### A blank answer after a failed step (0.9.31)

A live website task with an external Core checked a static page with `npm test`, which failed for lack of a `package.json`; the Core then answered HTTP 200 `stop` without any text, and the run ended, because the one re-request of such an answer followed only a successful step. After a failed step the Core has to correct its work, so:

- In a project run the one re-request with the compact project context (`coreui_agent_compact_project_prompt`) follows every recorded step (`success`, `error` or `info`). The failed result stays complete in that prompt, and the step is never run again. The conditions of `coreui_core_call_retry_allowed` are unchanged: an external Core, HTTP 2xx, a complete transport, end reason empty, `stop` or `length`, not cancelled, once per step.
- The example plan of `coreui_task_goals_menu` checks its page with a small acceptance test of its own (`python -m unittest -v` after `test_seite.py`), and names `npm test` only for a project whose `package.json` has a test script.

### Process steps and unfinished reads (0.9.33)

A development server, a program, a line of standard input and a stop (`pserver_start`, `pproc_start`, `pproc_input`, `pproc_stop`) act on a process that the sandbox worker runs after the PHP worker is gone, so their claims are fenced like a command step:

- The claim is inserted as `proc_fence` (`COREUI_TASK_JOURNAL_PROC_TOOLS`), and only the exact claimed step of that account, session and tool input gets the fence (`coreui_task_journal_proc_fence`). `coreui_pprocs_start`, `coreui_pprocs_input` and `coreui_pprocs_stop` do their effect under it (`coreui_pprocs_fenced`): in one transaction they lock the open claim (`coreui_task_journal_proc_lock`), insert the process, the input line or the stop request, and write the process store's marker on the claim (`coreui_task_journal_proc_commit`: `proc_commit` with the project, the process id, the action and, for input, the line's id). The action must match the claimed tool, so an input claim can never record a start. A claim that is no longer open does nothing, so one claim never starts a second process, and a finished step leaves no fence behind.
- `coreui_task_journal_reconcile_store` settles a lost worker's process step from the process record (`coreui_task_journal_proc_outcome`), after the process store's own reaper (`coreui_pprocs_reap`) has ended processes whose worker is gone (`worker_lost`) or that never left the queue (`no_worker`):
  - a claim without the marker did nothing (`not_saved`, `proc_not_started`);
  - a start still queued, an input line not yet taken by a running process and a stop of a process still running keep the claim open;
  - a running program is a verified `process` receipt; a running server is an error receipt with `http_verified` false, because only a successful `pserver_fetch` confirms its HTTP goal, and the resumed Core is told to check it with `[SERVER_ABRUF: /]` instead of starting it again;
  - a process that ended is an error receipt with its status, its exit code and the store's error code (never the text of an error);
  - a delivered input line (`sent_at`) and an ended process after a stop are verified; a line that was never delivered to an ended process is an error receipt;
  - a process or input record that is gone stays uncertain and blocks the resume.
- A reading step (`pfile_read`, `pproc_output`, `pserver_fetch`, `COREUI_TASK_JOURNAL_SETTLED_READS`) changes nothing, so its claim is marked `read_claim` and a lost worker's read is settled as not finished (`not_saved`, `read_not_finished`) instead of blocking the resume. A failed check after a change stays an open check.
- `coreui_task_journal_resume_context` names every settled process step and unfinished read to the resumed Core, with the process id, the port, the status and whether to run it again.

`task-journal-crash-selftest.php` kills workers after a server start claim and inside the real tool while it waits for the sandbox, and settles program starts, input lines, stops and reads from their records; `website-acceptance-selftest.php` loses the worker while the development server starts and resumes through the real chat endpoints with one server and a fetch, without a second start.

### Version steps (0.9.34)

A saved version, a new or switched working state and a merge (`pvcs_commit`, `pvcs_branch`, `pvcs_merge`) change the project's version history and its files, so their claims are fenced like a file step:

- The claim is inserted as `vcs_fence` (`COREUI_TASK_JOURNAL_VCS_TOOLS`), and only the exact claimed step of that account, session and tool input gets the fence (`coreui_task_journal_vcs_fence`). The version tool passes it to `coreui_pvcs_commit`, `coreui_pvcs_branch_create`, `coreui_pvcs_switch` and `coreui_pvcs_merge`. Each of them locks the open claim first inside the version store's own transaction (`coreui_pvcs_fence_lock`, `coreui_task_journal_vcs_lock`), then does its change and writes its marker on the claim in the same transaction (`coreui_task_journal_vcs_commit`: `vcs_commit` with the project, the action, the working state's id and, for a version and a merge, the version's id; never a message or a name). The action must match the claimed tool (`pvcs_branch` may record a new working state or a switch), so a working-state claim can never record a version. A claim that is no longer open, or one of another account, changes nothing.
- Because the change and its marker commit together, there is no window in which a change exists without its marker. `coreui_task_journal_reconcile_store` settles a lost worker's version step from the marker alone: with a valid marker the step is a verified `version` receipt (`vcs_commit`), without one nothing was changed and the step is an error receipt (`not_saved`, `vcs_not_done`). A marker that does not fit its tool is refused: the settlement changes nothing, and the open step blocks the resume.
- `coreui_task_journal_resume_context` names every settled version step to the resumed Core: the version id that was saved or merged (not to be saved or merged again), a working state that was created or switched to, or a step that was not done and can be done again as a new step.
- The person's own version actions in the project panel pass no fence and behave as before. A version history that does not exist yet is created by `coreui_pvcs_init` in its own transaction before the fenced change (a main working state and, when the project already has files, a first automatic version of them); this is idempotent and not part of the step, as it was not before.

`task-journal-crash-selftest.php` kills workers inside the version store's transaction and right after it, settles a version still in flight while the lost run is settled, refuses a late version of a settled claim and a version of another account, and records new working states, switches and merges with their own actions.

### Task goals and reads outside the project (0.9.35)

The task goals (`task_goals`) are usually the first step of a website task, and with them the project workflow (and so the claim of each step) starts. Until 0.9.35 their claim had no kind, so a worker lost while or after fixing them left a step with an unknown outcome, and the run could not be resumed at all. The same held for the reads outside the project (`web`, `archive`, `skill`, `document`) claimed later in a project workflow.

- The goals claim is inserted as `goals_fence` (`COREUI_TASK_JOURNAL_GOALS_TOOL`), and only the exact claimed step of that account, session and tool input gets the fence (`coreui_task_journal_goals_fence`). The goals tool passes it to `coreui_task_goals_save`, which now writes in its own transaction (`coreui_task_goals_atomic`, a savepoint inside a caller's transaction): it locks the open claim first (`coreui_task_journal_goals_lock`), checks the run, saves the manifest and writes its marker on the claim (`coreui_task_journal_goals_commit`: `goals_commit` with the manifest's SHA-256, the number of goals and whether this step saved it; never a goal's text). A claim that is no longer open, or one of another account, saves nothing.
- `coreui_task_journal_reconcile_store` settles a lost worker's goals step from the marker alone: with a valid marker that matches the run's saved manifest the step is verified (`goals_commit`), without one no goals were saved by it and the step is an error receipt (`not_saved`, `goals_not_saved`). A marker that does not match the saved goals is refused: the settlement changes nothing, and the open step blocks the resume. A manifest stays immutable per run, so goals are never fixed twice.
- `COREUI_TASK_JOURNAL_SETTLED_READS` also holds `web`, `archive`, `skill` and `document`: they are claimed as `read_claim` and a lost worker's read is settled as not finished (`read_not_finished`), like a project read.
- `coreui_task_journal_resume_context` names a settled goals step to the resumed Core (saved, with their count and not to be fixed again, or not saved and to be fixed as a new step) and the settled reads, and still appends the goals with their progress.
- Goals saved without a fence (tests and older callers) behave as before, now in one transaction.

`task-journal-crash-selftest.php` kills workers inside the goals store's transaction and right after it, lets the reaper of a reopened chat wait for goals still in flight, refuses late goals of a settled claim and goals of another account, records goals that were already saved as not saved again, blocks the resume on a marker that does not match, and settles a lost web, archive, skill and document read.

### Python steps (0.9.36)

A Python calculation of the work loop (`python`) runs as a job of the Python worker (`stu_ember_py_jobs`). Until 0.9.36 its claim had no kind, so a worker lost while the job was queued, running or finished left a step with an unknown outcome, and the run could not be resumed.

- The claim is inserted as `py_fence` (`COREUI_TASK_JOURNAL_PY_TOOL`), and only the exact claimed step of that account, session and tool input gets the fence (`coreui_task_journal_py_fence`). The tool passes it to `ember_py_run`, which queues the job with `coreui_console_py_enqueue` (`api/console_artifact_store.php`) in its own transaction (a savepoint inside a caller's transaction): it locks the open claim first (`coreui_task_journal_py_lock`), checks the turn, queues the job and writes its marker on the claim (`coreui_task_journal_py_commit`: `py_commit` with the job's id; never its code or output). A claim that is no longer open, or one of another account, queues nothing, so one claim never queues a second job.
- `coreui_task_journal_reconcile_store` settles a lost worker's Python step from the job's own record (`coreui_task_journal_py_outcome`, inside the settlement's transaction): without a marker no job was queued (`py_not_started`); a job still queued is withdrawn (`worker_lost`) before the Python worker can take it, so it never runs for a request that is gone, and the step is settled as not run; a running job keeps the claim open until its result is there, but a job still running `COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS` (300) after it was queued, longer than any request waits (at most 240 seconds), ends without a result as a live request that stopped waiting would end it, and a late result of the Python worker changes nothing; a finished job settles the step as verified with exit code 0 and no error, else as failed. A job whose record is gone has an unknown outcome (`uncertain`), and a marker that is not valid settles nothing; both keep the resume blocked.
- `coreui_task_journal_resume_context` names a settled Python step to the resumed Core: not run, ended without a result, failed with its exit code, or confirmed with the end of its output (`coreui_task_journal_py_output`, read from the job's record at the resume, at most 400 characters, with brackets and control characters replaced so the output can never open or close a marker of the context). The journal keeps no output.
- Python jobs outside the work loop (a calculation of an ordinary answer) pass no fence and behave as before.

`task-journal-crash-selftest.php` kills workers inside the job queue's transaction and right after it, withdraws a queued job, keeps a running job's claim open until its result, ends a job running past the limit, settles a failed job and a confirmed one with its output, waits for a job still in flight, and refuses a late job of a settled claim, a job of another account and markers that name another account's job or none.

### User interface

Both live response and chat history can include the server-owned task status, latest verified step and checkpoint revision. Existing chat messages and work-event logs stay intact; one stalled worker is never converted into a fake successful answer.

Since 0.9.26 the end of a turn without a saved answer is decided by the turn's latest run (`coreui_work_failed_turns`): failed, interrupted and cancelled runs (including `never_started`) are returned with their steps, also when they recorded none, and a newer working or answered run of the same turn hides an older failure. A run cancelled because its question was edited (`turn_deleted`) is not returned. The client draws the same row live (`endTurnWithoutAnswer`) and after a reload, and the answer details show the run's state and a plain reason for its error code without exposing the raw code. The chat list and the opened chat share one waiting window for `waiting_tool` runs (`COREUI_AGENT_RUN_WAITING_TOOL_SECONDS`, 45 minutes). `run-state-history-selftest.php` checks this on real MariaDB rows inside a rolled-back transaction.

## Required invariants

- No file/command/browse invocation inferred from language alone.
- No duplicate execution after confirmed or uncertain side effects.
- No arbitrary total project step count or wall-clock cap.
- No extra inferences on verified completed work.
- Provider/local Core and per-user API settings, serial model queue and CPU-only defaults remain untouched.
- No raw prompts, code, credentials, stdout, private thinking or untrusted free-form snippets in task metadata.
- Run cancellations remain effective and all saved project revisions remain intact.

## Remaining scope of Issue #374

Unify the native plan/build, browser/Playwright, Deep Research, web research, image/media and other asynchronous worker adapters with the same journal, leases, outcome verification and UI state. Build a first-class server-owned goal/dependency manifest with separate verified obligations (open checks since 0.8.49 are the first obligation derived from tool evidence). Live worker crashes are tested at the dangerous points: a tool claim, the checkpoint transaction and the gap between steps since 0.8.50, the project file store's own write since 0.9.22, the answer save before the SSE acknowledgement since 0.9.23 and the Core call itself since 0.9.24. Since 0.9.25 the provider's transport errors (rate limits, refused or missing keys, context overflows, timeouts, filtered, empty or reasoning-only answers and their retries) have one class each and end a run as interrupted with that class. Since 0.9.26 a reload shows the same end of every unanswered turn as the live chat did, from the turn's latest run. Since 0.9.27 the image step is a journaled artifact adapter: it is verified only with every requested image kept, and a resumed run attaches its images again and never makes them twice. Since 0.9.28 the plan and build tools are journaled steps: a plan is verified only with a complete version written under its claim, a build only with every planned file, a lost worker's plan versions are settled from the plan store's marker, and a verified build is attached again instead of built twice. Since 0.9.29 a run whose browser task reported while its goals were still open continues after that report once per verified checkpoint, with the verified results handed to the Core and its answer shown as the report's continuation. Since 0.9.30 a website task is accepted end to end through the real chat endpoints in a normal and a project chat, with a cancel and lost workers, and a sandbox command of a lost worker is settled from its run record instead of blocking the resume. Since 0.9.33 a server start, a program start, an input line and a stop of a lost worker are settled from the process record and never done twice, and an unfinished read no longer blocks the resume. Since 0.9.34 a saved version, a new or switched working state and a merge of a lost worker are settled from the version store's own marker and never made twice. Since 0.9.35 the task goals of a lost worker are settled from the goals store's own marker and never fixed twice, and an unfinished web search, archive look-up, skill or document read no longer blocks the resume. Since 0.9.36 a Python calculation of a lost worker is settled from its job's own record: a queued job is withdrawn, a running one is waited for up to the limit, and a finished one is never run again. Since 0.9.31 a blank external answer after a failed or waiting step is asked for once more with the failure in full, as after a successful step, instead of ending the project run. The issue remains open until the entire system meets these contracts.


## Native verification goals (0.8.72)

Migration 064 adds a separate owner/session/run-scoped immutable manifest tied to the original user turn's digest. The explicit `AUFTRAGSZIELE` metadata tool is offered in authorized native workspaces after schema availability is checked. It supports file, readback, command-check and HTTP-preview obligations. The server validates node identities, paths, currently allowed tool kinds and an acyclic dependency graph. Models cannot supply completion states, proof or authority fields. Persisted labels come from server-owned kind names rather than arbitrary model text. Metadata calls never execute the command input; only its exact tool/input digest is stored. Changing or removing a registered obligation is refused; another user request starts another run.

File/readback evidence must match the owner's current path/hash/revision. Command checks require the exact expected identity and a typed exit code 0; HTTP goals require that identity and a typed 2xx/3xx response. Server-created barriers make checks depend on current files/readbacks and previews depend on those checks, without copying every edge into every goal. Graph ordering and receipt indexing avoid recursion and quadratic growth in the number of files/checks. A newer file revision invalidates old downstream proof. A later failed receipt of the same check invalidates its previous success. A different passing command is unrelated evidence.

The authorized command/HTTP executor captures typed evidence before formatting display text. A missing or invalid process exit code remains unverified instead of being cast to zero. The real loop carries it to the same durable journal/checkpoint transaction; program output or a model sentence cannot forge the numeric result. File receipts include the actual validated path, hash and revision. Safe resume restores registered goals and computed evidence state; raw commands/output are not added to checkpoint metadata. Missing/corrupt goal storage fails closed. Existing runs without a registered manifest retain their earlier completion contract after migration, so this is not a claim that arbitrary user intent is now completely decomposed.

The relevant upstream comparison is [OpenAI Agents SDK RunState at a63c6112882b1c6d9bee9a74b057208d6dd10d92](https://github.com/openai/openai-agents-python/blob/a63c6112882b1c6d9bee9a74b057208d6dd10d92/src/agents/run_state.py), under its MIT license. It versions durable run snapshots and treats exact pending writes and scoped approvals as distinct from re-executing a tool. CoreAI retains its own database journal and permission dispatch, adds typed obligation verification, and does not deserialize model-created goals as authority. No upstream implementation was copied and no SDK dependency is added.

`task-goals-selftest.php` exercises current/stale revisions, exact/failed checks, preview status, forged goal fields, disabled tools, cycles, 1,500-node graphs and reverse chains, mixed markers, the real loop's typed receipt path, and actual SQLite owner/source/immutability/cancellation cases. Both release preflights run it and verify migration 064 on the host. This staged subsystem does not close #374: complete semantic request coverage, every asynchronous adapter and the remaining end-to-end crash/provider/cancellation boundaries still require implementation and acceptance.

## Browser and research job bindings (0.8.73)

Migration 065 adds owner/session/run-scoped bindings from existing browser/research producer jobs to a unique action in the same journal. This is a binding and evidence index, not a second queue or lifecycle state table. Source insertion, the action claim and binding commit in one transaction. Parent-row locking and a unique per-run kind/intent digest prevent a retry from queuing the same intent under a new job ID or changed Core. Different authorized intents can have distinct bindings. Original user-turn and immutable dispatch digests detect changed scope, model or frozen context/provider identity. No raw goal, URL, plan, prompt, credentials, page text or output is copied into the journal.

A saved Deep Research plan now leaves its parent waiting while the producer runs; a waiting run with a saved acknowledgement does not occupy the foreground SSE slot. Both adapters require actual producer-observed document-read digests and an exact persisted artifact hash; browser replies must be owned, undeleted Mara messages tied to the original turn. Research also checks the actual cited-source count. Read digests are retained before research checkpoints so a restored worker need not fabricate or replay completed reads. A worker `done` flag or prose alone cannot verify the action. Incomplete native goals still interrupt the parent after the report is verified. Complete semantic intent coverage remains a separate requirement.

A fixed CLI-only bridge accepts kind/ID, reads the authoritative source and owner binding, and records the terminal receipt and checkpoint together. It never executes a model/tool. A producer can notify without any page being open. The existing waiting-run reconciliation and owned research status endpoint repair missed notifications; duplicate callbacks never advance the checkpoint twice. A callback arriving during foreground response generation records evidence without prematurely ending it. Completion validation and its lifecycle CAS keep the parent fence until commit. Missing/deleted/changed source and foreign or missing artifacts fail closed and never fall through to legacy browser success for a bound job.

Owner task cancellation is forwarded to the exact producer; queued work can stop at once while running work acknowledges cooperatively. Research finish preserves a concurrent cancel flag and derives its chat notice from the actual stored status. Browser work checks the parent fence before actions and publication. Previously saved files/reports are retained. The existing worker leases and inference/HTTP interruption limits are not replaced here; remaining provider/crash/cancellation boundaries and autonomous inference continuation of unfinished goals remain open. No result notification grants permission to repeat a side effect. Jobs already present without a binding keep their pre-upgrade contract.

`task-jobs-selftest.php` uses real SQLite transactions to check shared claims, idempotency, exact artifacts, owner/session/source scope, duplicate intent, current goals, early/missed/duplicate notification, cancellation, privacy and producer rollback. `task-jobs-worker-selftest.py` executes production worker IO methods and checks read digests, restoration and the fixed notification transport. The actual Playwright worker regression now verifies document-read evidence on its real pages. Both preflights run these tests and verify the host schema. They do not substitute for target MariaDB crash/provider acceptance.

The lean worker/status entry points load the owner file-evidence store explicitly when checking a completed job. `coreui_pfiles_task_files()` resolves an existing owned project or hidden normal-chat workspace and reads current path/hash/revision facts without creating a workspace or loading the tool dispatcher. Both native goal evaluation and structural file obligations use that same read-only snapshot. SQLite acceptance includes completed named/hidden workspaces and stale, foreign and missing files; background verification must neither falsely interrupt fulfilled goals nor create new workspaces.
