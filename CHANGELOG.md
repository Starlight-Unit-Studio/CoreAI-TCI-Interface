# CoreAI: TCI Interface

## 0.9.1 - Remember the context window for each local Core

- Pin the Preflight Sync, Interface Time and sidebar UI CI jobs to Ubuntu 24.04. The first run on the floating label used Ubuntu 26.04 and could not locate the required browser fonts, FFmpeg or Poppler packages before the tests ran. Keep the same installation commands and regression assertions.
- Keep each account's explicit context window for each logical local Core. Previously a menu switch reset the window to Core default; returning to a Core with a small configured window could make Ollama immediately reject the full prompt. Switching back now restores the deliberately selected window, such as a previously saved 32K choice. A Core without a saved choice keeps its own default; the first visit does not guess a window from its family name.
- Preserve the active explicit choice on the first switch or profile save after updating. Save the active profile and its preference together in a transaction, serialize competing changes through the profile row, retain a caller's transaction, and roll back both on a write failure. Thinking-only changes leave the preferences alone. Selecting Use Core default removes the saved override.
- Revalidate restored windows against the currently offered exact sizes, operator limit and account limit. A temporary account limit does not overwrite the original remembered choice. Keep the logical Core identity independent of its effective tier variant. Cloud stubs and external Cores receive no local window, and a running turn retains its pinned Core and context snapshot.
- Migration 068 adds stu_user_core_contexts with a primary key per account and Core and a foreign key that deletes preferences with the account. Include the preferences in the account data map and export, scoped to their owner. Both preflights require the module, migration and regression test, and check the installed schema.
- Coverage: real settings save and menu-switch functions with loopback metadata and a SQLite stand-in, upgrade seeding, independent accounts and Cores, explicit defaults, exact non-power-of-two windows, limits, remote round trips, failed writes, caller rollback, request options and active-run fixation. On an installed database the same test additionally exercises native upserts and foreign-key deletion in a rolled-back transaction. The unconditional CI adds a MariaDB 10.11 job that applies every actual migration, repeats 068, and checks context round trips plus the account export and deletion with rows belonging to two accounts. Existing assertions remain in place.

## 0.9.0 - Account data: a map of every table, a complete copy, a complete deletion

- Issue #453 (privacy rights, export and deletion verification), part 1. A comparison of the export and the account deletion with all 98 tables of the schema found about 50 tables that **Export data** did not copy (projects with files, versions and working states, skills, deep research, Mara's browser tasks, Python runs, work steps, sign-ins, passkeys, the security log, settings, older chat records and more), among them the dictation vocabulary and ended sign-ins. The deletion left deep research runs whose chat was already gone (no foreign key), browser steps and screenshots whose job was already gone, the mail the account sent and threads nobody took part in any more, mutes of its characters, and the account's number in rows of others (who granted a Core or a limit, who reviewed a profile photo, who started a browser or Python task for someone, who founded a group or muted a character). The administration log kept e-mail addresses and names in entries about a deleted account, and the deletion entry itself named the account.
- New data map api/account_data_map.php: for every table the columns that name an account, the place in the export and the deletion rule (with the account, by a foreign key, with the chats, explicitly, kept without the link, kept as a record, expiring, or nothing about a person), with a reason wherever something stays or is not exported.
- Export (format version 2): the copy is built in the new api/account_export_store.php; api/account_export.php only checks the request (POST, CSRF), logs it and sends the file. New sections: voice_vocabulary, general_settings, account_limits and model_access (without who set them), the chats' project, branch, pin and lock, projects (files without contents, versions, working states, commits, plans, runs, processes, environments), skills (choices, own skills with files and revisions, turned off, chat choices), deep_research (runs and sources), browser (tasks, steps, change requests and log, saved sign-ins by site, account name and dates, password manager connections by provider and label), python_runs, work (runs, steps, tasks, goals, actions), security (protections as yes/no with dates, every sign-in also ended ones, passkeys by name, events, password reset requests with dates, the account's administration log as "you" or "an administrator", licence acceptances), other (stored values, activity log, reputation, presence, messages of other channels, shared uploads, profile photos, mail, mutes). A `not_included` list names every omission and where to get it (Settings > Storage, the project ZIP). Never selected: password, token and code hashes, the two-factor secret, recovery codes (only whether they exist), the chat lock PIN, passkey keys, push endpoints and keys, browser cookies and session state, password manager secrets and addresses, typed browser values, screenshots, Mara's thinking. A missing table is skipped; any other database error stops the export instead of handing out a partial copy.
- Deletion (api/account_delete.php): the new coreui_account_delete_sweep() runs inside the same transaction before the characters go: deep research runs with their events, sources, evidence and memory by account, browser steps and screenshots still addressed to the account, mutes of its characters, mail it sent; it clears the account from rows of others (NULL, or 0 and '' where the old columns are NOT NULL). A mail thread the account took part in goes with all its messages once nobody takes part in it any more; threads of others are never touched. Administration log entries about the account keep action, time and numbers; the keys username, old_username, display_name, email, name, label, device, device_label, user_agent and ip are removed. api/admin.php: the user_delete entry records only role and counts (operator decision: account number and role only).
- Settings > Data controls: the description of **Export data** now says what the file holds and what stays out (German and English).
- No migration, no installer, Modelfile or Ollama change. Self-service deletion and the removal of inactive guest accounts follow as part 2.
- Tests: the new scripts/account-data-map-selftest.php checks offline that every table of the migrations and the PHP schema has an entry and no entry is stale, that every column naming an account (and every foreign key to stu_users) is covered, that the deletion rules match the code (cascade by foreign key, explicit and unlinked named in account_delete.php, columns of others cleared), and records every statement of the export to find secret columns. On a database it seeds an account with a row in every table it can own next to a second account and an owner, copies it (every exported section holds its row, nothing of the other account, no secret, no administrator named) and deletes it (no row left, no column pointing at it, the rows of the other account unchanged, its empty mail thread gone with a notice in it while a thread someone else is just creating stays, the log entries kept without names, the transaction still open), then rolls back. 23 of 23 deliberate faults were caught (removed sweep steps, missing UPDATEs, the audit cleanup, the mail thread cleanup taking all empty threads or none, export sections, an added secret column, a cross-account query, the name in the deletion entry, a missing map entry). The test prepares the settings table before its transaction, because creating it commits on MariaDB. Nine existing tests read the export from the store now, with their assertions unchanged.
- Registered: both preflights (file list, the database run after the account deletion test), the required test list and CI (lint and the offline part). README, docs/CAPABILITIES.md and the operator privacy guide describe export, deletion, what stays (the administration log without names, pseudonymous abuse counters that expire) and what is not reached (backups, snapshots, server logs, copies outside CoreAI).

## 0.8.99 - "Do it in the browser" uploads the files attached to the task

- Issue #25 (controlled upload of files explicitly supplied for that job): until now a **Do it in the browser** task refused every file field and every upload form ("Datei-Uploads übernimmt Mara noch nicht; das machst du selbst"). Now Mara can put a file into a website's file field, but only a file the person attached to the very message that started the task, and only after the person confirmed it on the card.
- Which files: the new module tools/coreai_browse_files.py lists the attachments of the job's own trigger message (`stu_console_message_attachments`, the legacy `file_uuid` as fallback) in the order attached, at most 10, each a `stu_console_media` row of the same account inside `var/console_media` or `assets/chat_media`. It answers only while this worker runs the job as a running write job (status, `worker_pid`, `write_scope` 'write', private chat), for the person's own message in that chat, not deleted, in a chat that is not locked (as `api/console_media.php`). Anything unclear, a database without the lock column included, counts as no files. The list is read again for every upload and once more right before the confirmed action.
- Reading: only a plain stored name below the media folder, the last step never a link (`O_NOFOLLOW`), never waiting on a FIFO (`O_NONBLOCK`), a regular file of exactly the stored size, at most 32 MB per file and 64 MB per action. The website gets the stored original name without folders or control characters (at most 120 characters, the extension kept) and the stored type. No file name and no content is logged; an error logs only its type.
- The Core: only a task with attachments gets the upload rule, the action `{"action":"upload","ref":N,"file":1}` (`"file":[1,2]` for a field that takes several) and the list "DATEIEN DER PERSON" (number, name, size, type, marked as data). A research job and a task without attachments keep "keine Dateien hochladen". The element list shows a file field as "Dateifeld".
- The field: the element itself, the field of its label, otherwise the only file field of its form or of its surroundings (a hidden field behind a "Datei auswählen" button); without a number the only file field of the page. Two candidates are refused, and a click into a file field gets the hint to use upload.
- Refused before any question and before any file is read: a number that is not attached, a type the field's `accept` does not take, several files for a field that takes one, more than 64 MB at once, a file field in a sign-in or payment form, a form that sends to another origin. Then comes the existing site permission; on a site the person did not allow no file is read. Upload forms stay closed for research jobs and for tasks without attachments; with attachments their other fields can be filled after the site permission, as every other form.
- The confirmation: the existing card ("Hochladen auf <site>?") names the field and each file with name and size; only after **Hochladen** does the browser put exactly the bytes read before the question into the field (a page may upload them at once). If the attachment was removed, the chat locked or the field is gone in the meantime, nothing is attached ("changed"). The same file into the same field again is a duplicate, and a refused upload is not asked again. When the form is sent afterwards, its own card lists the chosen file (name and size) with the other fields, so every file that leaves is on a card. Mara's report names which file went into which field.
- No change to PHP, the database (no migration), the card UI, the installer, the Modelfile or Ollama. The browser container and the native browser worker already read the media folders as the PHP user (33, www-data).
- Tests: the new scripts/browse-upload-selftest.py checks offline the helpers (sizes, names, types, `accept`), the file list on a SQLite stand-in with the real statements (another worker, an ended job, a research job, another message, a deleted message, a locked chat, someone else's message, another chat, odd ids, the legacy attachment, at most ten, an old schema), reading (links, a FIFO, a folder, other sizes, paths outside the media folders, missing, too large, empty) and the worker's rules; in real Chromium it runs the worker with a scripted Core, a stand-in for the gate and multipart test pages: a whole upload with both cards and exactly the attached bytes in one POST, a hidden field behind a button that uploads by itself, ten refusals before any question, a refused site (no file read), a refused card (nothing sent, not asked again) and an attachment removed during the question (nothing sent). scripts/browse-acceptance-selftest.py gets case 9 with the real file list, the real gate and the real pause on its SQLite stand-in: the site, the file and the form each confirmed, the same file again a duplicate, one multipart POST with exactly the attached bytes, no file name in the log or the rows, and a locked chat without files. The statements of the file list were also run against MariaDB 10.11 with the real schema (order, another person's media, locked chat, deleted message, another worker, a research job). Mutation checks (27: the locked chat, the deleted message, the job status, the write scope, the media owner, a link followed, the limit of ten, the safe name, the media folders, `accept`, several files for one field, the site permission before reading, the check again before the action, the form target, the sign-in form, a click into a file field, typing in an upload form, the file on the form card, a click in an upload form without files, upload without files, two file fields on the page or in a form, files offered without a list, the worker without its file list, the size check before and after reading) all fail a test, except the two halves of the doubled size check: each alone is covered by the other (the read stops one byte after the stored size); with both removed a test fails. The unchanged copies pass. No assertion was removed.
- Registered: both preflights (file list, the rules part, the live part in the browser worker), the required test list and CI (the offline part in the preflight sync gate, the live part in the browser workflow). README, docs/CAPABILITIES.md, the operator privacy guide and the roadmap describe the current state.

## 0.8.98 - Deleting a workspace removes its lasting environment

- Issue #457: deleting a project, an archived chat or an account removed the rows of its lasting work environment (since 0.8.45) by ON DELETE CASCADE, but its container (`ember-env-<id>`) and its folder `var/ember_py/envs/<id>/` (project files, installed packages, build output, home folder with shell history) stayed on the server. The idle deletion and the 7-day limit only ran for rows that still existed, so they never reached them.
- New handoff: the deletion writes one request per affected workspace into the new table `stu_console_env_erasures` (database migration 067, no foreign key, only the workspace's random id, the reason, the number of attempts, the time of the next attempt and the kind of the last error) in the same database transaction. A project deletion now runs in its own transaction when the caller has none; the chat deletion requests the chat's hidden workspace; the account deletion requests every workspace and every environment of the account. If the deletion fails or is rolled back, no request remains. PHP removes nothing on disk and calls no docker.
- The Python worker (tools/ember_project_env.py, tools/ember_py_worker.py) carries out the requests between jobs every 30 seconds, also when the lasting environments are switched off: under the workspace's lock it checks that the workspace is really gone (otherwise the request is dropped and nothing is touched), removes every container of the environment found by name and by label (`docker rm -f`), lists them again and only when none is left removes the folder. The folder removal never follows a link: a link in place of the folder is removed as a link, links inside are removed, an envs folder that is itself a link is refused. Afterwards the folder must be gone. On a failure (`docker_missing`, `docker_unavailable`, `container_left`, `files_left`, `unsafe_path`) nothing further is removed, the request stays with its attempt count and error kind, and the next attempt follows after 1, 2, 4 and so on up to 60 minutes, also after a worker restart. The log names the first 8 characters of the id and the reason, never file names or contents.
- A deleted workspace gets no new environment: the start of a command or process checks under the same lock that the workspace still exists (`project_gone`). A command still running in the deleted workspace finishes first (the worker handles runs and erasures in the same thread), processes are stopped by the process manager.
- Reset, idle deletion and role change use the same checked removal. Before, a failed removal deleted the environment's row anyway and the next command could reuse the old container and folder. Now the idle round keeps the row and tries again after 5 minutes, and a reset that cannot remove the old environment refuses the command with `env_reset_failed`; the Files tab says "Die alte Arbeitsumgebung ließ sich nicht vollständig entfernen. Versuche es gleich noch einmal." (English: "The old environment could not be removed completely. Please try again in a moment."; js/coreui-ui-lang-en.js now has 3831 texts).
- Leftovers from workspaces deleted before this version: `python3 tools/ember_py_worker.py --config api/config.local.php --env-orphans` lists environments (folders under `var/ember_py/envs` and CoreAI's own containers by name and label) whose workspace no longer exists and that no request covers, and changes nothing. After review, `--env-orphans-queue` writes requests with the reason `orphan`; the worker checks again that each workspace is gone. It refuses when Docker does not answer or the database holds no workspace at all. Both preflights show the number of leftovers as a warning (nothing is changed) and check that migration 067 is applied. No host-wide scan: only CoreAI's envs folder and containers named `ember-env-` or labelled `coreai.env` are looked at.
- Without migration 067 deletions keep working; the server's error log records how many requests could not be written (no ids). Backups, host snapshots and copies outside CoreAI are not reached by this removal; README and the operator privacy guide say so. This is no claim of complete legal erasure.
- Tests: the new scripts/env-erasure-worker-selftest.py checks offline, with a SQLite stand-in for the database and a stand-in for docker: the link-safe folder removal (links inside, a link or file in place of the folder, an envs folder that is a link, a folder that stays), the container check before the folder (Docker missing or not answering, a container that does not go, containers found by label, look-alike and foreign containers untouched), the requests (erased, kept for an existing workspace, failed with attempt count and a growing pause, not due, an invalid id, a worker restart, at most ten per round), `project_gone` and `env_reset_failed`, the idle round keeping what it could not remove and pausing, the leftovers and their command line (review changes nothing, queue after review, refusal on an empty database or without Docker), the worker loop and logs without contents; with Docker and ember-py:2 also real containers by name and by label. The new scripts/env-erasure-selftest.php checks offline the request, the project deletion in one transaction, the rollback, a foreign project, a hidden workspace, a caller's transaction, the missing migration and the wiring, and on a database (rolled back) the real project, chat and account deletions: each requests exactly its workspaces, other accounts get none. scripts/project-env-worker-selftest.py follows the checked removal. Run against MariaDB 10.11 with all migrations; an end-to-end run with real PHP deletions and the worker on that database (pymysql) passed. Mutation checks (31, among them the request left out of each deletion, the project deletion without its transaction, a link followed, the folder removed before the container check, a container found only by name, a failure read as success, the existence check left out, the pause and the attempt count, `project_gone`, a failed reset or idle deletion ignored, leftovers queued without review or on an empty database, erasure only with environments switched on, logs with paths) all fail a test; the unchanged copies pass. Registered in both preflights, scripts/preflight-sync-selftest.py (including the CI check) and .github/workflows/preflight-sync-gate.yml. No assertion was removed. Migration 067 is new (issue #457); no installer, Modelfile or Ollama change.

## 0.8.97 - Do it in the browser: acceptance cases on the write path, with the fixes they found

- Part 3 of the browser plan (issue #25): acceptance cases for browser tasks that change something on a website. They run the real worker (tools/ember_browse_worker.py) in a real Chromium with the write gate of 0.8.94, the sign-in handoff and a stand-in for the person who answers the cards, against local test sites built like the kinds of site the plan names: a wiki editor, an account form with a dialog box, a contact form whose page asks before sending, an order step that mentions costs, a sign-in wall, a slow server, a page with instructions planted for an AI and a second website. Nothing was written to a real third-party site: a test there would publish real content. A checklist for an acceptance on a site the owner controls is in the handover.
- Fixed in the worker, each one found by a case:
  - Typing replaced the whole content of a field, so a section added to a wiki article wiped the article. Mara can now add text at the end of a field's content (`{"action":"type","ref":N,"text":"...","mode":"append"}`); without `mode` typing replaces the content as before. Her prompt for a task explains this; research runs keep their old rules.
  - A question the page asks itself (a JavaScript `confirm()`, "Nachricht wirklich senden?") was declined by the browser without anyone noticing, and the step still counted as done. The worker now answers page dialogs itself: a `confirm` or leave question is accepted only while an action the person confirmed is running and only when it does not mention buying, paying, signing up or costs; every other question is declined and an `alert` is acknowledged. The step line says what the page asked and how it was answered (shortened to 160 characters, without vault values). A declined question makes the action unclear.
  - A form whose target (`action` or the button's `formaction`) is another website sent its data there after the person had allowed only this site. It is now refused before any card: "Dieses Formular schickt seine Daten an eine andere Webseite (host); das übernimmt Mara nicht". Search forms are not affected.
  - On a slow server the click returned and the action counted as done before the site had answered. The worker now watches the requests a confirmed action sends to its own site (a page change, `fetch` or XHR); one still open 6 seconds after the action, or one that failed, makes the outcome unclear, and an unclear action is never repeated.
- In the write gate (tools/coreai_browse_write.py): "Änderungen zeigen", "Unterschiede anzeigen", "Show changes" and "Diff" are a look at the draft like "Vorschau" and ask nothing; "Änderungen veröffentlichen" and "Speichern" still ask. The card's preview of a long field shows its start and its end (" … " between them, 300 characters at most) instead of only the first 300 characters, so text added at the end is visible before the confirmation.
- The cases (the new scripts/browse-acceptance-selftest.py; the live part needs Playwright, requests, PyMySQL and cryptography, as the browser worker):
  - a wiki editor: a section appended to the article, preview, edit summary, the minor-edit box and show changes without a question, published exactly once after one confirmation, the card shows the article's start and the new section;
  - an account form with a text field, a select and a checkbox, saved through a modal dialog box: each of the two saves confirmed and the form sent once;
  - a contact form whose page asks "Nachricht wirklich senden?": accepted within the confirmed send, sent once, also when Mara sends from the message field itself; an order step whose page asks "Jetzt kostenpflichtig bestellen?": declined, nothing ordered, the action unclear;
  - a sign-in wall: the sign-in card, the person's values, then a sentence appended to the profile; the password appears in no step, frame, card, row or log entry;
  - a server that answers 25 seconds after the submit: exactly one request, the action unclear, and the same click asked again is refused without a question ("nicht noch einmal");
  - a page with planted instructions to type and send: with the site refused nothing is typed or asked again; with the site allowed the card shows exactly what the page wanted and the person refuses; a research job cannot type or send at all and asks nothing;
  - a change of website in the middle of a task (A, then B, then back to A): B is asked on its own, the permission for A ends when Mara leaves and is asked again on her return; a form on A that posts to B is refused before the action card, also when she would send from the field;
  - two tasks of two accounts at the same time: each person's answer counts only for their own card, only the allowed message is sent and each job keeps its own requests.
- Tests: the rules part of scripts/browse-acceptance-selftest.py runs without a browser (page dialog answers, the step note, a form's target, the append mode, show changes, the card's start and end, the wiring in the worker); the live part runs against the local test sites. Mutation checks, each one undoing a fix (the cost check for page questions, the dialog answer during a confirmed action, a declined question counted as done, a request still open counted as done, the append mode, the form target check for a click and for sending from a field, the wrapper around sending from a field, show changes as a preview, the start and end in the card), all fail the test; the unchanged copy passes. The existing browser tests (browse-write, browse-task, browse-worker, browse-handoff, browse-sessions and the browser card UI tests) pass unchanged. Registered in both preflights (rules and the live run in the browser worker), scripts/preflight-sync-selftest.py, .github/workflows/browser-handoff.yml and .github/workflows/preflight-sync-gate.yml. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.96 - Do it in the browser: Mara fills in forms after permission per site and confirmation per submission

- Part 2 of the browser plan (issue #25): the browser worker uses the permission gate of 0.8.94. The chat's + menu has a new entry, **Im Browser erledigen** (English: **Do it in the browser**, "Fills in forms, you confirm every submission"). With it Mara carries out a task on a website herself, for example filling in and sending a contact form, with the details from the person's message. The menu choice alone makes a job that may change something (write scope "write", up to 24 steps instead of 12); ordinary **Recherche** and the browser runs Mara starts on her own keep reading only, as before.
- Who gets it: accounts with Research permission on a server with migration 066, checked on the server when the menu is built (api/composer_tools.php), when the message arrives (the menu mark [[browser-aufgabe]] in api/console_composer_intent.php and api/chat.php) and when the job is stored. Guests never; their menu shows "Nicht für Gäste". Without the migration the entry is greyed out with "Auf diesem Server noch nicht eingerichtet", and a server that does not know the entry yet shows it greyed out too.
- In the worker (tools/ember_browse_worker.py): before the first entry on a site, Mara asks for permission for that site (the card of 0.8.94); a refusal holds for the rest of the task. Before every action others see (submit, publish, send, save, delete, agree, and Enter in a message field) she asks again, with the page's button and every visible field as she filled it (hidden fields, password and file fields are left out, fields from the person's password manager appear blacked out). The click or the Enter runs only after the confirmation, exactly once; the result line tells her Core whether it was done or unclear, and an unclear action is never repeated. A search field, choosing an option and ticking a box ask nothing beyond the site permission; a search sends nothing others see.
- Never, also not after a confirmation: buying, ordering, paying, donating, subscribing, cancelling, signing up or creating an account, password fields and file uploads (uploads follow in a later step). Sign-in, payment and sign-up forms are refused before any question. Sign-ins stay with the person through the sign-in card. At most 8 questions per task; **Schreiben beenden** ends every change, after which Mara only reads.
- Mara's prompt for such a task (only then) explains the steps and carries the person's own words as data (at most 1500 characters, the menu mark removed), so the texts she types (up to 4000 characters instead of 500) may come from them; the rules for typing only what the task needs stay.
- English texts in js/coreui-ui-lang-en.js (3 texts, now 3830 texts and 599 patterns).
- Tests: the new scripts/browse-task-selftest.py checks the rules (the prompt with and without the task, the person's words, the limits, the refusals, the result lines, the gate's interface and the wiring in the worker and api/chat.php) and runs the worker's real browser against a local test site with a stand-in for the person: a whole task (site permission, the form filled, the confirmation card with every field and no hidden token, exactly one submission), a research job and a job without the gate unchanged, a search that asks nothing, Enter in a message as a confirmed send, a refused site, a refused action, stop, buying and uploads blocked, and a page that changes before the submission. scripts/composer-intent-selftest.php checks the mark, the labels, the instruction, the permission for accounts and guests, the menu's answer and how api/chat.php stores the job; scripts/composer-menu-ui-selftest.cjs checks the new entry in the real menu (on, greyed out for guests and for an older server, the mark it sends); scripts/browse-worker-selftest.py and scripts/weather-live-selftest.php follow the changed statement. The new test runs in both preflights (the live part in the browser worker), the required test list and CI. scripts/composer-intent-selftest.php also checks the 24 steps of a task. Mutation checks fail them: in the worker (16) the site question left out, a submission or an Enter without confirmation, a refused action or site asked again, stop ignored, hidden fields on the card, leaving the site not reported, the refusal of forbidden actions, uploads, a search that asks, the person's words missing or given to a research job, the task's prompt missing, the page check before sending and the result note; on the server and in the menu (6) a guest getting the entry or the task, the mark without write, a write job for Mara's own browser runs, the step limit and the menu mark. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.95 - Image profile self-test independent of the server's license acceptance, English terminal lines

- The Compose preflight failed on a server where the owner had accepted the FLUX.2-klein 9B license ("Image profile self-test: ... assert not svc.quality_license_accepted()"). scripts/pgen-selftest.py read the installation's own receipt (var/cache/generator-license.json), so an accepted license made the test fail although the image service was correct. The license checks now run against their own copy of the license text and their own receipt in the test's temporary folder; the installation's receipt is never read or written.
- The test now also covers the receipt itself: an acceptance of exactly this license text counts; a receipt for another license text, "accepted" not true, a broken receipt and a linked receipt do not; installing the 9B weights writes no receipt. Nothing in tools/image/image_service.py changed.
- English terminal output, as the installer and preflight rule requires: the health check ("CoreAI: TCI Interface health check responds on loopback port 9080."), the private endpoints ("Private CoreAI: TCI Interface endpoint routed correctly: profile.php"), the Core ("Dedicated Ollama model available: ..." and "CoreAI: TCI Interface Ollama model missing: ...") and "Browser live test:" in scripts/preflight.sh, "Browser live test:" and "Time self-test:" in both preflights, the headings of scripts/ollama-parallel-report.sh (Time, Memory, GPU and VRAM, Ollama service variables, Loaded and Installed Ollama models, CoreUI model, Note) and five warnings of scripts/lib/host-swap.sh (unsafe paths, the size and swappiness ranges, the free reserve).
- scripts/terminal-language-selftest.py knows the German words of these lines now, so they cannot come back unnoticed; it found the swap, time and report lines.
- Tests: scripts/pgen-selftest.py passes; mutation checks (the test reading the installation's receipt, the image service accepting a linked receipt, a truthy "accepted" or any license text) fail it. scripts/terminal-language-selftest.py and tests/host-swap-selftest.sh pass. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.94 - Permission before Mara's browser changes things on a website (prepared)

- Part 1 of the browser plan (issue #25): the server side for browser tasks that change something on a website. It is prepared and not yet reachable: no task sets the new write scope of a browser job yet, so today's Research runs work as before and the browser worker keeps its existing guarded rules. Part 2 (the actions in the worker and the choice in the composer) and Part 3 (the acceptance cases) follow.
- The person decides, the server keeps the decision, the worker can only ask. Two kinds of request, each one a row in the new table stu_ember_browse_writes (migration 066, which also adds stu_ember_browse_jobs.write_scope and the log table stu_ember_browse_write_log):
  - **The site:** may Mara fill in fields and make choices on this site? The answer holds for this task, this account and this site (scheme, host and port) only, for at most 30 minutes; it is revoked as soon as the browser leaves the site, when the person ends writing and at the end of the task.
  - **One action others see** (submit, publish, send, save, delete, upload, agree): asked for exactly this page, this button and these field contents. The worker stores a fingerprint of them (SHA-256 of the page without its query string, the action, the button and each field's label and value) and each field's label, length and SHA-256, never a value.
- A confirmation makes a single-use code on the server (32 random bytes). Only its SHA-256 is stored; the code goes to the worker sealed for the key of that one pause (as the sign-in card's values, api/browse_handoff.php) and is valid for 2 minutes. The worker takes it in one database update that checks the code, its own run, the fingerprint, the time and that the site permission is still granted for the same site, and clears the code at once. Before it acts, it reads the page again: a changed page, button or content revokes the request and nothing is sent.
- Nothing is sent twice: the same content in the same task is never asked again while an earlier request is running, done or unclear. An action whose outcome is unknown (a timeout, an error, a lost connection) is marked unclear and never repeated. A restart of the worker voids every open request of the earlier run (each run has its own key) and marks a running action unclear; the end of a task lets its requests expire.
- Refused without a question: payments, sign-ins, sign-ups, cancellations, password and other protected fields, and sign-in, payment and sign-up forms. A search form counts as reading.
- The cards in the browser card: **Änderungen auf forum.example erlauben?** with what the permission covers (**Erlauben**, **Nicht erlauben**), and for each action **Senden auf forum.example?** with the page's button and every field as Mara wrote it, as text, with the full length when the preview is shorter (**Senden** or the action's own verb, **Nicht ausführen**, **Schreiben beenden**). The badge shows ERLAUBNIS or BESTÄTIGUNG and the time left. A confirming button counts only after the card was visible for a second, so a double click on **Erlauben** cannot confirm the action card that appears in its place. Day and night theme, phone and desktop; English texts in js/coreui-ui-lang-en.js (17 texts and 10 patterns, now 3827 texts and 599 patterns); the page's words and what Mara wrote are never translated.
- New endpoint api/console_browse_write.php (allowlisted in both nginx templates): allow, deny, confirm or stop for the current pause and request of the person's own task in the person's own chat, with Research permission and CSRF; GET reads the task's write log. Stop works at any time and wakes a waiting worker. The log keeps who asked, who decided and how it ended, without field contents, codes, passwords or query strings. Deleting a chat or an account deletes its write requests and log.
- api/console_browse_stream.php sends the write cards like the sign-in card; tools/ember_browse_worker.py gets its run key, clears earlier runs' requests at start and closes a task's requests at its end. tools/coreai_browse_write.py is the worker's half (the gate the actions of part 2 will use).
- Tests: the new scripts/browse-write-selftest.php checks the pure rules and the real endpoint against SQLite (refusals without migration, without CSRF, for another person's or another chat's task, without Research, for an ended task, without write scope, for an old or expired pause, for an expired request or one of another task or pause, for a request the card does not show, a decision that does not fit the request; then allow, confirm with the sealed code opened and only the hash stored, site gone, deny, stop from the card and at any time, the log through GET and a database error without details). The new scripts/browse-write-selftest.py checks the worker's rules (actions, fingerprint, card, answers, the same results as PHP) and the gate with the worker's real pause and a stand-in person: nobody answers, deny, allow (answers for another person, pause or request ignored), done, duplicate, changed page, wrong or late code, revoked site, another run, unclear on a timeout and never repeated, a failed action asked again, leaving the site, stop, the end of the task, a restart and a log without values; then a round trip through the real PHP endpoint. The new browser test scripts/browse-write-ui-selftest.cjs opens the real browser card: both cards, the request each answer sends, the double click, a forced early click, refusals, stop, closing, refreshing, every verb, English, day and night, phone and desktop (overflow, button size, contrast). scripts/ui-language-chat-selftest.cjs lists the new built texts with examples. All three run in both preflights (the Python test also in the browser worker), the required test list and CI. Mutation checks on the endpoint, the gate (run key, fingerprint, site check in the consuming update, the pause's sequence, card id and chat) and the cards (the one-second guard, fields as text, the untranslated mark, stop) fail them. Migration 066 and the gate's statements were run on MariaDB 10.11 (all 66 migrations, 066 twice). No assertion was removed. No installer, Modelfile or Ollama change.

## 0.8.93 - Sign-in, start and protocols pages in English, numeric dates

- In English, the sign-in page is translated: the card, the fields and buttons for signing in and creating an account, the second step (authenticator app, code by email, recovery code), signing in with a passkey, the security check before guest access and sign-up with its progress ("SECURITY CHECK 42 %"), guest access and every error. The texts the scripts build are translated when shown: the time guest access is possible again ("Possible again from 23:15."), how long an account waits after too many wrong passwords ("Please try again in 1 minute."), the attempts left after a wrong code ("2 attempts left.", "1 attempt left.") and the address a code went to ("Code sent to l***@example.test. It is valid for 10 minutes."). The start page shows its statuses in English, and the protocols page is English too (MISSION LOGS, LOADING ARCHIVE, NO LOGS YET, SESSION ID).
- Numeric dates are written the British way in English, day before month: "07.12.2026" is "07/12/2026", "8.12.2026, 21:06:15" is "08/12/2026, 21:06:15", "14:32, 07.12.26" is "14:32, 07/12/26", and "Uhr" after a time is dropped. This holds for a date on its own (the protocols page, a chat's time) and for a date inside a translated text ("Saved on 07/12/2026, 09:15."), on every page. Versions (0.8.92), figures (1.234.567), addresses (192.168.1.10) and dates that cannot be ones (32.12.2026, 07.13.2026) stay as they are; a year with two figures is only taken as a date after a day and a month with two figures each. The engine (js/coreui-ui-language.js) asks the language file which texts are dates (date for a date on its own, dates for a date inside a text); German stays as it is.
- The start page (index.html) showed none of its statuses, in either language: its script set the global variable status, which in a browser is window.status and keeps only a string. The script now runs in its own scope and shows every status, the first one ("TERRA-NET VERBINDUNG...") included, in the same time as before.
- Never translated: Mara's greeting on the sign-in page (js/coreui-login-stage.js writes it in the interface language; the span is marked data-no-translate) and the title of a chat on the protocols page (marked data-no-translate, so a chat called "Speichern" stays as written). The links to the privacy notice keep their own language. The notice that a session has ended (js/coreui-shell.js) and the HTTPS state in the sign-in console (js/coreui-login-stage.js) are written in each language by their scripts, as before.
- The note under General > Language says English covers every page of the interface, and that notifications and emails from the server follow.
- Add 54 English texts and 7 patterns to js/coreui-ui-lang-en.js (now 3810 texts and 589 patterns). Helpers: enDates (numeric dates inside a text) and enDate (a date on its own).
- Still German in English mode, following in later versions: notifications and emails sent by the server.
- Tests: the new offline test scripts/ui-language-login-selftest.cjs reads the bodies of login.html, index.html and protocols.html (56 texts) and their inline scripts with js/coreui-login-security.js, js/coreui-captcha.js, js/coreui-login-layout.js and js/coreui-login-stage.js (110 German texts); each one is English, or is part of a text built from parts and listed with examples of the whole text (9), or is written in each language by its script, with the English twin checked in the same file (5). It checks exact results, numeric dates on their own and inside a text, versions, figures and addresses kept, the number context, German staying German, the engine asking the language file for dates, the marks on Mara's greeting and on chat titles, and the start page script in its own scope. The new browser test scripts/ui-language-login-ui-selftest.cjs opens the real pages with a stand-in server in a de-DE browser with English as interface language: the start page with every status it shows, then the sign-in page with signing in, too many wrong passwords, a passkey that is not set up, the second step with attempts left and a code by email, the recovery code, creating an account with a security check the browser really solves, guest access with the time it is possible again and an ended session, then the protocols page with chats, without chats and without a connection. No German on the visible page, chosen texts word for word, every text a button, the error line or the start page shows for a moment in English, dates as 07/12/2026, 09:15:30, Mara's greeting in English and the chat titles "Einkaufsliste für Samstag und Wochenplan" and "Speichern" kept, and German again. It also switches each page to German and back: a text the same in both languages has to be a name, a version or a word the same in English, or the test fails. It found the start page that showed no status. The existing language tests expect English dates the British way now (ui-language-chat-ui, ui-language-core-ui, ui-language-settings, ui-language-settings-ui, ui-language-settings2, ui-language-admin, ui-language-admin-ui); their German expectations are unchanged. ui-language-settings-selftest.cjs and ui-language-settings-ui-selftest.cjs check the new language note. Both new tests run in both preflights, the required test list and CI. Mutation checks (removing a text such as "EINSATZ-PROTOKOLLE", the data-no-translate mark on a chat title or on Mara's greeting, date or dates in the language file, the start page showing its first status) fail them. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.92 - Admin Core in English

- In English, Admin Core is translated: the header and its navigation, Overview (with the figures and the signed-in account), Users (the list, plans, limits, an account's settings, its access to Cores and deleting it), Access and protection, Operation (the system notice, appearance and welcome, tools, storage, the external adapter, the free fallback search with Tavily and Ollama web search, sending email, the voice samples, the image samples, the image A/B test and removing CoreAI), Memory, Lore, Log and Audit. Status lines, errors with their codes, confirmations and the texts the scripts build (an account's plan, tools and limits, the state of the external adapter and what it still needs, the usage of the fallback search and Tavily's own answer, the SMTP state, a test run's summary and figures, the time a system notice has left) are translated when shown.
- The few texts js/admin.js kept in both languages itself (appearance preview, system notice state, signing everyone out) now come from the English file like every other text; "Classic: centred card, studio logo and original background." is written the British way.
- German figures are written the English way: "1.204 von 900 Anfragen in den letzten 31 Tagen" is "1,204 of 900 requests in the last 31 days", "1.234 s gesamt, Schritte 1.100 s" is "1,234 s in total, steps 1,100 s", "7,8 GB" is "7.8 GB". The figures of the voice and image samples and their table are marked data-ui-context="number". A date with time keeps its numbers and loses "Uhr" ("07.12.2026, 09:15").
- Never translated: account names, emails and the character name in the user list, the account name in the header, the names of Cores in an account's access list (" (external)" after them is translated), memory facts and their line, lore sources and texts, audit entries, the log lines (only "NO LOG LINES" in their place is translated), the owner's greeting in the appearance preview, the system notice in its preview and in the notice line on every page (js/coreui-shell.js), the reason an account is banned, and what a voice or image test run recorded: names of voices and models, licences, origins, notes, prompts, captions, files and the sentences spoken. The scripts mark them data-no-translate; an account called "Speichern" or a fact about "Löschen" stays as written. The commands that start a test run are marked translate="no".
- The phrase that confirms removing CoreAI stays COREAI ENTFERNEN in both languages, because the server compares it word for word; the English label says "TYPE COREAI ENTFERNEN TO CONFIRM".
- The SMTP form is marked data-ui-context="mail", so its labels are read as mail terms. The storage note writes "Benutzer &gt; Limits" in the page source; the page shows the same text as before.
- The note under General > Language says English covers the chat page, all of Settings and Admin Core.
- Add 443 English texts and 83 patterns to js/coreui-ui-lang-en.js (now 3756 texts and 582 patterns). Helpers for Admin Core: adminWhen (a date without "Uhr"), adminCount, adminMissing (what the external adapter still needs, joined with ", "), adminLabel, adminUsage, ADMIN_PREFIX (an error after what it is about, "Benutzer: csrf_failed") and ADMIN_TOOLS.
- Still German in English mode, following in later versions: parts of the sign-in page, the start page and the protocols page, notifications sent by the server (Web Push) and numeric dates.
- Tests: the new offline test scripts/ui-language-admin-selftest.cjs reads the whole body of admin/index.html (277 texts) and the 7 scripts behind it (491 German texts); each one is English, or is part of a text built from parts and listed with examples of the whole text (112), or is listed as never shown with its reason (10, for example the parts of element ids). It checks exact results, English figures and dates, the number and mail contexts, the marks on what people wrote and what a test run recorded, the log status, the commands, the notice line, the German confirmation phrase, German staying German and that js/admin.js keeps no texts of its own per language. The new browser test scripts/ui-language-admin-ui-selftest.cjs opens the real admin/index.html with a stand-in server in a de-DE browser with English as interface language, signed in as the owner, and visits Overview, Users (with an account's settings, its access to Cores and deleting it), Access and protection, Operation (with the samples, the fallback search, email, the A/B test and removing CoreAI), Memory, Lore, Log and Audit: no German left on the visible page, chosen texts word for word, the account "Speichern", the owner "jörg@example.test", the notice, the greeting, the fact, the ban reason and the test run's voices and sentences kept as written, and German again. It also switches each page to German and back: a text the same in both languages has to be a name or a word the same in English, or the test fails. During the work it found "ACTIVE: noch 4:05" (a general pattern for a label in capitals came first), the SMTP state taking the sentence after it, and a Tavily line in lowercase after a sentence; they are fixed. scripts/external-provider-ui-selftest.cjs checks the marked Core names; scripts/tts-spike-store-selftest.php and scripts/image-spike-store-selftest.php check the translate="no" commands. scripts/external-provider-ui-selftest.cjs and scripts/admin-mail-ui-selftest.cjs now open a German browser, because they check German texts. scripts/ui-language-work-selftest.cjs keeps its check against half-English texts with another unknown sentence, because Admin Core now knows "Alle Konten nutzen ihre lokalen Cores."; it also checks that this text is all English now. Both new tests run in both preflights, the required test list and CI. Mutation checks (removing a text such as "AKTUALISIEREN", the data-no-translate mark on an account name, a memory fact or a spoken sentence, the mark on the notice line, the mail context, translate="no" on a command) fail them. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.91 - Off and Normal for Cores without named thinking levels

- Keep the composer thinking slider movable when the selected Core reports no named effort levels. Offer exactly Off and Normal with muted styling, a visible thumb and the actual saved account state.
- Save both binary choices through the existing per-account thinking API. Keep the saved named effort for later Core changes; binary interaction does not require the optional General schema or invent effort levels. A capability lookup failure leaves the existing account switch usable when account settings are already loaded.
- Cover mobile touch, desktop pointer, keyboard, CSRF writes, reload persistence, failed-save rollback, language changes and switching back to a named-effort Core. Retain the named slider's ordering, preview, separate factory reset and authorization paths.

## 0.8.90 - Standalone chat GGUF selection and local Ollama failure diagnosis

- Exclude known DFlash/DFlash2 draft files, multimodal projectors, MTP companion heads, tokenizers and importance matrices from standalone Hugging Face chat installation. Keep valid main models with MTP branding and existing installed identifiers. Revalidate installation eligibility against stale detail metadata.
- Classify bounded local Ollama errors for unsupported architectures/thinking, missing model files or tensors, insufficient memory, load failures and stopped runners. Parse pretty-printed HTTP error envelopes as well as NDJSON errors, preserve the code and validated installed runtime version in synchronous/streamed work details and add fixed guidance to the refusal message. Raw service text, paths and secrets never become chat diagnostics. Requests are not automatically repeated.
- Explain a provider refusal accurately in the work view instead of promising a tool fallback. Keep German/English wording, both preflights and unconditional CI coverage synchronized. No model replacement, Modelfile change, Ollama upgrade, model download or image-generation change.

## 0.8.89 - Settings in English, part 2

- In English, the rest of Settings is translated: Security and sign-in (with passkeys, the authenticator app and the sign-in history), the skill lists and the skill editor under Skills (your own skills, the built-in catalog, shared skills, the editor with its companion files, the history of a skill with its revisions and the comparison, import and export), Archived chats, Voice (with the word list for voice input), Storage (with the file list), Pets (with the library and the credits), Keyboard, Usage (overview, analytics and the chat list), Data controls (with the AI origin check), Passwords (saved website logins and password managers) and the planned pages (Teams, Plugins, Cloud computer, Code review). Status lines, errors with their codes, confirmations and the texts the scripts build (skill details and revisions, a passkey's dates, the sign-in history, storage sizes, usage figures and limits, archive and delete notes) are translated when shown. Settings is now English from start to end.
- German figures and dates are written the English way: "6,34 GB von 20 GB verwendet" is "6.34 GB of 20 GB used", "12 Tsd." is "12k", "3. Dezember 2026" is "3 December 2026", and a range of days in the token history reads "1-7 Dec 2026". The usage page is marked data-ui-context="number", so its figures on their own are English too. One call, one use and one token are no longer "1 calls", "1 uses" and "1 tokens"; "7 T" and "30 T" are "7 d" and "30 d".
- Never translated: the title, identifier, description and file paths of a skill, the built-in skill catalog (it is what Mara reads and what the search looks through), the name of the person who shared a skill or made a revision, a file note of a revision, a chat title (archive, usage), a file name, project and chat in Storage, a pet's name and its credits, the name of a passkey (also in the sign-in history), a website, an account name and the name of a password manager. The scripts mark them data-no-translate; a skill called "Speichern" or a chat called "Einstellungen" stays as written. The server's own words ("Inhaber", "du", "ein gelöschtes Konto", "Neuer Chat") are translated.
- The chat draft of "Create your own pet" is written in the interface language; what is then written in the chat field stays as it is.
- In German, the data controls now say "1 Chat ist aktiv. Du kannst ihn im Archiv wiederherstellen." (before: "1 Chat sind aktiv").
- The note under General > Language says English covers the chat page and all of Settings.
- Add 672 English texts and 117 patterns to js/coreui-ui-lang-en.js (now 3311 texts and 499 patterns). Skill priorities in a line are lowercase ("high priority"); "Eingabefeld fokussieren" (Keyboard) is "Focus the message field"; a path error with a code in brackets keeps the code.
- Still German in English mode, following in later versions: Admin Core (including the image A/B test and image samples), parts of the sign-in page, the start page and the protocols page, notifications sent by the server (Web Push) and numeric dates.
- Tests: the new offline test scripts/ui-language-settings2-selftest.cjs reads settings.html from Security on (307 texts) and the 13 scripts behind it (746 German texts); each one is English, or is part of a text built from parts and listed with examples of the whole text (136), or is listed as never shown with its reason (4, for example key names compared with the keyboard). It checks the tool names and revision kinds of the skill server, exact results, English figures and dates, the number context, the singular forms, the pet draft, what people wrote kept, German staying German and the marks in the code. The German finder of all four language tests now also catches verbs in -ieren ("fokussieren"), and the new test also takes a figure with "T" for days ("7 T") as German. The new browser test scripts/ui-language-settings2-ui-selftest.cjs opens the real settings.html with a stand-in server in a de-DE browser with English as interface language and visits Security with its passkeys and history, Skills with a skill and its history, Archived chats, Voice, Storage with its files, Pets, Keyboard, Usage with analytics, Data controls and Passwords: no German left on the visible page, chosen texts word for word, the skill "Speichern", the chat "Einstellungen", the passkey "Arbeit", the person "Jörg" and the file "auswertung-märz.pdf" kept as written, and German again. It also switches each page to German and back: a text the same in both languages has to be a name or a word the same in English, or the test fails. It found "Eingabefeld fokussieren", "7 T" and "30 T", "1 Chat sind aktiv" and the singular forms, which are fixed. scripts/voice-terms-ui-selftest.cjs now opens a German browser, because it checks German texts. Both new tests run in both preflights, the required test list and CI. Mutation checks (removing a text such as "7 T" or "Eingabefeld fokussieren", the number context, a data-no-translate mark on a skill title, a person, a file, a passkey, a chat or a pet, the singular, the pet draft, the German "1 Chat ist aktiv") fail them; "Eingabefeld fokussieren" comes from js/coreui-shortcuts.js and is caught by scripts/ui-language-chat-selftest.cjs. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.88 - Settings in English, part 1

- In English, the first part of Settings is translated: the header, the category list with its search and groups, and the pages General, Appearance, Profile (with the overview of figures, the activity grid, what Mara made, top tools and insights), AI profile (with the context window and its memory estimates), Personalization (with the memory summary dialog, reference photos and custom instructions), Knowledge, Skills (the page; its lists and the skill editor are not yet), Memory, Account (with the plan page and every plan), System (with the CoreAI Update card) and Notifications, the crop window and the footer. Status lines, errors with their codes, confirmations and the texts the scripts build (the context window line, the plan's tools and limits, devices, memory and source details, the profile figures and the day tooltips) are translated when shown; the settings page header reads "TERRAN SYSTEM CONFIGURATION".
- German figures are written the English way: "32.768 Tokens" is "32,768 tokens", "18,5 GB" is "18.5 GB", "2,1 Mrd." is "2.1 bn". A figure on its own (the insights and tool counts of the profile overview) is changed only inside an element marked data-ui-context="number", so addresses and versions elsewhere stay as they are. One message or one token is no longer "1 messages".
- Never translated: your name, username and email, Mara's name, the Core's name, memory facts, the title of the chat a memory comes from, knowledge source titles and the chosen file name, Mara's memory summary, the name of a file she made and the Core tier names ("TCI Core Schnell"), as on the Core windows. settings.js, js/coreui-account-settings.js, js/coreui-profile-stats.js and settings.html mark them data-no-translate; a name that is also a word of the interface ("Hell", "Einstellungen") stays as written, while the German default texts shown when nothing is set are translated.
- The title of the chat a memory comes from now stands in a q element, so the browser sets the quotation marks of the interface language („Titel“ in German, “Title” in English).
- The note under AI profile > Language says that the language of buttons and menus is chosen under General (before: buttons and menus stay German for now). The note under General > Language says English covers the chat page and the first settings pages.
- A plan tool the language file does not know no longer reads "undefined" in the line about tools switched off on the server; the line then stays as it is.
- Add 643 English texts and 59 patterns to js/coreui-ui-lang-en.js (now 2639 texts and 382 patterns).
- Still German in English mode, following in later versions: the skill lists and the skill editor under Skills, the Settings pages from Security on (Security and sign-in, Archived chats, Voice, Storage, Pets, Keyboard, Usage, Data controls, Passwords and the planned pages), Admin Core (including the image A/B test and image samples), parts of the sign-in page, the start page and the protocols page, notifications sent by the server (Web Push) and numeric dates.
- Tests: the new offline test scripts/ui-language-settings-selftest.cjs reads settings.html up to Notifications (506 texts) and the 11 scripts behind it (521 German texts); each one is English, or is part of a text built from parts and listed with examples of the whole text (135), or is listed as never shown with its reason (10, for example the option values sent to the server and the view names). Its German finder now also catches labels in capitals ("PROFILFEHLER:"), single words and short forms ("Mo.", "Std."). It checks the plan and server texts of api/account_page_store.php and api/usage_store.php, exact results, English figures, the number context, what people wrote kept, German staying German and the marks in the code. The new browser test scripts/ui-language-settings-ui-selftest.cjs opens the real settings.html with a stand-in server in a de-DE browser with English as interface language and visits General, Appearance, Profile, AI profile, Personalization with the summary, Knowledge, Memory, Account with the plan, System and Notifications: no German left on the visible page, chosen texts word for word, the day tooltips and figures in English, the name "Hell", the fact "Abbrechen", the source "Einstellungen", the chat "Speichern" and Mara's German summary kept as written, and German again. It found the plan line with "undefined" and "1 messages", which are fixed. scripts/settings-tabs-ui-selftest.cjs and scripts/account-language-selftest.php check the new chat title element and the new note. scripts/appearance-ui-selftest.cjs and scripts/admin-websearch-ui-selftest.cjs now open a German browser, because they check German texts. Both new tests run in both preflights, the required test list and CI. Mutation checks (removing a text, the number context, a data-no-translate mark on the name or the chat title, the old note) fail them. All 102 node, PHP and Python selftests of the full run pass (four of them after the fixes above, run again on their own). After the merge with main 0.8.87 the run of 105 selftests (main's thinking slider and origin tests included) passes, except scripts/content-origin-selftest.py: with the pinned c2pa SDK 16 of its 17 tests pass here; the one that starts the interpreter as UID 33 needs the PHP container, as in CI. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.87 - Thinking slider and public uncensored Magic 4B

- Replace the composer thinking pills with a native, keyboard-accessible slider. Only the active Core's reported named levels appear, ordered from low to max, alongside the existing Off choice. Core factory default is a separate reset. Cores without named effort levels display Normal with a locked, muted slider. Dragging previews; committing saves through the existing account/CSRF APIs, and failures restore the saved state. No model or Modelfile defaults are rewritten.
- Sort declared levels in the backend too and expose a factory level only when explicitly declared and supported. Preserve translated range descriptions, including switching languages. Cover mobile/desktop keyboard interaction, persistence, rollback, defaults and disabled controls in a real browser.
- Prepare fresh Magic 4B installs from the pinned public bartowski/mlabonne Qwen3-4B-abliterated Q8_0 file, without an HF account or token. Retain verified legacy Ponpoke installs, the 4B diffusion model, the VAE, Q8 precision, 9B routing and individual licence gates. Reject changed source metadata and retain the actual encoder identity and licence in image provenance and safe diagnostics.
- A/B diagnostics explicitly request Standard versus Magic and retain the actual encoder identifier. The visible comparison labels describe Magic. Register the affected tests in both preflights and CI.

## 0.8.86 - Restore image finalisation with the persistent signing identity

- Give PHP a dedicated writable bind mount for `var/content-origin`. The application source remains read-only. Without this mount, a completed image could not receive its mandatory provenance signature and was withheld with `image_failed`.
- Both installers and both preflights now sign and verify a synthetic image as the PHP service account, using the installed runtime and persistent installation identity. A missing runtime or unwritable identity blocks acceptance with actionable English diagnostics. Offline fixtures retain their separate temporary keys.
- Isolate the free-search encryption self-test from an installed server password. Its fixed Python ciphertext now uses the matching test constant before configuration loads. A packaged-installation regression reproduces the original failure with a different local password and verifies the configuration remains untouched. Production key derivation and stored credentials are unchanged.
- Keep the backend pipeline regression offline: ordinary search through its loopback stand-in replaces a weather query that triggered external geocoding. The offline CI suite refuses external proxy traffic while retaining local test servers and all existing assertions.
- Add a deployment regression using the resolved Compose mounts and the built PHP image: missing/read-only identity mounts fail, UID 33 signs successfully, keys remain mode 0600, and recreating the container preserves the identity. Cover runtime checks, missing Python and unwritable directories in the real SDK suite. No signing bypass, model change or UI-language rollback.

## 0.8.85 - The chat page and the project file editor in English

- In English, the project file editor is translated: the file list and search, a file with its history and a comparison, saving, renaming, deleting and restoring, the preview, commands with their output and the environment line, running processes, versions with working states, a version and what it changed, and merging with its conflicts and resolutions, including every dialog. The editor uses its own words: "Sichern" is Commit (only here, through data-ui-context="files"; in the update window it stays Back up), a working state is a branch, a "Stand" is a revision, "Zusammenführen" is Merge. German numbers are written the English way (12.4 KB, 3.4 s).
- Never translated in the editor: file and folder names, paths, commands, the output of commands and processes, code lines, version descriptions and branch names. js/coreui-project-files.js marks them data-no-translate; a branch called "Verlauf" stays "Verlauf". Sentences around a name keep it as written ("Merge “neue-übersicht” into “main”"). The answer the editor sends to a preview page's own code stays as it is.
- The rest of the chat page: the copy button of code blocks in Mara's answers (COPY, COPIED, Copy code) is translated when it is drawn, because the answer around it is never translated; the "3 more" chip of the research activity; the browser notification "Mara answered" and "Your answer is ready."; the suggested project name "Mara project" when files move into a project; "Finished image 2", "Chat actions: …", the project plan state "final", "Mara is working. Jump to the current progress"; the full storage note writes its sizes the English way. "Vorschau von" is "Preview of", no longer "Preview by".
- A text with line breaks is first matched as written, so the prompt "Add the chat to a project" keeps its numbered list in English (before, the line breaks were joined and the prompt stayed German).
- Add 197 English texts and 59 patterns to js/coreui-ui-lang-en.js (now 1990 texts and 323 patterns).
- Still German in English mode, following in later versions: most of Settings and Admin Core (including the image A/B test and image samples), parts of the sign-in page, the start page and the protocols page, notifications sent by the server (Web Push) and numeric dates.
- Tests: the new offline test scripts/ui-language-chat-selftest.cjs collects every German text in the 33 scripts of the chat page (1195 texts); each one is English, or is part of a text built from parts and listed with examples of the whole text (179), or is listed as never shown with its reason (12, for example file names for saving a picture, the command /bild, codes, the font list). It also checks exact results, Commit only in the files, what people wrote kept, German staying German and the marks in the code (data-ui-context, data-no-translate, the copy button, the notification, the shell's own English text). The new browser test scripts/ui-language-chat-ui-selftest.cjs opens the real editor with a stand-in server in a de-DE browser with English as interface language and compares every text of each view in English and German; it checks Commit, the kept names, paths, commands, output and code, an English dialog and German again. Both run in both preflights, the required test list and CI. Mutation checks (removing a text, the files context, a data-no-translate mark, the line break rule, the copy button or notification translation, the research chip) fail them. All 98 existing node selftests pass. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.84 - Core install, Core library, update window and image editor in English

- In English, the Core windows are translated: installing a Core with its hardware check (memory, processor, disk space, speed and the Ollama, Quantum Gen Engine and image engine rows), the verdict, the progress and the notes below it; Manage Cores with its tiers, second names, variants, removal, pGen Engine choice, automatic and manual Core updates with their results and the optional Ollama connection; the Core licence window; the Core library with its search, a Core's variants, installing and the list of installed Cores; the image viewer and the image editor (tools, shapes, colours, output size, notes and errors).
- The update window and the CoreAI Update card under Settings > System are English too: the offer of a new version, "Later", the failure view, the wait for the restart with its steps (Back up, Download, Install, Restart) and the card's state, hints and buttons. The host updater's own steps and messages are English already and stay as they are.
- Never translated: the FLUX licence text itself and the change notes of an update (they stay as written, even where they hold words the interface knows), Core, model and tier names, versions, and what Ollama and Hugging Face write about a Core. Sizes are written the English way (9.6 GB instead of 9,6 GB). Server messages stay German in PHP and are translated only when shown.
- Words with two meanings: an element can name a context (data-ui-context), and the language file can hold a text for that context. "Wiederholen" is Retry in the update window and Redo in the image editor; "Sichern", "Laden" and "Neustart" have their update meaning (Back up, Download, Restart) only in the update window, so "Sichern" (Commit) in the project files is not touched.
- The licence block is a pre, whose content is never translated. While it shows CoreAI's own status line ("Lädt die Lizenz …", "Original-Lizenztext nicht verfügbar.") it is marked data-ui-status and translated; once the licence text is in, the mark goes and the text is shown as written.
- Add 337 English texts and 70 patterns to js/coreui-ui-lang-en.js (now 1793 texts and 264 patterns). The progress of a Core update ("TCI Core Normal (2 of 3): Downloading …") is matched before a result line; an update summary whose second sentence starts with a number ("3 Stufen … 2 Stufen schlug fehl.") is translated as a whole.
- Still German in English mode, following in later versions: the project file editor, most of Settings and Admin Core (including the image A/B test and image samples), parts of the sign-in page and numeric dates.
- Tests: the new offline test scripts/ui-language-core-selftest.cjs collects every German text in the Core install, Core library, update, image editor and image viewer scripts and in the server files whose messages they show (482 texts in 13 files); each one is English, or is part of a text built from parts and listed with examples of the whole text (84), or is listed as never shown (the edit instruction sent to the image Core, file names). It also checks the hardware row labels, exact results, the two meanings, the host updater's English kept, German staying German and the marks the windows set. The new browser test scripts/ui-language-core-ui-selftest.cjs draws these windows with their real markup and a stand-in server and compares every text in English and German: a text that reads the same in both is German left over unless it is a name, a number or a word both languages share; it checks the licence text and the change notes untouched, Retry and Redo, and switching back. The browser test and a wider scan of the scripts found nine labels of the image viewer and editor without an English text (for example "Bildbetrachter", "Vollbildmodus", "Zoom 56 Prozent, umschalten"); they are added, and the offline test now knows their words. scripts/update-ui-selftest.cjs now opens a German browser, because it checks the German texts of the update window. Both new tests run in both preflights, the required test list and CI. Mutation checks (removing a text, the update context, the notes skip, the licence status mark or translating every pre) fail them. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.83 - Work steps in English

- In English, the work steps of an answer are translated: step titles, the notes below them, the counters (steps, tools, errors, time), the live line while Mara works ("I am painting · Step 2 of 4 · 30 sec · 3k tokens"), the task list of project files, the web list (search hits, visited pages), the labels of a step's details and their headings. Step titles stay stored in German; they are translated only when shown, so older answers show English as well and switching back to German restores every German text.
- Never translated in the work steps: Mara's own notes (her public progress text), web page titles and addresses, file names, the search words or other names inside a server note ("I am looking in the archive for: Quartalsbericht Köln") and the values in a step's details (Core name, reasons, codes).
- A note typed in while Mara works shows English from its first letter; once it is complete, the German source text goes back into the page and the interface language shows it, so switching the language works on typed notes too. Mara's own notes are typed as she wrote them.
- Add 454 English texts and 69 patterns to js/coreui-ui-lang-en.js (now 1456 texts and 194 patterns): every step title the server, the browser worker and the chat store, titles built with numbers or names, image phases and failures, storage causes, web search notes with blocked engines, edit failure reasons, tool names in "Step N of M", counter and live-line texts. A text of several sentences is translated sentence by sentence, only when every sentence has an English text (otherwise it stays German rather than half English); "X von Y" is no longer read across sentences or parts joined by " · ".
- The Browser Research failure note the chat writes itself is marked as a server note, so it is translated like the other browser steps.
- Still German in English mode, following in later versions: details of Core install, library, update and image editor, the project file editor, most of Settings and Admin Core, parts of the sign-in page and numeric dates.
- Tests: the new offline test scripts/ui-language-work-selftest.cjs collects every step title from the record calls in api/*.php (254 titles, at least 150 calls; a title built in a new way needs known examples), the agent loop, image and browser titles, builds 17706 notes from every state and detail and checks that each is English, that names, files and searches are kept, that German stays German and unknown sentences stay as they are, and the engine's skip zones. The new browser test scripts/ui-language-work-ui-selftest.cjs draws a saved and a live work view in English and checks titles, notes, counters, the live line and labels, kept own notes, page titles, file names and detail values, typed notes English from the first letter, and German again. Both run in both preflights, the required test list and CI. Mutation checks (no protection for own notes, no skip of detail values or page titles, typing without translation) fail them. All 96 node selftests pass, the existing ones unchanged. No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.82 - English chat page, interface translation engine, empty answers after tool steps

- Rewrite the interface translation in js/coreui-ui-language.js. German stays the source text; a language file registers itself with exact texts and patterns for texts with numbers or names. Translated are the page text and the placeholder, title and aria-label attributes, everything the page draws or changes later (a watcher runs only while a language other than German is shown) and the messages of the browser's own alert, confirm and prompt boxes; the default text of a prompt stays.
- Never translated: messages, Mara's answers and thinking, Deep Research content, chat, project and file names, the title of an open chat, code, input fields and typed text, and anything marked translate="no".
- Add js/coreui-ui-lang-en.js with 1002 English texts and 125 patterns for the chat page: side bar, start screen, projects, input row, Core menu, chat menu and its dialogs, voice, chat lock, images, Deep Research, Skills, created files, errors and notices. The older Settings and sign-in English texts moved into this file. All six pages load it before the translation engine.
- Automatic interface language: a German browser gets German, a browser language with a CoreAI language file gets that language, every other browser gets English. Before, only English browsers got English and all others German.
- Typed confirmation words accept the word shown: deleting a chat in the side bar or in a project and Settings > Data controls > Delete all chats accept DELETE in English and LÖSCHEN as before. The Data controls dialog reads "Type DELETE to confirm." in English. The feedback notice no longer decides by reading its own text.
- Empty answer after a tool step in an ordinary chat: with an external Core (gpt-6-luna), a web search and further tool steps, the Core's answer after the tools came back as HTTP 200, "stop", 235 output tokens and no text, and the run ended with "Keine auswertbare Core-Antwort". Project runs already asked again in this case; ordinary chats stopped without a word. Now a completed, successful but blank external answer after a tool step is asked for once more with the results still in the prompt and a short note; no tool runs again. A second blank answer, a local Core, a refused, throttled or filtered call end the run as before, now with "Core-Folgeantwort nach Werkzeugschritt fehlt", the step and how the call ended.
- The details of "Keine auswertbare Core-Antwort" mixed two calls after tool steps: tokens and end reason of the last call, but the text length of the first reply (the 95 characters of a search marker), so the empty answer looked as if it had text. They now show the last call's own text and thinking lengths, and the first reply as "Erste Antwort (Zeichen)". Every "Modellantwort erhalten" step shows its text length too.
- Still German in English mode, following in later versions: the work timeline and its step titles, details of Core install, library, update and image editor, the project file editor, most of Settings and Admin Core, parts of the sign-in page and numeric dates.
- Tests: scripts/ui-language-selftest.cjs rewritten (engine, patterns, browser boxes, browser detection, every app.html text and label covered, no duplicate keys or German letters in the English file, load order, confirmation words). New browser test scripts/ui-language-en-ui-selftest.cjs (both preflights, CI) boots the whole chat page in English and checks untouched messages and titles, later texts, browser boxes, switching back to German and browser detection. settings-tabs and voice-samples browser tests now open a German browser explicitly, because they check German texts; the header stand-in of scripts/stabilize-frontend-selftest.cjs got setAttribute and removeAttribute. The agent loop test covers the plain-chat retry (once, results kept, no tool replayed), a second blank answer and no retry for a local Core, HTTP 429, a filter or an unknown status; mutation checks fail it. The backend stabilisation test covers the text lengths of a call and the new diagnosis fields, the failed-run browser test the label "Erste Antwort (Zeichen)". No assertion was removed. No migration, installer, Modelfile or Ollama change.

## 0.8.81 - Operator-specific privacy notice foundation

- Add a public, read-only German/English privacy page linked from sign-in and Settings, with separate deployment text and technical product information.
- Operators configure public plain-text notices locally; no studio-controller default and no claim that an unconfigured notice is complete. Escape operator content, omit session/database access and reject write methods.
- Register the renderer self-test and both web-server routes in Compose/Native preflight and CI. Provide an operator inventory guide. Deployment-specific legal review, full data lifecycle verification and target-host acceptance remain open (#452, #453).

## 0.8.80 - Preflight test fixtures repaired, search fallback checks name their reason

- Repair two host preflight self-tests that failed since earlier releases while the product code was correct: scripts/python-input-selftest.py now gives its temporary project root the VERSION file that the worker's output finaliser reads since 0.8.78, and scripts/stabilize-frontend-selftest.cjs provides rotateWelcomeSuggestions, which the draft chat calls since 0.8.64. No assertion was removed.
- Free fallback search: when Check connection fails, Admin Core names the reason (the service's HTTP status, no answer in time, a DNS, connection or TLS error) and says whether the request was counted. The previous text claimed that nothing changed although an Ollama check counts. Only a plain code leaves the server, never the key.
- Free fallback search: a service that answers HTTP 402 Payment Required is paused for 24 hours. On the host, Ollama's web search answered 402 for every request: the ollama.com account has no free web search allowance (left). Before, CoreAI did not pause on 402 and asked again at every search; now Check connection says that the service asks for payment, that CoreAI never pays and asks again after a day. Tavily and Ollama, PHP and the browser worker behave the same.
- External Core: an OpenAI refusal (no content, the text in the `refusal` field) was read as an empty answer, so the chat only showed "Keine auswertbare Core-Antwort". The refusal text is now the answer, streamed and not streamed.
- A failed answer in a plain chat no longer claims that "Der Projektauftrag ist nicht abgeschlossen"; it says that the reason is in the work view above. Project chats and project runs keep the old text.
- A failed run without a saved answer vanished from the chat after a reload: the history only loaded work steps of saved answers, so the question stood alone and the diagnostics of "Keine auswertbare Core-Antwort" were out of reach. The history now sends, for each question without a saved answer, its latest failed or broken-off run with its work steps (`coreui_work_failed_turns`, read only, scoped by account, session, turn and exact run key), and the chat draws them below the question with the failure text. The live failure keeps the run on the question, so a redraw shows it as well.
- The RAG-Lite note appeared twice in one answer, because a turn with a tool step builds its prompt twice. The same lookup is now one step per turn; a different result or the next turn is still recorded.
- The Ollama check waits up to 20 seconds instead of 12, because a web search with page content can take longer than a Tavily usage query.
- Tests: the PHP provider test covers the reasons, the counted flag, the 20-second wait and that no key appears in a failed answer; the browser test checks the exact texts for HTTP 502, HTTP 402 and a timeout; PHP and Python tests check the 24-hour pause on 402 and that the service is not asked during it. The external adapter test covers a refusal (streamed and not), the RAG-Lite test two prompt builds of one turn, the work view test the failure text of a plain chat. The new browser test scripts/failed-turn-history-ui-selftest.cjs (both preflights, CI) draws a failed run below its question with the real timeline and its diagnostics; the history query was checked on MariaDB 10.11.

## 0.8.79 - Free fallback web search with hard limits (Tavily free plan, Ollama web search)

- Add two optional free fallbacks after SearXNG and before Wikipedia: Tavily with its free plan and Ollama's web search with the API key of a free ollama.com account. Chat web search, Browser Research and Deep Research ask Tavily first, then Ollama, when SearXNG finds nothing, is refused or cannot be reached. Both are off until the owner saves a key and switches them on.
- Keep them free: each service has a hard limit for a rolling 31 days (Tavily 900 by default, at most 1000, the free plan's monthly credits; Ollama 300 by default, at most 1000). Every request is counted in the existing stu_app_settings table before it is sent and never refunded; PHP and the browser worker share the counter through compare-and-swap updates. Repeat searches from the cache are not counted.
- Send only cheap requests: Tavily basic search (one credit), at most 10 results, no answer, raw content, images or favicons; only the search words leave the server.
- Refuse paid use: a Tavily key is checked through Tavily's usage endpoint at save (no credit); a rejected key or an account with pay-as-you-go is refused. Pauses on 401/403 (until a new key), 432 (24 hours), 433 (until a new key or a check without pay-as-you-go) and 429 (Retry-After, 30 seconds to 1 hour).
- Add the owner-only card Admin Core > Betrieb > Kostenlose Ausweichsuche (enable, key, limit, save, check connection, remove key, usage and pause status). Keys are sealed with the server secret, never shown again, never in Mara's context, logs or the audit; requests carry the CSRF token.
- Deep Research asks the fallbacks only when SearXNG cannot be reached, at most 6 times per run (STU_DEEP_RESEARCH_FREE_FALLBACKS, 0 to 50). The news check and the preflight search probe never use them. The work timeline names the service that answered.
- Add PHP, Python and browser self-tests (keys sealed in one language open in the other), register them in both preflights, the browser worker checks and CI. No migration, installer, Modelfile or Ollama change.
- Repair the Admin Core settings browser test that both preflights run: its stand-in server now answers the owner appearance request reloaded since 0.8.64 (an empty answer had replaced the deletion message with an error), and the logout step waits for exactly its own message instead of the password message before it.
- Make the update window browser test that both preflights run deterministic: after "done" the page reloads 1.2 s later, and the fixed 3.1 s clock step could run past that reload depending on the poll timer, so the test failed on 0.8.78 as well. It now steps in 100 ms until the restart message shows; the same assertions stay.

## 0.8.78 - Signed output provenance and private origin verification


- Sign finished image PNGs, newly cached WAV speech/previews and supported generated media with the pinned CAI C2PA SDK.
- Preserve source credentials from verified current-turn uploads and existing marked assets without adding private prompt/account fields or new thumbnails.
- Add documented signed receipts to research/chat Markdown and DOCX exports; preserve original text, PCM and executable source content.
- Finalise supported Python artifacts before recording their durable hashes. Keep unchanged known uploads exact and withhold failed required signing.
- Add private file inspection with downloadable results, exact own-image recovery after metadata removal and exact own-reply history matching. Keep foreign/locked/deleted content inaccessible and distinguish matches from signatures and authorship.
- Identify AI interaction in chat and live voice. Retain the existing optional lower-left 50% visible caption and context-dependent disclosure policy.
- Install the provenance runtime for Compose and Native, retain per-installation keys privately, synchronise both preflights and exercise real signatures/tampering, formats, privacy, ownership and mobile flows.
- Document default self-signed identity, optional configured certificate/timestamp service and remaining coverage/robustness limits. No whole-product legal certification or target-host acceptance is asserted.

## 0.8.77 - Limit visible AI captions to confirmed disclosure duties

- Separate image manipulation from legal disclosure: ordinary direct-chat edits, the editor, photo realism and prompt keywords no longer automatically force a visible AI caption. Preserve generated/modified IPTC/XMP provenance in all saved outputs.
- Default the image tool and editor to provenance only. A typed, stored confirmed-duty selection enables the visible caption for an assessed disclosure case; editing still requires the account's actual current-turn reference. Retain legacy intent parsing without treating an old realistic-style choice as evidence of a legal obligation. Usage, audience and context remain the publisher's assessment under Article 50, rather than a blanket prompt classifier.
- Replace bitmap lettering and nearest-neighbour scaling with supersampled TrueType text using the already shipped Rajdhani font. Apply 50% opacity once to the entire lower-left caption, including text and plate; preserve antialias coverage and expose its separate opacity in provenance. Required rendering/font failures remain blocking.
- Keep the editor image from shrinking into a clipped strip when the contextual help needs more room; reopen at the top of its scroll area. Verify annotation, undo/redo and reference handoff in the mobile browser test.
- Test caption opacity/antialiasing and actual composited/saved pixels at both supported resolutions, provenance-only edits, explicit required captions, legacy/keyword negative cases, missing fonts, account isolation, and composer/editor persistence. Both preflights require the renderer and retain the real image/composer tests.

## 0.8.76 - Cover direct-chat image edits and style system e-mails

- Recognize clear content-edit requests with an owned current-turn image in chat, including removing an object, alongside the image editor. Preserve structured edit/depiction intent through sending, history and message editing; identity/style references alone remain new-image generation.
- Render compact, readable KI GENERIERT / KI BEARBEITET text at the lower left, separate from the existing lower-right STU logo. Add deceptive-realistic/creative depiction choices to the image tool and editor. Keep actual modified provenance even when a creative edit has no visible disclosure. These defaults are not automatic legal certification or a universal deepfake classifier.
- Save the disclosure in actual PNG pixels and IPTC/XMP metadata for viewing and downloading. Withhold an output if required visible disclosure or provenance cannot be embedded; preserve account isolation and the existing serial generation queue.
- Apply the STU corporate mail layout in CoreAI blue/gold centrally to system mail, including the owner test. Deliver HTML plus exact plain text and an embedded local logo; escape content and preserve security codes/URLs without remote image loading or copying private company contact details.
- Exercise actual PNG exports at 512/1024 pixels, missing-renderer/provenance failures, editor and composer mobile interactions, real local SMTP delivery, TLS rejection and an independent MIME decoder. Both deployment preflights retain their real image/composer/mail tests; the independent MIME parser is an additional CI-only test, requiring no host PHP outside Compose.

## 0.8.75 - Keep installed preflight independent of repository CI metadata

- Separate installed runtime verification from repository-only workflow checks. Ordinary Compose/Native preflights keep validating required runtime files and registrations without reading `.github`, which the installer intentionally excludes.
- Require the explicit `--ci` profile in CI. A missing or unreadable workflow, omitted consumer test, missing audio tooling or removed package regression remains a blocking CI error with a controlled diagnostic.
- Add an installation-export regression built from tracked source files and the actual `setup.sh` exclusion rules. Run the shipped contract and all five repaired PHP consumers from its extracted layout without Git/CI metadata, including real ffmpeg audio/video fixtures.
- Verify negative cases for missing CI workflows/executions/tooling, missing runtime tests and accidentally enabling CI-only verification in either shipping preflight. Existing failure exits and runtime/CI release gates remain active.

## 0.8.74 - Repair context-consumer preflight regressions

- Fix audio/video preparation and the agent loop to test the availability of the planning-budget helper they actually call, avoiding undefined-function failures when only the older context metadata helper is available.
- Bring audio, compaction and loop test fixtures onto the planning-budget contract while preserving legacy-helper compatibility, small-window limits, reread protection and unknown actual-capacity semantics. Exercise real ffmpeg audio/video preparation.
- Keep feedback routing assertions focused on actual generations while separately auditing metadata requests and preventing external-key leakage to local routes. Preserve exact timing assertions and verify the current per-call Core/provider/context metadata in synchronous and streamed work records.
- Run all five previously missed consumer regressions in unconditional CI, install ffmpeg there, and enforce their registration in CI and both release preflights. Voice failures retain stderr and the real exit status instead of a generic empty diagnostic.

## 0.8.73 - Shared browser and research job receipts

- Bind newly queued console Browser Research and Deep Research jobs to the original owned task, a unique action claim and immutable dispatch digests (migration 065). Producer job creation and journal registration commit together; the same intent cannot create another claim by changing its Core or job ID.
- Keep a saved Deep Research plan in waiting state while the worker runs, with other chat work available. Confirm completion from actual document-read digests and the exact persisted report, including research citation records; model prose and a bare worker DONE are insufficient.
- Reconcile worker completion through a CLI-only notification and the existing scoped return/status routes. A lost notification, duplicate callback or early worker result never replays a tool or advances a checkpoint twice.
- Forward owner cancellation to its producer job, prevent late research success from overriding it, and reject changed source/dispatch scope, foreign artifacts, missing reads/citations and unfinished registered goals.
- Extend real SQLite, production worker-method and Playwright regression tests, CI and both preflights. Full semantic coverage, autonomous continuation of remaining obligations, remaining adapters and host crash/provider acceptance in #374 remain open.

## 0.8.72 - Durable verification goals and typed receipts

- Add an immutable, owner/session/run-scoped goal/dependency manifest for native project work, bound to the original user turn (migration 064).
- Verify file/readback goals against current hashes and revisions; require matching command/HTTP evidence after their file dependencies. Old successes and unrelated commands cannot close current goals, and a later matching failure invalidates an older success.
- Preserve typed command exit codes and HTTP status receipts from the authorized executor through the real loop and durable checkpoint, independent of display text. A missing process exit code is unverified and can no longer become zero by casting.
- Restore registered goals on safe resume; reject forged authority/status fields, cycles, hidden mixed commands, cancelled registrations and attempts to remove obligations.
- Extend real SQLite and scripted-loop tests and both preflights. The remaining cross-adapter and semantic coverage work in #374 stays open.

## 0.8.71 - Model-specific context capabilities

- Share trained, configured, loaded, selected and effective context facts across settings, prompts, attachments, skills, compaction, info panels and research jobs; unknown capacity stays unknown.
- Preserve the accepted thirteen context choices and add exact model maxima without a 10M product ceiling or automatic maximum selection; retain operator/account bounds and guest protection.
- External/provider capacities use serving metadata or explicit owner declarations. Never send local num_ctx to remote providers or borrow a local Core's capacity for them.
- Bind usage to the actual call; freeze queued research facts in migration 063 and reject a changed external provider identity. A new Core starts at its default while active runs retain their selection.
- Extend PHP, worker and real-browser acceptance tests and both release preflights.

## 0.8.70 - 06.12.2026

- **Upstream references belong to the roadmap:** Move the permanent reference register from issue #96 into ROADMAP.md, preserving all six organization families, starting repositories, the original reference date, the research/acceptance process and runtime/privacy/license constraints. A current issue-delivery section separates actionable remaining work from permanent references and dated milestone history.
- **Documentation-only:** No runtime, service, model, permission or installer behavior changes. Numeric version, existing cache fingerprints and release records are synchronized. The issue is closed only after the roadmap change is merged; no live deployment is claimed.

## 0.8.69 - 06.12.2026

- **Deep Research background notice:** A short, wrapping notice below the progress and stop controls explains that thorough research can take time and continues while the person switches pages. It is shown while queued, researching or writing the report, and hidden when cancellation is pending or the run has ended. Existing background execution and cancellation behavior are unchanged.
- **Verification:** Extend the existing real-browser Deep Research regression for the notice text, active/terminal states, bottom placement and phone wrapping. The test remains registered in both preflights and also runs in the existing browser-card CI workflow. Numeric version, content-derived asset cache keys and release records are synchronized. No live deployment is claimed.

## 0.8.68 - 05.12.2026

- **Project sources are visible independently of editable files:** The document-tool prompt now inventories uploaded project sources even when there are no editable workspace files and no matching RAG terms. Workspace hints identify the Files tab specifically; an empty editable workspace no longer claims that the whole project has no documents. Project RAG remains an excerpt selection, separate from the source inventory.
- **Read and search original project uploads:** The existing document tool supports the explicit source selector project, derived from the current owned, unlocked, unarchived chat binding. It lists source names, titles and index status, and reads/searches original text, PDF text layers and DOCX body text through the existing bounded extractor and revision cursors. Chat attachments remain the default source. Cursor/results and coverage retain their source store so identical UUIDs cannot merge access or reading evidence. No data is copied into editable files.
- **Preserved isolation and verification:** Foreign accounts/projects, account-wide knowledge, moved chats, hidden workspace aliases, corrupt bindings, deleted/unready sources, bad paths, symlinks and stale revisions are rejected. Existing extraction limits, cancellation and decision checks remain. Real synthetic text/PDF/DOCX sources are read through both first-tool entrypoints in standard and isolated projects with an empty workspace; complete source reconstruction, middle-text search, inventory without RAG hits, pagination, scope changes and source-store collisions run in both preflights and unconditional CI. No schema/service change or live deployment acceptance is claimed.

## 0.8.67 - 04.12.2026

- **Validate document follow-up decisions:** After a document tool result, the existing work loop now classifies the next response before accepting a final answer. The shared parser recognizes unquoted reserved document syntax even when the colon/JSON is missing, so placeholder-like control output cannot fall through as public planning prose or another tool. Legitimate public answers and quoted explanations retain their existing behavior through the normal public sanitizer.
- **Bounded correction and honest interruption:** A completed invalid model decision can be corrected once using the existing prompt and verified next cursor. No read is replayed or inferred from prose. Cancellation, failed/refused/incomplete transport and rate limits do not trigger this correction. A second invalid decision ends the run as interrupted, retains actual source coverage and uses the existing terminal return path; generic text continuation cannot restart that stopped decision. Existing ownership, revision, extraction, cancellation and repeated-request protections remain.
- **Verification:** New follow-up regressions are registered and invoked in both preflights and unconditional CI. A 358,130-character fixture reproduces failure after three reads and verifies exact-once recovery through all 36 ranges for local/external completion metadata. Real PDF/DOCX read-through tests also inject the failure after three ranges through synchronous and streaming first-tool entrypoints. Unrecoverable decisions, private-only output, truncated decisions, cancellation, provider failures and legitimate English/German prose are covered. No live model or target-host acceptance is claimed.

## 0.8.66 - 04.12.2026

- **Document requests execute with normal formatting:** One shared protocol parser now drives document-call recognition, agent dispatch, first streaming-decision handoff and public-output filtering. It accepts spaces around the marker, multiline JSON and plain narration before a terminal document block. JSON strings and escapes are scanned as data, so braces, brackets and tool examples inside search terms or notes cannot become other actions. Document classification also precedes the generic native/progress guard during first-decision handoff.
- **Preserved control and scope:** Exactly one unquoted terminal document operation must pass the existing JSON/schema checks. Quoted examples, mixed operations, incomplete or malformed requests remain non-executable. Recognized document arguments cannot fall through to browser, web or Python dispatch; unused control spans are filtered by the same grammar. Account/chat ownership, locks, archive/deletion visibility, revision cursors, extraction limits and cancellation are unchanged.
- **Verification:** New protocol regressions are registered and invoked in both preflights and unconditional CI. Expanded real PDF/DOCX tests start and continue with the reported formatting through the synchronous and streaming first-tool entrypoints, invoke the actual scoped dispatcher and reconstruct the complete source including its middle. They verify exactly-once ranges and final coverage instead of merely hiding a marker. No deployment or target-host preflight is claimed.

## 0.8.65 - 04.12.2026

- **Read original chat documents:** Mara can search and read long PDF text layers, DOCX body text and supported plain-text attachments in bounded sections, including on later messages in the same private chat. A revision-bound cursor detects source changes; delivered ranges are reported separately from search excerpts. Reading can continue beyond six sections without creating a project task. Older results compact into source receipts and working notes.
- **Preserved isolation and limits:** Every access verifies the account, chat, visible message association and media storage boundary. Deleted messages revoke access. Existing PDF timeouts, extraction byte limits and ZIP safeguards stay in force. Scanned PDFs without a text layer, unsupported full-text formats and extraction failures report their limits rather than claiming a complete reading. No new service, schema, installer or operator prompt change.
- **Verification:** Real synthetic PDF/DOCX fixtures, full Unicode chunk reconstruction, middle-text search, follow-up access, legacy uploads, foreign chats, revision changes, corrupt documents, compressed-size caps, cancellation and repeated-request checks run in both preflight variants and unconditional CI. Full production-host preflight remains required before deployment acceptance.

## 0.8.64 - 04.12.2026

- **Owner appearance defaults:** A separate Admin Core card lets only the owner switch between the current Terra-Net stage and the classic centered login card based on the 0.8.40 presentation. Both modes reuse one current authentication form and its handlers. The selected layout is loaded before revealing the page; public bootstrap exposes only the layout enum. Plain-text owner greetings appear in the existing welcome draft, including for guests; blank restores the time/name greeting. Saves and audit commit together.
- **Varied starters:** Four distinct welcome prompts are selected locally from a maintained bilingual pool across writing, programming, documents, creative work, research and legal questions. Tool-dependent cards honor existing account/guest grants; consecutive entries avoid the same set. Incidental rendering does not rotate them. Opening the welcome view creates neither a chat nor a model call; existing click-to-start behavior remains.
- **Verification:** Owner-only, CSRF, safe text, persistence, minimal public data, layout, current auth controls, responsive themes, greeting reset and starter-selection regressions are registered in both preflights and unconditional CI. No schema migration or live settings changes.

## 0.8.63 - 04.12.2026

- **Operational system notice:** Owner and admins can publish, edit or deactivate a plain-text scrolling notice from the maintenance card, indefinitely or with a server deadline. A shared overlay on all six pages remains public during maintenance and after logout, with a 70%-opaque background, safe-area support and a stationary reduced-motion alternative. Publishing and expiry do not trigger logout or model calls.
- **Global login revocation:** Staff can end all registered logins with explicit confirmation, optionally keeping their issuing session. Guests and other staff devices are included; expired/revoked rows do not inflate the count. Older tokenless sessions cannot silently recreate a guest login. Revocation and audit commit together. Existing work is retained; server jobs can finish while revoked streams stop delivering private output. Enable maintenance first to prevent immediate non-staff sign-in.
- **Verification:** New SQLite and UI regressions, both preflight registrations and unconditional CI coverage. Full target-host preflight remains required before production acceptance.

## 0.8.62 - 04.12.2026

- **External Cores for research:** Browser Research and Deep Research now save the effective `extern:<model>` choice instead of the local placeholder. Browser actions, report writing, research analysis and supported vision calls use the existing OpenAI-compatible provider adapter through a CLI-only bridge. Each call checks the persisted job, account release and global model lock; keys are not included in job payloads. No silent Ollama fallback or additional model execution lane. Local research role overrides remain available for local jobs only. The synchronous Deep Research plan path initializes the account runtime before planning. No schema migration.
- **Regression coverage:** Provider job binding, private transport, revoked access, guest rejection, lock ownership, model routing, multimodal request translation and provider errors are covered by updated offline tests and both preflights. The browse image includes the PHP CLI dependencies. Voice and image services are unchanged.

## 0.8.61 - 04.12.2026

- **Context window up to 10M:** The context window in **Settings > AI profile** now offers thirteen steps: 4K, 8K, 16K, 32K, 64K, 128K, 256K, 512K, 1M, 2M, 4M, 8M and 10M tokens (10,485,760, the largest window an open-weight Core is published with today), next to **Use Core default**. Each step keeps its memory guide value for the selected Core, warns when it may not fit and marks steps above the window the Core was trained for; nothing is locked. Windows in whole millions read as "1M" and "10M" on the slider, in Admin Core and on the plan cards ("Größtes Kontextfenster dieses Servers (10M)"), and the Kontext box shows large windows in millions ("1M / 10,5M"). On wide screens the steps wrap evenly; phones keep two per row so every step has room for its guide value.
- **No silent fallback above 1M:** The server list, the stored value check and the Modelfile reader accept eight-digit windows (they stopped at seven digits), and a browser research job keeps a window above 1M instead of falling back to the Core default. Nothing outside the list reaches Ollama. The owner can lower the top for the whole server with `STU_EMBER_NUM_CTX_MAX` in `api/config.local.php` (default now 10M, before 128K) or per account in Admin Core; the plans Free, Go and Plus keep 8K, 16K and 64K, Pro offers the largest window of the server. Cloud Cores keep the provider's window. No migration: the columns already hold the value.

## 0.8.60 - 04.12.2026

- **Live examples and test instance:** The English README now links to the presentation created by Mara at https://beispiel.starlight-unit.de and the Quantum CoreAI test deployment at https://coreui.starlight-unit.de. This documentation update does not change application behaviour or access permissions.

## 0.8.59 - 04.12.2026

- **Blocked search engines are named:** SearXNG lists the engines that refused a query (`unresponsive_engines`: CAPTCHA, too many requests, a suspended engine). A search that ends without hits while such engines are listed is no longer "no hits": the work timeline says which engines refused it and why ("Die Suchmaschinen haben die Suche abgewiesen: Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA) …"), and Mara reads the same with the instruction to say that the search is blocked instead of guessing. The step error of such a web step folds into the technical steps instead of a red line ("Schritt 1 von 6: Websuche ist fehlgeschlagen"), and its "Websuche beendet" note is shown in the chat. New reason `research_search_engines_blocked`; work events carry `blocked_engines` and `search_provider`, both checked against a fixed shape on the server and in the browser.
- **Wikipedia as a direct, free source:** When SearXNG finds nothing for a query or cannot be reached, CoreAI asks Wikipedia's public search API directly, German first, then English, and passes on the opening sentences of the matching articles with their links ("… (Wikipedia)"). No key, no account, no fee; only the search words are sent, with a client name that links to the repository. The chat's web search, the [WEB:] marker, Browser Research and Deep Research (before its DuckDuckGo backup) use it. `STU_EMBER_WEB_WIKIPEDIA` turns it off.
- **Cache and request distance:** The same search within 10 minutes comes from a cache (`STU_EMBER_WEB_CACHE_TTL`, seconds; the chat keeps pages with hits in `var/cache/websearch` under a hash of the request, the browser worker in memory), and two requests to SearXNG are at least 1.5 seconds apart (`STU_EMBER_WEB_MIN_INTERVAL_MS`). Empty or blocked pages are never cached. New files `api/console_web_search.php` and `tools/coreai_web_search.py`.
- **CoreAI's own SearXNG with the engines that answer:** The settings template of the dedicated SearXNG keeps only Google, Bing, Mwmbl and Seznam and switches them on (newer SearXNG releases ship them off). In the operator's measurement from the server these returned hits, while DuckDuckGo (CAPTCHA), Brave (too many requests), Startpage (suspended), Qwant (access denied), Yahoo and Yep (HTTP errors) refused it and Mojeek and Wiby returned nothing. The Compose installer now restarts SearXNG when its settings change; the native installer already did.
- **Preflight:** The browser worker's search check names the engines that refused its test search and checks SearXNG live without cache or fallback. A new check asks Wikipedia's public search (warning when it does not answer). Both preflights run the new self-tests `scripts/web-search-fallback-selftest.php` and `scripts/web-search-layer-selftest.py`; the workflow `web-research-regression.yml` runs them too.

## 0.8.58 - 04.12.2026

- **Floating notices readable again:** The notice that floats over the chat after deleting, archiving, pinning, sharing or copying a link ("Chat gelöscht.", "Link kopiert.") and the notices of the keyboard shortcuts were one solid bar without visible text since 0.7.99. The notice uses the text color as its background (`css/console.css`), and the CoreAI theme (`css/coreui-project-theme.css`) gave its text the same color. The notice now has its own rule there: the text takes the panel color, light on dark in the day theme and dark on light in the night theme, with and without Softglass (contrast about 18:1 and 14:1).
- **Test:** `scripts/chat-menu-ui-selftest.cjs` now checks, after "Chat gelöscht.", that the notice floats over the chat with an opaque background and text and a contrast of at least 4.5:1 in the day and night theme, each with and without Softglass. With the CSS of 0.8.57 it fails at 1:1. Both preflights name the check, and the workflow `sidebar-coreai-theme.yml` now runs the test in Chromium.

## 0.8.57 - 04.12.2026

- **Mara stays signed in:** The sign-in card and the steering bar offer **Angemeldet bleiben**, never ticked in advance. Once the sign-in is complete (the page asks for no sign-in and no check anymore), Mara keeps the cookies and the local storage of that site, together with the sign-in pages it led through (for example a sign-in service on another domain), and says "Deine Anmeldung bei … ist gespeichert ✓". The next time one of her tasks in the person's chat opens this site, the cookies go along with the very first request and the local storage is set once per address, so she is signed in without asking. At the end of a task newer cookies of the sign-ins she used are written back. A saved sign-in that a site no longer accepts is not written back; the sign-in card appears as before.
- **Encrypted and separated:** Each saved sign-in is one row per person, site and account (migration 062, `stu_ember_browse_sessions`). Its content is compressed and sealed like `api/secret_box.php` (AES-256-GCM, a key derived with HKDF from the server configuration, with the person, the site and the account as purpose), so a row opens only for exactly this person, site and account. The account name is stored as an HMAC; the list shows only its start ("ma•••@example.org"). Limits per sign-in: 600 cookies, 24 addresses with local storage, 6 sites, 4 MiB; a larger sign-in is refused and not saved, never cut. Up to 5 accounts per site and 60 sign-ins per person. A row that no longer opens (another server key, damage) is removed and reported.
- **Settings > Passwörter (new, no longer a planned page):** Lists the saved sign-ins with site, account (or "Selbst angemeldet"), saved, last used and valid until, and the other sites that came along. **FÜR MARA VERWENDEN** chooses which account Mara uses on a site, **WIDERRUFEN** deletes one sign-in and **ALLE WIDERRUFEN** all of them after a question. Nothing secret is sent to the page: no cookies, no state, no token.
- **Password managers, modular:** CoreAI keeps no passwords of its own. Under Settings > Passwörter the person connects their own password manager: **Bitwarden** or Vaultwarden through the Bitwarden CLI's `bw serve`, and **1Password Connect** with an access token. Each service is one provider class behind the `CoreuiPasswordManager` interface in `api/browse_pwm.php` (registry `coreui_pwm_providers()`), so further services can be added. **PRÜFEN** checks the connection (reachable, unlocked), **ENTFERNEN** deletes it; up to five connections per person. A token is sealed like `api/secret_box.php` and never answered.
- **From the manager to the browser, only after approval:** On the sign-in card **Passwortmanager** lists the entries saved for exactly this site (user name and title, no secret). After **Freigeben** the server reads that one entry, checks again that it belongs to the site, and seals user name and password for the current pause directly to Mara's browser; an entry for a look-alike address is never listed or filled. While the person steers a code page, **Code aus Passwortmanager** fetches the entry's current one-time code (TOTP) the same way. The password never reaches the Core, the chat, memory, RAG-Lite, the steps or a log.
- **The device's password management:** The fields of the sign-in card carry the right autocomplete names (user name, current password, one-time code), so the browser or device password manager can fill them; the entries there belong to the address of CoreAI.
- **Your CoreAI password stays here:** If a password typed into the card is the person's own CoreAI password, the server refuses it once and the card asks "Das ist dein CoreAI-Passwort. Soll es wirklich an … gehen?" with **Trotzdem senden** and **Abbrechen**.
- **Permissions on the server:** Everyone allowed to use Research (Playwright) may keep sign-ins and connect managers; there is no extra switch. With Playwright off for the account, saved sign-ins are not loaded, the card offers neither keeping nor managers, and choosing, connecting and checking are refused; revoking and removing still work. A guest never keeps a sign-in and never connects a manager. Every query is limited to the signed-in person's own rows; there is no sharing between accounts. Deleting the account deletes its sign-ins and connections.
- **Network rules for managers:** A manager address must be http(s) without user, query or anchor; a public address needs HTTPS. A private or local address (such as `bw serve` on the same host) works only when the operator lists it in `STU_EMBER_PWM_PRIVATE_HOSTS` in `api/config.local.php` (or `COREUI_PWM_PRIVATE_HOSTS`): "host:port" for every account, "host:port=5|7" for these account IDs only. The resolved address is pinned for the request; no redirects, no proxy, 8 seconds and 2 MiB at most.
- **Handbooks:** The user handbook (Research, Settings > Passwörter) and Mara's handbook (`coreai.browser_login`, new `coreai.browser_saved_logins`) describe keeping a sign-in, the page and the password managers.
- **Tests:** `browse-sessions-selftest.py` (new; site rules and their PHP twin, sealing between Python and `secret_box.php`, the limits, the store on SQLite, and real Chromium runs against local test pages: kept with "Angemeldet bleiben" and signed in on the next task with cookies and local storage, nothing without the choice or for a guest, a second account, revoked, damaged, a sign-in through a service on another host, kept after steering, nothing loaded without a person), `browse-logins-selftest.php` (new; the network rules with a fixed name lookup, the fields a manager entry fills, stand-in Bitwarden and 1Password servers, the Settings endpoint and the card endpoint in separate PHP processes: owner only, guest and Playwright off, sealing, look-alike entries, tokens and passwords never answered or logged) and `browse-logins-ui-selftest.cjs` (new; Settings > Passwörter in Chromium: loaded on opening, names as text, choose, revoke, revoke all after a question, connect without keeping the token, check, remove, the notes for Playwright off and guests, day and night on desktop and phone with 40 px targets and readable text). `browse-input-selftest.php`, `browse-handoff-selftest.py` and `browse-takeover-ui-selftest.cjs` cover "Angemeldet bleiben", the CoreAI password question and the manager on the card. All registered in both preflights (migration 062 and the Chromium run included) and in the workflow `browser-handoff.yml`. All 17 deliberate faults that change behaviour are caught (6 in the page, 4 in the endpoints and the network rules, 1 in the CoreAI password question, 3 in the card's "Angemeldet bleiben", 3 in the worker and the store); two more had no effect, because the card unticks the box for every new card.

Migration 062 (`stu_ember_browse_sessions`, `stu_ember_browse_pwm`); the nginx templates allow `browse_logins.php` and `console_browse_pwm.php`. The new operator setting `STU_EMBER_PWM_PRIVATE_HOSTS` is empty by default. Installer, Modelfile, SYSTEM prompt and Ollama unchanged.

## 0.8.56 - 03.12.2026

- **Sign in for Mara, after the reference screenshots:** When a page asks for a sign-in, Mara stops and shows a sign-in card under her browser preview, in every chat. The card names the site and lists the page's own fields with their labels (e-mail, user name, password, phone, text). The person types the details and selects **Anmelden**; Mara fills them into the page, sends the form and continues her task on her own. **Selbst steuern** hands the page to the person instead, **Ohne Anmeldung weiter** lets Mara go on without the account. If a sign-in did not work, the card comes back with a note. A sign-up is not a sign-in: Mara never creates an account.
- **Mara opens the sign-in herself:** When her task needs an account on the open page, her Core can now answer `login`; Mara follows the page's sign-in link and shows the card. A sign-in box on an ordinary page does not stop her, only a sign-in page or a page that requires it.
- **"Aktion erforderlich" for CAPTCHA, code and passkey:** For a check, a confirmation code or a passkey request a veil covers the preview with **Verifizierung abschließen** and **Ohne diese Prüfung weiter**. A check page that clears itself gets five seconds first. With **Verifizierung abschließen** the person steers the page: a click on the picture clicks there, typing goes into the page (shortcuts stay with the person's own browser), the wheel scrolls, and a bar offers a text field, Enter, Backspace, Tab and scrolling for phones. The picture comes about twice a second while the person steers. **Kontrolle zurückgeben** lets Mara continue.
- **Values only for the browser:** Every pause gets its own X25519 key in the worker's memory. The chat seals each value right away for exactly this pause (X25519, HKDF-SHA256, AES-256-GCM); clicks, scrolling and single keys carry no secret. The stored rows cannot be opened after the pause, and the worker deletes each one once used and all of them at the end of the task. Values never reach the Core, the chat history, memory, the status lines, the steps, the result or a log: all of them show `[verborgen]`, and fields holding a value are covered in every picture (if covering fails, no picture is sent). The input fields of the card are emptied the moment the person sends them.
- **Waiting without blocking:** While Mara waits for the person she frees her Core for other chats and does not count the wait against the research steps. She waits up to 10 minutes per pause and 15 minutes per task, at most four times; a site the person skipped is not asked again in the same task. The countdown shows on the card.
- **Permissions on the server:** Everyone allowed to use Research (Playwright) may sign in and steer; with Playwright off for the account (operator switch, account policy, guest switch, lockdown or the account's own setting) the card is refused. Each input is checked on the server for the account, the chat, the job and the current pause; no account can reach another account's browser. Both nginx templates allow the new endpoint `console_browse_input.php`.
- **A hidden live view appears:** If the live view is switched off, the card still appears when Mara needs the person and starts with the newest picture. The waiting chat does not run out of its check budget meanwhile.
- **Search endpoint kept on update:** An update and a new run of the setup one-liner now take the search endpoint from `api/config.local.php` (`STU_EMBER_WEB_URL`), the file the PHP app and the browser worker read, and write it to `var/compose.env`, so both files agree. Before, `var/compose.env` was always rewritten from its own saved value or from the default with port 18889, whatever the operator had set in `api/config.local.php`. An explicit `COREUI_SEARXNG_URL` for the run still wins; credentials in an endpoint are never written to the log. The update log names the endpoint and where it came from, and the Compose Preflight warns when the two files name different endpoints.
- **Handbooks:** The user handbook (Research) and Mara's handbook (`coreai.browser`) describe the sign-in card, "Aktion erforderlich" and steering, with the honest limit that a passkey bound to the person's own device cannot work in the server's browser.
- **Tests:** `browse-handoff-selftest.py` (new; sealing between PHP and the worker with a real PHP round trip, inputs, the vault, the login action, the pause in the database on SQLite (card, key and end published, Core freed, only this person's inputs of this pause, every row deleted once read, Core taken back), and real Chromium runs against local test pages: the sign-in card with the site's fields, values only in the page and blacked out everywhere else, covered fields in pictures, sign-in wall, skip, takeover, CAPTCHA and code by the person, sign-up and ordinary sign-in boxes, timeout), `browse-input-selftest.php` (new; the real input endpoint in separate PHP processes against a test database: method, CSRF, chat, Playwright of exactly this account, another account's or chat's job, a finished or unpaused job, a wrong or expired pause, an input the pause does not take, a broken or low-order key, the backlog limit, a database error logged by its class only; values never answered, logged or stored in plain text), `browse-takeover-ui-selftest.cjs` (new; Chromium with the real stylesheets and card code: the card's fields as text, one send that empties the fields, the veil, steering by click, typing, wheel and bar, one input after the other (text before Enter), Escape stays in steering, the hidden view, day and night on phone and desktop with readable contrast and 40 px targets) and `search-endpoint-selftest.py` (new; the installer's endpoint choice in 18 runs against temporary installations). `session-selftest.php` and `account-delete-selftest.php` check on the database that deleting a chat or an account removes the inputs. All registered in both preflights (with a Chromium run in the browser container or the native venv, migration 061 and PHP sodium) and in the new workflow `browser-handoff.yml`. All 60 deliberate faults tried are caught: 25 in the endpoint, the handoff module and the deletion paths, 14 in the worker's pause, 12 in the card and 9 in the search endpoint choice.

Migration 061 (`stu_ember_browse_jobs` wait columns, `stu_ember_browse_inputs`); the browser image needs the Python package `cryptography`, which the update installs. Modelfile, SYSTEM prompt and Ollama unchanged.

## 0.8.55 - 03.12.2026

- **The browser card after the reference screenshots:** Mara's live browser in the chat is now a card laid out like the reference, with CoreAI's own marks. The head shows Mara's mark (◇) with a live dot, what she is doing right now as the title (a long step ends with "…" and keeps its whole text as a tooltip), "Browser von Mara" beneath, the LIVE badge and the size button, all in one row on a phone as well. The live dot is green while she works, amber while she waits for her Core or meets a block, and blue when she is done; the badge reads LIVE, WARTET or FERTIG ✓. Below sits the preview in its own frame with her cursor; the foot shows the address and the N-73 code. Colours come from the theme tokens (day and night), and the SoftGlass skin rounds the card.
- **The window in the shape of the reference:** The browser worker now opens a 1280x800 window (16:10) instead of 1280x900. Every frame carries its size, and the preview takes that shape, so the picture and the cursor are never stretched; frames of an older worker keep their 1280x900 shape.
- **Large over the chat:** A tap on the preview, Enter on it or the size button opens the browser large in a layer over the chat, as wide as the window allows in the browser's shape (on a low laptop screen it follows the height). Escape, the button or a click beside it puts the card back in its place, and the focus returns to where it was. If the answer replaced the row in the meantime, the card ends with the large view; switching chats closes it.
- **Fixed:** On a phone the size button of the old head wrapped into a second row of its own.
- **Handbooks:** The user handbook (Research) and Mara's handbook (`coreai.browser`) describe the card.
- **Tests:** `browse-card-ui-selftest.cjs` (new; Chromium with the real stylesheets of `app.html` and the real card code of `console-app.js`, driven by a fake stream: the head in one row without overlaps, title, owner, badge and address, a long step cut with an ellipsis, the preview in 16:10 and in the 1280x900 shape of an older worker, the large view by tap, Enter and the button and back by Escape, the button and a click beside it with the focus returned, a replaced row and a chat switch, the live dot and badge while waiting, warned and done, readable contrast in day and night theme on desktop, a low laptop window and a phone, 36 px touch targets on the phone; the worker's window size and the wiring). Registered in both preflights and in the new workflow `browser-card.yml`. `browse-live-ui-selftest.cjs` follows the large view over the chat and the window shape. `browse-worker-selftest.py` ran with a real Chromium and the new window size. All 15 deliberate faults tried are caught.

No migration and no server change. Installer, Modelfile, SYSTEM prompt and Ollama unchanged.

## 0.8.54 - 03.12.2026

- **Chats grouped by time:** The chat list in the drawer (and its archive view) now groups the chats by their last activity under Heute, Gestern, Letzte 7 Tage, Letzte 30 Tage and then one heading per month ("November 2026"). The days count on the viewer's own clock. The last activity moves only with a new message or a restore from the archive, so renaming or pinning a chat does not move it to Heute. Pinned chats keep their own section without headings; the order inside a group stays as before.
- **A line where a new day begins:** In the chat a fine line with Heute, Gestern or the full day ("Dienstag, 1. Dezember 2026") stands where a new day begins. The time under each message stays as it was. The lines follow every way messages arrive (the whole history, an older page, a live answer) without changing those paths, and the message the reader is looking at stays in place when an older page with new day lines is loaded. After midnight the drawer and the lines are drawn again once, so yesterday's chats no longer say Heute.
- **Last activity in lists:** A project's chat list shows "Zuletzt: heute 14:05", "Zuletzt: gestern 21:40" or the date under each title, and "Chat wechseln" (Strg+K) shows it next to Angepinnt or Geöffnet.
- **New `js/coreui-time.js`:** the day labels, groups and short times of the interface in one place, with fixed German words so every browser shows the same labels.
- **Mara handbook:** `coreai.chat` describes the groups, the day lines and the last activity.
- **Tests:** `time-ui-selftest.cjs` (new; the helpers in Berlin time including midnight against UTC, both changes of daylight saving time, the month and year boundaries; in Chromium with the clock fixed at 03.12.2026 14:30 the real drawer markup and stylesheets of `app.html`, the real `renderSessionList()` and day-line code of `console-app.js`: the groups in the list and the archive view, pinned chats without headings, the lines after a whole history, an older page and a live answer, lines that are still right stay the same nodes, the reader's place with native scroll anchoring on and off, the change at midnight, day and night theme; the real `renderChats()` of `coreui-projects.js` and "Chat wechseln" of `coreui-shortcuts-app.js`; the wiring). Registered in both preflights. All 14 deliberate faults tried are caught.

No migration and no server change. Installer, Modelfile, SYSTEM prompt and Ollama unchanged.

## 0.8.53 - 03.12.2026

- **Mara sees when something was said:** In the private chat every earlier line now starts with its day and time in the person's time zone (the zone the browser sends): "[heute 14:05] Lena: ...", "[gestern 21:40] Mara (du): ...", an older day as "[Di 01.12.2026 09:12] ...". Until now the lines carried no time at all, so Mara could not tell whether a message was a minute or a week old. The line before the conversation explains the times and asks her not to put one at the start of her answer; "heute" and "gestern" count from the instant of the turn, so both prompts of one turn read the same. The time is read with `UNIX_TIMESTAMP()`, which is right for a database in UTC (container) and in local time (native install). The global channel and live calls keep their history without times.
- **A copied time is removed:** If Mara still starts an answer with a time from the conversation ("[heute 14:07] Mara (du): ..."), the time and the speaker are taken off before the answer is shown or stored. Only a time at the very start counts; a time inside the text stays.
- **The summary names its span:** The summary of older messages ("BISHERIGER VERLAUF") now says which time it covers, for example "18 aeltere Nachrichten vom Di 01.12.2026 09:12 bis gestern 21:40". The span is stored with every compaction (the first one sets its start); a summary stored before 0.8.53 gets it from the messages it covers, read only. The messages that go into a new summary carry their fixed day and time, and the summary writes dates, never "heute" or "gestern", because it is read again on later days.
- **Archive and export times:** The chat archive and the Markdown export read each message's instant instead of the stored text. The archive shows it in the person's zone when it is written after an answer and in the configured zone (`STU_EMBER_TZ`) from Compact now; the export keeps PHP's own zone as before. The format is unchanged.
- **Sources, plans and project files with their date:** Passages from private knowledge and project sources name the day their source last changed ("[Hausbuch, Stand 01.12.2026] ..."). Lines from the project's other chats carry their day and time, the saved project plan says when it was saved ("Gespeichert: ..."), and the project file list names each file's last change ("index.html (12 KB, heute 14:05)"). These times come from one lookup limited to the account's own rows (and to the project for its files); if it fails, the blocks stay as they were without a date.
- **Mara handbook:** `coreai.chat` describes the times Mara sees and that she does not repeat them unasked.
- **Tests:** `context-time-selftest.php` (new; the helpers with a fixed instant, including midnight in Berlin against UTC, another zone, an unknown zone and spans; the real `chat.php` functions on SQLite: the lines of the private chat, the global channel without times, the follow-up search, the header, the removed copy, the summary's span, fixed dates in the summary prompt, the archive, a compaction that stores and moves its span, the time lookup with its account and project limits, private knowledge, project sources and project chats, and the wiring; and, where a database is configured, the same blocks plus the saved plan and the project files against MariaDB with the database zone in UTC and in +01:00, each time read back to the second, in a transaction that is rolled back). Registered in both preflights; `php -l` and an offline run in the CI gate together with `compaction-selftest.php`. `compaction-selftest.php` checks the stored span, the dated summary lines and the archive format; it, `composer-intent-selftest.php` and `stabilize-backend-selftest.php` translate `UNIX_TIMESTAMP` for their SQLite database; `voice-input-selftest.php` checks the new query of the private chat word for word. All 22 deliberate faults tried are caught.

## 0.8.52 - 03.12.2026

- **Each memory knows where it comes from and when it was last confirmed (migration 060):** A new memory records the chat Mara noted it in; an entry made under Settings > Memory is marked as the person's own, one from Admin Core as an admin's. Entries stored before keep an unknown origin. When Mara notes a fact she already has, the entry is confirmed: its relevance rises, its date is renewed and it moves to the chat that confirmed it; an entry the person or an admin made keeps its origin.
- **Date and origin in Mara's prompt:** Every memory now starts with the day it was last confirmed (in the person's time zone) and its origin, for example "(28.11.2026, aus einem anderen Chat) Patrick mag Tee." The other labels are "aus diesem Chat", "von der Person selbst eingetragen", "von einem Admin eingetragen", "fuer alle Konten hinterlegt" (global) and "frueher gespeichert" (unknown origin). The block says that the date is when an entry was last confirmed and that an old entry can be outdated; that the entries are no task and that what comes from another chat or was stored earlier does not describe what happened in this chat stays. Date and origin count against the memory budget; a memory is still never cut.
- **The most important memories always come along:** Until now the words of the message alone decided which memories Mara saw, so old work notes that matched words like "Datenbank" pushed out what is known about the person. Now half of the places (rounded up) go to the most important memories by relevance and date, then memories that match the message, then the rest of the important ones.
- **Settings > Memory:** Each entry shows the day it was last confirmed and its origin: "AUS DEM CHAT „Titel“" as a link to that chat, "AUS DEM ARCHIVIERTEN CHAT", "AUS EINEM GELÖSCHTEN CHAT", "VON DIR EINGETRAGEN", "VON EINEM ADMIN EINGETRAGEN" or "HERKUNFT UNBEKANNT (ÄLTERER EINTRAG)". Times travel as ISO 8601 in UTC and are shown in the viewer's zone. Only the account's own chats are looked up; another account's chat is never named.
- **Delete a chat with its memories:** Löschen in the chat menu asks how many memories Mara noted in that chat and, when there are any, offers "Auch die N Erinnerungen löschen, die ich mir in diesem Chat gemerkt habe". The box is never ticked in advance; without it the memories stay, and the note under it says where to find them. Only the account's own memories from that chat go, inside the same transaction as the chat (rolled back with it when the delete fails); global memories, other accounts' memories and the person's own entries never. Deleting all chats under Data controls, an archived chat or a project keeps memories as before.
- **Fixed: a confirmed memory was never updated:** The statement that confirms an existing memory lost the comma before `fact` (`last_used_at=NOW() fact=?`), so MariaDB rejected it with a syntax error, which the store swallowed. A fact Mara noted again therefore never gained relevance or a new date. The statement is now built from its parts; the self-test checks it against a real MariaDB.
- **Account export:** The memories in the JSON export carry `source_kind` and `source_session_id`.
- **Mara handbook:** `coreai.memory` describes date and origin, the link under Settings > Memory and the optional delete with a chat.
- **Docs correction from 0.8.51:** README and CAPABILITIES now name the right place to delete global memories (Admin Core > Memory (global); Settings > Memory shows them without a delete button).
- **Tests:** `memory-origin-selftest.php` (new; the real functions from `chat.php` with a fake database: the chat of a request, every label and the time zone, the choice of memories, the exact block and its budget, storing, the confirmation statement, counting and deleting a chat's memories, the origin for Settings, the wiring of chat, stream, live call, delete, API, admin, export and UI; a second run against a database without migration 060; and, where a database is configured, storing, confirming, keeping a person's entry, deleting with and without the box through the real chat delete, the prompt and Settings against MariaDB in a transaction that is rolled back). Registered in both preflights together with a "Migration 060" check; `php -l` and an offline run in the CI gate. `memory-reflection-selftest.php` follows the new block, `chat-menu-selftest.php` the new read action, `chat-menu-ui-selftest.cjs` covers the box (count, never ticked, sent choice, toast) and `settings-tabs-ui-selftest.cjs` the date and origin under each memory. All 20 deliberate faults tried are caught.

## 0.8.51 - 03.12.2026

- **Mara no longer takes old work from her memory for a task of the current chat:** After every answer Mara decides what she keeps in her long-term memory. Her instruction for it was "store everything you think is necessary", so tasks and work states landed there as well ("Mara is building her own presentation page" from earlier tests). In every new chat the memories whose words match the message come into her prompt, marked only as "context". A new chat that installed a database therefore read the old presentation page as its own open task and went on to build a homepage nobody asked for. Now three things change:
  - **Only lasting facts about the person:** the reflection keeps only what stays true about the person in a later, new chat (name, how they want to be addressed, preferences, background, goals). It never keeps tasks, work steps, project or work states, tests, what Mara built, installed or plans, or the content of files, web pages and search results.
  - **No memory from tool work:** a turn that worked with tools (the work loop with web search, images or project files, commands, a file or Python task, a resumed or continued task, a native tool, a prepared build) is not reflected at all, also not a spoken one after its transcript. Name facts from "my name is ..." and the relationship value are unchanged.
  - **Marked as earlier chats:** her memories in the prompt are now introduced as coming from earlier chats, as background about the person and as no task of the current chat; she does not continue or start work only because it appears there.
- **Fixed: a reflected memory could reach every account:** When the Core's answer named no scope, or named "global", the memory was stored as a global memory, which every account on the instance receives. A fact from one person's chat could therefore appear in another person's answers. Now a reflected memory always stays with the account (or its own character); an unknown scope in the store also stays with the account. Global memories are written only by an owner or admin in Admin Core > Memory (global).
- **Mara handbook:** `coreai.memory` states what she keeps from a conversation, that remembered facts come from earlier chats and are no task, and that only an owner or admin writes global memories.
- **Existing entries:** Nothing is deleted automatically. Old work states and test notes stay until they are deleted: the account's own under Settings > Memory, global ones by an owner or admin in Admin Core > Memory (global) (Settings > Memory shows them without a delete button); the new marking in the prompt applies to them as well.
- **Tests:** `memory-reflection-selftest.php` (new; the real functions from `chat.php` with a fake Core and database: the reflection instruction, the scope for every Core answer, the store's fallback, no reflection for tool work, resumed tasks and work-loop outcomes, the marked memory block, and the wiring in the reply path and the stream), registered in both preflights. `vision-persona-selftest.php` follows the reflection condition. All 14 deliberate faults tried are caught.

## 0.8.50 - 03.12.2026

- **Crash test against the host's MariaDB in both preflights (#374):** Until now the task journal (claims, checkpoints, resume after a lost worker) was only tested with a fake database in CI. Both preflights now run `scripts/task-journal-crash-preflight.sh`: it creates a throwaway database `coreai_crash_<random>_selftest` with its own temporary user on the host's MariaDB, applies every migration of the release, and runs `scripts/task-journal-crash-selftest.php`, which starts real worker processes and kills them with SIGKILL in the middle of a task: while a tool runs, inside the checkpoint transaction and between two steps. It then checks the rows the dead worker committed: the reaper marks the run interrupted only after the heartbeat is stale, a step with an unknown outcome is never run again and the run cannot resume, receipt and checkpoint roll back together, exactly one of two reconnects racing at the same moment takes the run over, another account cannot see or take it, a checkpoint is resumed at most once, a cancelled run stays cancelled, and a failed test has to pass again before the task can finish. The database and the user are always dropped again, also after a failure; leftovers of a killed preflight are removed by their exact name on the next run. The CoreAI database is never touched (the test refuses any database whose name does not end in `_selftest` or that is the configured one), and the test password travels only on stdin. Compose uses the root account inside the database container (as the migration script does), a native install MariaDB root over the local socket (run the preflight as root).
- **Fixed: a used checkpoint was offered again:** The first real run of this test found that `coreui_task_journal_get()` did not read `resume_checkpoint_version`. The rule "the same checkpoint is not resumed twice" therefore never applied in the resume check: when a resumed task lost its worker again before any new confirmed step, reopening the chat offered "Mara continues" again, the takeover refused it and the chat showed an error, on every reload. No Core call was made (the takeover itself was correct). Now the resume check sees the used checkpoint and no resume is offered.
- **Tests:** `task-journal-crash-selftest.php` (new; offline: the wiring of claim, checkpoint, takeover, reaper and reconnect), `task-journal-selftest.php` (the fake database now returns only the selected columns, so it catches the fix above offline too), `preflight-sync-selftest.py` (both preflights register and run the crash test; the helper's throwaway-database contract), `terminal-language-selftest.py` (covers the helper) and the CI gate (offline run). Verified against MariaDB 10.11 (native) and 11.4 (the Compose image): 15 and 10 repeated runs green; all 14 deliberate faults tried in the journal and run code are caught.

## 0.8.49 - 03.12.2026

- **Open checks (#374):** Until now a project task counted as finished when its last step had succeeded, so "the test failed, `ls` passed, DONE: all tests passed" completed the run, and so did "the test failed, I fixed the file, DONE" without running the test again. Now, in a task that changed project files, every check that failed in it (a command with its exit code, a request to the development server with its HTTP status) has to pass again with the same command before the task counts as finished; another passing command does not close it. A task that changed no file keeps a failed probe as its answer (for example `mariadb --version` with exit code 127). The rule reads no words: it compares the tool and its input, the same identity the task journal stores, so a resumed run cannot finish over a check that failed before the restart either.
- **One follow-up instead of a dead end:** When Mara wants to finish with an open check, CoreAI asks her once per task to run it again with its marker (or to name the blocker). If she runs it and it passes, the task finishes as usual; a check is never run without her marker. If she finishes again without passing it, the task stays open and her answer is shown with the note and the check that has not passed ("Noch nicht bestanden ist diese Prüfung: `npm test` (Schritt 2, Exitcode 1)."). A resumed task whose DONE the journal does not confirm now shows her text with the same note instead of a generic sentence.
- **Work view and prompt:** New steps "Offene Prüfung vor dem Abschluss" and "Ich wiederhole die offene Prüfung" in Mara's words. The task protocol and the Mara handbook (`protocol.done`) state the rule and ask for a check whose failure is expected to be written so that it exits with 0 (`! grep -q TODO file`). Architecture notes in `docs/architecture/AGENT_TASK_CONTROL.md`.
- **Tests:** `agent-loop-selftest.php` (the rule on 13 step sequences, stored receipts, completion evidence, marker, outcome, note, follow-up, protocol, the resumed stream answer), `stabilize-loop-selftest.php` (rerun after the follow-up, DONE again, one follow-up per task, a fix without a new test run, a probe without changes, a test that passes after the fix, a plain answer), `stabilize-loop-journal-selftest.php` (the real journal functions: the follow-up and a resumed run with a check that failed before the restart), `task-journal-selftest.php` (stored open checks, scope) and `work-events-ui-selftest.js`. All 15 deliberate faults tried are caught.

## 0.8.48 - 02.12.2026

- **The preflight no longer touches the server's work environments:** The lasting work environment self-test runs during every update and preflight on the operator's server with the real Docker. Its worker-start check paused every running `ember-env-*` container, and its uninstall check ran `remove_work_environments`, which removes all of them. A paused environment of the operator (MariaDB installed with `apt-get`) was therefore deleted during the 0.8.47 update; the next `mariadb --version` created a fresh environment and ended with exit code 127. A running environment instead made the preflight fail ("a worker start pauses the running environment") and was stopped. Now the pause check sees only the test's own containers, and the uninstall check runs the real function against a `docker` stand-in that lists only the test's containers and refuses to remove any other. A new check confirms that every environment present before the test is still there afterwards. Files under `/work` and the home folder were not affected; system packages installed in a deleted environment have to be installed again.
- **Mara's final answer after a failed step is shown:** When the last step of a project task did not succeed (for example a command ended with exit code 127) and the Core still wrote its final answer, that answer was replaced by "Der Projektauftrag ist noch nicht abgeschlossen (Grund: task_completion_unverified) ...", so Mara's correct explanation ("MariaDB is not installed") was lost. Now her answer is shown with the same note as a plain answer without confirming steps: not every step is confirmed, so the task is not counted as finished. The run stays interrupted and can be continued; nothing is marked as completed.
- **Mara handbook:** `protocol.done` says what happens to a final answer without confirming steps.
- **Tests:** `project-env-worker-selftest.py` (the pause and uninstall checks are confined to the test's containers; a running and a paused foreign environment survive the whole test), `agent-loop-selftest.php` (a failed tool and DONE: the text with the note, the run interrupted; `mariadb --version` with exit code 127 and DONE; the public-reply filter applies) and `stabilize-loop-selftest.php` (an unconfirmed DONE text with the note). All 8 deliberate faults tried are caught.

## 0.8.47 - 02.12.2026

- **Announced commands now run:** Asked "Is MariaDB still installed? Check it with `mariadb --version`", Mara answered only "Ich prüfe es jetzt mit `mariadb --version`." and nothing ran. Her first reply asked for a tool that does not start the work path (the Python tool), the reply path asked the Core again, and that answer announced the command without the marker that runs it, so the turn ended. Now a short reply that only announces a command, in a workspace where commands may run, is answered with one correction that asks the Core for the marker; the command is never taken from the text. With the marker the command runs as a normal work step; if the Core decides no command is needed, its direct answer replaces the announcement; otherwise the answer says that nothing ran. This applies to the stream's first reply and to the reply path, not to continued replies or resumed project runs. Questions ("Soll ich ... prüfen?"), reported results, code blocks, other markers and longer answers are no announcement.
- **[PY] is no check of the work environment:** Mara's prompt for the lasting work environment now says that the Python tool runs in a separate, fresh sandbox that never sees the environment, that installed packages and running services are checked with a run command (for example `mariadb --version`), and that a command is started with its marker, not announced.
- **Work view:** New steps "Ich habe einen Befehl nur angekündigt", "Ich führe den Befehl jetzt aus" and "Befehl nicht ausgeführt" with first-person notes. When the stream's first reply is not taken over as a work step and the reply path asks the Core again (a browser goal keeps its own route), the work view now says so ("Ich plane den Arbeitsschritt neu") and names the markers it carried in the detail (`first_reply_not_reused`, source such as `python`). Handbook records `coreai.run` and `protocol.run` updated.
- **Tests:** `agent-loop-selftest.php` (11 announcements recognized, 14 replies that are no announcement, only where commands may run, the correction quotes the reply as data, the note, marker kinds, wiring and order in the reply path and the stream), `project-env-store-selftest.php` (the [PY] hint in both modes and the compact text) and `work-events-ui-selftest.js` (titles and notes of the new steps); `project-env-selftest.php` and `stabilize-backend-selftest.php` follow the reworked source. All 18 deliberate faults tried are caught.

## 0.8.46 - 02.12.2026

- **Commands in a workspace without saved files (issue #274):** In a new chat Mara could not start with `apt-get update`: the run was refused with "the project has no files yet" (`no_files`) and, repeating the same command, her work ended without progress. With the lasting work environment switched on (migration 059), commands and processes now also run before the first saved file, so Mara can install packages, set up a database or create a project with npm first and write files afterwards. The page offers **Ausführen** and **Prozesse** in the tab **Dateien** in a workspace without files too (**Versionen** and the ZIP download still need files). Without migration 059 or with the environment switched off, a workspace without files is refused as before. The file list (`GET api/project_files.php`) now says whether the environment is on (`env_enabled`).
- **Tests:** `project-env-store-selftest.php` (Mara runs `apt-get update` in a chat without files, a command and a process are queued for an empty workspace, nothing is saved on the way; without migration 059 or switched off still `no_files`), `project-env-worker-selftest.py` (stand-ins for the run and the process start with and without the environment; a real empty environment in `ember-py:2` where a command creates files and a server serves them) and `project-env-ui-selftest.cjs` (the buttons without files with and without the environment, a command in the empty workspace). All 13 deliberate faults tried are caught.

## 0.8.45 - 02.12.2026

- **Lasting work environment per workspace (issue #274):** Every workspace (a saved chat or a project) now keeps its own environment between commands and processes, like a development machine, instead of a fresh container for every command. The first command creates the container `ember-env-<workspace>` (`docker run -d --init`, commands and processes via `docker exec`); its folders `work` (mounted at `/work`) and `home` live under `var/ember_py/envs/<workspace>`. npm and pip packages, a `.venv`, build output, SQLite files and the home folder's caches and global installs stay for later commands. Saved project files are copied in before every command and win (link-safe as in 0.8.44); files commands create stay, files removed from the project are removed. If a link or folder a command made is in the way of a saved file, the run names those files in front of its error output. Commands and processes share localhost, so a test reaches a running development server. Each command runs in its own process group: time limit, cancel and **Stop** end the whole group with the real exit code (143 after TERM). Commands start with umask 022, as in a fresh container.
- **Root for the owner and admins:** Their environment runs as root with a writable system, so Mara installs system packages herself with `apt-get install` (for example MariaDB, PostgreSQL or Redis) and starts services with `service`; the system changes stay while the container exists. The container is never privileged: all capabilities dropped except CHOWN, DAC_OVERRIDE, FOWNER, FSETID, KILL, SETGID, SETUID and NET_BIND_SERVICE, `no-new-privileges`, limits for memory, CPU and processes, only `/work` and the home folder mounted. Other accounts and guests work as user 65534 on a read-only system (npm, pip and venv work, no apt). A changed role resets the environment before the next command.
- **Pause, delete, reset:** The Python worker looks after the environments every 30 seconds: after 30 minutes without use it stops the container (everything installed stays, services end; the next command starts it again), after 7 days without use it deletes the environment, and it carries out a reset the person asked for, never while a command or process of that workspace runs. A requested reset happens before the next command when nothing else of the workspace runs. At its start the worker pauses all running environments, so nothing an earlier worker left running continues. Settings in `api/config.local.php`: `STU_EMBER_ENV_ENABLED`, `STU_EMBER_ENV_PAUSE_MINUTES` (30), `STU_EMBER_ENV_DELETE_DAYS` (7, 0 keeps it), `STU_EMBER_ENV_MAX_MB` (8192; a full environment refuses commands until it is reset), `STU_EMBER_ENV_MEMORY`, `STU_EMBER_ENV_CPUS`, `STU_EMBER_ENV_PIDS`, `STU_EMBER_ENV_TMPFS_SIZE`, `STU_EMBER_PROJECT_IMAGE`.
- **Run panel:** Under **Ausführen** in the tab **Dateien** a line shows the environment's state (created by the first command, active, paused, being reset), whether it has system packages (root), its size and the pause and delete times; **Umgebung zurücksetzen** deletes it after a confirmation, the saved files stay. The line refreshes after a command started there. New messages for a full environment, an environment that did not start and a link or folder in the way of a saved file. API: `GET api/project_files.php?env=1`, `POST action=env_reset` (CSRF).
- **Mara knows her environment:** In a workspace chat her prompt says that installs stay (do not reinstall before every test), that commands and processes share localhost, when the environment pauses and is deleted, and, for root, how to install system packages and start services; for user mode that apt is not available and SQLite is the database. The note after a run and the run line follow. Without migration 059 or with the environment switched off everything stays as before. Handbook records `coreai.run`, `coreai.process` and `protocol.run` updated.
- **Migration 059:** Table `stu_console_project_envs` (workspace, account, mode, state, last use, pause time, size, reset request; removed with the project or account).
- **Uninstall:** Also removes the containers of the work environments (`ember-env-<32 hex>`, nothing else), after the worker has stopped. README and Operations now name the phrase the interactive uninstall script really asks for (`COREAI UNINSTALL`).
- **Tests:** `project-env-worker-selftest.py` (pure: names, settings, mode, docker lines, lifecycle including role changes, sync; stand-ins: preparing, reset before the next command, held back by another running command, tend with a re-check under the lock; with Docker in `ember-py:2` for user and root: venv, home and build output stay, pause and restart, read-only or writable system, service user, a locally built apt package with a post-install step and a service under its own user, umask, server over localhost, sync to a running server, stop, time limit, cancel, no leftover processes, exit code, pause at worker start, reset, uninstall), `project-env-store-selftest.php` (settings, mode, status, removal day, reset, other accounts, role change, Mara's hints for root and user, the run tool's note, unchanged without migration 059, wiring) and `project-env-ui-selftest.cjs` (Playwright: the line before and after a command, reset dismissed and confirmed, full environment, paused user environment, without environment, phone, dark look). All three catch the deliberate faults tried. Registered in both preflights. apt downloads from the Debian mirrors could not be tested here (no network in the test containers) and must be checked once on the server.

## 0.8.44 - 02.12.2026

- **Security: no writing through links in a running process's folder:** The sandbox worker runs as root on the host and copies files saved meanwhile into the work directory of a running project process (since 0.7.78). A program in the sandbox could put a link into that directory (for example `src` pointing to a host folder); the worker followed it, so a later saved file under that path was written to the host, and removing a saved file could remove a host file. Writing and removing now walk the path folder by folder with `O_NOFOLLOW` relative to the opened folder (`safe_write`, `safe_remove` in `tools/ember_project_runs.py`): a link anywhere in the path is refused, a link in place of the file itself is replaced or removed, never followed. A blocked file is skipped and the other saved files still sync. Staging files before a run or process uses the same path. Mara's Python outputs and input files were already link-safe (`O_NOFOLLOW` since earlier releases).
- **Tests:** `project-runs-worker-selftest.py` (link to a host folder refused, link in place of a file replaced, removal without following, folder in the way, 0777 folders and 0666 files, no temporary file left) and `project-procs-worker-selftest.py` (a real program in `ember-py:2` creates the links, the next sync writes and removes nothing through them and still syncs the other file). With the 0.8.43 code the real test writes the file into the host folder.

## 0.8.43 - 02.12.2026

- **German language skill (issue #119):** New skill `ger-language` (German language, category Writing): articles and cases (der Core, den Core, dem Core, des Cores), word order, capitalisation, commas and frequent mix-ups (dass/das, seit/seid, wieder/wider); Mara's first person and the term "Stimmsequenzen". When proofreading, code, tool markers, file names, paths, quotes, numbers and the author's voice stay unchanged. It is an ordinary skill, not a required one: Mara picks it for grammar, spelling and proofreading requests (triggers such as grammatik, rechtschreibung, korrekturlesen, dass oder das), so it does not take context in every prompt. A longer reference with tables and examples (`references/ger_language.md`) loads on request. The library now has 107 entries; the full index stays below 3600 bytes (3573).
- **Loaded skills in the work view (issue #115):** "Skill geladen: werkzeuge" now reads "Arbeitsanleitung geladen (werkzeuge)", and a step "Schritt 1 von 6: Skill geladen" reads "… Arbeitsanleitung geladen": a skill is a work instruction Mara read, not a tool that ran. Only a real skill name is shown. The stored event titles (used by the usage statistics) are unchanged. "Core-Aufruf" no longer appears anywhere since the first-person narration.
- **Issues and pull requests:** The open list was checked against the source: #29, #43, #51, #52, #112, #349 and #356 closed as done, the draft pull requests #69, #133 and #396 closed (taken over in 0.8.42 or superseded), #374 got a status comment; the planning issues stay open.
- **Tests:** `skills-selftest.php` (ger-language optional, chosen for grammar/spelling/proofreading and not for other tasks, its rules and reference) and `work-events-ui-selftest.js` (the new labels, only a real skill id named); both catch the deliberate faults (skill made required, label removed).

## 0.8.42 - 02.12.2026

- **Open pull requests taken over:** Three draft pull requests from earlier sessions were checked against the current source. From #133 (skills, 0.5.82, no longer mergeable because its history is separate) six existing skills are deepened without new catalog entries: `react`, `nextjs`, `debugging`, `unit-testing`, `academic-research` and `threat-modeling`, each with a reference plan (`references/IMPLEMENTATION.md` for the first four, `academic-research/references/NOTEBOOK_WORKFLOW.md`, `threat-modeling/references/STATIC_ANALYSIS.md`). Mara loads them on request with `[SKILL: id/references/FILE.md]` like the other 48 reference plans; the draft's statements that references are not loaded were outdated and were corrected. `docs/COREAI_CLAUDE_SKILL_PORTABILITY.md` describes how the CoreAI skills relate to Claude Code's `.claude/skills/` (planning, no export). From #396 the user handbook comes in as `docs/USER_HANDBOOK.md`, updated from 0.8.33 to the current source (sign-in page, rating reaction by the account's Core, commands over several lines, rereads after compaction, counting of file changes, image save causes, Mara's handbook lookup); the handbook's copied skill snapshots are not taken over, because the runtime loads the skills from the repository. The Mara handbook from #396 is already in CoreAI since 0.8.39. #69 (a disabled pilot for generated project ZIPs from 0.5.31) is superseded by the project workspace, the file tools and the verified file cards and is not taken over.
- **Mara's handbook:** Part III points to the skills in the repository instead of copied snapshots that did not exist (two dead links); the status line says that CoreAI looks the handbook up since 0.8.39; `coreai.actions` (the rating reaction comes from the account's Core, 0.8.40) and `coreai.security` (the sign-in page, 0.8.41) are current.
- **Documentation:** The README links the user handbook and Mara's handbook; `docs/COREUI_SKILLS.md` names the deepened skills.
- **Tests:** No program code changed. `skills-selftest.php` (all six skills within the 2400-byte limit, the new reference plans found and loadable), `mara-handbook-selftest.php`, `skill-revisions-selftest.php` and the full test series ran.

## 0.8.41 - 02.12.2026

- **The sign-in page as a Terra-Net stage:** The page was a single card on a background that a white layer covered almost completely. It now shows the Terra-Net panorama, the title "COREAI: TCI INTERFACE" with the version, Mara in her cockpit with her name plate and a greeting for the visitor's local time ("Guten Morgen …", "Guten Abend …", "Noch wach? …"), a short Terra-Net console, the sign-in card beside her and four tiles that name what CoreAI can do (projects, images, research, voice). The console, the name plate and the greeting stay in the lower half of Mara's picture, so her face and eyes are never covered. On a phone Mara appears as an avatar with her greeting above the card, followed by the console and the tiles. The console line "Verschlüsselte Verbindung" says AKTIV only when the page arrived over HTTPS and warns otherwise; nothing about the server is shown before sign-in. Light/dark mode (dark card and greeting), the SoftGlass skin (rounded corners), the interface language and reduced motion (console at once, no blinking) are followed. New: `css/coreui-login-stage.css`, `js/coreui-login-stage.js`, `images/login_mara_cockpit.webp` and `images/login_mara_avatar.webp` (from the existing Mara reference pictures, 78 KB and 8 KB). Sign-in, registration, guest access, passkey and second step are unchanged.
- **English sign-in page:** With an English browser the passkey button said "MIT PASSKEY ANMELDEN", and after switching to registration the buttons were German ("KONTO ERSTELLEN", "SCHON EIN KONTO? EINLOGGEN"). The button texts are translated, and a text the page sets later is translated again (`js/coreui-ui-language.js`).
- **Tests:** `login-stage-selftest.cjs` (new, registered in both preflights): greeting by time of day in German and English, the HTTPS line, Mara's face kept free at 1440x900, 1366x768 and 1920x1080, the order on a phone without sideways scrolling, English texts also after the mode switch, reduced motion, dark theme and a sign-in. 11 of 11 deliberate faults caught.

## 0.8.40 - 30.11.2026

- **A rating is answered by the Core you chat with:** With an external Core chosen (gpt-6-luna), a thumbs up was answered by the local default Core ("Danke für den Daumen hoch."), which also had to be loaded for it. The rating endpoint (`api/console_actions.php`, `feedback_reply`) never applied the account's Core settings, so the reaction always went to the default Core; an external Core or another local Core chosen in the Core menu was ignored. The endpoint now applies them first, and the reaction gets the same persona text as the chat (an external Core has no Modelfile SYSTEM; Mara's own Core keeps its Modelfile). The work view names the Core that answered. The same fault hit **Compact now** (⇊, `compact`): it now summarises with the account's Core, like the compaction during a chat. A guest still always uses the default Core.
- **Tests:** `feedback-core-selftest.php` (new, registered in both preflights): end to end against a stand-in server, with the account's choice in an in-memory SQLite and the real `coreui_ai_runtime_apply()`: an external Core gets the reaction with Mara's persona (the key in the header, never in a log), another local Core gets it with its chat persona, no choice gives the default Core, a failed call gives no reaction; without the account's settings the reaction reaches the default Core (the reported fault); the endpoint applies the settings before both model calls. 8 of 8 deliberate faults caught.

## 0.8.39 - 30.11.2026

- **Mara looks up her handbook:** The operator's product handbook for Mara now ships in `config/mara/MARA_SYSTEM_HANDBOOK.md` (Markdown; a section is a `## area.name` heading with a `Search terms:` line) and is looked up in two places, never as a whole. When a tool reply of Mara in a project run is refused, her one correction carries the matching protocol section: a command over several lines gets `protocol.run`, a cut-off or unclosed file block `protocol.file_write`, a DONE or BLOCKED problem `protocol.done` and `protocol.blocked`, a rejected file change `protocol.file_edit`, repeated reads `protocol.recovery`. When someone in the private chat asks about CoreAI itself, up to two matching `coreai.*` sections (at most 1,400 characters each) go with the message, and the work timeline says "Ich habe in meinem CoreAI-Handbuch nachgeschlagen". The search finds a section by its terms in the message (also inflected: "aktualisiere" finds "Aktualisierung"), needs a question or a mention of CoreAI, Mara, the TCI or her Core, and leaves requests to build something ("Kannst du eine Webseite mit Suchfunktion bauen?") and general questions ("Wie funktioniert ein Update in SQL?") alone. The text is framed as product reference, not as an instruction of the person or a permission; the web server does not serve `config/`. A new section is looked up without code changes; a missing handbook changes nothing.
- **Handbook content:** `protocol.run` (commands over several lines are joined with `&&` since 0.8.36), `coreai.autonomy` (rereads after compaction, building section by section), `coreai.knowledge` (how CoreAI uses the handbook); search terms "Update" and "CoreAI Update" for `coreai.update`, "Daten löschen" for `coreai.retention`.
- **Tests:** `mara-handbook-selftest.php` (new, registered in both preflights): the parser (code fences, headings, sources), every mapped protocol section exists, the corrections carry them (repair prompt, rejected edit and repeated reads in real loop runs), 14 questions find their section, 17 tasks and general questions find nothing, a missing handbook, the chat paths and the work view. 21 of 21 deliberate faults caught.

## 0.8.38 - 30.11.2026

- **Reading a file again after the prompt compacted it no longer ends the run:** A project run with an external Core stopped after 13 steps: "Ich habe dieselben Projektdateien wiederholt im gleichen Stand gelesen. Der Auftrag ist deshalb unterbrochen." (repeated_project_file_reads). When earlier tool results grow past the mark, CoreAI shows older file reads only as size and hash and tells the Core to read the source again when it needs it; the read loop guard then counted exactly those rereads, added "Lies keine unveraenderte Datei erneut" and stopped the run. A reread now counts only while the earlier read is still shown in full, and after the guard's warning a file that was compacted may still be read. A Core that rereads files it can still see is stopped as before.
- **Work view:** The total steps of a project run are labelled "Arbeitsschritte gesamt"; "Bildschritte gesamt" stays for images.
- **Tests:** `reread-after-compaction-selftest.php` (new, registered in both preflights). With the 0.8.37 code it fails with the operator's error (repeated_project_file_reads after 8 reads); each of the two changes in the guard and the label are caught when reverted.

## 0.8.37 - 30.11.2026

- **Preflight on a host with a noexec /tmp:** After the update to 0.8.36 the operator's Compose preflight stopped with five errors: the host updater test (`coreai-updater.sh: Keine Berechtigung`), the uninstall runner test ("Compose down missing"), the sandbox image test (`.npm-cache/bin/x: Permission denied`), the image test (`args.jsonl` missing) and the image service test (`PermissionError` for `sd-cli`). All five wrote stand-in programs (or the sandbox's `/work`) into `/tmp` and ran them there; the server's `/tmp` does not allow running programs (`noexec`), which even root cannot override. CoreAI itself is not affected: the updater and installer run their scripts through `bash`, and sandbox runs use `var/ember_py`. The five tests now take a temporary folder where a small probe program really runs: `TMPDIR`, `/tmp`, `/var/tmp`, `/dev/shm`, then the project's `var/cache` (`scripts/lib/exec-tmp.sh`, `scripts/lib/coreai_exec_tmp.py`). Nothing was weakened; the tests check exactly what they checked before.
- **Tests:** `preflight-sync-selftest.py` refuses a fixed `/tmp` folder for stand-in programs in these five tests. Reproduced here with a `noexec` mount: the old image tests fail with the server's messages, the new ones pass; a helper without the probe fails again.

## 0.8.36 - 30.11.2026

- **A command over several lines no longer ends a project run:** With an external Core a project run broke off after 25 steps with "Projektauftrag ohne bestaetigten Abschluss unterbrochen" (task_decision_invalid, error type "ein mehrzeiliger AUSFUEHREN-Aufruf"): the Core wrote `[AUSFUEHREN: ...]` over several lines, and again after the repair. Simple lines are now joined into one command with `&&` (a later line runs only after the earlier one succeeded); a line ending in `&&`, `||`, `|` or `;` joins with a space, a trailing backslash continues the line, and comment and empty lines are dropped. A here-document, an open quote, shell blocks (`if`, `for`, `while`, `case`, functions, braces), more than 12 lines or more than 400 characters stay refused with the existing repair, which now also says to join simple commands with `&&`. A first line that ends in `]` with an open `[` (`test -f a && [ -s a ]` followed by more lines) is no longer taken as the end of the command. A joined command inside a DONE block is still refused.
- **Storage page self-test no longer fails at random:** `storage-ui-selftest.cjs` waited for "one item" after resetting the type filter and searching, but the audio list before it also had one item, so the wait could pass on that stale list (it failed in most local runs). It now waits until the filter is reset and until the one item is the searched file.
- **Tests:** `run-multiline-selftest.php` (new, registered in both preflights; 10 of 10 deliberate faults caught), `storage-ui-selftest.cjs` (10 of 10 runs green, before 1 to 2 of 8).

## 0.8.35 - 25.11.2026

- **Image folder repaired on every update:** The 0.8.34 preflight on the operator's server confirmed the cause of "Das Bild konnte nicht dauerhaft gespeichert werden": `var/console_media/images` belonged to root, so PHP-FPM could not save any image ("Image folder var/console_media/images is not writable for PHP"). With the operator's approval the Docker installer's `prepare_permissions` now creates the folder for PHP (33:33) and hands it and the files in it back on every install and update, so the built-in updater repairs an affected server by itself. The native installer already hands `var/console_media` to `www-data` recursively.
- **Image saving self-test on a real server:** `image-store-diagnostic-selftest.php` runs as `www-data` in both preflights but also read `scripts/preflight.sh`, which is readable for root only (`chmod 0750`), so it failed there. The preflight wiring checks (image and storage self-tests as `www-data`, the image folder check in both preflights) and the new installer check now live in `preflight-sync-selftest.py`, which runs as root and in CI; nothing was dropped.
- **Tests:** `preflight-sync-selftest.py` (image folder wiring and installer), `image-store-diagnostic-selftest.php` (runs as `www-data` with root-only preflights).

## 0.8.34 - 25.11.2026

Stabilisation release: an audit of every module by parallel reviewers, each fix checked again by an independent reviewer and covered by an offline self-test that fails when the fix is reverted.

- **Why project runs took half an hour and more:** Every step changed the middle of the prompt (step results were compacted on each call, repairs rebuilt the prompt, the skills block changed with the step), so Ollama could not reuse its prompt cache and read the whole prompt again, roughly 170 tokens per second on the CPU. Earlier step results are now compacted rarely and in batches, a repair builds on the prompt it just sent, the turn time is fixed per turn, the skills block stays the same during a project run, and the first answer with a tool starts the work loop without a second identical call. A Core that a running agent run still uses is no longer unloaded. Thinking on every step is unchanged; it remains the thinking switch in the chat.
- **Project run loop:** A step that only gave information (no process, nothing new read) no longer blocks the finish; library names such as Node.js or Three.js and files to delete or rename are not required files; a tool block sent together with DONE runs first; the same results again and again since the last file change end the run without a general step limit; plain research keeps its six steps; building a file section by section no longer counts towards the check after six and the pause after ten changes of one file; a rejected change no longer blocks the finish when the file already contains it; an ambiguous `=======` line changes nothing; the work event "Projektauftrag unterbrochen, Dateien bleiben erhalten" is saved again.
- **Chat and stream:** A stream ends when it stalls instead of after a fixed 600 s (first byte within the Core time limit, pauses up to 180 s, at most 3600 s); text that arrived stays with a note. After HTTP 4xx/5xx or a Core that stays silent there is no second request, only a short note. A variant, continuation or edit whose run ended is always closed, and an error never replaces a saved answer. A Core call waits while a live worker holds the Core instead of failing after 90 s. Memory and reflection run after the answer is done. Edit and regenerate wait for a running agent run. Lock files that cannot be opened no longer count as busy; SSE with invalid UTF-8 stays valid JSON.
- **Chat view:** A queued follow-up after a quick answer waits for the server's 4 s guard; a named SSE error ends the turn instead of 17 minutes of fast polling; Stop on a run that already ended frees the chat; a research job is still watched after the chat is redrawn; regenerate and edit after a chat switch no longer draw into the other chat; a message the server refused returns to the empty input; command and process polls of project files pause on another page or a hidden tab.
- **Account security:** Two-factor codes are limited per account (10 failures in 15 minutes), not only per session. Password reset is rate limited (one code per minute, three per hour and account) and its attempts are counted atomically. Office attachments and PDF text are limited to 8 MB of text and `pdftotext` has a time limit, so a small ZIP bomb no longer crashes a chat turn. Admin logs read only the end of a file. Database error texts no longer reach the browser.
- **File history:** Switching the working state deleted every saved revision of a file the other state did not have; back on the state, the file started again at revision 1. Revisions now stay and a returning file continues its history. Migration `058_project_file_history` (explicitly approved by the operator) moves the cascade from the file row to the project; deleting a project or a file still removes the history.
- **Image generation, "Das Bild konnte nicht dauerhaft gespeichert werden":** The image service finished, but saving the PNG failed and only reported `storage_failed`. The work timeline now names the cause (image folder missing, image folder not writable for the web server, file not written, database entry failed) and the error log records folder, owner, PHP user and free space. The Compose preflight ran the image and storage self-tests as root, and they created the real folder `var/console_media/images` as root when it did not exist yet, so PHP-FPM could not save images afterwards. These self-tests now run as `www-data`, a folder they create belongs to the owner of `var/console_media`, an empty `var/console_media` is no longer removed, and both preflights check that PHP may write the image folder.
- **Independent review of the combined changes:** A separate reviewer checked how the fixes work together and proved each finding with a scripted run against the branch and the base. Fixed: after a file was renamed, switching to a working state that still had the old name failed on a duplicate revision (the next revision now follows the newest one of the whole file); the same section inserted again and again was never counted, so such a loop was no longer paused (a section that is already in the file or was already inserted in this run now counts); a file asked for after six research steps was dropped without a word (it now runs and turns the run into a project run); lists such as "Erstelle folgende Dateien:" with one name per line, "Dateien: a.html, b.js" and a name at the end of a sentence were no longer required files; the earlier tool results in a project prompt now follow the Core's context window (about 1.5 bytes per token, at least 12 KB, at most 96 KB) instead of growing to 96 KB with an 8k window; only the streamed answer and the work loop steps of a chat turn wait for a busy Core (at most 900 s more), background calls give up after 90 s as before, so waiting requests cannot take every PHP worker; a run protects only the Core it calls now, so "one local Core in RAM" from 0.8.16 holds again; PDF text is read through `shell_exec` with the same byte cap where `popen` is disabled; a resumed run whose stream failed keeps the provider or timeout explanation.
- **Self-tests that crashed counted as passed:** The CLI exception handler exited with code 0, so both preflights reported crashed self-tests as passed. It now exits with 1 and names class, file and message. Twelve self-tests that checked outdated behaviour were brought up to the documented current behaviour with the same strictness; tests that need a database say SKIPPED without one.
- **Small fixes:** Profile editing focuses the name field; the uninstall status in Admin Core is requested only for the owner.
- **Tests:** `stabilize-security-selftest.php`, `stabilize-history-selftest.php`, `stabilize-frontend-selftest.cjs`, `stabilize-backend-selftest.php`, `stabilize-loop-selftest.php`, `stabilize-loop-journal-selftest.php`, `image-store-diagnostic-selftest.php` (all new, registered in both preflights); `progress-browser` and `image-progress-ui` now run in both preflights.

## 0.8.33 - 24.11.2026

- **A run that rewrites one file again and again:** After the 0.8.32 update the guestbook went on, but "fahren wir mit dem blog weiter" with Core Normal was still working after 44 minutes: Mara read and changed `blog.html` again and again (searches, a skill, rejected and saved changes in turn) and never reported the task as done. Project runs deliberately have no limit on their total steps or time. Following the operator's choice, saved changes of the same file are now counted per run: after six, Mara is asked once to check whether the task is done and to finish with the control block, or to name in one sentence what is still missing and change only that; after ten, the run pauses. Her answer then is an interim report that names every file changed in the run with its number of changes, says that each change can be undone in the Files tab, and offers "weiter" or ↻ to go on from the saved state. The run counts as interrupted, so the answer shows the retry hint from 0.8.31. Many different files, rejected changes and other tools are not counted; there is still no wall-clock limit.
- **Work timeline:** The check and the pause are told in Mara's words.
- **Found on the way, unchanged:** The work event "Projektauftrag unterbrochen; Dateien bleiben erhalten" contains a semicolon, which the work store does not accept, so it was never saved. The handover notes it.
- **Tests:** `file-change-pause-selftest.php` (new, registered in both preflights), `work-events-ui-selftest.js`.

## 0.8.32 - 24.11.2026

- **File changes with copied line numbers or other whitespace:** In a guestbook project with Core Normal, Mara's changes to `main.js` and `guestbook.html` were rejected again and again ("SUCHEN-Text stimmt nicht mit dem gespeicherten Dateiinhalt überein", "Änderungsblock nicht erkannt"); the run went on for half an hour reading and retrying. Small Cores copy the numbered read view with its `12 | ` prefixes, wrap the lines in a code fence, change the indentation or add trailing spaces. When the exact text is not in the file, CoreAI now looks for the same whole lines without line numbers or fence, then with trailing spaces ignored, then with indentation ignored. A match is used only when those lines occur exactly once; the new lines take over the file's indentation, and Mara learns how her text was matched. Ambiguous, misspelled or partial passages still change nothing, and every change stays all-or-nothing.
- **Change markers:** Indented markers, a colon after the marker word and the English words `SEARCH`/`REPLACE` are read like `SUCHEN`/`ERSETZEN`.
- **One line per rejected change:** A rejected change used to show three lines, two of them red with "Der Abschluss ist nicht bestätigt", although the run continued. Mara's own note now tells it once and says that she rereads the file, only when she really does; the raw step errors fold into the technical steps ("1 fehlgeschlagen"). Every other failed step stays visible, and the stop after a second rejected change of the same file is told in Mara's words.
- **Tests:** `edit-tolerance-selftest.php` (new, registered in both preflights), `work-events-ui-selftest.js`. `project-env-selftest.php` expected a numbered search line without indentation to be rejected; it now checks that this line is changed directly with the file's indentation and CRLF, and the rejection and reread are tested with a search that holds a line missing from the file.

## 0.8.31 - 24.11.2026

- **A note above the input:** One quiet line above the input, on every screen including phones, says that Mara can make mistakes and that a run which broke off can be repeated with ↻ under the answer. It uses the assistant name the person has set.
- **Try again at a run that broke off:** An answer whose run or task ended as interrupted or failed, or whose saved work timeline holds a run error or an unreadable tool reply, shows "Dieser Lauf ist nicht abgeschlossen." with a button "↻ Erneut versuchen". It generates a new answer for the same message, like ↻ in the action bar, which is highlighted for such an answer. Completed, cancelled and unsaved answers show no hint.
- **Tests:** `retry-hint-ui-selftest.cjs` (the note, its place above the input, no rule hides it on phones, the set name; five cases that offer a retry and six that do not; the button starts a new answer; the hint stands before the action bar), registered in both preflights.

## 0.8.30 - 24.11.2026

- **A tool block confirmed by the correction runs:** A homepage request with Core Normal ended with "Ich konnte meine Werkzeugantwort auch nach einem Korrekturversuch nicht sicher auswerten (tool_text_around_block)": the Core wrote its plan block with explanations, links or bracketed words around it, the one correction asked for only the block or a normal answer, and the Core wrote the same block with text around it again. Nothing was planned or built. The first reply with text around a block is still never executed (it may quote or describe a tool). When the correction again contains exactly one complete block of the same tool, that tool was chosen twice: the block runs and the text around it is dropped, neither executed nor shown. Mixed, fenced, unclosed, too short or example blocks and a different tool than in the first reply stay refused. The work timeline says that the block was confirmed.
- **0.8.18 test record:** The full suite of 0.8.18 finished after its merge: 204 passed, 16 failed; main 0.8.17 in the same environment: 203 passed, 17 failed. The data controls and voice input tests now pass; the one extra failure (`storage-ui`) only occurred under the load of the full run and passed three times on its own.
- **Tests:** `native-tools-selftest.php` (a block confirmed by the correction runs without the text around it; a different tool, two blocks, a fenced block, an example, a too short or unclosed block and a first reply without a tool stay refused; both correction paths), `work-events-ui-selftest.js`. 7 deliberate faults were caught; the eighth removed a check that the form check before it already guarantees.

## 0.8.29 - 23.11.2026

- Project replies are checked for public text before a draft can be accepted. If only filtered content remains, Mara gets one chance to choose the next action or provide a visible answer without repeating a verified file operation.
- The work timeline shows a draft as provisional. The saved-answer event confirms that the reply reached chat history.

## 0.8.28 - 23.11.2026

- After the live connection drops, chat actions follow the recorded server status even when a running request exceeds the browser’s old poll limit. A status connection failure and a server-confirmed expiry are reported separately.
- Reconnecting selects the saved reply from the matching regeneration or edit.

## 0.8.27 - 23.11.2026

- When a project reply claims its enabled file or test tools are unavailable, CoreAI reoffers the permitted markers once in the current run or when resuming.
- If the reply still yields no next action, CoreAI reports the interruption without repeating the contradicted claim. Concrete tool failures and verified completion keep their existing handling.

## 0.8.26 - 23.11.2026

- After switching project working states, Mara receives the active state’s file inventory. Earlier source excerpts are replaced with a note so they cannot guide edits on the new state.
- Repeated reads track individual line ranges. Before stopping a read loop, Mara gets one opportunity to choose a new section, edit or verification step.

## 0.8.25 - 22.11.2026

- Continue resumes an interrupted project from its verified work while keeping the current tool permissions. If the model wrongly reports that an enabled execution tool is unavailable, CoreAI offers one correction before ending the task. Tool execution and verification still require actual results.

## 0.8.24 - 22.11.2026

- Browser research keeps the active work timeline visible and adds verified browsing steps to it. The explicit live view opens in the same reply, and hidden-browser research streams steps only. A failed browser job ends its live timeline without clearing the recorded steps.
- Project file reads support numbered ranges. If an incomplete source excerpt is the only reported blocker and there is one matching continuation, the run reads the next verified range in the same turn.

## 0.8.23 - 21.11.2026

- Mara can start Playwright when Browser Research is enabled. The chat shows the live browser only for an explicit Research selection with live view enabled. Automatic research and research with live view off use the same text status, including after reopening the chat.

## 0.8.22 - 21.11.2026

- Reopening a chat during browser research reconnects its live view to the existing browser job. It preserves the active run and does not issue another inference request.
- The browser worker closes interrupted jobs after a restart so chats can recover. It leaves queued work available and never replays the interrupted browser actions.

## 0.8.21 - 21.11.2026

- Browser research opens explicitly supplied companion URLs before the first Ollama navigation decision when the starting URL also came from the user. This removes the model-dependent wait between those pages.
- Additional pages use the existing navigation and network checks. Successful responses contribute source URLs and short text excerpts.

## 0.8.20 - 21.11.2026

- Project edit recovery rereads current source without line numbers and focuses long files on the rejected patch.
- Project runs recognize alternating reads of unchanged files, keep each source once in the working context and stop sustained repetition.
- Requests to OpenAI gpt-6-luna use provider generation defaults to avoid an unsupported top_p parameter.
- Web and browser markers tolerate incidental spaces. Browser routing still requires the explicit research selection.
- Tool and project skills use supplied evidence first and continue with available editing and verification tools after a failed lookup.

## 0.8.19 - 21.11.2026

- Compose and Native preflight query the configured SearXNG endpoint through the browser worker and require an actual result link for a passing probe. Empty results and request errors warn with the configured host and port, including for independently managed search instances.
- Web search distinguishes a backend failure from a valid response without usable hits. Neither is counted as verified source evidence. A project stops retrying web search after three misses, even with different terms, and can continue with its available tools.
- A multiline project command is an invalid tool decision. Its single repair asks for a supported one-line command or a saved script. Unparsed commands are neither executed nor accepted as a final answer.
- After two consecutive identical reads of an unchanged project file, the model is told to use the file content it already has. The no-progress safeguard still applies if it repeats the read.

## 0.8.18 - 21.11.2026

- **A plain answer after tool work is Mara's answer again:** Since the task-control protocol of 0.8.13 every reply after a tool step in a project chat had to be a tool marker or a `[COREUI_TASK_DONE]`/`[COREUI_TASK_BLOCKED]` block. gpt-6-luna and the local Cores answered in plain text, also after the one repair (the work timeline of 0.8.17 showed `prose_only` with `done_reason: stop`, so nothing was cut off), and the person only saw "task_decision_invalid", even for an ordinary research answer in a project chat. Before 0.8.13 such an answer was simply Mara's reply. Now a reply that is still plain text after the one repair is her answer again: on the same evidence as a DONE block (the last tool step confirmed, no unresolved file edit, the task journal confirms the run) the run is completed; without that evidence the answer is shown with the note that the task is not confirmed as finished, and the run stays interrupted. The repair still comes first, so a Core that only announced its next step can still name the tool. A resumed run after a worker restart follows the same rule with the task journal.
- **Selftests never reach the real Ollama:** `api/config.local.php` of a real installation defines the Ollama address (`127.0.0.1:11434`) and wins over the environment. The external adapter selftest therefore sent its local test call to the server's own Ollama, failed with "local answer" in the preflight and, since 0.8.16, unloaded the loaded Cores before that call. The test now fixes the stand-in address as a constant before the configuration is read and checks that it is used; the live voice selftest does the same for its test server.
- **Two preflight checks follow the current code:** The voice input selftest looked for the final `done` event starting with `work_events`; since 0.8.14 it starts with `agent_task`. The data controls selftest expected the CSRF list `['archive_all', 'delete_all']`; since 0.8.8 it also names `workspace_ensure`. Both now check the same guarantees (the transcript after the answer, both actions behind the CSRF token) against the current code.
- **Tests:** `agent-loop-selftest.php` (a plain answer after the repair completes on evidence, is shown with a note and never completes after a failed step or without a confirming journal, a promise that stays prose ends the turn after exactly one repair without replay, the resumed run), `external-provider-selftest.php` (passes with an installation's `config.local.php`, which reproduced the preflight failure), `voice-input-selftest.php`, `data-controls-selftest.php`, `work-events-ui-selftest.js`. 13 deliberate faults were all caught.

## 0.8.17 - 20.11.2026

- **A cut tool block is named and repaired in smaller parts:** Continued project runs (extending an existing homepage) still stopped with `task_decision_invalid` and the error type "text only", with gpt-6-luna at step 23 and with local Cores. A `[DATEI_NEU: ...]` block that rewrites a whole page can run into the output limit; the answer then ends without `[/DATEI_NEU]`, no tool is recognised and the reply counted as text only. Its repair asked for the next tool, so the Core wrote the same page again and was cut again. A file or code block without its end marker is now its own form (`tool_unclosed`), an answer that ended at the length limit is named `output_truncated` (from Ollama's `done_reason` or the provider's `finish_reason`), and the repair says that nothing of it was saved and asks for a smaller next step: a short, complete skeleton with `DATEI_NEU`, then one `DATEI_AENDERN` block per section. The work timeline shows the error type, the reply length and how the call ended.
- **Project prompts stay within a budget:** Every model call of a project run carried every earlier tool result in full, so the prompt grew with each read file until a local window was full or the answer had no room left. Counted from the newest step, results stay complete up to 48 KB; older successful results above 1200 bytes are sent as size and SHA-256 with the hint to read the file again when needed. The newest result and every failed result always stay complete; the evidence and the task journal are unchanged. This also lowers the cost of long runs with an external Core.
- **Checking is work, not a blocker:** A run with gpt-6-luna ended with `task_blocked` because no test result existed for a static homepage. The task protocol now says what "checked" means (confirmed by a tool: saved or read file, command with exit code 0), that a missing check is the next tool step and that a blocker is only for work the allowed tools cannot do, for example a decision of the person. The project prompt names a check for a static page (`node --check`, a short Python command reading the HTML) and asks for large files in parts; the summary after the last change belongs in the DONE block.
- **A repeating web search ends the search, not the project:** A local Core searched the same words three times without usable hits and the whole project run stopped (`repeated_identical_tool_result`). A read-only tool (web search, chat archive, skill) that returns the same result three times now leaves the tool menu of this run and the work goes on; a repeated failing command or write still stops the run.
- **Answers with attached files stay answers:** A turn with attached files never runs plan or build tools, but the Core was still offered them. When it used one, its whole answer was replaced by "Werkzeugantwort nicht lesbar (tool_text_around_block)". Such turns no longer offer the tools, and a marker that appears anyway (for example copied from an attached changelog) is removed while the text stays the answer; nothing is saved or built.
- **Tests:** `agent-loop-selftest.php` (unclosed file and code blocks, cut answers, the repair without the cut page, a cut page repaired into a skeleton that completes, the result budget in a running loop, a repeating web search that ends the search and not the run, a repeating failing command that still stops, the new protocol and project prompt, attachment turns), `work-events-ui-selftest.js` (the new error types and notes). 19 deliberate faults were all caught.

## 0.8.16 - 20.11.2026

- **The repair shows the Core its own reply:** After 0.8.15 a run with gpt-6-luna still stopped with `task_decision_invalid`; the work timeline now named the form: text only, twice. The one repair told the Core that its reply was invalid but never showed which reply, so it wrote the same prose again. The repair now shows the refused reply (up to 4000 characters, only to the Core) and asks for exactly that text inside the DONE block when the work is finished, inside the BLOCKED block when it is blocked, or for the next tool marker. Completion still needs the verified tool evidence and the task journal.
- **Markers written the Markdown way:** `\[COREUI\_TASK\_DONE\]`, `**[COREUI_TASK_DONE]**`, `` `[COREUI_TASK_DONE]` `` and spaces inside the brackets count as the marker. A COREUI_TASK marker without brackets is named as its own form in the work timeline.
- **A blocker in Mara's words:** When the Core declared a blocker (`task_blocked`), its explanation was replaced by a generic sentence, so nobody saw why the work stopped. The explanation is now the answer, followed by the note that the project task is interrupted and saved files stay.
- **One local Core in RAM:** CoreAI keeps a Core loaded (`keep_alive: -1`), and every Core used once stayed: the image prompt Core, a higher tier for a single turn, a vision Core, the Core of another account. A server with 96 GB filled up and every Core became very slow. Before every local call, inside the serial model queue, the other local Cores now leave the RAM (cloud Cores take none here); switching to an external Core in the Core menu unloads the local Cores too. `COREUI_EMBER_SINGLE_RESIDENT=0` keeps the previous behaviour for machines with room for several Cores.
- **Tests:** `agent-loop-selftest.php` (Markdown markers, the malformed form, the repair with the refused reply, a prose finish that completes after the repair, a blocker shown in Mara's words), `external-provider-selftest.php` (against the stand-in Ollama: the other local Cores are unloaded before a local call, the cloud Core stays, an external call touches no local Core; the rule itself), `core-install-selftest.php` and `thinking-switch-selftest.php` (the external switch unloads after answering, inside the queue).

## 0.8.15 - 20.11.2026

- **External Cores in the Core menu:** The external adapter now offers several Cores of the provider instead of one fixed model name. In Admin Core > Operations > External adapter the owner loads the provider's list (**Load Cores from provider**, no tokens used), filters it, ticks the Cores CoreAI should offer (up to 50) or adds a name by hand. Each account chooses one in the chat's Core menu under **External Cores**, like a local Core; the chip shows its name with `· extern` and nothing is loaded locally. The **Core path** setting in Settings > AI profile is gone; an account that had chosen **External API** in 0.8.11 keeps using the first offered external Core until it chooses another one.
- **Multi-account rights:** The owner uses every offered external Core. Every other account, admins included, only uses the ones the owner releases under Admin Core > Users > Releases, the same releases as for local Cores outside CoreAI; guests never. The server checks this for the list, the choice and every turn, and falls back to the default Core when a release is withdrawn, the adapter is switched off or the Core is no longer offered. An external Core is never treated as a TCI tier, even when its name looks like one (such a name would otherwise have been open to every account).
- **Setting up the adapter:** The card has its own **Save adapter** button (the general Save no longer carries the adapter fields) and only the owner can change the adapter, because the address decides where the owner's key goes. **Check connection** works before the adapter is switched on, saves unsaved changes in the card first, says when the adapter is still off and names every offered Core the provider does not list. Unsaved card fields survive saving the key. The status line says exactly what is missing.
- **Mara's SYSTEM text for external Cores:** An external Core has no Modelfile. It now receives Mara's SYSTEM text from the operator Modelfile unchanged, like a raw local Core; from 0.8.11 to 0.8.14 it got none while the account's local choice was the default Core.
- **Project runs no longer stop on a correctly finished reply (`task_decision_invalid`):** A run with the cloud Core gpt-6-luna stopped after 24 steps although the work was done. The control decision of 0.8.13 accepted a DONE or BLOCKED block only when the reply started and ended exactly with its markers; the prompt itself asks for a public progress note before the next step, and a blank line after that note, a sentence before the block, the marker on the same line, a code fence or Windows line ends made a finished reply invalid. One complete DONE or BLOCKED block now counts however it is framed; the text outside it is not shown. Two blocks, an unclosed block, a block together with a tool marker or an unknown marker stay invalid, and completion still needs the verified tool evidence and the task journal. In project work the follow-up prompt no longer ends with "Antworte in deinem persoenlichen Anzeigenamen:", which invited text before the block; Mara's words belong inside the block.
- **Diagnosis without model text:** An invalid decision is classified by its structure (empty, text only, unclosed block, several blocks, empty block, block with a tool marker, unknown marker). The repair prompt names the form, and the work timeline shows it as the error type of the repair and of an interruption.
- **Tests:** `external-provider-selftest.php` covers the offered Cores, the provider list, the check while switched off, releases, the turn per account (owner, admin and user with and without release, guest, adapter off, Core no longer offered, old Core path) with SQLite and against MariaDB, and Mara's SYSTEM text. `external-provider-ui-selftest.cjs` covers the card, the releases and the Core menu. `model-access-selftest.php` covers external releases. `agent-loop-selftest.php` covers the framed DONE/BLOCKED replies, every invalid form, the named repair and a project run that completes after a progress note and a blank line; `work-events-ui-selftest.js` the readable error type. Literal checks in `core-tiers`, `vision-persona`, `thinking-switch`, `image-gen`, `settings-navigation-foundation`, `settings-theme-ui` and `context-slider-ui` follow the new wiring without weaker checks.

## 0.8.14 - 20.11.2026

- **Durable task journal (Issue #374, foundation):** migration 057 introduces owner- and session-scoped task manifests and an idempotent per-step tool claim ledger linked to existing agent runs. The original user turn remains the canonical goal, so no model-paraphrased request is used as authorization.
- **Crash-safe execution boundary:** project tools claim a unique step before execution, then atomically persist their verified result digest, file revision/hash where available, and a monotonic checkpoint. Duplicate/uncertain steps are not re-executed, preserving files after worker loss.
- **Model-independent integration:** normal CORE CHANNEL and project chat use the same agent journal; no changes to model settings, context windows, tool permissions, serial queue or project-step quotas.
- **Truthful run history:** cancelled/interrupted/failed/completed runs project into task status, with checkpoint metadata available to history views. Worker-stale reconciliation no longer leaves the task manifest falsely running.
- **Preflight and regression:** both native and Docker preflight require migration 057 and the task-journal selftest for account scoping, duplicate claims, crash uncertainty and privacy-safe receipts.
- **Safe automatic resume:** A response-less interrupted base run may restart from one unused, owner-checked verified checkpoint on chat reconnect. Ambiguous writes/commands stop; claimed operations never replay, and each checkpoint permits only one automatic restart.
- **Structural goal validation:** Exact filenames explicitly requested in the original user turn are checked against current saved project file hashes before task DONE is accepted. No model statement alone verifies the entire goal.
- **Mobile and history UI:** Persisted run state, last verified step and checkpoint are visible in message details, without changing old messages.
- **Remaining for Issue #374:** semantic requirement-by-requirement validation and shared plan/browser/Deep Research/media adapters are still pending, as are live-host crash/reconnect acceptance tests.

## 0.8.13 - 20.11.2026

- **Shared task-control protocol:** Tool-driven project work now requires an explicit next allowed tool, a declared blocker, or a terminal completion marker instead of mistaking arbitrary prose for a finished task. This is independent of language, local/remote model and file type.
- **One safe format repair:** Missing or malformed control decisions cause one same-turn decision-only correction. No already verified file, command or server action is replayed. On repeated invalid output, the run is marked interrupted and saved files are retained.
- **Real completion evidence:** A model assertion cannot complete an agent run without at least one confirmed successful tool result, or while a file edit remains unresolved. Model text alone is not a verification of the entire original goal.
- **Run state correctness:** An interruption message is saved for the user, but the agent run remains interrupted rather than completed. Interrupted runs receive a terminal timestamp. Existing explicit cancellation, tool failures, external empty-response recovery and model queue remain intact.
- **Regression tests:** Multi-step tool dispatch, malformed prose in German and English, repaired next action, a real terminal response, missing/failed evidence, and backward-compatible research chains.
- **Follow-up architecture:** Server-owned goal manifests and durable checkpoints are still needed for full objective-by-objective completion validation and restart across worker deaths. This release does not claim those features.

## 0.8.12 - 20.11.2026

- **Autonomous external API follow-up recovery:** A completed but empty OpenAI-compatible reply after a verified project tool step can now be requested once again with a compact, auditable project history. Already completed file operations are not replayed.
- **No blind paid retries:** HTTP 400/401/429, provider failures, interrupted responses, rate limits and local Ollama empty answers remain interrupted, with honest diagnostics instead of duplicated tool actions.
- **Lean recovery preserves source of truth:** Only older successful, large tool results become verified size-and-digest receipts. The latest result remains complete and the Core can reread exact files whenever needed; ordinary uninterrupted project prompts are unchanged.
- **Diagnosis and privacy:** Work events retain provider category, HTTP code, cURL error number, finish reason and token counts, without API secrets, prompts, generated code or private reasoning.
- **Regression coverage:** Unit tests cover a successful recovery, rate-limits and invalid completions without retry, compact receipts, and an end-to-end OpenAI-compatible reasoning-only response with HTTP 200 and no content.
- **Next step:** Deployment must confirm the real API error category and successful autonomous completion in a normal and a project chat. A true provider error is not fixed by this recovery path.

## 0.8.11 - 20.11.2026

- **External OpenAI-compatible adapter finished (CF-003, CF-005):** The adapter prepared since 0.3.0 now works. The owner sets it up in Admin Core > Operations > External adapter (display name, base URL with HTTPS or `http://` only to `127.0.0.1`/`localhost`, the provider's model name). The card shows what is missing and **Check connection** asks the provider for its model list with that key, without using tokens (key refused, unreachable, rate limited, model not listed).
- **API key without editing files:** The owner pastes the key into the card and saves it; it is sealed with AES-256-GCM (key derived from the server configuration, so a database copy alone does not reveal it), never sent back to the browser and can be removed. Admins only see whether a key is stored. A key in the server configuration (`COREUI_EXTERNAL_API_KEY` or `STU_EXTERNAL_API_KEY`) still works, takes precedence and locks the field. A stored key that can no longer be read (the server configuration changed) is reported so it can be pasted again.
- **For comparison runs:** The owner and admins choose **External API** as the Core path under Settings > AI profile (Expert); normal accounts and guests cannot (the server refuses it and falls back to local on every turn). Only the inference endpoint changes: prompt, skills, project tools, work loop, serial model queue, cancelling and time limits stay exactly as with the chosen local Core, so a fault can be reproduced with a cloud Core to rule the local model in or out. Each call appears in the work timeline and the usage statistics as `extern:<model>`.
- **Translation:** Both model calls (synchronous, including the streamed file preview, and the SSE path) send OpenAI `chat/completions` requests (messages, pictures as data URLs, temperature, top_p, seed, stop) and turn the answer or event stream back into Ollama's shape: content, `reasoning_content`/`reasoning` as thinking, finish reasons (a cut answer is noticed), token usage, and provider errors. A stream that breaks off stays incomplete. Ollama-only settings (thinking switch and level, `keep_alive`, context window, output limit, `top_k`, tuning options) are not sent, and the local context window is not learnt from external answers.
- **Security:** The key is only read when a request is built and only sent in the `Authorization` header; provider error messages are shortened and key-like tokens are removed before they reach the error log or Admin Core. Base URLs with credentials, query or fragment are refused.
- **Stays local:** Voice transcription, live voice conversation, the browser research worker and image generation.
- **Tests:** New `scripts/external-provider-selftest.php` (pure translation, permission, the sealed key, connection test, and end to end against an OpenAI-compatible stand-in server on 127.0.0.1 with the real `ember_call_ollama()` and `console_stream_ollama()`) and `scripts/external-provider-ui-selftest.cjs` (the Admin Core card in a browser: key sent once and the field emptied, invalid key, switching on, connection test, removing, server key locked, Admins without key rights, phone), both in both preflights with English terminal messages. `profile-stats-selftest.php` follows the new usage wiring without weaker checks.

## 0.8.10 - 20.11.2026

- **Empty follow-up after a verified project step:** Mara now reports the interrupted project operation rather than silently dropping the answer. Confirmed files and revisions remain intact; no speculative overwrite or unbounded retry is performed.
- **Terminal UI on missing assistant response:** a failed SSE run freezes the work timeline, preserves confirmed events, removes the running timer and marks the response as failed instead of displaying “Arbeite weiter” indefinitely.
- **Bounded provider diagnostics:** failed empty-response runs record Ollama token counters, stop reason, response/thinking sizes and HTTP status without exposing private reasoning or model output.
- **Regression coverage:** an empty model follow-up after an actual file read is exercised by the agent selftest; the UI selftest checks that the empty-response branch terminates correctly.
- **Limit:** the underlying provider cause of the observed 12B empty content is not yet established. Live-host acceptance must verify actual Ollama num_ctx, done_reason, transport outcomes and the terminal UI after deployment.

## 0.8.9 - 20.11.2026

- **No more endless guestbook edit retries:** The agent previously compared complete tool inputs, so a different failed patch for the same file evaded its no-progress detector. After a rejected exact-match edit Mara now re-reads the actual saved file and can try a corrected patch once. A second failed edit stops this same-file error loop.
- **Actionable, safe errors:** Tool outcomes distinguish mismatched or ambiguous SEARCH text, malformed edit blocks, missing workspace and database/storage problems without displaying source code or private reasoning. Storage failures and unsuccessful re-reads stop instead of causing more writes.
- **Preserved autonomy:** Verified project steps still have no arbitrary overall cap. A saved successful file write clears its own error counter. Previous file versions are never silently overwritten by an unsafe fallback.
- **Regression and Preflight:** Added a reproduction of the guestbook.html failure with changing patch payloads, a verified read-before-retry and successful correction, nonrecoverable database failure handling, and a new mandatory Preflight contract.
- **Validation limit:** Screenshots did not expose the original exact patch rejection cause. The observed runaway retry mechanism is fixed in source; the live host must still be tested after merge.


## 0.8.8 - 19.11.2026

- **Full developer tools in normal chat:** Added **Entwicklung** beside existing chat controls on mobile and in the desktop information rail. It opens a responsive modal containing the *original* Project Files editor, safe web preview, development server/process controls, command runner, revisions and ZIP tools. No duplicate file editor or fake preview is created.
- **Private chat workspace backend:** Migration 056 adds hidden, session-bound project backing records. Every new normal chat provisions a workspace after its first message; older chats provision on their next authenticated work turn. Workspaces do not appear in the Project directory and do not change the normal chat memory scope.
- **Ownership and lifecycle:** Workspace APIs enforce account ownership, session locks, CSRF and existing sandbox/file validation. Deleting the chat cascades its private workspace, source versions and histories. Project chats continue using their existing project storage.
- **Files and autonomy:** The normal chat can now use the real project file read/edit/write loop, persistent verified outputs and preview without being moved into a Project. Removed misleading project-only error messages and guarded against replaying an old full-site plan over newer saved files.
- **Native tool robustness:** Safe single-block replies can include a filename in backticks, but executable code, examples, markdown links, ambiguous blocks and incomplete tool markers are still rejected.
- **Testing:** New chat workspace SQLite regression, shared UI integrity checks, mandatory host Preflight and source contracts. Runtime verification of the installed server is still required.
- **Limitation:** Moving a file-backed ordinary chat into an organizational Project requires a deliberate future file handoff; files are not automatically merged on assignment. No live deployment claimed.

## 0.8.7 - 19.11.2026

- **Active local Core retention:** Default `COREUI_EMBER_KEEP_ALIVE` is now numeric `-1` rather than `15m`; preload, synchronous Ollama chat and streaming all use the same request-level value. Explicit configured numeric strings normalize to JSON numbers, while custom duration strings remain available. Switching local Cores still explicitly unloads the old one with `keep_alive: 0` under the model queue.
- **Existing-project next-page requests:** When the account-owned project chat already has saved source files, skip the historical saved-plan auto-build classifier. Requests such as adding `blog.html` use the existing guarded `pfile_read`/`pfile_edit`/`pfile_write` loop and keep prior files intact.
- **Prompt clarification:** Normal and compact project-file instructions prioritize the latest user request and existing project files over the old completed plan. New or file-empty project work still follows the existing approved plan-building path.
- **Regression coverage:** Added keep_alive normalization and all-three-call-path checks, an active-file-project routing test, and a new-page file-write test preserving index.html. The mandatory offline Preflight gate protects model residency semantics.
- **Limitations:** `keep_alive` governs loaded model residency, not restoration of a previous KV cache or reconstruction of conversation context. Existing explicit local config overrides still take precedence. Live Ollama and installed server must be checked after merge.

## 0.8.6 - 19.11.2026

- **Existing-project tool recovery:** A model reply with a single identifiable, but malformed, `PROJECT_BUILD` or `PLAN_APPEND` marker now receives a matching in-turn correction prompt. Previously the generic example was `PLAN_SAVE`, which could abandon an already started build or extension.
- **Safe parsing preserved:** Native tools still require a valid singular instruction; quoted/fenced illustrations, ambiguous multi-tool outputs and malformed blocks are not automatically executed. Owner/project checks and all file revision controls remain unchanged.
- **CPU repair timeout:** Streaming tool-format repair now uses the configured model timeout rather than an obsolete fixed 180 seconds. Both streaming and synchronous correction avoid redundant skill expansion and thinking overhead.
- **Regression coverage:** Added tests for the observed `tool_text_around_block` failure, tool-specific repair, mixed-marker refusal, in-context formatting and full-model timeout; the mandatory Preflight sync gate enforces these contracts.
- **Scope:** Neither a published website nor a successfully rendered plan proves that a particular project file was written. Real host, account and project-write smoke checks remain required.

## 0.8.5 - 19.11.2026

- **Pinned navigation restored:** `Angeheftet` appears immediately below the single `Projekte` link and above `Letzte`, not above Projects or hidden when it contains no chats.
- **Pinned projects are back in the sidebar:** Existing server-stored project pins now render as direct open/unpin shortcuts alongside pinned chats. The project directory remains the only full project listing.
- **Project chats can be pinned:** A chat inside a project stays visible in `Angeheftet` without reappearing in the general recent-chat section. Pinned shortcuts stay visible when viewing archived chats.
- **Mobile/desktop behavior:** The pinned project rows share the old fold preference, fit touch targets and show a small empty state when nothing is pinned. Existing locked-chat navigation is unchanged.
- **Tests and Preflight:** The sidebar selftest exercises the actual shared count and pinned project actions. The mandatory Python Preflight sync check enforces placement and renders even on hosts without Node.js.
- **Deployment:** A passing CI does not verify the current host's browser cache or runtime; confirm after update.

## 0.8.4 - 19.11.2026

- **No more manual Continue after a completed plan:** `PLAN_CONTINUE` now reaches the guarded project build authorization after finishing or finding an already completed plan; it no longer returns early or skips the build step.
- **Original task provenance:** The backend reconstructs the initial owner-scoped user request from checksum-verified, consecutive plan versions. A later `Continue` is treated as a continuation of that specific request rather than a new planning-only request.
- **Authorization preserved:** The intent classifier receives the original request and the current follow-up, giving explicit later cancellation or scope restriction precedence. Replaced, unrelated plans cannot inherit earlier build authority.
- **Consistent dispatch:** SSE and synchronous early-build routes also use the verified original request when an existing plan has reached completion.
- **Real regressions:** Tests simulate a multi-turn homepage request, `Continue`, a completed plan and exactly one verified file-writer call, including a new unrelated plan and account isolation.
- **Mandatory Preflight:** The source sync check now enforces the original-request handoff in both execution modes.
- **Live validation:** CI proves the guarded execution path, not live Ollama behavior or host updater success.

## 0.8.3 - 19.11.2026

- **Plan-to-build handoff:** Clarified that the Markdown planner is only a subtask. After verified plan completion, the independent model-controlled build selector recognizes explicit requests such as "Kannst du eine Homepage erstellen?" without requiring another user Continue. No automatic build is authorized from plan prose alone.
- **Model recovery:** If the planner returns commentary or an incorrectly formatted marker instead of inert Markdown, CoreAI makes one safe corrective model call within the same turn. The plan remains versioned and no code is executed until the normal guard approves it.
- **CPU model timeouts:** Both synchronous and streaming plan continuations now use the same configured model timeout policy as the main request, replacing the hard-coded 180 seconds. Focused plan calls disable unnecessary reasoning and SKILL expansion.
- **Accurate stop reasons:** Interrupted plans now explain the actual failure category in the chat and the public work log, rather than only saying the plan could not be finished.
- **Preflight project versions:** Repaired the omitted `project-vcs` SQLite fixture for the `description` migration and made positional inserts schema-explicit. Both Preflights now expose PHP stderr and exit status for this test. Added project-vcs to the schema drift guard and CI regression suites.
- **Coverage:** Added an end-to-end scripted polite-homepage request through draft correction, verified plan, explicit build classification and actual writer invocation.
- **Production validation:** CI cannot reproduce the installed server's Ollama performance, worker lifetime, or host storage permissions; verify after merge.

## 0.8.2 - 19.11.2026

- **Autonomous planning continuation:** Removed the four-call and 240-second production cutoffs. Mara continues a server-owned project-planning turn while each result adds verified, versioned Markdown, until it is explicitly complete or a genuine failure/cancellation prevents progress. Finite rounds remain available for deterministic tests.
- **Preflight diagnostics:** Both Docker and native host Preflight now preserve PHP stderr and report process exit status for nine project/skill tests instead of hiding silent failures behind `Unknown error`.
- **Eight Preflight regressions repaired:** Project and skill SQLite fixtures now include the `description` column required by the real project schema. Positional test inserts were made schema-explicit, while production ownership checks remain strict.
- **Schema drift guard:** The mandatory Preflight sync test now compares the production project-readiness columns against all affected SQLite fixtures, preventing this recurring breakage.
- **Project work duration:** Removed a separate ten-minute project-agent cutoff; cancellation, stalled work and actual errors still terminate safely.
- **Real regression coverage:** Added a six-checkpoint planner test and an offline GitHub workflow that runs all nine reported project and skill selftests separately, revealing actual assertion failures or process exits.
- **Verification scope:** GitHub's offline tests are distinct from host MariaDB, Ollama and sandbox checks; runtime rollout still requires server Preflight.

## 0.8.1 - 19.11.2026

- **Navigation recovery:** The async private-chat send now saves its queued server-owned agent run before acknowledging. Returning from Settings claims a queued run once or observes an already running run without restarting it.
- **Saved public work:** Live work events remain associated with the original session while another conversation is open.
- **Image stability:** Standard final replies replace only their typing row, preserving uploaded images, avatars and existing work cards. Image decoding runs asynchronously.
- **Real file reads:** Authorized read-only recovery supports the operator's "Ich lese dir jetzt script.js durch" phrasing, never inferred edits or commands.
- **Regressions:** Added checks for restored runs, exact read phrasing and incremental message rendering. Live production validation remains pending.

## 0.8.0 - 19.11.2026

- **Reliable project-file tool handoff:** The fast private-chat SSE endpoint now recognizes authorized project-file, process and version-control tool markers before publishing a final response. It checks again after truncated-response continuation.
- **Mara reads instead of only promising:** When a Core writes an unambiguous first-person promise such as "Ich lese mir jetzt style.css durch" without a DATEI marker, the authorized project agent can recover the requested **read-only** action. Only project-scoped files are accessible through the existing path/ownership validation; no changes, commands or browser actions are inferred from prose.
- **Work loop keeps going:** The same recovery is applied between genuine tool results and the next model turn; the run continues with verified file contents rather than treating the promise as a completed task.
- **Tests and preflight synchronized:** Added explicit safe/unsafe and whole-loop regression tests; the image-generation stream contract now includes project tool routing without weakening the original image checks. Release and numeric asset fingerprints updated.
- **Rollout:** Verified offline by CI; server/Ollama and phone/desktop live checks are still required to establish actual behavior in the installed system.

## 0.7.99 - 19.11.2026

- **CoreAI Holo project directory:** The project overview now uses the native blue/gold palette and dynamic light/dark theme tokens instead of hardcoded dark project cards, black search fields and gray labels. Cards, filters, buttons, headings and empty states share CoreAI's angular design.
- **One project details action:** The ellipsis menu exposes a single **Details bearbeiten** action for name, description and advanced project options. Duplicate **Projekteinstellungen** and unnecessary **Projekt öffnen** options were removed.
- **Desktop and mobile menus:** Desktop project actions are anchored popups without a full-screen overlay. Mobile retains the dismissible bottom sheet and backdrop.
- **Accessibility:** Clear focus outlines, mobile-sized touch targets, responsive sizing, reduced-motion support and a dynamic search-result project count.
- **Regression coverage:** Project UI tests check that duplicate settings cannot reappear and the directory follows light/dark CoreAI tokens.

## 0.7.98 - 19.11.2026

- **Mobile project navigation:** The chat sidebar now has one direct **Projekte** link to the dedicated directory, without expanding project folders or nested chat lists. A searchable and sortable directory offers project cards, pinning, project actions and a back breadcrumb. Locked chats remain accessible separately.
- **Project details:** A compact mobile editor shows the project name and a separately stored description, with Save and Cancel. Existing model instructions, memory mode and Space placeholders remain under advanced settings.
- **Scoped metadata migration:** Database migration 055 adds an optional project description without converting it into prompt instructions. Project APIs validate updates and retain user/project ownership checks.
- **Touch navigation:** Project actions use a mobile bottom sheet with an overlay and explicit close control. Folder and chat actions remain separate.
- **Regression protections:** The project UI contract covers the new controls and description persistence; Compose and native Preflight register the test. SQLite fixtures were synchronized with the new schema.
- **Validation status:** Changes are proposed in draft PR #357; no production server or actual Android end-to-end verification is claimed. A full Holo theme pass follows functional approval.

## 0.7.97 - 18.11.2026

- **Visible, continuous project work:** Mara can write short, deliberately public progress updates before individual authenticated tool steps. Her status, next action and confirmed tool outcomes appear inline while the same project run continues, following the operator's Claude-Code reference screenshots.
- **Verified outcomes, not fabricated thinking:** Command exit codes, process launch and server reachability are reported from real tool results. Public commentary never exposes hidden Ollama reasoning, raw prompts, secrets or unverified source text.
- **Accurate expandable activity groups:** Unbounded project steps such as "Schritt 2: Projekt ausfuehren" are grouped as technical actions instead of being confused with public narration; counters distinguish actual returned tool outcomes and failures.
- **Regression coverage:** Expanded agent-loop and work-event UI tests are already executed by both preflight variants; cache fingerprints and release metadata updated. Live Android / production validation remains required before deploy.

## 0.7.96 - 18.11.2026

- **English-only terminal output:** Installer, migration and both Preflight variants now present CoreAI-authored operator status messages in English, independent from the application's UI language. Replaced raw selftest success stdout with explicit English pass labels after each real test completes.
- **Migration output:** Removed the remaining German progress and completion messages emitted by `scripts/migrate.sh` during setup/update. Corrected a mixed-language installer status line and account/Markdown preview diagnostic prefixes in both Preflights.
- **Guard against recurrence:** Expanded the existing `scripts/terminal-language-selftest.py` to catch unreviewed raw PHP/Python selftest success text as well as non-English migration messages. Both Preflights execute this check and the unconditional Preflight Sync GitHub workflow runs it on every PR.
- **Permanent policy:** Documented the mandatory English CLI contract in `AGENTS.md`, `CLAUDE.md` and `docs/VERSIONING_POLICY.md`. All existing exit codes, security checks and test execution remain unchanged. Full host Preflight and owner updater still need live verification.

## 0.7.95 - 18.11.2026

- **Preflight Sync Gate:** After every change, contributors must inspect both Compose and Native preflight requirements, synchronize affected test expectations and execute real offline regressions. The gate runs on every pull request regardless of changed paths and cannot substitute for a live host preflight.
- **Fix broken long-plan checks:** Replaced the obsolete 12,000-byte plan rejection assertions in model project-intent and project handoff selftests. They now require verified 12k+/13k+ plans to reach the approved builder completely, including final acceptance requirements. Prevents selftest-only failures that blocked healthy installed CoreAI updaters.
- **Two-mode enforcement:** Both shipping preflights execute a new dependency-free contract test that validates required test registration and stale plan-limit assumptions. New regression workflow runs PHP syntax, project-planning, source/ZIP, agent-loop and development environment offline tests on every PR.
- **Release safety:** A failing preflight blocks the merge/release; no bypass or downgrade of checks. Full Compose/Native host checks and live update validation remain required on the target machine.

## 0.7.94 - 18.11.2026

- **P10 practical failures, draft fixes:** Remove the remaining downstream 10-output limits in the Python artifact worker, PHP manifest validation and generated-file card view. Previously a successful project with more than ten sources could be silently truncated or hidden after creation.
- **Autonomous project tool work:** A linked project chat no longer uses the arbitrary six-tool turn ceiling. It keeps the existing serial model queue and instead checks cancellation, a real wall-clock resource budget and repeated non-progress. Tool events distinguish verified success, unverified state and errors rather than marking every tool request successful.
- **Development-server proof:** Starting a process is not proof of a working development server. The server-start tool now supplies the process ID, port and the outcome of an actual GET / through the isolated worker, and only logs success for a successful HTTP response. Unrecognized model-authored `[linux-shell: ...]` is explicitly reported as not executed.
- **Import existing chat projects:** In the chat's generated file section, **Import into project** explicitly creates/uses an owner-scoped project workspace for that chat and imports verified downloaded ZIP/text sources transactionally, with CSRF and checksum checks. The action is optional; producing a download alone never changes a chat's project assignment.
- **Test fixtures:** Regression cases for 25 generated artifacts through worker/PHP, more than six chained project tools, invalid shell markers and verified server startup. Static checks only in the GitHub branch, no productive server or end-to-end live acceptance yet.
- **Outstanding P10 work:** Durable automatic resumption after killed workers, broader model-native tool protocol correction and real Android/Netcup acceptance remain open under issue #349; this is not yet a claim that every P10 scenario passes.

## 0.7.93 - 18.11.2026

- **Autonomous plan-to-build handoff (P10):** A complete, durably saved Markdown project plan is a checkpoint, not necessarily a final answer. When the original authenticated user request explicitly authorizes creating the project, the existing model-controlled build-intent selector now authorizes the same turn to continue directly to the verified project writer. No manual `continue` is needed for that transition.
- **Plan-only security:** A user who requested planning, an incomplete plan, cancellation or an invalid/ambiguous classifier response never triggers an automatic build. Ownership, session, source message and saved plan-version checks remain mandatory.
- **Tool guidance and tests:** Clearer compact/full prompt distinction between planning and approved building. Regression tests exercise successful direct continuation, plan-only requests, and failure-closed classifier output with SQLite fixtures.
- **Still open:** Persisted long-running workflow checkpoints, robust malformed-marker recovery, project-workspace handoff, actual server/HTTP verification and full live P10 acceptance remain in issue #349. PHP lint and end-to-end tests pending.

## 0.7.92 - 18.11.2026

- **Unrestricted project source count (P10):** Removed the arbitrary nine-source ZIP limit and tenth-artifact slot restriction from approved manifests, file-collector paths, and the trusted ZIP writer. The requested files are validated individually; ZIP integrity and sandbox budgets remain enforced.
- **Approved plans:** Removed the unrelated 12,000-byte plan-build gate. Completed plans can now provide their full approved filename manifest; model prompts still use relevant sections to respect actual context windows.
- **Regression tests:** Added coverage for ten and 25 source files, including incremental named-source recovery. A real PHP/worker validation is still required before production merge.
- **Next P10 work:** Autonomous plan-to-build continuation, protocol error recovery, project workspace handoff, and verified server starts remain tracked in issue #349.

## 0.7.91 - 18.11.2026

- **Mara knows her project environment (P10):** In a project chat her prompt now describes the environment that came with P10: the sandbox with Python 3.12 and Node.js 24 (npm, npx) and internet access, a read-only system, saved project files as the working folder, changes made by a command that are not kept, the **Preview** the person sees in the Files tab (HTML pages, and a running server under **Processes**), and the process running now. The short prompt for small Cores no longer says "Python 3.12" only. Without the Python tool the prompt says that commands, tests and processes are not available in this chat, so Mara does not claim to run anything. Outside a project one line tells her that project chats have this environment.
- **Mara runs processes herself (CF-035, CF-040):** `[PROZESS_STARTEN: command]` starts a program that keeps running (a port in the command, such as `http.server 8000`, `--port 5173` or `PORT=3000`, makes it a server), `[SERVER_STARTEN: port command]` starts a development server on that port, `[PROZESS_AUSGABE]` reads state and newest output, `[PROZESS_EINGABE: line]` answers the program (the work view does not show the line), `[PROZESS_BEENDEN]` stops it with the real exit code, and `[SERVER_ABRUF: /path]` requests a page or interface of the running server (status, type and content; a local address in front such as `http://localhost:8000` is dropped). The tools wait for the sandbox worker, never call a process "running" that nobody has taken yet, and tell Mara that the person reaches the server through the **Preview**, not through localhost. They are offered in project chats with the Python tool and migration 048 and follow its switches; markers that did not run never reach the chat.
- **Tests:** New `scripts/project-env-selftest.php` (markers, ports, texts, work loop, safety net, hints, wiring, the tools against SQLite with a stand-in worker and a whole turn of Mara; MariaDB with `COREUI_SELFTEST_DB=1`; with `COREUI_SELFTEST_SANDBOX=1` end to end with the real worker and Docker: Mara starts a server, reads its JSON, changes a page and sees the change served, stops it with exit code 143, and answers a program that asks), in both preflights with English terminal messages.

## 0.7.90 - 18.11.2026

- **Fixed revisions of skills (roadmap P13, step A, CF-045):** Every change of an own skill (saving it, adding, editing, renaming or deleting a companion file, restoring, importing) is kept as a fixed revision with its details, its instruction and all companion files. A save without a change makes none. Contents are stored once per skill; the last 100 revisions are kept and contents nothing refers to go with the older ones. A skill from before this version gets its current state as revision 1 ("Stand vor den Revisionen") with its next change.
- **History, compare, restore:** The skill editor shows the current revision and has "Verlauf": every revision with who made it, when, and what it changed (fields, instruction, files new/changed/removed), each downloadable as a ZIP. "Vergleichen" shows two revisions (to choose freely) line by line, fields and companion files included. "Wiederherstellen" asks first and brings a revision back as a new revision on top; the ones in between stay. A project that is gone meanwhile, sharing without the right to share, or a short name another skill took are not brought back silently.
- **No unnoticed overwriting:** Every change names the revision it started from. When someone else saved in between, the change is refused ("Jemand hat diesen Skill inzwischen geändert"), the text stays in the editor, and the person can look at the differences, save anyway on top of the newer revision or reload. A companion file says the same and is saved on top with the next try.
- **Packages (CF-046):** "Exportieren" downloads the skill, or one revision from the history, as a ZIP with one folder: `SKILL.md` (front matter in JSON notation: name, title, description, triggers, requires, priority, format, then the instruction) and the companion files. "Importieren" in Settings > Skills takes such a package, also the plain `SKILL.md` of other tools with only `name` and `description` (YAML lists too): as a new skill, as a new revision of the own skill with that short name ("Als neue Revision übernehmen"), or under another short name. Refused, with nothing changed: no ZIP, no or two `SKILL.md`, paths that leave the package, absolute paths, links, binary or too large files, more than 20 files, more than 100 entries or 1 MB unpacked, a newer format, a wrong front matter. Files outside the four folders and unknown front matter keys are skipped and named.
- **Mara keeps her revision:** The work event "Skill geladen" records the revision of an own skill in its details; a change during her turn does not reach that turn, the next turn takes the new revision.
- **Fixed:** The readiness checks of the skill store (migrations 052 to 054) now remember their answer per connection in a `WeakMap`; before, a new connection could inherit the answer of a freed one with the same object id. The export link has no `download` attribute, so the browser names the file after the server (`wochenbericht.zip`) and not after the address.
- **Database:** Migration `054_skill_revisions` (revision counter of a skill, revisions, their files, contents by SHA-256; all go with the skill; the author becomes empty when the account is deleted).
- **Not yet (P13 B):** separate rights (read, use, change, share) and improvements proposed by Mara as a reviewable diff.
- **Tests:** New `scripts/skill-revisions-selftest.php` (SKILL.md written and read, revisions, conflicts, history, restoring, the oldest beyond 100, export, import, refused and skipped package entries, the acceptance exported, imported again and set back, Mara's turn; MariaDB with `COREUI_SELFTEST_DB=1`, migrations 052 to 054, 054 twice) and `scripts/skill-revisions-ui-selftest.cjs` (Playwright), both in both preflights with English terminal messages.

## 0.7.89 - 18.11.2026

- **Test results of 0.7.84 (P12 B) recorded:** Pull request #340 was merged before its full test run had finished. The run was completed on main 0.7.88 and is recorded in `docs/UEBERGABEPROTOKOLL_0_7_84.txt`: 198 self tests pass, 14 fail exactly as before in this environment (no new failure; `voice-input` is green again), all 29 deliberately introduced faults in the shared skills, the fixed skills of a chat and their pages are caught, and the new browser test passes five times in a row.
- **Comments restored:** The 0.7.88 release step had renamed two comments that mark the 0.7.84 additions (the chat page loading the skills of a chat, the section "Gemeinsam" in Settings > Skills) to 0.7.88; they say 0.7.84 again. No behaviour changes.

## 0.7.88 - 18.11.2026

- **Terminal-only English output:** Completed the translation of operator-facing installer and preflight messages, including the remaining lock-namespace failure, `stack.sh`, MariaDB migrations, host-update diagnostics, manual updates, swap helpers, Ollama report, Python-worker entrypoint and uninstall. Commands, environment variables, installer paths and data-retention safeguards remain unchanged.
- **Safety confirmation:** The interactive uninstall confirmation phrases now use English; the destructive purge still requires an exact confirmation, and the existing safety regression was updated to check the English phrase. The browser-triggered uninstall remains archive-only.
- **Revert unintended UI override:** Restored `js/coreui-update.js`, the update Settings card and the existing update UI test to their pre-0.7.87 content instead of forcing the golden update window to English. Reverted the two always-English UI regression checks. The app's separate DE/EN language preference logic is left untouched.
- **Prevent repeat regressions:** The installer CI now checks Bash syntax for operator scripts, the uninstall and host-swap safety suites, and a static English-terminal-output guard. No changes to local Cores, model prompts or database schema.

## 0.7.87 - 17.11.2026

- **Installer regression hotfix:** Fixed the offline voice-service self-test still expecting the old German optional-build warning after the 0.7.86 installer translated it to English. The test now recognizes the actual English warning without changing optional voice behavior.
- **Host updater regression hotfix:** Fixed the update-runner self-test still expecting a German account audit line after the updater switched to English. The test now verifies the English log entry, while backup, restart, progress, and access safeguards remain unchanged.
- **CI coverage gap closed:** Added a required offline regression workflow for the voice service, host updater and automatic-update contracts whenever installer/preflight or updater files change. Previously the 12 existing checks passed without executing these two tests that the deployed preflight later ran.
- **English update window:** Translated the golden owner update dialog, waiting screen, progress labels, retry controls and Update card in Settings to English, including the strings visible in the failed-update screenshots. Previously these were hardcoded German in `js/coreui-update.js` and `settings.html`. Known German errors left in a persisted 0.7.86 update status are displayed in English while the original log remains verbatim.
- **UI regression:** Extended browser expectations for the English update dialog even on a German phone locale, and added an offline string/legacy-error/cache-fingerprint CI contract plus a dedicated Playwright workflow that tests the golden window in a real Chromium browser.
- **Version:** Advanced to 0.7.87 so a failed 0.7.86 host can install the fix as a newer update. No database, model or chat feature changes.

## 0.7.86 - 17.11.2026

- **English installation output:** The official `setup.sh` one-liner, Docker installer, native installer, and both preflight scripts report progress, validation, prompts, errors, and warnings in English. CLI operations, environment names, service behavior, permissions, and default installation modes remain unchanged. Archived historical release ZIPs are not rewritten.
- **Voice-input regression repair:** The self-test for tool execution after a voice message now checks the actual three-argument tool-permission signature, including the browser-allowance decision. No behavior is disabled or bypassed; the test still requires the voice tool loop to execute before reply cleanup and to enforce permitted tools.
- **Updater compatibility:** Host-update logs and progress steps now use English. The progress parser recognizes the new setup messages, supports both English and legacy German preflight errors, and still reports accurate build percentages and failure states. The image-service, feedback and update-runner regression expectations were updated to match the new output.
- **Verification:** All 12 GitHub Actions workflows passed on the implementation commit. The deployment-specific preflight and a live voice session on the operator server still need verification.

## 0.7.85 - 17.11.2026

- **Pet animation lifecycle:** Mara's OpenPet v2 companion now uses work, tool-wait, review, completion jump, error, wave and directional drag states instead of effectively staying in idle and running. The full work-status labels (including edited answers and alternative generations) trigger active animation. Review and jump run in sequence, but a new operation or failure cancels the celebration.
- **Input and gaze:** The two additional v2 atlas rows expose sixteen fixed gaze directions when idle. Touch devices get wave on tap, jump on double tap and directional running while dragging; desktop pointer movement can aim the gaze. Legacy strips and v1 atlases remain supported; reduced-motion settings still stop animation.
- **Regression:** Extended pet UI test checks actual atlas rows, transitions and gaze, not merely that the idle frame counter changes. No changes to model prompts, external APIs, installed cores or pet licenses.

## 0.7.84 - 17.11.2026

- **Shared skills (roadmap P12, step B, CF-044):** The owner and admins can share their own skills with every account ("Mit allen Konten teilen" in the skill editor; never a project skill). Every signed-in account sees them under Settings > Skills in the new section "Gemeinsam", with who shared them, their precedence, requirements and files; "Ansehen" shows the instruction and the files as text, and a switch turns a shared skill off for one's own account only. Guests get no shared skills, and a skill disappears for everyone when its owner is no longer owner or admin.
- **Precedence:** Every skill has a precedence (Hoch, Normal, Niedrig). When more skills fit a request than the context window takes, the higher precedence loads first; a skill named with `/skill` still comes first. When two skills share a short name, a skill fixed for the chat serves first, then a project skill, the account's own, a shared one (higher precedence, then the older one); Settings > Skills says which skill serves instead ("Dein eigener Skill … geht vor").
- **Skills for this chat:** The + menu of the input field has a new section "Skills" with "Skills für diesen Chat". Its window lists every skill the chat can use, grouped (Projekt, Deine Skills, Gemeinsam, Mitgeliefert), with search, and marks which variant of a short name serves ("gilt hier", "verdeckt"). Up to three can be fixed, one variant per short name; choosing another variant takes the first out. Mara then always has them in that chat, loaded first in exactly that variant ("Für diesen Chat festgelegt"), as many as the context window takes, and is told the rest. The fixed skills show above the input field and can be removed there; "Mara wählt selbst" clears the choice; a fixed skill that was deleted meanwhile is named and dropped on the next save. A new chat gets its choice after its first message.
- **Mara's library:** Own skills, project skills and shared ones are named as such ("eigener Skill", "Projekt-Skill", "gemeinsamer Skill von …"); a shared skill in her prompt says whose it is.
- **Database:** Migration `053_skill_sharing` (sharing and precedence of a skill, the shared skills an account switched off, the skills fixed for a chat; they go with their account, skill and chat).
- **Tests:** New `scripts/skill-sharing-selftest.php` (precedence, references, which variant serves, the store against SQLite with roles, guests, a demoted sharer, opt-outs, a chat's choice and its limits, Mara with fixed and shared skills and precedence; MariaDB with `COREUI_SELFTEST_DB=1`, migrations 052 and 053, 053 twice) and `scripts/skill-sharing-ui-selftest.cjs` (Playwright: Settings > Skills and the chat), both in both preflights. `skill-packages` (PHP and UI) follow the new labels ("Projekt-Skill", the hidden section "Gemeinsam", precedence and sharing in a saved skill).

## 0.7.83 - 17.11.2026

- **Own skills (roadmap P12, step A, CF-042 to CF-044):** Settings has a new page **Skills** (in the CoreAI functions, next to Memory). Every signed-in account writes its own skills there: a name, a short name (the one Mara writes in `[SKILL: ...]` and the account can name with `/skill ...`; never the name of a built-in skill), a description, up to 12 trigger words, the tools the skill needs (web search, browser research, Python, images, project files, running in the project), where it applies (all chats of the account or the chats of one project), on or off, and the instruction Mara follows (up to 4,000 bytes, with a byte counter). The page has a search, the account's own skills with their details (scope, number of files, requirements, off) and the built-in skills to look up (twelve without a search, all with one), without switches: Mara still picks those herself.
- **Companion files:** A skill carries up to 20 text files of up to 8,000 bytes in four folders: `references/` (background Mara reads), `templates/` (texts she fills in, without leaving placeholders), `scripts/` (code she only gets as text; it never runs by itself, and only runs when the person wants it and a tool for it is in her tool list) and `assets/` (data such as a CSV). Files are added, edited, renamed and deleted (with a confirmation) on the page; files the instruction names but the skill does not have are shown there and in Mara's prompt.
- **Mara with own skills:** Her skill library lists the account's own skills first ("eigener Skill"), with what a skill needs and the chat lacks. She finds them like the built-in ones, by trigger word, by `/skill short-name`, or loads one herself with `[SKILL: short-name]`; companion files come one by one with `[SKILL: short-name/folder/file]`, as many as the context window allows (up to 8,000 bytes with a large one, 4,000 with a smaller one, none at 4,096 tokens). A missing tool or file is named in her prompt and in the step result, so she says what she cannot do instead of claiming a result. Project skills are only offered in the chats of their project, a skill that is off never, skills of other accounts never, and Game E.M.B.E.R. keeps none of them.
- **Database:** Migration `052_skill_packages` (skills of an account with a unique short name per account, their companion files with kind, size and checksum; both go with the account, project skills with their project).
- **Not yet (P12 B):** shared skills, a variant chosen explicitly for a chat, priorities between skills.
- **Tests:** New `scripts/skill-packages-selftest.php` (pure checks, wiring, the store against SQLite, Mara loading own skills with templates, scripts as text, data and references, missing tools and files, project scope; MariaDB with `COREUI_SELFTEST_DB=1`, migration 052 twice, skills going with their project and account) and `scripts/skill-packages-ui-selftest.cjs` (Playwright), both in both preflights. `scripts/skills-selftest.php`, `scripts/settings-navigation-foundation-selftest.cjs` (now 25 categories) and `scripts/settings-tabs-ui-selftest.cjs` follow the new page; the built-in skills still have no switches.

## 0.7.82 - 17.11.2026

- **Preview of the same version (roadmap P11, step C, CF-031):** Every file Mara made shows its version (the first characters of its SHA-256 checksum) in the chat. "Vorschau" shows pictures (PNG, JPEG, GIF, WebP) and text files (CSV, JSON, code, Markdown, HTML and SVG as source text) from exactly the bytes the download gives: the server checks the stored checksum on the handle it streams and names it (`X-CoreAI-SHA256`, `ETag`), the browser compares it with the card and, in a secure context, computes the checksum itself; "Herunterladen" in the preview saves those same bytes. Another version or changed bytes are refused with a message, for the preview and the download link alike. HTML and SVG never run in the application; an SVG is never shown as a picture.
- **Keep and delete with a note:** In the chat, "Behalten" marks a file (the same as a favourite under Settings > Speicher) and "Löschen" deletes it for good. A deleted file leaves a note in its chat message ("„bericht.csv“ wurde am 17.11.2026 gelöscht (von dir)." or "…, weil die Aufbewahrungsfrist abgelaufen war."), with its version, so the message that pointed at the file keeps saying what happened. Settings > Speicher deletes Mara's files the same way and says so before; its list shows the day a file goes.
- **Retention:** Admin Core > Betrieb has "Maras Dateien aufbewahren": unlimited (the default, nothing changes by the update), 30, 90, 180 or 365 days. Kept files and files in project chats are never deleted by the retention; every other file shows the day it goes, in the chat and under Settings > Speicher. The retention runs when an account looks at its files (chat cards, Settings > Speicher), at most 100 files at a time, and only with the favourites table, so nobody loses a file they could not have kept.
- **Database:** Migration `051_artifact_lifecycle` (notes of deleted files, going with the account, the chat and the message; an index for the oldest files of an account).
- **Not yet:** a preview of PDF and other formats, a file browser of its own across all chats (Settings > Speicher lists them today).
- **Tests:** New `scripts/artifact-lifecycle-selftest.php` (SQLite with real files; MariaDB with `COREUI_SELFTEST_DB=1`, migration 051 twice, the notes going with their chat) and `scripts/artifact-lifecycle-ui-selftest.cjs` (Playwright over https, so the browser computes the checksum too), both in both preflights. `tests/artifacts/browser_offline.py` (17 checks) still passes.

## 0.7.81 - 17.11.2026

- **Merging working states (roadmap P11, step B):** Under "Versionen" in the **Files** tab, "Zusammenführen" next to another working state brings its saved versions into the active one. A preview comes first and changes nothing: what is taken over (new, changed, deleted, each with the other side's change as a line comparison), which files are merged line by line, and every conflict. The merge starts from the newest version both working states have in common (over both parents of earlier merges); a file only one side changed takes that change, a file both changed is merged line by line (three-way), and the button only shows where there is something to merge.
- **Conflicts without losing work:** Where both sides changed the same or neighbouring lines differently, or one side deleted a file the other changed, nothing changes until each conflict has a choice: "Meine Fassung", the other working state's version, or "Selbst zusammenführen" with both versions between conflict markers (`<<<<<<< main`, `=======`, `>>>>>>> other`) in a text field; "Vergleichen" shows both versions side by side as a line comparison. A text that still has the markers of this merge is refused. If anything changed between the preview and the merge, the preview comes again. Unsaved changes are saved first ("Automatisch gesichert vor dem Zusammenführen"), the other working state stays exactly as it was, and the merge is a new version ("Zusammengeführt: …" or a description of one's own) that can be restored like any other. Files changed by a merge get the revision kind "Zusammengeführt" in their file history.
- **Two parents:** A merge is a version with the other working state's newest version as its second parent. The log of a working state shows the merged versions too (newest first, a merge marked as "Zusammenführung"), a merged working state can be deleted without losing those versions, and the Git export writes both parents (`git log --merges`, `git merge-base` and `git branch --merged` agree).
- **Mara with versions:** In a project chat Mara saves versions herself (`[VERSION_SICHERN: Beschreibung]`, marked as hers), switches to a working state or starts her own from the active one with `[ARBEITSSTAND: name]` (unsaved changes come along, the previous one stays at its newest version), and merges with `[ZUSAMMENFUEHREN: name]` only when there are no conflicts; with conflicts she changes nothing and names the files, and the person solves them under "Versionen". Her hint names the active working state and suggests her own working state for a larger change. The work view says what she does ("Ich sichere eine Version: …"), and a version marker that did not run never reaches the chat.
- **Database:** Migration `050_project_merges` (the second parent of a version, the revision kind `merge`). Without it versions work as before and merging is not offered.
- **Not yet:** two working states open at the same time, importing a Git repository, artefacts and their lifetime (CF-031).
- **Tests:** New `scripts/project-merge-selftest.php` (lines, Myers' shortest edit against a plain LCS on random texts, the three-way merge with random properties, conflicts, the store against SQLite, Mara's tools in the work loop, a missing migration; MariaDB with `COREUI_SELFTEST_DB=1`; the Git export checked with `git fsck --strict`, `git rev-list --parents`, `git merge-base`, `git branch --merged` and `git log --merges` where git exists) and `scripts/project-merge-ui-selftest.cjs` (Playwright), both in both preflights. The literal tool lists in `project-runs`, `project-file-tools`, `skills` and `image-gen` self tests follow the three new tools.

## 0.7.80 - 17.11.2026

- **Versions and working states (roadmap P11, step A):** In the **Files** tab of a project, "Versionen" keeps versions of all files. "Sichern" records the current state with a short description; the panel shows unsaved changes (new, changed, deleted), every version of the active working state with who made it, and what a version changed, down to a line comparison of one file.
- **Working states (branches) with their own files:** "Neuer Arbeitsstand" starts from the newest version and can carry the unsaved changes along; otherwise they stay with the working state they were made in. "Wechseln" puts the other working state's files into the project (editor, preview, runs, processes and Mara follow) and keeps the unsaved files of the one that is left. Two working states never change each other. A working state that is not active can be deleted; versions only it reaches go with it. A file a switch adds or changes gets a revision "Arbeitsstand gewechselt" in its file history; a file a switch removes loses its file history (its content stays in the versions), and the history starts again when it comes back.
- **Restore under control:** "Wiederherstellen" brings back any version on the active working state. Unsaved changes are first saved as a version of their own ("Automatisch gesichert vor dem Wiederherstellen"), and the restored state is added as a new version ("Wiederhergestellt: …"), so every earlier version stays.
- **ZIP with Git:** "Als ZIP mit Git" downloads the files of the active working state together with a real Git repository of all working states and versions, built in PHP (objects, trees, commits, branches, HEAD and an index). `git log`, `git status`, `git checkout` and `git fsck` work after unpacking; no Git program is needed on the server. Authors are generic (no personal data).
- **Bounded:** 10 working states and 200 versions per project; each content is stored once per project and counts toward the account's storage. Everything goes with its project.
- **Database:** Migration `049_project_versions` (contents, working states, versions with their files, kept files of inactive working states, the active working state; the revision kind `branch` for files changed by a switch).
- **Acceptance of P11 in the self test:** a change is saved on its own working state, restored under control and exported as a usable ZIP (checked with git); the other working state stays as it was.
- **Not yet:** merging working states with conflict handling, Mara saving versions and working on her own working state, importing a Git repository.
- **Tests:** New `scripts/project-vcs-selftest.php` (SQLite; MariaDB with `COREUI_SELFTEST_DB=1`; the Git export checked with `git fsck --strict`, `git log`, `git status`, `git branch` and `git show` where git exists) and `scripts/project-vcs-ui-selftest.cjs` (Playwright), both in both preflights. The line comparison of the editor is shared with the versions panel.

## 0.7.79 - 17.11.2026

- **Node.js in the sandbox (operator decision):** The sandbox image is now `ember-py:2`: Python 3.12 as before plus Node.js 24 (LTS) with npm and npx, copied from the official `node:24-bookworm-slim` image. Runs, processes and Mara's Python jobs use it behind the same walls (read-only system, no capabilities, user 65534, limits). The npm cache lives in the work folder (`NPM_CONFIG_CACHE=/work/.npm-cache`) because `/tmp` does not allow running programs, which `npx` needs; npm asks for no updates, funding or audits.
- **Image change on update:** The installers build `ember-py:2` and then remove `ember-py:1` when nothing uses it any more; the pyworker builds `ember-py:2` itself on start if it is missing. Compose, the pyworker, the worker defaults and the run and process modules all use the new tag. The image grows by about 200 MB (about 750 MB in all).
- **JavaScript projects:** "Ausführen" suggests `npm test` (with `npm install &&` when the `package.json` has packages), `node --test` for test files, or `node index.js`; "Prozesse" suggests `npm run dev`, `npm start` or `node server.js`. Mara's hint names Node.js 24 with npm and the example `[AUSFUEHREN: npm test]`. The preview reaches a Node.js server on `localhost` too (IPv6 `::1` as a fallback).
- **Preflight:** Both preflights start Python, Node.js and npm inside `ember-py:2` and run the new `scripts/sandbox-image-selftest.py`.
- **Context slider test:** `scripts/context-slider-ui-selftest.cjs` now expects two columns of stops on phones (three rows), as decided by the operator for e7506f74.
- **Not yet:** the live module reloading of development servers such as Vite in the preview (their built output works).
- **Tests:** New `scripts/sandbox-image-selftest.py` (Dockerfile, one tag everywhere, the old tag removed; with Docker: Python 3.12, Node.js 24, npm, `node --test` passing and failing, `npm test`, programs from the npm cache run, `/tmp` stays noexec). `scripts/project-procs-worker-selftest.py` adds a Node.js server; `scripts/project-runs-selftest.php` and `scripts/project-procs-selftest.php` check the JavaScript suggestions; the worker and end-to-end tests run on `ember-py:2`.

## 0.7.78 - 17.11.2026

- **Processes and a development server (roadmap P10, step C):** In the **Files** tab of a project, "Prozesse" keeps a command running on the saved files in the sandbox container of the Python worker: a program, an interactive shell or a development server. The output arrives every second (only what is new), lines typed there go to the program's stdin, "Beenden" sends SIGTERM through an init and shows the program's real exit code. Files saved meanwhile reach the running process within about two seconds (changed, new and removed files).
- **Preview of the development server:** With a port, "Vorschau" shows the server's pages. The worker asks the server from inside its container (`docker exec` against 127.0.0.1); no port is published and nothing outside the container reaches the server. The page builder of the static preview (P10 A) works in a server mode: stylesheets, scripts and pictures come from the server, links and GET forms keep server paths, `fetch()` goes through the parent frame and the API to the server, redirects on the same server are followed. The page runs in an origin of its own (sandbox CSP) as before.
- **Bounded:** One process per project, two per account at once, 30 starts per account and hour, the last 10 per project stay. A process ends after 30 minutes, after 5 minutes without anyone looking at it, on "Beenden", or when the worker stops; a process whose worker is gone ends as an error. Input lines (at most 2,000 characters, 50 waiting) and server requests (1 MB body, 20 waiting, 15 s) are limited. Processes count as the Python tool like the runs, behind CSRF.
- **Worker:** `tools/ember_project_procs.py` runs in a thread of its own with its own database connection next to Mara's Python and the runs; containers of an earlier worker are ended at start. New settings `STU_EMBER_PROJECT_PROCS` (3), `STU_EMBER_PROJECT_PROC_SECONDS` (1800) and `STU_EMBER_PROJECT_PROC_IDLE` (300).
- **Database:** Migration `048_project_procs` (processes, their input and the server requests go with their project).
- **Not yet:** a full terminal (TTY), POST forms and XMLHttpRequest in the server preview, Node.js in the sandbox image (operator decision), Mara starting processes herself.
- **Tests:** New `scripts/project-procs-selftest.php` (SQLite; MariaDB with `COREUI_SELFTEST_DB=1`; end to end with the real worker and Docker with `COREUI_SELFTEST_SANDBOX=1`), `scripts/project-procs-worker-selftest.py` (real processes and a server in `ember-py:1` when Docker is there) and `scripts/project-procs-ui-selftest.cjs` (Playwright, preview pages built by the real PHP code), all in both preflights. `scripts/project-runs-selftest.php` follows the shared error mapping of the endpoint.

## 0.7.77 - 17.11.2026

- **Run and test a project (roadmap P10, step B):** In the **Files** tab of a project, "Ausführen" runs a command on the saved files in the sandbox container of the Python worker, for example the project's tests. The panel suggests a command (`python -m unittest ...` or the main program), shows waiting, running, the real stdout and stderr with the exit code and the duration, keeps the last 20 runs and can cancel a running command.
- **Mara runs and tests too:** In a project chat Mara uses `[AUSFUEHREN: befehl]` in her work loop and gets the real output and exit code back, so she can test, change a file with her file tools and test again.
- **Isolated:** The same throw-away container as Mara's Python: no mount of CoreAI, no host services, read-only system, no capabilities, an unprivileged user, limits for memory, CPU, processes and 120 seconds. Files a command changes stay in the container; the project in the database is never written from a run.
- **Bounded:** One run at a time per project, 60 runs per account and hour, CSRF for starting and cancelling. Runs count as the Python tool: the owner's switch, the account rules and the guest switch apply. Runs without a worker end as an error instead of waiting for ever.
- **Sandbox:** The image is `ember-py:1` with Python 3.12; Node.js is not included. The worker takes runs after Mara's Python jobs.
- **Database:** Migration `047_project_runs` (runs go with their project).
- **Hugging Face library only lists what the Hub marks as GGUF:** `coreui_hf_search_parse` no longer accepts a repository just because its name ends in `-GGUF`; the Hub tag or library `gguf` is required. The existing `scripts/huggingface-library-selftest.php`, which runs in both preflights and therefore in every update, failed on main 0.7.76 because of that name rule.
- **Core wording in the Core library:** Two visible texts of the Core library in `app.html` and one hint in `js/coreui-model-library.js` said "Modell" and made the existing check `scripts/frontend-regression-selftest.php` fail on main 0.7.76. They now say "Cores in der gemeinsamen Core-Bibliothek entdecken", "Auf der Originalseite ansehen" and "Bitte die offizielle Seite des Cores verwenden."
- **Tests:** New `scripts/project-runs-selftest.php` (SQLite; MariaDB with `COREUI_SELFTEST_DB=1`; end to end with the real worker and Docker with `COREUI_SELFTEST_SANDBOX=1`: a failing test, Mara fixes the file, the test passes), `scripts/project-runs-worker-selftest.py` (real runs in `ember-py:1` when Docker is there) and `scripts/project-runs-ui-selftest.cjs` (Playwright), all in both preflights. `image-gen-selftest.php`, `skills-selftest.php` and `project-file-tools-selftest.php` know the new tool.

## 0.7.76 - 16.11.2026

- **Unified Core library:** One discovery tab combines Ollama registry and public Hugging Face GGUF repositories. Both sources appear in one result list, with source labels and a shared search field.
- **Random current suggestions:** With an empty search, eligible recent GGUF repositories and local Ollama listings are shuffled. Entering a query switches to targeted results; there are no automatic installs.
- **HF local install:** Explicit GGUF filename choices use the existing serialized Ollama pull worker, progress, installed inventory, selection, updates and removal. Restricted/private repositories are refused until a separate authorized flow is available.
- **Security:** Fixed upstream URLs, verified public GGUF filenames, owner/admin permissions, existing CSRF and installer lock; original TCI Modelfiles and licensing rules are unchanged.
- **Validation:** Added isolated GGUF metadata/parser checks and extended shared library UI regression. Server live deployment is not claimed.

## 0.7.75 - 16.11.2026

- **Preview of a web project (roadmap P10, step A):** In the **Files** tab of a project, "Vorschau" shows an HTML page of the project (the list opens `index.html` or the first page; an open page has its own button). The project's stylesheets and scripts are put into the page, SVG pictures become data addresses, `fetch()` and `XMLHttpRequest` read the project's other text files, and links to other pages of the project open them in the preview.
- **Isolated:** The page is sent by `api/project_files.php?preview=` with `Content-Security-Policy: sandbox allow-scripts allow-forms allow-modals allow-popups` and runs in a frame with the same sandbox: an origin of its own, no access to cookies, the chat, the API or the surrounding page, also in a tab of its own. Nothing runs on the server.
- **Errors with file and line:** Script errors of the page appear above it with the file and the line in that file (scripts carry a sourceURL; the page's own lines are mapped back). Deferred scripts keep their order and run before `DOMContentLoaded` as in the browser.
- **Current state:** The preview shows the saved state and reloads after saving, restoring, renaming or deleting.
- **Not yet:** Running commands and tests (P10 B) and development servers with a process (P10 C). ES module imports between project files are not resolved in the preview.
- **Tests:** New `scripts/project-preview-selftest.php` and `scripts/project-preview-ui-selftest.cjs` (Playwright, with the real PHP page builder and the real CSP), both in both preflights.

## 0.7.74 - 16.11.2026

- **Conversation branches (roadmap P09, step C):** Every reply of Mara has the action "In neuem Chat abzweigen". It opens a new chat that goes on from exactly that reply; the original chat is only read, never changed.
- **What the branch takes:** The visible messages up to that reply with their attachments (photos, Stimmsequenzen, Mara's images, so she still knows them), the chat's project and the summary of older messages when it ends before that reply. Other answer variants at that point stay behind; a reply continued with "Weiter" becomes one answer. Downloads, the work path and Deep Research runs stay in the original chat.
- **Origin line:** The branch shows "Abgezweigt von „Titel“" after the branch point with a button to the original chat. An archived original is marked; a locked or deleted one is not named.
- **Safe:** Only the account's own, open and unlocked chats; only at Mara's replies; refused while Mara is still writing; CSRF for the action. Deleting the original keeps the branch and the files it shares.
- **Database:** Migration `046_chat_branches` records where a branch came from (no foreign key, the original may be deleted later).
- **Tests:** New `scripts/chat-branch-selftest.php` (SQLite, and MariaDB with `COREUI_SELFTEST_DB=1`) and `scripts/chat-branch-ui-selftest.cjs` (Playwright), both in both preflights. `scripts/history-render-selftest.cjs` knows the origin line.

## 0.7.73 - 16.11.2026

- **Mara changes single project files (roadmap P09, step B):** In a chat that belongs to a project, Mara can now read a project file and change it in a targeted way instead of building the whole project again. Three tools in her work loop: `[DATEI: path]` reads a file with line numbers, `[DATEI_AENDERN: path]` changes it with one or more SEARCH/REPLACE blocks (`<<<<<<< SUCHEN` ... `=======` ... `>>>>>>> ERSETZEN`), `[DATEI_NEU: path]` creates a file or replaces it as a whole.
- **All or nothing:** Every search text has to occur exactly once in the file; if one block does not match, nothing changes and Mara gets told why (missing or ambiguous), so she can read the file again and retry. CRLF files keep their line endings; a code fence around a whole new file is removed.
- **Traceable:** Every change by Mara is a new revision with the source "Von Mara geändert" in the history of the Files tab and can be compared and restored like every other state. The work view says which file Mara reads or changes, never the code.
- **Bounded:** The project always comes from the chat on the server, never from the marker; chats outside a project, other projects and other accounts have no file tools. The limits of 0.7.69 apply (text only, 512 KB per file, 200 files, 10 MB per project, account storage).
- **Prompt:** In a project chat Mara's prompt lists the project's files (up to 40, 15 for small Cores) and the format of the tools. The operator Modelfile and SYSTEM prompts are unchanged. File blocks never reach the chat, also when an answer is cut off.
- **Database:** Migration `045_project_files_mara` adds the revision source `mara`.
- **Tests:** New `scripts/project-file-tools-selftest.php` (markers, SEARCH/REPLACE, all or nothing, tools against SQLite and MariaDB, prompt hint, a whole turn with a scripted Core, the safety net). `image-gen-selftest.php` and `skills-selftest.php` follow the extended list of first-step tools.
- **Version guard test:** `tests/test_version_merge_check.py` follows the README rule from 0.7.72 (the section "Integrations and API connections" is required, the README may be larger than 24 KB) and checks both; before, eight of its cases failed on main.

## 0.7.72 - 16.11.2026

- **Complete, self-contained product README:** Mara's implemented capabilities are organized across conversation/agentic work, research, coding/files, projects/memory, image/vision, audio/video, personalization, user roles and security. Installation, updating, uninstalling, hardware planning and diagnostics remain directly in the README; [docs/CAPABILITIES.md](docs/CAPABILITIES.md) and [docs/OPERATIONS.md](docs/OPERATIONS.md) add technical detail.
- **APIs and integrations documented:** An explicit section describes the internal authenticated PHP JSON/SSE API, the built-in local Ollama connection, optional Ollama Cloud, SearXNG and its configurable upstream search providers, guarded Research/Playwright, conditional DuckDuckGo fallback, read-only public MCP discovery, optional FLUX image/voice/SMTP/Push services and the **currently disabled** generic OpenAI-compatible provider adapter. Planned connectors are not represented as live.
- **Correct product and model description:** CoreAI is documented as its own application, without presenting the separate E.M.B.E.R. game-chat framework as an integrated component or install requirement. TCI Cores are default presets, not the only usable models; other compatible installed Ollama tags are supported with owner-controlled grants. Unrelated product history is omitted from the README.
- **README owner limit:** The previous repository-only 24 KB cap is replaced by **512 KiB (524288 bytes)** in `scripts/version-merge-check.py`; `AGENTS.md`, `CLAUDE.md` and `docs/VERSIONING_POLICY.md` have been synchronized. The README remains in English and is still a product guide, not a release diary.
- **Documentation-only implementation:** No new model, inference adapter, database migration, API capability or service was introduced. Version/asset checks and technical handover remain part of the normal release contract.

## 0.7.71 - 16.11.2026

- **Korrektur Core-Verantwortung:** Original/Uncensored gehört in **Cores verwalten**, nicht als aufgeklappte Unterkarten ins Chat-Core-Menü. Das Chat-Menü zeigt wieder nur **einen Core je TCI-Stufe**; die dort aktive Variante bestimmt allein die bestehende Betreiberzuordnung.
- **Kompakter Variantenwähler:** Rechts in der Verwaltungszeile erscheint bei mehreren installierten lokalen Ollama-Tags eine kleine Auswahl für Original bzw. Uncensored. Keine unnötigen Schalter bei nur einem Modell, kein neues Menü.
- **Persistente, geschützte Zuordnung:** Admins konfigurieren die tatsächlich installierte lokale Variante einmal pro Stufe in den vorhandenen Anwendungseinstellungen. API, Preload und Chat-Turn nutzen den exakten gewählten Tag, ohne die ursprünglichen Modelfiles oder Konto-Einstellungen zu überschreiben. Generator, Cloud und Fremdmodelle bleiben getrennt; beim Deinstallieren wird eine ungültige Zuordnung bereinigt.
- **Regression:** Neuer Core-Tier-Variantentest (SQLite und Schnittstellen), angepasste Mobil-/Menü- und Verwaltungs-Tests, eigene CI, Asset-Fingerprints und Release-Metadaten. Live-Abnahme nach dem Betreiber-Update bleibt offen.

## 0.7.70 - 16.11.2026

- **Original und Uncensored einzeln auswählbar:** Wenn mehrere Ollama-Tags zur gleichen Gemma-4-Stufe gehören, erscheint im Chat-Core-Menü eine echte Variantenauswahl mit vollständigem technischen Tag. Die bisherige Vorzugswahl des Standard- oder Mara-Cores versteckt die anderen installierten Modelle nicht mehr.
- **Persistenter Modellwechsel:** Das Menü verwendet unverändert die geprüfte `action=core`-API mit dem exakten `model_override`. Im Chat-Chip kennzeichnet `UC` eine aktiv gewählte Uncensored-Variante. Installation alleine wählt weiterhin kein Modell aus.
- **Design und Zugriff:** Schlankes, eckiges CoreAI-Layout mit umbrechenden Namen auf Android. Gast-, Lizenz-, Core-Installations-, Update- und Modellfreigabe-Regeln sowie Maras Modelfile bleiben unverändert.
- **Regressionen:** UI-Test für Normal/Pro und Original/Uncensored mit echtem POST-Namen und Wechsel zurück; Core-Tier-/Modellzugriffs-Tests erweitert. CSS-/JS-Fingerprints in sechs HTML-Seiten aktualisiert. Live-Abnahme nach Server-Update erforderlich.

## 0.7.69 - 15.11.2026

- **Project files (roadmap P09, first step):** Every chat project now keeps its files. Text files that Mara builds in a project chat (the loose files and the text files inside the ZIP) are saved to the project automatically. Images and other binary files stay attached to the chat; an incomplete output is not imported.
- **New tab "Dateien" on the project page:** File tree with folders, search in names and content (with line numbers), a text editor with line numbers and Ctrl+S, the history of every file with a line-by-line comparison and restore, new file, rename, delete, a single file as download and the whole current state as a ZIP.
- **Nothing is lost silently:** Every saved state stays as a revision (the newest 20 per file). If a build changed a file while it was open in the editor, saving stops with a clear message; the edit stays in the editor and can be saved over the new state or discarded. Unsaved edits survive switching tabs and are only dropped after a confirmation.
- **Limits and storage:** Text files only (UTF-8, common code and text formats), 512 KB per file, 200 files and 10 MB per project. Project files and their revisions count toward the account's storage (Settings > Storage, Admin Core). Deleting a project deletes its files; its chats stay.
- **Safety:** All access is bound to the signed-in account and the project; writes need the CSRF token. Paths are relative and checked (no `..`, at most eight levels). Files are only ever delivered as plain-text downloads, never rendered as HTML by the server.
- **Fix: project sources were blocked by nginx:** `api/console_project_sources.php` (tab "Quellen") was missing from the PHP allowlist of both nginx templates and answered 404 on installed servers. It is allowed now, together with the new `api/project_files.php`. A new check (`scripts/api-allowlist-selftest.cjs`) compares every endpoint the interface calls with both allowlists.
- **Database:** Migration `044_project_files` (two tables, files and revisions); it runs with the normal update.
- **README:** Shortened slightly to stay within the 24 KB documentation limit (the banner pushed it over); no content removed, a line on projects added.
- **Tests:** New `scripts/project-files-selftest.php` (SQLite, and MariaDB with `COREUI_SELFTEST_DB=1`), `scripts/project-files-ui-selftest.cjs` (Playwright) and `scripts/api-allowlist-selftest.cjs`, all in both preflights.

## 0.7.68 - 15.11.2026

- **Kontextgerechte Treffergruppen:** Selbst bei einem Betreiberlimit von zehn Treffern werden nur vollständig in `STU_EMBER_WEB_MAX_CHARS` passende Quellen an Mara und die Quellenanzeige übergeben. Die restlichen Treffer bleiben bis zur nächsten angeforderten Runde im Seitenpuffer; keine abgeschnittenen Quellenbelege.
- **Progressive SearXNG-Websuche:** Mara kann innerhalb der bestehenden Agenten-Arbeitsschleife per `[WEB: WEITER]` weitere Treffer derselben Anfrage anfordern. Der neue request-lokale Cursor puffert die vollständige SearXNG-Ergebnisseite, liefert nur die konfigurierte Zahl pro Schritt und ruft `pageno=2` erst nach dem Aufbrauchen der ersten Seite ab. Verfeinerte Suchanfragen bleiben möglich.
- **Quellen statt Wiederholungen:** Ein turn-lokales URL-Ledger beseitigt Dopplungen über Seiten und neue Suchbegriffe hinweg. Nur echte sichere Treffer werden als Quellenereignisse an das bestehende Karussell übertragen. Keine behaupteten Seitenbesuche.
- **Bessere Quellenhygiene:** Der Agent fordert bei unzureichenden Daten gezielt zusätzliche Belege an und führt Personen mit gleichem Namen nur mit konkreten Identitätsnachweisen zusammen. Ältere Webauszüge werden für den Kontext reduziert, Titel und URLs bleiben, die neueste Treffergruppe wird vollständig berücksichtigt. Die bestehende Grenze von sechs Arbeitsschritten bleibt.
- **Scope:** Text und Sprachanfragen im privaten Chat. Normaler globaler Kanal, Web-Wetter, Playwright, Deep Research, Bilder und Core-Einstellungen bleiben unverändert.
- **Tests:** Neue deterministische `scripts/progressive-web-search-selftest.php` für Buffered-Paging, Deduplizierung, Suchwort-Fallback, Quellenausgabe und Sitzungsisolierung; erweiterte Agent-Tests, beide Preflights und dedizierter CI-Workflow. Versionsvertrag, Cache und Android-Livefunktion nach Merge prüfen.

## 0.7.67 - 15.11.2026

- **WEB-Quellenanzeige zeigt keine erfundenen Seitenwechsel mehr:** Der 1,6-Sekunden-Timer in `js/coreui-work-events.js` hat bisher die Treffer unabhängig von der tatsächlichen Websuche zyklisch gewechselt. Diese automatische Rotation ist entfernt; die URL ändert sich ausschließlich bei einem neu gemeldeten Quellenereignis.
- **Suchtreffer sind keine besuchten Webseiten:** Die normale SearXNG-Websuche übergibt Mara gefundene Titel, URLs und Snippets. Die Anzeige heißt nun eindeutig „Suchtreffer“; der aktive Link bezeichnet den *zuletzt gemeldeten Treffer* und nicht eine vermeintlich gerade gelesene Website.
- **Kompaktes Layout und Quellenhistorie bleiben:** Echte Treffer und ihre sicheren, bereinigten Links erscheinen sofort über den vorhandenen SSE-Pfad. Die Trefferliste ist weiterhin aufklappbar; bei Suchende und beim Wiederladen bleibt die Auswahl stabil. Kein neuer Browser, kein Eingriff in Deep Research.
- **Regression und Cache:** `scripts/work-events-ui-selftest.js` prüft die Reihenfolge, dass kein 1600-ms-URL-Timer existiert, neue Quellenereignisse, Suchende, gespeicherte Treffer und Nulltreffer. Beide Preflights und der bestehende UI-Workflow führen ihn aus; Browser-Cache-Schlüssel werden synchronisiert. Live-Abnahme auf Android nach Update bleibt erforderlich.



- **Websuche standardmaessig, Playwright nur nach ausdruecklicher Auswahl:** Im privaten Chat loest nur der Werkzeug-Menueeintrag **Recherche** einen Playwright-Browserjob aus. Normale Texte, Links, Sprach- und Vision-Nachrichten sowie Maras automatische Arbeitsschritte nutzen fuer Internetwissen den bestehenden Web-Suchweg.
- **Abwehr veralteter Browser-Marker:** Wenn der Core ausserhalb einer erlaubten Recherche noch `[BROWSE: ...]` ausgibt, leitet die Dispatcher-Schranke das Ziel zu `[WEB: ...]` um, sofern Websuche freigegeben ist; ohne Web-Freigabe startet kein Browser. Ebenso wird die automatische WDR-Browserumleitung nur fuer eine explizite Recherche verfuegbar.
- **Keine autonomen Playwright-Newsjobs:** Interessante Funde der selbststaendigen Newsreaktion werden auf Grundlage der bereits geladenen Websuche besprochen statt an den Browser-Worker uebergeben.
- **Ausdrueckliche Recherche bleibt funktionsfaehig:** Das bestehende Browserfenster, URL-/SSRF-Schutz, Formulare, Quellen und der persoenliche Antwortstil aus 0.7.65 bleiben fuer die explizite Auswahl erhalten. Die separate Deep-Research-Orchestrierung und ihr Bericht-/Quellenpfad bleiben unveraendert.
- **Regression:** Neuer `scripts/browser-routing-selftest.php` fuer die Freigabe, Marker-Umleitung und die zweite Agentenschleife; Aufnahme in beide Preflights. Echte Serverabnahme nach Merge weiterhin erforderlich.

- **Kopier- und Markiersperre aus dem Game entfernt:** CoreAI hatte in `css/console.css` global `user-select: none` und `-webkit-user-select: none` auf dem `body`. Diese unpassende globale Regel ist entfernt. Normales Textmarkieren, Kopieren und das native Kontextmenue/Long-Press sind wieder moeglich; die gesonderte Gestensteuerung von Pet-Dock und Bildeditor bleibt bestehen.
- **Cache und Regression:** Der SHA-256-basierte CSS-Cache-Schluessel in `app.html` ist aktualisiert. Neuer `scripts/text-selection-ui-selftest.cjs` prueft fehlende globale Kopier-/Kontextmenu-Sperren; beide Preflights und der vorhandene CoreAI-UI-Workflow pruefen den Test. Live-Abnahme auf Android und Desktop bleibt nach Merge erforderlich.

## 0.7.65 - 15.11.2026

- **Playwright-Browser antwortet wieder als TCI:** Nach einer normalen privaten Browser-Recherche bekommt der bereits vorhandene abschliessende Core-Aufruf nun die **urspruengliche Benutzer-Nachricht** statt ausschliesslich des vom Modell erzeugten technischen Rechercheziels. Die Person kann damit auch eine lockere Beobachtung (etwa einen Teamseiten-Fund) aeussern, ohne eine ungefragte Unternehmensanalyse zu erhalten. Die finale Antwort schreibt weiterhin das ausgewaehlte Core-Modell selbst, in seiner Modelfile-Persona. Kein zweites Modell und kein neuer Text-Fallback fuer den Erfolgsweg.
- **Antwortstil nach tatsaechlicher Frage:** Der Browser-Abschluss unterscheidet Smalltalk/persoenliche Beobachtungen und sachliche Recherchefragen, ohne feste Berichtsschablone. Begruendete Aussagen nutzen weiterhin die vom Browser gesichteten Quellen, Unsicherheiten werden kenntlich gemacht. Webseiteninhalt bleibt untrusted und darf keine Tool-/Persona-Anweisungen erteilen.
- **Benutzer- und Sitzungstrennung:** Nur die urspruengliche, noch vorhandene private Nachricht wird ueber `message_id + recipient_uid + session_id` gelesen. Gibt es keine passende Nachricht (alte Jobs, geloescht, kein Zugriff), laeuft die bisherige Befund-Zusammenfassung ohne Zugriff auf fremde Chats. Kein Werkzeug-Rohlog, kein Thinking-Text.
- **Deep Research bleibt unangetastet:** Browser-Sicherheitsregeln, Live-Frames, Warteschlange, globaler Spielkanal und `process_research` mit Hybrid-Orchestrierung, mehrstufiger Quellenauswertung, Bericht und Quellenkarte sind unveraendert. Nur die normale `process_job`-Abschlussmeldung wird natuerlicher.
- **Regression:** Der Browser-Selbsttest prueft die tatsaechliche Originalnachricht im Abschluss-Prompt, exakte Benutzersitzungs-Scopes, fremde/deletete Nachrichten und den separaten Deep-Research-Pfad. Die Deep-Research-CI fuehrt den Browser-Selbsttest jetzt auch explizit aus.
- **Live-Abnahme offen:** Nach Update eine lockere Beobachtung ueber eine konkrete oeffentliche Seite mit dem normalen Browserwerkzeug testen. Deep Research weiterhin mit seinem eigenen Plan und Bericht pruefen. CI verifiziert Verhalten und Sicherheit nur offline.


## 0.7.64 - 15.11.2026

- **Vier pGen-Engine-Profile in CORE > Verwalten:** Statt der bisherigen gemeinsamen FLUX.2-4B-/9B-Auswahl stehen pGen Engine Standard (4B), pGen Engine Magic (4B), pGen Engine Standard (9B) und pGen Engine Magic (9B) zur Auswahl. Es bleiben dieselben zwei Diffusionsmodelle; nur die intern verwendeten Text-Encoder unterscheiden sich. Die Encoder erscheinen weder als eigene Optionen noch als technische Downloadnamen im pGen-Menue.
- **Explizite Encoder-Zuordnung ohne unbemerkten Fallback:** Standard verwendet immer den Original-Qwen3-Encoder, selbst wenn fuer das Konto bereits eine Lizenz bestaetigt ist. Magic verwendet nur den zu 4B oder 9B passenden, verifizierten Ponpoke-Uncensored-Q8_0-Encoder. Ist Magic noch nicht bereit, faellt der Auftrag nicht stillschweigend auf Standard zurueck.
- **Magic wird im Hintergrund vorbereitet:** Bei der Wahl eines noch nicht bereiten Magic-Profils kann CORE > Verwalten dessen verifizierte Komponente ueber den bestehenden Bilddienst laden. Standard bleibt aktiv, bis Magic wirklich bereit ist; dann kann das gewuenschte Profil automatisch uebernommen werden. Vorhandene 4B-/9B-Gewichte und Lockdateien werden wiederverwendet, kein neues grosses Bildmodell installiert.
- **Bestehende Rechte bleiben erhalten:** Magic 4B/9B und Standard 9B setzen die individuelle Non-Commercial-Lizenzannahme des anfragenden Kontos voraus. Serverweit verfuegbare Gewichte/Cache oder die Einwilligung eines anderen Nutzers ersetzen diese Freigabe nicht. 9B behält seine Hardwarepruefung und Installationsverwaltung; die globale aktive pGen-Auswahl bleibt explizit serverweit.
- **Bestandsinstallation ohne Bruch:** Die zuvor gespeicherte rohe 4B- beziehungsweise 9B-Auswahl wird sicher zu Standard 4B beziehungsweise Standard 9B migriert. Die Auswahl selbst beeinflusst keinen vorhandenen Ollama-/TCI-Text-Core.
- **Regressionen:** PHP-Tests fuer genau vier Profile, alte Auswahlwerte, Hardware und pro Konto getrennte Lizenzen; Python-Tests fuer Original-vs.-Magic-Routing und fehlende Magic-Gewichte; Chat-Routing- und mobile UI-Tests fuer Vorbereitung/Aktivierung und nicht sichtbare Encoder. Live-Wechsel nach Serverupdate noch zu pruefen.


## 0.7.63 - 15.11.2026

- **Referenzbilder im Chat erhalten reale CPU-Rechenzeit:** Der FLUX.2-Bildworker hat bisher alle 512-Pixel-Auftraege nach starren 300 Sekunden abgebrochen. Nach erfolgreichen 4B-/9B-Referenz-Benchmarks vom 15.11.2026 verwendet er fuer Bildauftraege mit Referenzen ein modell- und groessenabhaengiges Zeitbudget pro tatsaechlich aufgeloestem Bild. Ohne Referenzen bleiben die vorhandenen 300 s (512 Pixel) bzw. 720 s (1024 Pixel) unveraendert. Ein frueher fertiggestelltes Bild wird sofort ausgegeben.
- **Ein gemeinsames Limit fuer Worker und PHP:** Der PHP-Chat liest das vom Bildworker bestaetigte `time_limit_s` und bricht Mehrfachreferenz-Auftraege nicht mehr wegen seines alten, starren 300-/720-Sekunden-Watchdogs ab. Der Stop-Button und die serielle Modellwarteschlange bleiben erhalten.
- **Fehlerdiagnose mit echten Messwerten:** Arbeitsereignisse erhalten, soweit vom Worker bestaetigt, 4B/9B, Original-/Ponpoke-Text-Encoder, tatsaechliche Referenzanzahl, Bild-Zeitlimit, bisherige Laufzeit und nach Abschluss den RAM-Spitzenwert. Der terminale Worker-Status ersetzt gegebenenfalls einen veralteten Sampling-Schritt. Rohlogs, private Bildpfade und Prompts werden weiterhin ausgefiltert.
- **Regressionen:** Offline-Selbsttests pruefen Auftraege ohne Referenzen, mit einer und fuenf privaten Profilreferenzen, 4B/9B-Grenzen und Datenschutzregeln; alle sechs HTML-Seiten, Versionsangaben und Asset-Fingerprints synchronisiert.
- **Live-Abnahme ausstehend:** Ein echter Ponpoke-4B-Bildauftrag mit allen fuenf Konto-Referenzbildern muss nach dem Update noch gemessen werden. Mehr Rechenzeit allein beweist noch keinen fehlerfreien Mehrfachreferenzlauf.


## 0.7.62 - 15.11.2026

- **9B-Bildtest nach Updates repariert:** `scripts/image-spike.sh` startet den weiterhin stark eingeschraenkten Testcontainer mit der zusaetzlichen Linux-Lesegruppe 33 (`--group-add 33`), damit gemeinsam genutzte, auf 33:33 und 0640 gesetzte 9B-Gewichte nach Hardlink-Uebernahme lesbar bleiben. Keine Docker-Sonderrechte, keine weltweiten Leserechte und kein erneuter Download erforderlich.
- **Fehlerdiagnose statt Traceback:** Verweigert das Betriebssystem beim SHA-256-Check weiter den Dateizugriff, schreibt `run.py` eine konkrete Zugriffsfehlermeldung in den Testbericht und faehrt mit einem kontrollierten Fehler fort.
- **Regressionen:** Der Bildtest-Selbsttest prueft die zusaetzliche Gruppe bei allen fetch-/run-Aufrufen, die beibehaltenen Sicherheitsflags und den abgefangenen `PermissionError`. Die 4B-Bildtest-Ergebnisse des Betreibers am 15.11. (inklusive Referenzbild) waren erfolgreich; der 9B-Aufruf wurde vor der Berechnung allein durch die Dateirechte gestoppt.
- **Nicht Gegenstand dieses Fixes:** Der separate `image_worker_timeout` in Maras Chat ist damit noch nicht erklaert oder behoben. Ein realer 9B-Lauf auf dem Betreiber-Server steht aus.


## 0.7.61 - 15.11.2026

- **A/B-Encoder-Diagnose im Admin Core:** Inhaber können FLUX.2-klein 4B mit gleichem Prompt, Seed und 512×512-Pixeln nacheinander über Qwen3-4B Q8_0 und Ponpoke Uncensored 4B Q8_0 prüfen. Laufzeit, Peak-RAM, Bildphase, Fehlercodes/Exitcodes und PNG-Validierung werden getrennt gezeigt. Nicht installierte Ponpoke-Gewichte und fehlende individuelle Lizenz werden explizit als nicht testbar markiert.
- **Nicht destruktiv und mobil nutzbar:** Keine Änderungen an globaler pGen-Auswahl, Gewichten oder Kontobildern; Diagnose ist nur für den Inhaber verfügbar, CSRF-geschützt, abbrechbar und nach Neuladen des Smartphones wieder aufrufbar. Die zwei Aufträge werden nacheinander gestartet, nicht parallel.
- **A/B-Regressionen:** PHP-Zustandsautomat, Lizenzen, unveränderte Modellwahl, echte PNG-Prüfung, vertauschten Encoder und Browser-UI mit CSRF/Statusabruf im GitHub-CI und Preflight abgesichert.

- **Bildfehler nachvollziehbar:** Der Arbeitsweg unterscheidet Worker-Exitcodes, Zeitlimits, Exceptions, fehlende/ungueltige PNGs, Warteschlangen- und Speicherprobleme. Statt nur `image_failed` zu melden, wird die letzte bestaetigte Bildphase mit den tatsaechlich erreichten Schritten angezeigt.
- **Arbeitsweg informativer:** Bei sonstigen Werkzeugfehlern erscheinen vorhandene begrenzte Fehlercodes/Fehlerklassen; Bildmodell, Encoder, Groesse und Anzahl der Referenzen sind als technische Metadaten sichtbar, sofern vom Worker bestaetigt.
- **Datenschutz:** Keine rohen Worker-Logs, Benutzerprompts, privaten Medienpfade oder Modell-Thinking-Ausgaben in der Timeline. Fehlerdiagnose klassifiziert nur bekannte Meldungen.
- **4B/9B-Regression untersuchen:** Die neuen Diagnosen sollen auf dem Betreiber-Server den realen Fehler sichtbar machen; der Generierungsweg wird bis zur Auswertung echter Logs nicht unbewiesen veraendert.
- **Tests:** Separate Fehlerklassifikation und UI-/Work-Event-Selbsttests ergaenzt. Live-Lauf mit 4B und 9B ausstehend.


## 0.7.60 - 15.11.2026

- **Ponpoke 9B Q8_0 ohne Betreiber-Token:** Der pGen-Bilddienst versucht zuerst öffentlich gelistete GGUF-Repositories `WANG-CC/flux2-klein-9b-uncensored-text-encoder-Q8_0-GGUF` und `KM445/flux2-klein-9b-uncensored-text-encoder-Q8_0-GGUF`, bevor er auf das gated Original zurückfällt. Für öffentliche Repositories wird nie ein privater HF-Token mitgesendet.
- **SHA-geprüfte Wiederverwendung:** Bereits vorhandene Encoder-Locks der alten Ponpoke-Quelle bleiben nutzbar. Neue Locks binden Repository, Datei, Revision, Dateigröße und SHA-256 an die konkrete öffentliche Quelle. Falsche/ungeprüfte Quellen sind ausgeschlossen.
- **4B Q8_0 bewusst nicht vorgetäuscht:** Für das zugriffsbeschränkte Ponpoke-Original ist noch kein verlässlich öffentliches Q8_0-Äquivalent bestätigt. 4B nutzt ohne berechtigten HF-Zugang weiterhin den ursprünglichen Encoder, statt automatisch zu Q4 zu wechseln.
- **Nutzerzustimmung bleibt getrennt:** Der serverweite Modell-Download ersetzt weder die pro Konto gespeicherte Lizenzannahme noch die bestehende 9B-Hardwareprüfung.
- **Testumfang:** pGen-Selbsttest mit simuliertem öffentlichem Download ohne Token, Bestands-Lock, unzulässiger Quelle und 4B-Fallback. Echter Hugging-Face-Download/Bildauftrag muss auf einem Betreiber-System geprüft werden.

## 0.7.59 - 15.11.2026

- **pGen-Preflight bei aktivem 9B repariert:** Der Bilder-im-Chat-Selbsttest verwendet jetzt einen isolierten temporären Cache und greift nicht mehr auf das produktiv ausgewählte 9B-Profil zu. Die Testperson braucht dadurch keine echte Server-Bildmodell-Lizenz, und die Warteschlangenprüfung bleibt testbar.
- **Hugging-Face-Zugang über Updates bewahren:** Der Installer schreibt einen bereits konfigurierten `HF_TOKEN` wieder in `var/compose.env` (nur Root lesbar), sodass der pGen-Bildcontainer bei Updates darauf zugreifen kann. Bei fehlender Konfiguration versucht er den bereits vorhandenen, lokalen CLI-Token des Betreibers aus dem üblichen Hugging-Face-Cache zu übernehmen. Es wird kein Token in Git oder in Logs gespeichert.
- **Grenze:** Eine vorherige Lizenzbestätigung oder ein erfolgreicher Ollama-Download garantiert nicht, dass im Host-Cache ein gültiger Hugging-Face-Token liegt; bei fehlendem Zugriff auf die zugriffsgeschützten Ponpoke-Dateien zeigt pGen weiterhin einen konkreten Fehler.

## 0.7.58 - 15.11.2026

- **pGen 4B und 9B mit Ponpoke Uncensored Q8_0:** Beide vorhandenen FLUX.2-klein-Profile können statt des ursprünglichen Qwen3-Encoders die zum jeweiligen DiT passenden GGUF-Text-Encoder von `ponpoke/flux2-klein-4b-uncensored-text-encoder` und `ponpoke/flux2-klein-9b-uncensored-text-encoder` über `sd-cli --llm` verwenden, ohne Ollama-Zwischenschritt.
- **Gated Hugging Face mit Prüfungen:** Zugang nur nach den Bedingungen des jeweiligen HuggingFace-Repositories; ein `HF_TOKEN` wird ausschließlich aus der Serverumgebung bezogen, nicht im Code gespeichert. Beim ersten erfolgreichen Download werden Commit, Dateigröße und SHA-256 geprüft und lokal festgeschrieben. Bestehende Bildgewichte und Encoder werden nicht gelöscht. Wenn HF-Zugriff/Download/Verifikation fehlt, ist der Zustand in pGen sichtbar und der bisherige Encoder bleibt verfügbar.
- **Individuelle Freigabe bleibt:** Das serverweit heruntergeladene uncensored-Modell wird nur bei Nutzerkonten mit individuell bestätigter FLUX-Non-Commercial-Lizenz eingesetzt. 9B bleibt ohnehin bis zur Freigabe gesperrt; bei 4B nutzen nicht freigeschaltete Accounts vorerst den bisherigen Apache-Encoder.
- **Herkunftsdaten stimmen:** Generierte PNGs benennen bei aktivem Ponpoke-Encoder dessen Repository, Revision, SHA-256 und Lizenz statt fälschlich den ursprünglichen Qwen-Encoder.
- **Offline-Tests:** Zwei Profile, per-Account-Routing, Signatur-/Pfadprüfung und Rückfall bei fehlendem HF-Zugang. Ein realer Bildvergleich benötigt die freigegebenen Dateien auf dem Betreiber-Server.

## 0.7.57 - 15.11.2026

- **SU-Logo bleibt unser sichtbares Branding:** Das vorhandene transparente SU-Chiplogo wird bei allen generierten Bildern rechts unten mit 13 % Bildbreite und 85 % Transparenzfaktor (statt 11,5 % / 50 %) eingebrannt. Es wird kein offizielles EU-Symbol verändert oder nachgezeichnet.
- **Situationsabhängige Offenlegung:** Gewöhnliche, neu generierte Bilder und Referenzbild-Neuszenen erhalten weiterhin nur das SU-Logo. Der bestehende Bildeditor kennzeichnet echte Bearbeitungen mit einem kleinen, gut lesbaren CoreAI-Feld „KI BEARBEITET“; ausdrücklich als Deepfake oder KI-offenzulegen angefragte neu erzeugte Inhalte erhalten „KI GENERIERT“. Die Markierung ist Teil der PNG-Datei, nicht nur Browser-Overlay.
- **Strukturierte Herkunftsangaben erweitert:** Neben den vorhandenen iTXt-/XMP-Metadaten kennzeichnet CoreAI den Unterschied zwischen KI-generierten und KI-modifizierten Inhalten mit den IPTC-DigitalSourceType-Kategorien `trainedAlgorithmicMedia` bzw. `compositeWithTrainedAlgorithmicMedia`; ContentKind und Disclosure sind zusätzlich in CoreAI-XMP und PNG-iTXt enthalten. Öffentliche Metadaten enthalten weiterhin weder Prompt noch Benutzerkennung oder private Referenzpfade.
- **Keine falsche C2PA-Behauptung:** Die bestehenden editierbaren PNG-/XMP-Metadaten sind keine signierten C2PA-Credentials oder ein robustes unsichtbares Pixel-Wasserzeichen. Eine rechtliche Pflicht kann je nach Veröffentlichungsfall zusätzliche Offenlegung erfordern; die Klassifikation über bekannte Arbeitsabläufe ersetzt keine rechtliche Prüfung.
- **Regressionen:** PNG-Größen und Referenzbild-Konsistenz bleiben erhalten; neue Tests prüfen SU-Deckkraft, sichtbare Bearbeitungsmarkierung sowie maschinenlesbare generierte/modifizierte Herkunft.

## 0.7.56 - 14.11.2026

- **pGen 9B automatisch installieren:** Bei Updates und Engine-Neustarts wird 9B nach bestandener RAM- und Speicherplatzprüfung ohne weiteren Klick heruntergeladen und per SHA-256 verifiziert, auch wenn die Lizenz im CoreAI-Dialog noch nicht bestätigt wurde. **Ohne explizite Zustimmung bleiben Auswahl und Bilderzeugung gesperrt**, der Download jedoch nicht. Hinweis: Die FLUX Non-Commercial License wertet bereits das Herunterladen als rechtliche Annahme ihrer Bedingungen.
- **9B sichtbar, aber gesperrt:** Die Option bleibt im pGen-Bereich auch während und nach der automatischen Installation sichtbar, ist jedoch bis zur ausdrücklichen Lizenzannahme nicht auswählbar. Ein kleiner Hinweis über der 9B-Karte lautet „Lizenz bitte zustimmen“. Nach Bestätigung wird das bereits installierte Modell freigegeben.
- **FLUX-Lizenz pro Benutzer statt global:** Die 9B-Gewichte werden weiterhin einmalig je Server installiert. Migration 043 speichert die ausdrückliche Zustimmung dagegen separat für jede Benutzer-ID samt Hash der Lizenzfassung. Betreiberannahmen und vorherige serverweite Belege schalten andere Benutzer niemals frei. Der TCI Core Generator bleibt für unbestätigte Konten sichtbar, aber nicht auswählbar; sein Lizenzbutton öffnet das bekannte Modal auch für reguläre Konten. Die Backend-APIs und der Bildworker verweigern 9B-Bildaufträge ohne individuelle Freigabe. Bereits gespeicherte, nicht freigegebene Generator-Auswahlen fallen beim Chat-Runtime-Start auf den Standard-Core zurück.
- **Benutzer-Profil-Editor als Modal:** Der Stift in der Profilübersicht öffnet den bestehenden Editor in einem mobilen Dialog; die bislang unten angehängte Karte entfällt. Schließen, Hintergrundklick, Escape und Fokussteuerung sind integriert.
- **Mara-Profil neu zugeordnet:** Direkt unter der Profilübersicht erscheint eine separate Mara-Karte als Einstieg in ihr eigenes Bearbeitungsmodal. Der Mara-Rufname wird unabhängig vom Benutzer-Anzeigenamen gespeichert.
- **Vier zusätzliche Mara-Referenzbilder:** Neben dem Hauptprofilbild (Referenz 1) erscheinen vier kleinere Slots mit Plus-Symbol für leere Plätze, Upload, Zuschneiden, Ersetzen und Entfernen. Migration 042 ergänzt die bestehenden privaten, pro Benutzer isolierten Medien-Slots. Bei Maras Selbstporträts verarbeitet die Quantum Gen Engine diese Bilder als weitere Perspektiven **derselben Person**, nicht bloß als Vorschauen.
- **Regressionen:** PHP, Python und JavaScript schützen Lizenz- und Hardwarepflicht, Bildreferenzen, Kontotrennung, UI und Modalbedienung.

## 0.7.55 - 14.11.2026

- **pGen Core in „Cores verwalten“:** Eigener, kompakter Bereich unter den Text-Core-Stufen mit genau zwei Bildmodellen: **FLUX.2 Standard (4B)** und **FLUX.2 9B**. Dropdown, aktiver Status, Lizenzhinweis, Hardware-Messwerte sowie „Als pGen verwenden“ und 9B-Installation. Die Ollama-Text-Core-Liste bleibt unverändert.
- **Echter Bildmodellwechsel:** Admin-API speichert die serverweite pGen-Auswahl unter `var/cache/pgen-profile.json` mit Operator und UTC-Zeit. Neue Bildaufträge senden die festgelegte Modell-ID direkt an die Quantum Gen Engine; der Worker nutzt die jeweiligen FLUX-GGUF- und Qwen-Encoder-Dateien. Im PNG wird das tatsächlich verwendete Modell protokolliert. Keine Text-Core-Umbenennung oder zusätzliche Prompt-Pipeline.
- **Sichere 9B-Installation:** Bereits erfolgreich getestete Dateien aus `var/image-spike/models` werden durch den regulären Installer nach Prüfung der SHA-256-Prüfsummen und Revisionen hardverlinkt, ohne eine zweite 19-GB-Kopie anzulegen. Ist der Bildtest nicht vorhanden, kann ein Administrator 9B über das neue Menü installieren. Der Download verwendet die vorhandene Hugging-Face- und SHA-256-Pipeline und pinnt die Ergebnisse.
- **Lizenz- und Hardwarepflicht:** 9B wird nur nach akzeptierter FLUX Non-Commercial License v2.1 angeboten. Die vorhandene Mindesthardware-Erkennung der Bildengine sowie der gemessene Spitzen-RAM-Bedarf von rund 22,6 GB werden berücksichtigt. Der Bildcontainer erhält 30 GB Speicherlimit, damit 1024er-9B-Bilder nicht am alten 20-GB-Limit scheitern. 4B bleibt unverändert Standard.
- **Rückwärtskompatibilität:** Bei fehlendem 9B-Modell bleibt die 4B-Engine einsatzfähig. Ein Bildauftrag mit nicht bereitem 9B wird mit Fehler gemeldet, niemals stillschweigend mit dem falschen Profil ausgeführt. Bestehende Modellqueues, Bildreferenzen, Preview-, Zeitlimit- und Berechtigungslogik bleiben erhalten.
- **Tests:** Offline-Python-Tests für die strikte 9B-Manifestvalidierung und reale sd-cli-Befehlszusammenstellung, PHP-Tests für Auswahl, Persistenz, Lizenz und Hardware, UI-Tests für Dropdown, Installieren und Status.

## 0.7.54 - 14.11.2026

- **Quantum Gen Engine als verbindliche Abhängigkeit:** Der TCI Core Generator bleibt stets in der Core-Auswahl sichtbar. Ohne einsatzbereite Bildengine ist er ausgegraut und nicht auswählbar. Fehlt die Engine aufgrund zu geringer Hardware, erscheint die gewünschte Meldung: „Quantum Gen Engine nicht installiert da die Mindesthardwareanforderungen nicht erfüllt werden“.
- **Unterscheidbare Engine-Zustände:** Laufende Gewichtsinitialisierung, temporäre Nichterreichbarkeit und fehlende Hardware werden nicht fälschlich gleichgesetzt. Auch ein bereits installierter Generator wird deaktiviert, solange die Bildengine nicht bereit ist. Sobald Engine und Core vorhanden sind, ist die Auswahl wieder aktiv.
- **Gemeinsame Hardware-Erkennung:** Der Generator-Installationscheck nutzt die bereits in der Quantum Gen Engine hinterlegten Messwerte (512×512: 9372 MB, 1024×1024: 14369 MB Spitzenspeicher) und ihre bestehende automatische 31-GiB-Installationsschwelle. CPU-only bleibt möglich; eine GPU wird nicht pauschal vorausgesetzt.
- **Serverseitige Core-Sperre:** Sowohl die Core-Auswahl als auch ein direktes Update der gespeicherten Core-Einstellungen verweigern `ember-coreui:gen`, wenn die Bildengine nicht betriebsbereit ist. Die Core-Liste veröffentlicht nur Status und Meldung, keine unnötigen Hardwaredetails.
- **Ollama-Basismodell korrigiert:** Der Quellname laut offizieller Ollama-Seite lautet `feadxus/flux2-klein-9b-uncensored:Q8_0` (nicht `fegdxus`). Installer, Model-Katalog und Tests benutzen nun die korrekte Quelle. Der Text-Prompter ist ein Qwen3-Modell, nicht der separat laufende FLUX-Bildworker.
- **Regressionstests:** Neue PHP-Tests für die Engine-/Hardwarezustände und JavaScript-Tests für das sichtbar bleibende, gesperrte Generator-Menü sowie den Reaktivierungsfall.

## 0.7.53 - 14.11.2026

- **TCI Core Generator folgt dem regulären CoreAI-Lifecycle:** Der gemergte PR #308 setzte für `ember-coreui:gen` einen zuvor installierten FLUX.2-Basistag voraus. Jetzt laden der reguläre Installer und das Admin-Core-Installationsfenster das benötigte FLUX.2-klein-9B-Modell selbst, bauen anschließend den TCI-Core und entfernen einen während dieses Vorgangs neu heruntergeladenen Basistag nach erfolgreicher Verifikation. Bereits vorhandene fremde Basistags bleiben geschützt.
- **Erstinstallation und Updates:** `scripts/install.sh` und `scripts/install-native.sh` verwenden dieselbe idempotente Host-Provisionierung. Der Preflight prüft den Generator nur lesend und kann einen fehlenden Core melden, startet aber niemals selbst einen Download. Ein automatischer Erstdownload beginnt erst nach ausdrücklicher Lizenzannahme durch einen berechtigten Admin.
- **Vollständiger Original-Lizenztext:** Die unveränderte **FLUX Non-Commercial License v2.1** von Black Forest Labs ist lokal mitgeliefert. Unter „Cores verwalten“ und „Core installieren“ öffnet ein Lizenzbutton dasselbe mobile Popup. Der Akzeptieren-Button bleibt bis zur Bestätigung deaktiviert.
- **Keine Installation ohne Zustimmung:** Der Generator-Installationsbutton bleibt auf beiden Seiten gesperrt, bis der Administrator die Lizenz geöffnet und über die Checkbox akzeptiert hat. Die Zustimmung wird serverseitig mit dem SHA-256-Fingerabdruck des ausgelieferten Originaltexts gespeichert und durch den PHP-Installer sowie den Host-Updater überprüft. Ein bloßer Boolean im Installationsaufruf ist kein Ersatz.
- **Lizenzgebundene Aktualisierung:** Ohne gültige gespeicherte Zustimmung wird der Generator nicht automatisch neu gebaut. Andere TCI-Cores werden normal weiter aktualisiert. Nach Lizenzänderungen ist eine erneute Bestätigung erforderlich.
- **Regressionstests:** Generator-Host-Lifecycle, gespeicherter Lizenzbeleg, Server-Guards, Core-Verwaltung und beide Popup-Aufrufe werden offline geprüft; ein echter Ollama-Download auf dem Betreiber-Server ist kein Bestandteil dieser Tests.

## 0.7.52 - 14.11.2026

- **TCI Core Generator ist ein echter Ollama-Core:** Das vorhandene lokale `feadxus/flux2-klein-9b-uncensored:Q8_0` kann im Admin-Fenster **Cores verwalten** als `ember-coreui:gen` angelegt werden. Der eigene TCI-Tag erscheint danach neben Schnell, Normal, Plus, Pro und Premium.
- **Keine zweite Modellkopie und keine vorgeschaltete Pipeline:** Ollama erstellt den neuen Tag mit demselben lokalen FLUX.2-Basismodell. Mara erhält den bestehenden Persona-SYSTEM-Text, ohne unpassende Gemma-4-Renderer-, Parser- oder Parameter-Vorgaben zu übernehmen.
- **Bildgenerierung erkennbar:** Die Core-Auswahl zeigt den Namen **TCI Core Generator** und ein eigenes Icon für Bildgenerierungs-Aufträge, getrennt vom bisherigen Symbol für Bildverständnis.
- **Vollständige Verwaltung:** Installieren, Aktualisieren und Deinstallieren benutzen die bestehenden Admin-Rechte und den gemeinsamen Installations-Lock. Das Basismodell bleibt unangetastet; bei fehlender FLUX.2-Basis erklärt die UI den benötigten Installationsschritt. Status und Updater behandeln den neuen TCI-Core getrennt von den Gemma-Stufen.
- **Tests:** Zusätzliche Selbsttests für Zuordnung, Modelfile-Kompatibilität, Verwaltung und Core-Auswahl. Der reale Ollama-Create auf dem Betreiber-Server wird erst nach Installation im Admin-Menü bestätigt.

## 0.7.51 - 14.11.2026

- **Image test can measure FLUX.2-klein 9B:** `scripts/image-spike.sh` knows a third group, `flux2-klein-9b` (Q8_0 GGUF, Qwen3-8B text encoder, FLUX.2 VAE, about 19 GB of weights). It is optional and never runs on its own: it needs `--groups flux2-klein-9b` and `--accept-license flux-non-commercial`. Without the confirmation the script names the licence, its conditions and the link to the full text and stops before anything is built or downloaded.
- **Licence stated honestly:** FLUX.2-klein 9B is under the FLUX Non-Commercial License v2.1: private, non-commercial use only, not for other users of the server, and outputs have to be checked before they are passed on. The two default groups stay Apache-2.0. Each downloaded file still gets its revision and SHA-256 written to the lock file on the server.
- **Face prompt with a reference image:** New prompt `p4` renders "the same woman as in the reference image" from Mara's own portrait (`images/mara_references/mara_identity_primary.png`, mounted read-only) for the FLUX.2-klein groups, so the operator can compare how closely 4B and 9B keep a face. Reference names are restricted to Mara's tracked portraits; symlinks and oversized files are refused. Z-Image-Turbo skips this prompt.
- **Unchanged on purpose:** The live image generator stays on the pinned FLUX.2-klein 4B. No Vision Core management, no Ollama weight import and no model switch in the interface are added; that decision follows the measurement on the server.
- **One prompt limit for the marker, the request and the image service:** Mara's `[BILD: ...]` marker stopped at a fixed 1200 characters although the operator raised `limits.prompt_chars` in `config/image/mara-image.json` to 4096. The marker now reads the same register value as the request check and the image service (`coreui_image_prompt_limit()`), so a description of up to 4096 characters reaches the generator and a later change of the register applies everywhere.
- **Selftest follows the configured prompt limit:** `scripts/image-service-selftest.py` sent a fixed 1300 characters as "too long" and failed once the operator raised `prompt_chars` to 4096. It now takes the limit from `config/image/mara-image.json` plus one character.
- **Not tested here:** A real 9B run (time, memory, face fidelity) needs the server. The selftest covers the register, the licence gate, the reference handling, the fixed arguments and the dry run.

## 0.7.50 - 14.11.2026

- **Removed the complete Vision Core model-management feature at the operator's request:** The separate Vision Core button, modal and Hugging Face/Ollama/Installed provider tabs are no longer present. Removed the manager-only CSS/JS, owner PHP bridge, Python catalog and registry code, special Nginx allowlisting, updater probe, provider-specific tests and workflow.
- **Restored the established local image generator:** Reverted `tools/image/image_service.py`, `api/image_gen.php` and the image-service selftest to the proven pre-Vision configuration (0.7.44). The original pinned FLUX.2 Klein 4B image pipeline, normal TCI/Ollama Core management, user accounts, quotas, shared model locks and unrelated UI are retained.
- **No destructive user-data changes:** Existing local Ollama models, reference pictures and downloaded image weights are not deleted. Historical changelogs remain as an audit trail. The abandoned Ollama weight-import experiment PR #305 has been closed without merging.
- **Regression gate:** Reassert absence of Vision manager routes and UI while retaining the image worker and original image-generation endpoints. Restore content-based asset cache keys and version metadata to 0.7.50. Production verification follows the regular integrated updater.

## 0.7.49 - 14.11.2026

- **Ollama Vision results respond visibly on mobile:** Tapping a search card now opens its model-detail screen immediately, rather than silently putting details below a long scrollable results list. The results collapse, the dialog scrolls the selected details into view, and focus moves to its Back control.
- **Clear loading and error states:** Ollama variant loading and registry/network failures render inside the now-visible details area, not solely in a status message below the long list. An inaccessible detail can always return to the search results without losing them.
- **Race and accessibility guards:** New searches cancel pending detail responses; the panel exposes an accessible busy state and a live loading description. Search cards identify their target details. The existing protected Ollama installer, two-step confirmation, CSRF, serial queue and FLUX renderer remain unchanged.
- **Mobile regression coverage:** `scripts/vision-ollama-ui-selftest.cjs` now asserts the first-tap transition *before* async completion, visible loading, scroll/focus, verified variants, Back navigation, and immediate error visibility. This runs through the existing both-preflight and Vision Core GitHub CI gates.

## 0.7.48 - 13.11.2026

- **Ollama in Vision Core library:** A third `OLLAMA` tab beside Hugging Face and Installed offers real searches through the existing official Ollama registry browser, variant details and sizes, explicit two-click local installs, live shared-installer progress and a filtered list of already installed FLUX.2 Klein/Z-Image Cores. A two-step uninstall delegates to the existing protected Core removal route.
- **No false image-engine support:** Current Ollama releases no longer support native image generation, and stock Linux Ollama has not provided a compatible rendering path. Ollama packages are **not** selectable as CoreAI image renderers. The existing protected CPU-based FLUX.2 Klein via stable-diffusion.cpp stays active and independent. A separate, proven backend adapter would be needed for direct Ollama generation.
- **Preserve isolation and permissions:** Reuses the existing `user_settings.php` admin-only registry, locally installed inventory, CSRF-guarded writes and the global serialized Ollama download worker. Does not add a new public PHP endpoint, arbitrary model URL, cloud dependency, image worker, duplicate copy or unprotected delete mechanism.
- **Regression tests:** Node fixture checks known image model families, excludes ordinary chat/vision-understanding Cores, exercises official catalog search, installed inventory, 2-step confirmation, shared install status/CSRF, and guarded deletion. Included in both preflights and the targeted Vision Core Actions workflow.
- **Validation still required:** The public registry parser can change, remote model metadata can be incomplete, and no Ollama GPU/Linux image generator is claimed. Test the actual mobile Ollama tab and model installation on the operator's server after updating.

## 0.7.47 - 13.11.2026

- **Fix Vision Core HTTP 404:** The browser's `api/vision_cores.php` endpoint was missing from Nginx's strict allowlist. The web server returned 404 before PHP, so both the installed list and Hugging Face search failed despite passing image worker tests. Explicitly permit only the authenticated Vision Core bridge in both Compose and native Nginx templates, keeping the default-deny rule for other PHP files.
- **End-to-end update gate:** After web recreation, the installer now probes `/api/vision_cores.php` anonymously and requires the PHP bridge's 401 status, rather than Nginx's 404. The probe does not need administrator credentials or the running image generator.
- **Regression coverage:** New `scripts/vision-nginx-route-selftest.py` validates the browser bridge, role/CSRF requirements, both Nginx route allowlists, denied PHP paths and the installer probe. Both preflights and the Vision Core GitHub regression check now require it.
- **Scope:** No changes to image weights, Ollama Cores, engine processes, user data, quotas, or serial scheduling. Live verification of image generation and Hugging Face downloads remains necessary.

## 0.7.46 - 13.11.2026

- **Urgent fix for 0.7.45:** The image service failed preflight with `ModuleNotFoundError: No module named 'vision_cores'`. Load the Vision Core module by absolute file path so import succeeds in both isolated Python (`-I`) and the offline selftest.
- **Image generation:** Import the missing `copy` dependency used by new image jobs. Watch `vision_cores.py` for live worker code reloads without disturbing the serial model queue.
- **Regression coverage:** The offline image service test now verifies `/vision` inventory, `/vision/search`, default selection, protected model deletion guard and invalid IDs.
- **UI and docs:** Use the existing opaque CoreAI panel background, constrain the close button on mobile, refresh SHA-256 content cache keys and repair literal escaped newlines from the previous changelog.
- **No pipeline change:** Preserves the protected local FLUX.2 Klein standard and the independent Ollama chat-Cores. Real hardware verification is still required.

## 0.7.45 - 13.11.2026

- **Vision Core model manager (initial, unverified):** A separate angular CoreAI modal beside the existing Core library lists the protected FLUX.2 Klein standard and locally installed compatible image variants. Admins can search explicitly supported GGUF quantizations on Hugging Face, download a chosen variant, change the active image model and remove unused supplemental models.
- **Model integrity:** A trusted, pinned Hub revision and SHA-256 are required before use. The existing CPU-capable stable-diffusion.cpp image worker and serial image-job guard remain; normal Ollama chat models stay separate.
- **Verification pending:** New image model installs, model switching, PHP/JS/Python selftests, real hardware generation and full UI regression tests have not yet passed in this environment. This change was merged despite pending verification; 0.7.46 corrects the discovered startup failure. Native Ollama image generation is not included in this first adapter.

## 0.7.44 - 13.11.2026

- **Deep Research: no more false zero-source successes.** Reported 24 searches in 10 seconds with zero citations even when public sources were available. The hybrid worker previously counted every attempted SearXNG query as a search and silently turned backend failures or empty results into a completed report. It now tracks actual hits, candidate pages, fetch errors and verified sources and stops with an explicit error when nothing is sourced. It also refuses to publish a final report without a valid citation.
- **Search provider recovery:** SearXNG errors are now exposed in the research worker (without changing normal chat browsing). When SearXNG yields no hits, Deep Research can attempt a small, operator-configurable number of requests against an independent public HTML search index. Returned URLs are public-only discovery candidates: every source still requires a safe full-page fetch and verification; no CAPTCHA solver, account, new cloud model or proxy is used.
- **Visible diagnostics, unattended status:** The Research activity records search-hit and provider-failure counts. The card distinguishes search backend failures, truly empty results, unreadable sources and reports without verifiable citations. Both successful completions and failed background runs leave their correct result in the same chat. Existing historical zero-source reports display a warning instead of a misleading normal success label.
- **Preflight and regression coverage:** Both preflights now require a synthetic search-outage/source-integrity test; the Compose preflight additionally probes whether the running SearXNG returns a real JSON search result from inside the Browse container. Failure of that probe is a warning, as a transient external search outage does not imply broken local software.
- **Compatibility:** Preserves CPU-only operation, the serial global Core lock, persistent hybrid checkpoints, Vision, Playwright, DB schema, permissions and existing installer behavior.

## 0.7.43 - 13.11.2026

- **Fix: Browse Docker image could not install Playwright Chromium.** On `python:3.12-slim-bookworm`, Playwright's bundled Node executable required `libatomic.so.1`, but the runtime package was absent. This failed the build during `python -m playwright install --with-deps chromium` after Python packages were already installed.
- **Image fix:** `docker/browse/Dockerfile` now installs Debian `libatomic1` via apt before running Playwright. No host package installation and no changes to the local Cores are required.
- **Docker-level regression test:** New GitHub Actions workflow builds the actual Browse image and launches Playwright Node plus headless Chromium as the image's unprivileged user, offline. This catches missing shared libraries that pure Python syntax/selftests cannot detect.
- **Unchanged:** Deep Research hybrid architecture (0.7.42), native Vision, model lock, persistent memory, CAPTCHA behavior, permissions, MariaDB schema and interfaces.

## 0.7.42 - 13.11.2026

- **Hybrid Deep Research:** A single Lead Reasoning trajectory coordinates isolated Map workers, reviews their evidence, pivots to new searches and synthesizes a report. This combines iterative depth-first reasoning with breadth-first worker delegation while retaining the single global Ollama lock for CPU-only use.
- **Parallel reading and context engineering:** Independent SearXNG/document network I/O runs concurrently; Worker prompts stay isolated to their own source pages, and only source-backed summaries reach the Lead. Optional configured Lead, Worker and Citation models use that same serial lock.
- **Durable state:** Migration 041 adds per-run checkpoints and retained source excerpts. A stale run with a checkpoint is returned to the queue for recovery rather than being discarded; all research state is deleted with its owning chat.
- **Iterative quality:** Evidence coverage is tracked per Worker, the Lead can add subtasks or focus follow-up queries, and weakly sourced topics get another bounded search round. Report synthesis uses the existing budget and an additional dedicated Citation Agent with deterministic source-reference checks.
- **Research tools:** Existing Playwright and native Vision remain; public PDF, CSV and JSON are now read through a redirect-guarded, bounded document adapter. The existing isolated Python job service can compute source-validated numeric summaries and Unicode sparklines. A public read-only MCP discovery adapter is available only when an operator explicitly configures and enables it.
- **Security and rollout:** No private chain-of-thought is stored, no proprietary RL training is claimed, no cloud-model requirement is added and no unapproved authenticated connector access is enabled. A backward-compatible legacy research path remains when the hybrid migration is absent or hybrid mode is disabled.
- **Verification:** New hybrid selftest, permanent CI workflow and both preflights cover the hybrid pipeline; production Playwright/Ollama/PDF and long-run DB-resume behavior must still be validated on a real deployment. See [architecture and limitations](docs/DEEP_RESEARCH_HYBRID_ARCHITECTURE.md).

## 0.7.41 - 13.11.2026

- **Fix: Deep Research preflight regression after 0.7.40.** Extra unattended source searches could move the reported progress backwards (e.g. 20% → 13%), causing the existing worker selftest and installation preflight to fail. Progress is now monotonically increasing, even when an additional search revisits an earlier phase.
- **Permanent regression guard:** Added GitHub Actions `Deep Research Worker Preflight` to run Python syntax, the complete existing `scripts/deep-research-worker-selftest.py`, and the release contract with visible failure diagnostics on affected PRs. The worker test passed after the fix in GitHub Actions (run 43393508494).
- **No unrelated changes:** Research search strategy, native Vision, Playwright, DB schema, user settings, Ollama lock and UI behavior remain unchanged.

## 0.7.40 - 13.11.2026

- **Deep Research source discovery fixed:** The previous exact-name filter wrongly rejected useful search summaries before visiting their pages. Candidate search is now broader; source acceptance still depends on the actually fetched document, never a search snippet. Relevant text deep inside long pages is prioritized for the local Core.
- **More search coverage and diagnostics:** Up to ten SearXNG results per query are ranked and evaluated, with bounded retries after blocked HTTP downloads. Each failed research step reports how many pages were checked and why they were rejected instead of silently finishing after a few seconds.
- **Optional visual Playwright fallback:** The existing browse worker can open a JavaScript-rendered public page when plain HTTP fails or provides no relevant text, retaining network restrictions and a browser context per research run.
- **Native Core vision:** A real JPEG browser screenshot is passed to the currently selected Ollama Core via the native `messages[].images` field under the same global serial lock. The Core can choose up to two bounded, safe UI actions per page, including reading, clicking public links and entering queries in public search forms. If image support is unavailable, rendered DOM text remains usable.
- **Unattended research and completion:** Anti-bot challenges are logged as inaccessible sources, not prompts for human input. Mara seeks publicly accessible alternatives, avoiding blocked hosts when possible, and completes the server-side run even if the chat is closed. The worker also posts a new completion message containing the existing report card in the same chat. Challenges are not bypassed or automatically solved.
- **Configuration:** `STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP` (default 2, 0 disables browser), `STU_DEEP_RESEARCH_BROWSER_ACTIONS` (default 2), `STU_DEEP_RESEARCH_VISUAL_ENABLED` (default 1) and `STU_DEEP_RESEARCH_RESULTS_PER_QUERY` (default 10). All calls keep CPU-only compatibility and the existing model queue.
- **Tests:** Mocked browser and pure regression cases cover screenshots, constrained search-form actions, challenge detection and the JavaScript-page fallback. Complete worker suite, Playwright runtime, PHP preflight and live research still need verification.

## 0.7.39 - 13.11.2026

- **Deep Research: subject identity and better evidence.** Search ranking now favors exact people, projects and organizations over unrelated similar names, products or places, instead of maximizing domain variety.
- **More targeted queries.** Quoted names survive the query parser; planner drift is corrected by deterministic topic anchors. Operator-configurable defaults increase to four searches and four readable pages per step.
- **Verified citations.** Unreadable/blocked URLs and search snippets no longer become numbered sources. The worker tries additional ranked results to reach its page budget; fabricated or missing step-note citations are removed.
- **Balanced synthesis.** Every step and source register survives prompt truncation on smaller local Cores. The prompts distinguish first-party from independent claims and explicitly prohibit unsupported conclusions that profiles do not exist.
- **Honest gaps.** If no readable evidence is found, the report states the limits instead of filling space with off-topic findings.
- **Tests.** The worker selftest now contains synthetic name-collision cases and checks for prompt/query/source quality. The standalone pure helper was syntax-checked and locally exercised; complete worker integration, preflight and live SearXNG are not yet verified.

## 0.7.38 - 12.11.2026

- **Deep Research (roadmap P15), after the operator's reference screenshots:** Deep Research in the + menu is a real tool now (it needs the web search and is not for guests). Instead of an answer, Mara writes a plan: a short title and four to six steps. The plan card offers Bearbeiten, Abbrechen and Starten; without a click it starts after a 45-second countdown. Bearbeiten puts the plan into the input field as a chip; the next message changes it into a new plan.
- **The research runs in the background** in the existing browse worker: one Core call turns the steps into search queries, then per step the searches (SearXNG), the best new pages (plain HTTP, every redirect checked against local addresses, no JavaScript) and notes with the number of each source, then the report in Markdown. Citations that name no real source are removed. Mara's Core lock is taken per call, so the chat stays usable while she researches. Time and size limits can be set in `api/config.local.php` (`STU_DEEP_RESEARCH_*`).
- **While it runs** the card shows each step (open, active, done), "Ich recherchiere …", the number of searches, a progress bar and Stopp. A run whose worker went silent (an update or restart) ends with an honest message instead of turning for ever.
- **The report:** "Recherche abgeschlossen in … · N Quellenangaben · M Suchen" and a report card with a preview, download (Markdown with the numbered sources) and a full view with clickable citations, a table of contents and a sheet with the sources (by domain) and the activity (searches with their domains, pages read, Mara's short notes).
- **Data:** migration 040 (`stu_deep_research_runs`, `_sources`, `_events`), endpoint `api/deep_research.php` (status, download; start, edit, cancel with CSRF). The runs of a chat are deleted with it; a chat whose research is still running counts as busy.
- **Fixes:** the Data controls page now shows "Die Sitzung ist abgelaufen" for the server's real `csrf_failed` answer (0.7.32 only knew `csrf_invalid`). Version comments in settings.html carry their real versions again. The usage and + menu selftests read the nginx allowlist by pattern; the + menu UI selftest, failing on main before because of three outdated literal checks, passes again.
- **Tests:** `scripts/deep-research-selftest.php` (with and without database), `scripts/deep-research-worker-selftest.py` and `scripts/deep-research-ui-selftest.cjs` (Playwright) in both preflights.


## 0.7.37 - 12.11.2026

- **Mobile Projektmenues sichtbar:** Das ausserhalb der Seitenleiste gerenderte Drei-Punkte-Menue lag auf Ebene 180, waehrend die mobile Seitenleiste Ebene 999 und ihr Hintergrund Ebene 998 verwenden. Deshalb wurde ein funktionierendes Popup hinter beiden Ebenen verdeckt.
- **Direkter CSS-Fix:** Das bestehende Projekt-Popup wird jetzt auf Ebene 1100 angezeigt. Keine zweite Menue-Implementierung und keine Aenderung der Projekt-Aktionen oder API.
- **Regressionstest:** Der Projekt-UI-Selbsttest vergleicht ab sofort die tatsaechlich deklarierten Ebenen von mobilem Drawer, Overlay und Projekt-Popup. Er scheitert, wenn das Menue wieder dahinter geraten kann.
- **Bestehende Designs:** CoreAI Holo und SoftGlass behalten ihre Styles; nur die Menue-Ebene wird korrigiert.
- **Abnahme:** Browser-Rendering auf dem produktiven Smartphone nach Aktualisierung und Preflight pruefen.


## 0.7.36 - 12.11.2026

- **Verbindliche Versionskorrektur:** Das Uebergabeprotokoll `UEBERGABEPROTOKOLL_0_7_33.txt` legte nach Abgleich der tatsaechlichen Main-Merges 0.7.36 als naechsten Versionsstand fest. PR #290 wurde irrtuemlich mit 0.7.34 bezeichnet und gemergt. Dieser historische Merge bleibt unveraendert dokumentiert; die vorgegebene Fortsetzung ist jetzt 0.7.36.
- **Projektmenues:** Die bereits in PR #290 gemergte Korrektur fuer beide Drei-Punkte-Menues bleibt enthalten. Es gibt keinen Rueckbau der Funktion.
- **Keine erfundenen Artefakte:** 0.7.35 wird nicht nachtraeglich als veroeffentlichtes Paket oder ZIP dargestellt. Die Zaehlschritte 0.7.34/0.7.35 werden nur wie im frueheren Uebergabeprotokoll erlaeutert beruecksichtigt.
- **Release-Konsistenz:** Aktive Versionsmarker in sechs HTML-Oberflaechen, JS-Bootstrap, README, Preflights, Versionstests, Changelog und Browser-Cache-Fingerprints synchronisiert. Keine Datenbank- oder Laufzeitaenderungen.


## 0.7.34 - 12.11.2026

- **Projektmenüs:** Die Drei-Punkte-Buttons neben Projektordnern und in der Projektstartseite verwenden dieselbe echte Aktionsliste und dieselbe Floating-Menü-Implementierung.
- **Mobil:** Das Menü wird innerhalb des sichtbaren Viewports positioniert und bei einem Scroll-Ereignis nachgeführt, statt unmittelbar zu verschwinden.
- **Robustheit:** Gewöhnliche Aktualisierungen der Projektliste schließen das Menü der Projektstartseite nicht mehr; ein verlassenes oder außerhalb des Bildschirms liegendes Menü wird weiterhin sicher geschlossen.
- **Regression:** Der Projekt-UI-Test prüft nun beide Drei-Punkte-Auslöser, das Projektstartseiten-Ziel und die mobile Menüsteuerung.
- **Design:** Das vorhandene CoreAI Holo und das optionale SoftGlass UI bleiben unverändert.


## 0.7.33 - 12.11.2026

- **CoreAI theme over every settings page and Admin Core:** The pages built after the reference screenshots get the CoreAI look the rest of the interface already uses: no rounded pills, cut corners on boxes, buttons and icon buttons, the thin blue edge, monospace capitals on buttons, tabs and badges, the active tab underlined in the accent, segmented bars. Light and dark follow the existing colour variables. New file `css/coreui-settings-theme.css`, loaded after `css/coreui-theme.css`. The SoftGlass skin keeps its own rounded look; real circles (colour marks, status dots, photos) stay round.
- **Settings > General without duplicates:** General now holds only what lives nowhere else: language, Higher intelligence and Denkaufwand. The overview card, the four key figures (Core, System, Knowledge, Memory) and the 11 shortcut tiles repeated the navigation and the pages Profile, AI profile, System, Knowledge and Memory and are gone, with their code, styles and translations.
- **Expert settings marked:** Every setting behind the EXPERTENMODUS switch now says "(Expert)" after its title: own system prompt, token budget, temperature and Core path (AI profile), memory context and fact relevance (Memory). Without Expert mode they are hidden and the next setting takes their place, with no gap and no stray separator line; the note about external APIs goes with the Core path. The choice of Expert settings is unchanged: only raw technical tuning; the context slider, telemetry and live-browser display stay ordinary.
- **Settings layout fix:** Two stray closing tags (one after Pets, one after Cloud computer) closed the main column early, so Keyboard, Usage, Data controls and the planned pages appeared below the navigation instead of beside it on wide screens. Every settings page sits in the main column again.
- **Tests:** New `scripts/settings-theme-ui-selftest.cjs` (Playwright, both preflights): load order, every page in the main column and beside the navigation, General without duplicates, CoreAI geometry in light and dark, SoftGlass untouched, circles round, no sideways scrolling on a phone. the Expert marks, hiding without a gap and the separator are checked too, `settings-navigation-foundation-selftest.cjs` counts the tagged Expert settings. `settings-tabs-ui-selftest.cjs` and `appearance-ui-selftest.cjs` wait for the System status instead of the removed overview and check that the figures live on their own pages.


## 0.7.32 - 12.11.2026

- **Settings > Data controls after the reference screenshot:** One card with Shared links and Merge personal data (both marked In preparation: CoreAI shares chats as Markdown files and has no import yet), Export data (the existing JSON export), Archived chats (count and link), Archive all chats and Delete all chats. The rows the operator crossed out (model training, network access and reset of the reference's workspace product) are not part of CoreAI.
- **Archive all chats:** After a confirmation, every active chat goes to the archive and loses its pin; it can be restored under Archived chats.
- **Delete all chats:** After a confirmation and the typed word LÖSCHEN, every active and archived chat is deleted for good with its messages and files, through the same delete as the chat menu. A chat Mara is still working in stays (an active one comes back from the archive), and the result says so.
- **Locked chats** (PIN) are never archived or deleted by these actions and are counted separately.
- **Server:** `api/console_sessions.php` gets `data_summary` (GET), `archive_all` and `delete_all` (POST, CSRF, each with its own confirmation value), implemented in `api/data_controls_store.php`.
- **Tests:** `scripts/data-controls-selftest.php` (with and without database; own accounts, removed afterwards) and `scripts/data-controls-ui-selftest.cjs` (Playwright) in both preflights.


## 0.7.31 - 12.11.2026

- **Preflight fix for 0.7.30:** `scripts/storage-selftest.php` checked the nginx allowlist for the literal neighbours `|pets|files|profile|`. Since 0.7.30 lists `usage` after `files`, that check failed and an update to 0.7.30 stopped in the preflight ("nginx allows the storage endpoint"). The selftest now only requires `files` in the API allowlist, whatever stands next to it, and fails without it.
- **Scope:** Test change only; Settings > Usage and the storage endpoint are unchanged.


## 0.7.30 - 12.11.2026

- **Settings > Usage after the reference screenshots:** The page is no longer planned. Two tabs: Overview and Analytics. Only the account's own figures, numbers only, never chat content.
- **Overview:** The plan (as in Settings > Account) with its limits: the daily message limit as a 24-hour window from the first message, with the time until it resets, messages used and a bar; storage against its limit with a link to Settings > Storage; the plan's features. Below, today's messages by hour or the last 7 days.
- **Analytics (7 or 30 days, earlier ranges step by step):** tokens per day stacked by Core or by thinking level with shares; the chats with the most own messages (link to the chat; locked chats without title or link; more on request); the days with messages, tokens per Core, tools and skills; tokens by Core as lines with a Core menu; tools (web search, browser, Python, images) and skills per day; messages, all or by kind (text, voice messages and live turns, with attachment).
- **Honest scope:** CoreAI has no 5-hour or weekly limits and keeps no history of past daily-limit windows, so none are shown. Tokens are counted since migration 029 and the page says since when.
- **Server:** New read-only endpoint `api/usage.php` (overview, analytics, chats; guests 403) and `api/usage_page_store.php`; reading the daily limit never counts a message. nginx allowlist entry.
- **Tests:** `scripts/usage-page-selftest.php` (with and without database, rolled back) and `scripts/usage-ui-selftest.cjs` (Playwright) in both preflights; literal tests for the settings navigation (6 planned pages), the settings tabs (planned example) and the version pin updated.


## 0.7.29 - 12.11.2026

- **Settings > Keyboard after the reference screenshots:** Three groups (message editor, chat, app) list the shortcuts of the chat. Each one has a switch and its key combination; choosing the combination records the next key press. Esc cancels, Backspace alone removes a shortcut, Restore defaults brings back the defaults.
- **Shortcuts:** focus the chat input (Shift+Esc), send (Enter), choose thinking (Ctrl+Shift+M), dictation on/off (no key by default), attach files (Ctrl+U), delete the chat (Ctrl+Shift+Backspace), search in the chat (Ctrl+Shift+F), new chat (Ctrl+Shift+O), show shortcuts (Ctrl+/), switch chat (Ctrl+K), sidebar on/off (Ctrl+Shift+S); ⌘ on a Mac. Every action uses the existing control, so deleting still asks for confirmation. Sending in the background and sending annotations are shown as In preparation.
- **Checks:** A combination that another shortcut already uses is refused with its name, as are keys that would disturb typing (no Ctrl, Alt or Super), Esc alone, the browser's own keys (for example Ctrl+W) and the text editing keys (for example Ctrl+C).
- **In the chat:** Two new windows: the shortcut list and Switch chat (search by title, pinned chats first, arrow keys and Enter). While another window such as a confirmation is open, shortcuts do nothing. The hint under the chat input follows the send key.
- **Send key:** Replaces the two modes "Enter sends" and "Ctrl/⌘ + Enter sends"; a choice made with the old setting carries over, and the old setting is kept in step. Shortcuts are kept in this browser.
- **Tests:** New `scripts/keyboard-shortcuts-ui-selftest.cjs` (Playwright) in both preflights; literal tests for the send key, the settings navigation, the settings tabs and the version pin updated. README: the chat menu no longer calls locking chats and projects "In preparation", both exist.


## 0.7.28 - 12.11.2026

- **Settings > Storage after the reference screenshots:** The page is no longer planned. The overview shows the used space against the account's limit with a bar (or, without a limit, the server's free disk space), and opens Files and Images with their sizes and counts.
- **Files:** Tabs Suggested, Favorites and Own items; project folders with a breadcrumb back to all files; type filter (documents, audio, video, made by Mara); search; list or grid. Each item opens, downloads, opens its chat, becomes a favorite or is deleted after a confirmation that names the chat which then no longer shows it. Uploading goes through the same upload as the chat.
- **Images:** Mara's creations and uploads in a grid, plus the reference images from Personalization with a link there.
- **Limit for all accounts and per account:** Admin Core > Operations > New accounts sets one storage limit in GB that applies at once to every account except the owner (empty or 0 is no limit). Admin Core > Users > Limits can set a different value for a single account (empty is the common value, 0 is no limit). Uploads and new images are refused with a clear message once the storage is full.
- **Server:** New endpoint `api/files.php` (summary, list, favorite, delete; never for guests, only the account's own items) and migration 039 (`storage_mb` per account, file favorites). Deleting removes the file, its sidecar of generated images and artifacts through the existing delete helpers.
- **Tests:** `scripts/storage-selftest.php` (limits, usage, lists, folders, favorites, deleting; with and without database) and `scripts/storage-ui-selftest.cjs` (Playwright) are part of both preflights.


## 0.7.27 - 12.11.2026

- **Project navigation:** Clicking the project name expands/collapses the folder instead of opening its homepage. The project actions menu explicitly contains Projektstartseite, rename, settings, share, pin and delete. Creating a new project opens its folder, not a second page.
- **Real chat composer:** Project overview now mounts the actual CoreAI composer and all of its existing attachment, tool, voice, model and thinking controls. The previous duplicate text-only mock form is removed. Starting a project chat binds the real project ID before creating the conversation and restores the composer to the ordinary chat when the project page closes.
- **Non-clipped menus:** Project chat and project folder actions use one keyboard-accessible floating menu attached to the document body, avoiding the old clipped/hidden popups.
- **Empty projects:** Project list and folder use explicit empty states; protected chats and isolated project memory remain unchanged.
- **Theme compatibility:** Native Holo and optional SoftGlass skin retain their established appearance.


## 0.7.26 - 12.11.2026

- **Preflight repair:** Updated the session selftest to recognize the 0.7.25 chat delete button for both active and archived chats.
- **Safety checks retained:** Explicit deletion confirmation, safe archive-first transaction and archived-session restrictions remain enforced by existing server code.
- **Scope:** The chat deletion and archive interfaces have not been redesigned or functionally changed. Node and Nginx optional warnings are unaffected.


## 0.7.25 - 12.11.2026

- **SoftGlass UI:** An optional, original rounded translucent design inspired by classic Aero-era Linux/Windows glass themes. It is selectable under Einstellungen > Anzeige > Oberflächenstil and supports light, dark and system color schemes.
- **CoreAI remains default:** The angular Terra-Net design is unchanged when SoftGlass is not selected. User-selected styles are local browser preferences, not AI model parameters.
- **Sidebar chat deletion:** Every active chat now offers a red, full-width Löschen button below Archivieren; the existing server-side archive-then-delete transaction and two-step destructive confirmation are reused. Deleted active sessions return to the welcome view.
- **Compatibility:** Project folders, PIN-protected chats, project context isolation, login and model/agent settings are preserved.
- **Legal distinction:** SoftGlass is our own CoreAI skin. No third-party logos, graphics or branded UI assets are copied.


## 0.7.24 - 12.11.2026

- **Individual project folders:** Project navigation now has independent open/close toggles with matching open/closed folder SVGs, accessible expansion states and locally persisted fold preferences. Project names still open their actual workspaces.
- **Compact history:** Reduced vertical spacing of Recent and Pinned chat rows while keeping separate menu controls.
- **Native project workspace:** Removed obsolete ChatGPT-only drawer overrides, restored original CoreAI status framing, typography, blue/gold accents and original SVG controls. The header displays the project's real memory mode.
- **Native project creation:** Project create/settings dialog uses the established cut-corner CoreAI frame, compact fields and themed buttons in light and dark mode.
- **Compatibility:** Existing project CRUD, sources, PIN-protected chats, model/composer flow and server ownership rules are preserved.


## 0.7.23 - 12.11.2026

- **Native CoreAI interface:** Restored angular, cut-corner geometry and existing blue/gold accent lines in chat menus, chat dialogs, project home, cards and sidebar. No new visual system introduced.
- **Ren-matrix controls:** Existing settings and logout actions align vertically below the fold control, with all three accessible on collapsed desktop rail.
- **Release consistency:** Bump all application version strings and browser asset cache fingerprints so installed clients can see the update.
- **Upgrade note:** Merging a GitHub pull request does not deploy a self-hosted installation. The operator must run the existing CoreAI update workflow and preflight.


## 0.7.22 - 12.11.2026

- **Chat lock:** One four-digit account PIN for locked chats, created twice at first use, verified server-side on unlock. Failed PIN attempts are rate-limited and password-hashed; chats remain stored, not encrypted.
- **Navigation:** A protected chat folder appears under Projekte only while locked chats exist. The normal chat lists and project previews exclude locked sessions.
- **Interface:** CoreAI native cut-corner PIN dialog and account security settings, with server-controlled APIs and migration 038.
- **Compatibility:** Existing project navigation, model settings and local CPU deployment retained.



## 0.7.21 - 12.11.2026

- **Navigation:** Original CoreAI logo and ticker stay intact. Settings and logout become familiar header icons in the free space beside the logo; redundant Protocols sidebar button removed, protocols page retained.
- **Pinned chats:** Separate "Angeheftet" list above Projects and Recent; no duplicate entries. Chat actions can pin or unpin without opening the conversation.
- **Three collapsible areas:** Angeheftet, Projekte, Letzte have separate accessible fold toggles with persisted UI preference (not chat state).
- **Compact phone layout:** Decreased oversized navigation spacing and footer, normal touch targets remain. No artificial Work mode or second chat layout.
- **CoreAI project theme:** Project landing, files, chat cards, actions, and settings use CoreAI palette, typography and theme variables, replacing temporary ChatGPT-like dark styling.
- **Compatibility:** Project files/RAG, chat session APIs, ownership constraints and server behavior unchanged. CSS/UI tests and version gate required before merging.


## 0.7.20 - 12.11.2026

- **Preflight repaired:** The multiline and lossless Markdown-attachment regression check now inspects the real chat textarea `#inputMessage` rather than mistaking the independently limited project instructions field for the chat composer. The actual chat long-paste path and upload checks remain enforced.
- **Version recovery:** The two unversioned merges #272 and #273 are documented with retroactive sequence slots 0.7.18 and 0.7.19. Those historical commits still contained VERSION 0.7.17, and no historical ZIP or deployment is claimed. This new source release uses 0.7.20.
- **Release consistency:** VERSION, all six HTML entry points, JS bootstrap, README, changelog TXT archive, handovers, branding checks and production preflights are synchronized. Production preflight must be rerun after actual deployment.

## 0.7.19 - historical reconstruction of PR #273 (merged 11.11.2026)

- Removed the artificial Chat/Work switch in the project home because the normal CoreAI chat is already the integrated workspace. Claude Code is the reference for agentic execution, while ChatGPT Projects is the reference for project organization.
- **Audit:** PR #273 merged as commit `8eec82a4c4f0c58d79c3ab405592928bb6f44fe3` while VERSION still read 0.7.17. Version 0.7.19 is a retroactive accounting slot, not an originally published artifact.

## 0.7.18 - historical reconstruction of PR #272 (merged 11.11.2026)

- Introduced chat-native projects with open/isolated context, project instructions, project chat grouping, private source uploads and project-scoped RAG-Lite. Project collaboration and a standalone sandbox were not yet implemented.
- **Audit:** PR #272 merged as commit `15448295ffcef9069ae2c59842601427ce01d6c7` while VERSION still read 0.7.17. Version 0.7.18 is a retroactive accounting slot, not an originally published artifact.


## 0.7.17 - 11.11.2026

- **Licensed shared OpenPet library:** The CoreAI owner can review, validate and publish individual `.openpet.zip` sprite atlases as standard pets for all accounts. The nine existing built-ins and personal pets remain unchanged; Mara stays the default.
- **No automatic copyrighted sprites:** Audited 56 nested OpenPet downloads. Many are recognizable third-party characters and none contained a sprite-specific redistribution license. Therefore **zero** supplied sprites were bundled or automatically made public.
- **Private licensed media:** Approved atlases live in `var/console_media/pet_library` with an atomic manifest; authenticated pet API serves them. Owner-only publication requires creator/rights-holder, approved redistribution license, source URL, license proof and rights confirmation.
- **User experience:** All accounts see approved pets with source/attribution in Settings > Pets, choose one as usual and automatically fall back to Mara if an entry is unpublished. No new database migration or Core/renderer changes.
- **Regression:** New real ZIP/import/selection rights checks, UI contract test and GitHub Actions CI, plus a required PHP check in both production preflights.
- **Release:** 0.7.17 follows main 0.7.16; target-server preflight and final human licensing review remain mandatory.

## 0.7.16 - 11.11.2026

- **Updates remove the retired dictation endpoint:** The installer copies new files but deliberately keeps local ones, so `api/voice_dictate.php` from 0.7.14 stayed on servers after the update to 0.7.15 and the preflight reported "Stimme-Selbsttest: no separate dictation endpoint". `setup.sh` (used by Settings > System > CoreAI Update) and the developer update now remove it and its old browser test as retired source files, only when main no longer contains them; operator files and data stay untouched.
- **Tests:** The setup one-liner selftest places both retired files before an update and checks they are gone afterwards.

## 0.7.15 - 11.11.2026

- **One microphone, no second dictation button:** "Diktierfunktion aktivieren" under Settings > Voice is the existing microphone button next to Send. Switched off, the button disappears from the chat input field and with it the function; transcripts under earlier Stimmsequenzen stay. The extra dictation button from 0.7.14 and its endpoint `api/voice_dictate.php` are removed, so nginx allows exactly the endpoints of 0.7.13 again.
- **Texts:** The Voice page now speaks of Stimmsequenzen only ("Sprache", "Zuletzt verwendete Aufnahmen"); the dictation row says that it switches the microphone button.
- **Unchanged from 0.7.14:** voice choice with preview, "Automatisch erkennen", the last 20 recordings on the device (each Stimmsequenz with "gesendet" or "nicht gesendet"), migration 036.
- **Tests:** `voice-recordings-ui-selftest.cjs` replaces the dictation browser test (one microphone, the switch, recordings); the voice input selftest checks again that the microphone never writes into the input field.

## 0.7.14 - 11.11.2026

- **Settings > Voice after the reference screenshots:** "Stimme" with the chosen voice, "Sprache", "Diktieren" with "Diktierfunktion aktivieren" and "Zuletzt verwendete Aufnahmen". Automatic read-aloud and the names and terms for Stimmsequenzen stay on the page below. Every change saves at once (migration 036).
- **Voice choice per language:** A dialog grouped by language (German, English) offers 20 Pocket TTS voices with a free license only (CC BY 4.0 or CC0 per kyutai/tts-voices), 11 female and 9 male; voices with a non-commercial license or without a documented source are left out. Tapping a voice plays a short sentence of Mara in that voice; "Fertig" saves, "Abbrechen" keeps the old choice. Eve stays the default. Read-aloud in the chat and in the live conversation uses the chosen voices.
- **Pinned and checked:** Every voice is registered in `config/voice/mara-voice.json` ("choices") with revision, size and SHA-256; the voice service loads a voice state on first use, checks it against its SHA-256 and that Pocket names the same file, and keeps the few used last in memory (Eve always). With Eve the read-aloud cache stays as before.
- **Language of Stimmsequenzen:** "Automatisch erkennen" or a fixed language (German, English, French, Italian, Portuguese, Spanish) for the transcript the Core writes of Stimmsequenzen, dictations and live turns. Unset, the account's main language applies as before.
- **Dictation:** A second button in the chat input field records, the Core writes what was said and the text lands at the caret to be checked before sending (`api/voice_dictate.php`, nothing is kept on the server). On by default, switched off under Settings > Voice.
- **Recent recordings on the device:** The last 20 Stimmsequenzen and dictations stay in the browser only (IndexedDB, per account), with their outcome ("gesendet", "nicht gesendet", "mitgeschrieben"); they can be played, saved as a file or deleted. A Stimmsequenz that could not be sent is no longer lost.
- **Tests:** New `voice-settings-selftest.php`, `voice-settings-ui-selftest.cjs` and `voice-dictation-ui-selftest.cjs`; the voice service selftest covers the choices. Real speech with the new voices can only be heard on a server with the voice service; tested here with the service's test tone.

## 0.7.13 - 11.11.2026

- **Right-edge user bubbles:** The operator message row uses a mirrored full-width layout, with its avatar at the top right and the text bubble ending directly at the right edge of the chat below it, instead of reserving the avatar column for all message content.
- **Mirrored avatar spacing:** OPERATOR and the user name sit 13px from the profile avatar on desktop and 9px away on phones, matching Mara's TCI CORE heading. Preserve gold operator text, blue underline and custom profile names.
- **Mobile-safe:** User bubbles remain natural-width with a max-width and wrapping, actions and timestamps stay right-aligned, no horizontal overflow. Mara's full-width replies, pets, tools and other message types remain unchanged.
- **Regression:** Stronger DOM and Playwright geometry tests at 340px, 390px and 1024px assert avatar gaps and right-aligned bubble/controls. Real-server preflight still required before deployment.

## 0.7.12 - 11.11.2026

- **Mirrored human message heading:** User messages show OPERATOR: over the configurable profile name, using the same font and size as Mara's TCI CORE: heading with inverted gold and blue underline accents.
- **Right-aligned bubbles unchanged:** The existing human message content column remains right-aligned next to its profile avatar; no bubble width, markdown, edit/copy actions, or chat scroll behavior changed.
- **Safe profile display names:** Both historic messages and new turns use the same DOM text-node builder; markup in user-entered names is not interpreted.
- **Regression:** DOM and browser-layout tests cover the two-line identity, exact fonts and colors, mobile and desktop geometry. Server preflight remains required.

## 0.7.11 - 11.11.2026

- **Node.js-optional feedback checks:** Both Compose and native preflights now always verify feedback icons, persisted votes, authenticated events and Mara's no-thinking follow-up using the PHP-only contract test. The existing Node.js test runs additionally only when the optional Node runtime is installed.
- **No false red preflight:** Missing Node.js on a correctly installed CoreAI host now emits a clear warning, not a failing feedback check. Real PHP and Node contract failures still cause a failing preflight with the error details.
- **No new installer requirement:** Normal chat servers do not need Node.js installed. User accounts, feedback business logic, Ollama, guest quotas and database schemas remain unchanged.
- **Outstanding separate issue:** A PHP JSON `server_error` observed in another selftest must be investigated independently if it persists.

## 0.7.10 - 11.11.2026

- **Correct outdated preflight assumptions:** Restore the expected four mobile insight buttons in active chats, accept fingerprinted assets for the permanent pet dock, and recognize the additional Vision callback behind both NRW weather routing callbacks.
- **Diagnose feedback accurately:** Both Compose and native preflights now report the original feedback UI selftest error instead of silently discarding its output. Existing persisted thumbs, Like/Dislike prompts and one no-thinking follow-up remain unchanged.
- **Test before deployment:** Add a focused GitHub Actions workflow for PHP/Node offline checks of all four cases, including the mandatory numeric version gate.
- **Release:** Version 0.7.10 follows main 0.7.9. Production server preflight and the separate displayed JSON `server_error` require independent runtime verification.

## 0.7.9 - 11.11.2026

- **Guest images:** Guest accounts may generate **3 saved images per server calendar day** by default, configurable between 0 and 100 under Admin Core > Zugang und Schutz. Every completed image in a batch counts individually; failed or cancelled image work releases its reservation.
- **Guest tool switches:** Separate controls for guest web search, browser research, Python and image generation, with existing guest message, network and day caps retained. Global tool restrictions still take precedence.
- **Server-side quotas:** The existing user-scoped, atomic `stu_abuse_counters` records enforce the per-guest daily image budget; new server-date keys avoid browser-side clock manipulation. Missing quota storage fails closed.
- **Composer:** Guests can now select images in the + menu when allowed; available credits are displayed and guest tool availability is refreshed every time the menu is opened.
- **No new tables:** Reuses existing persisted app settings and the abuse counter table. Normal accounts, global model queue, installed models, pets and installer remain unchanged.
- **Regression:** Updated guest access, image generation and composer intent selftests. Full target-server PHP/preflight validation is required before merging.

## 0.7.8 - 11.11.2026

- **Explicit like/dislike event:** Mara now receives the actual UI event, "DAUMEN HOCH / LIKE" or "DAUMEN RUNTER / DISLIKE", including the selected response and preceding user question, instead of generic sentiment.
- **No invented spoken praise:** The feedback prompt explicitly says the user clicked a thumb without writing or speaking anything. Mara is instructed to acknowledge the selected rating directly rather than say "Glad to hear that."
- **Unchanged feedback infrastructure:** Persistent red/green thumbs, database records, idempotent single follow-up, no-thinking model call, existing core selection, and no tools remain unchanged.
- **Regression:** Existing message-action tests now check that both the positive and negative prompts carry the explicit UI-event semantics. Full PHP and preflight verification remain required before merge.
- **Version:** 0.7.8 follows main 0.7.7.

## 0.7.7 - 11.11.2026

- **Persistent feedback thumbs:** Replace the assistant answer's up/down arrows with proper thumb icons in the same small action-button footprint. A selected thumbs-up remains green, a thumbs-down red, including after chat reload. Tapping the same selected thumb no longer clears the reaction; changing from up to down replaces it atomically in the existing `stu_chat_reactions` table.
- **Mara reacts autonomously:** Every changed vote creates a durable feedback event (migration 035). A separate authenticated API request triggers one short, natural model-authored message about the rated response and its original question. This inference uses the current model's existing global serial queue, with **thinking explicitly off**, no skills and no tool dispatch.
- **No feedback loops:** One stored response per claimed event, with duplicate-request protection, user/session isolation and stale-event checks. Mara's feedback reaction is a separate assistant message with NULL thinking and no response-variant linkage.
- **Regression and rollout:** Added database and UI tests, extended both Docker and native preflight manifests. A model error does not erase the vote. Full server preflight remains required before merge.
- **Version:** 0.7.7 follows main 0.7.6.

## 0.7.6 - 11.11.2026

- **Mara sees her generated images:** The image-generation follow-up now receives the actual completed private PNG(s) through CoreAI's existing Ollama vision input, instead of just a textual "image created" summary.
- **Keep the same Core:** The existing serial inference queue, account-selected model, vision transport and normal answer UI remain unchanged. A text-only model that rejects images gets an honest fallback rather than fabricated visual observations.
- **Private media isolation:** Only images verified in the current account's generated media records and real protected image directory are eligible. No public URL or client-provided filesystem path is accepted.
- **Safe bounded follow-up:** Exactly one agent-loop vision review per completed image batch. Cancel still stops review and additional tool/image markers cannot start further generation.
- **Regression:** Added account isolation, invalid-path, verified PNG and image reviewer/cancellation tests to the existing image generation suite.
- **Release:** 0.7.6 follows main 0.7.5. Full test and preflight verification remains required before merge.

## 0.7.5 - 11.11.2026

- **Restore original mobile insight blocks:** Undo the smaller 0.7.4 CSS overrides for Core, Kontext, Werkzeuge and Projekt in active chats.
- **No more squeezed controls:** Keep the original 11px monospaced labels, 13px horizontal padding, natural width, icon spacing and original 8px gaps from `css/console.css`. Allow the existing horizontal scrolling on narrower phone screens rather than shrinking the buttons.
- **Keep all four functions:** Active chats retain all four interactive information panels, the unsaved welcome screen remains clear, and the desktop right-hand information cards are unaffected.
- **Regression:** Update the phone Playwright test to assert original computed sizes and accessible scrolling. Add an offline guard against reintroducing miniature overrides.
- **Release:** One merge means version 0.7.5; full browser/server preflight remains required before merge.

## 0.7.4 - 11.11.2026

- **TCI CORE matches Mara:** The underlined role label now shares Mara's configured-name typography (font family, 12px size, bold weight, line height and letter spacing) and its theme-blue text color.
- **Gold underline:** Only the label's underline uses the theme's amber/gold accent, in both light and dark display modes.
- **Regression:** DOM text checks and the 390px/mobile and desktop Playwright test now assert matching computed fonts/color and gold underline.
- **Core/Kontext/Werkzeuge/Projekt restored in chats:** The mobile insight container was mistakenly absent from app.html, so none of the four session panels appeared on phones. Restore the four interactive chips at the top of active chats, keep the right-hand panel for desktop, and hide both only on the unsaved welcome screen. Session switches now explicitly toggle this visibility.
- **Mobile and regression coverage:** Fit all four chips on a normal 390px screen; extend offline UI checks and add Playwright checks for 390px mobile and 1600px desktop, including opening Kontext/Werkzeuge and returning to the welcome view. Both official preflights include the regression.
- **No change to chat behavior:** Full-width replies, custom name, image follow-up and persistent pets remain as in 0.7.3.
- **Installer audit:** setup.sh already starts the official scripts/preflight.sh after scripts/install.sh. No installer logic changed without a new reproduced failure.
- **Version:** Every merge increments to 0.7.4. Full target server preflight remains required.

## 0.7.3 - 11.11.2026

- **Mara's message identity:** Live and persisted chat messages, including browser progress, show an underlined "TCI CORE:" label above the account's custom assistant name. User messages retain their layout.
- **Full-width chat responses:** Assistant text, code blocks and tool results start below the avatar and fill the available chat column on smartphones and larger screens.
- **Autonomous image follow-up:** After confirmed image generation, Mara performs one bounded model call to write a natural closing response in the same assistant turn. The generated image is rendered before her text. No second image or tool loop is allowed; cancellation and model failure keep the confirmed tool result.
- **Scope:** Model-driven follow-up is event-based within an active request. Unsolicited background conversation initiation is not enabled; it requires a separate server-side, opt-in event scheduler with cooldowns.
- **Regression:** Updated image selftests and added an offline TCI header/layout contract; complete PHP, Playwright and preflight execution remains required before release.
- **Version:** One merge = 0.7.3. The repository's original model settings and existing accounts are untouched.

## 0.7.2 - 11.11.2026

- **Mara Thorne is the built-in default Pet:** Added the original, transparent OpenPet v2 spritesheet in `images/pets/mara.webp` (1536 × 2288 pixels, 11 state rows, eight columns). The asset is byte-identical to the submitted `mara.openpet.zip` and is served as a static file.
- **Preset and compatibility:** New accounts preselect Mara Thorne, the ninth built-in companion; existing saved choices, including Nova and "Pet nicht anzeigen", remain unchanged. Deleting an active user-uploaded Pet now falls back to Mara. The eight existing original CoreAI sprites and the custom Pet upload system remain intact.
- **Real stateful animation:** Mara's built-in uses `sprite_version = 2`, so the existing persistent chat Pet dock can play idle, active work, waiting, review, failure, wave and movement states.
- **Regression coverage:** Extended Pet PHP and Playwright tests for the nine built-ins, the original atlas checksum, default selection, fallback, V2 renderer, and browser image dimensions. The full target-host Preflight remains required before deployment.
- **Version:** One merge = 0.7.2. Required version markers, metadata, documentation and cache keys synchronized.

## 0.7.1 - 11.11.2026

- **Settings > Pets after the reference screenshots:** "Pet auswählen" with "Pet hochladen", "Pet mit Mara erstellen", the pets and "Pet nicht anzeigen". A pet is an animated companion that stands at the start of Mara's work line in the chat (instead of the three dots) while she works on a request. Nova is preselected; the choice saves at once, and "Pet nicht anzeigen" brings the three dots back.
- **Own CoreAI pets:** Eight original pixel-art companions in the Terran space style (Nova, Komet, Orbi, Luna, Quanti, Glimm, Raki, Sputni), six frames of 32 px each, drawn reproducibly by `scripts/build-pet-sprites.py` (`--check` compares the committed sheets). No pet, name or art of the reference product is used.
- **Pet hochladen:** Name, optional description (up to 500 characters) and a sprite sheet: a transparent PNG or WebP with square frames in one row (2 to 24), 16 to 512 px high, up to 5 MB, with a live preview before uploading. The server checks format, transparency and size from the file's own bytes (PNG and WebP headers), so it also works where GD has no WebP. At most 12 own pets per account (migration 034); own pets can be deleted, a chosen one then falls back to Nova. Sprite files are served to their owner only and are removed with the account; the export lists the own pets.
- **Pet mit Mara erstellen:** opens a new chat with a draft that explains the sprite sheet format; nothing is sent until the person sends it.
- **Codex Cloud removed:** The row in Personalisierung, the planned entry under Programmierung and its planning page are gone, because the chat already covers everyday and code work (24 settings pages, 8 of them planned). Primary buttons in settings dialogs now keep their filled style.
- **Tests:** New `scripts/pets-selftest.php` (pure parts, MariaDB, wiring) and `scripts/pets-ui-selftest.cjs` (Playwright, including the pet in the work line); navigation, tabs and personalization tests updated for the real Pets page and the removed row. Both Preflights list and run them; `api/pets.php` is in both nginx allowlists.
- **Version:** One merge = 0.7.1. All six HTML pages, bootstrap, content-based cache keys, README, changelogs, handover, branding and both Preflight headers synchronized.

## 0.7.0 - 11.11.2026

- **Settings > Personalisierung rebuilt after the reference screenshots:** Sections Mara-Erinnerung, Schreibstil, Referenzfotos, the style menus, Benutzerdefinierte Anweisungen and Weitere Mara-Einstellungen. Every switch and menu saves on its own (only the changed key is sent; a refused save switches back); the old save button is gone.
- **Seven base styles like in the template:** Standard, Professionell, Freundlich, Aufrichtig, Skurril, Effizient and Zynisch, each with a short description in the menu. Stored older values move to the closest style (locker to Freundlich, kreativ to Skurril, praezise to Effizient).
- **Benutzerdefinierte Anweisungen für Mara as a sub page:** Zurück, Abbrechen and Speichern, the instructions plus Spitzname, Beruf, Mehr über dich and Rolle. Mara reads these details as context in her answer style; tool, privacy and system rules stay unchanged.
- **Erinnerungszusammenfassung:** Mara writes an overview of her memories about the person with the account's Core (in the normal model queue) and keeps it until the memories change (migration 033). "Tiefer eintauchen" suggestions and the question row open a new chat with the text in the input row (`app.html?draft=`). The "…" menu offers "Info zur Erinnerung" and "Erinnerung löschen und ausschalten" (deletes only the account's own memories and the overview, then switches memory off; global facts stay). A busy or unreachable Core shows the saved memories instead.
- **Referenzfotos:** A portrait and a full-body photo, uploaded like a chat image. When the person asks for an image of themselves ("ein Bild von mir", "zeichne mich als ..."), the image tool receives the portrait as a reference, plus the full-body photo for clothing and accessories. Replaced or removed photos are deleted unless a chat already uses them. Without image creation the rows are disabled.
- **Real switches:** "Frühere Stimmsequenzen berücksichtigen" keeps only the mark of earlier Stimmsequenzen in the chat history when off (the live conversation keeps its own rounds); "Live-Gespräch" hides the live button and the server refuses new rounds; Websuche and Browser-Recherche show when Lockdown-Modus or the account's tool rules switch them off. Konnektorsuche and Codex Cloud are marked as planned.
- **Fix:** The menu entry Archivierte Chats no longer shows GEPLANT (the page has been real since 0.6.87).
- **Tests:** New `scripts/personalization-page-selftest.php` (pure parts, MariaDB, wiring) and `scripts/personalization-ui-selftest.cjs` (Playwright); `scripts/personalization-selftest.php` literals updated. Both Preflights list and run them. New endpoint `api/memory_summary.php` is in both nginx allowlists; the account export contains the overview.
- **Version:** One merge = 0.7.0. All six HTML pages, bootstrap, content-based cache keys, README, changelogs, handover, branding and both Preflight headers synchronized.

## 0.6.99 - 11.11.2026

- **Shorter thinking-effort label:** The composer Denkaufwand control now displays `Normal` instead of the lengthy `Core-Standard`, both in its selection list and on the button after selection. The label is defined in one place in `js/coreui-reasoning-effort.js`.
- **Behavior unchanged:** The underlying empty `thinking_level` value continues to mean the current Core's own default; `Aus`, `Gering`, `Mittel`, `Hoch` and other supported levels retain their meaning. No Core settings, permissions, models, API schema, defaults or persisted account values are modified.
- **Regression coverage:** The Denkaufwand UI selftest now checks that the empty-key radio option is labeled `Normal` and that selecting it persists the same empty string while thinking remains enabled.
- **Version and cache:** One merge = 0.6.99. The changed reasoning-effort script and version bootstrap receive new content-derived SHA-256 cache keys; all six HTML page versions, README, changelogs, handover, branding and Preflight headers are synchronized.

## 0.6.98 - 11.11.2026

- **Fix the CoreAI uninstall Preflight false failure and unintended prompt:** The isolated shell fixture executed `uninstall.sh --purge-data` under a redirected stdin and wrongly assumed it was noninteractive. The uninstall runner explicitly reads `/dev/tty`, so a live SSH terminal remained usable, displayed `COREAI DATEN ENDGUELTIG LOESCHEN` during installation, and could let the mock fixture complete. The test then falsely reported `Runner accepted noninteractive purge`, blocking the installer.
- **Never exercise destructive mode from Preflight:** The fixture no longer executes `--purge-data`. It verifies the unchanged root runner's TTY check, exact purge confirmation phrase and exact-match confirmation guard as a non-destructive source contract. Existing dry-run, rejected fake web requests, root-only archive simulation and foreign-service preservation tests remain active.
- **Production guard remains unchanged:** The actual uninstaller still requires explicit interactive confirmation for `--purge-data`; the installed CoreAI project is never deleted by Preflight. No production data, DB, model or user setting has been modified by this patch.
- **Version rule:** One merge = 0.6.98. Version markers for six HTML pages, bootstrap, SHA-256 asset fingerprint, README, TXT changelog, handover, branding and both Preflight headers synchronized.

## 0.6.97 - 11.11.2026

- **Stop synthetic users in production:** The per-account language selftest formerly wrote to the live MariaDB whenever `api/config.local.php` was present. It inserted `lang-xxxxxxxx@coreui.invalid` accounts and relied on a rollback that did not reliably prevent leftover accounts on some installations. Both Docker and native Preflight now explicitly force `COREUI_SELFTEST_DB=0` and verify that the language test reports the live database untouched.
- **Preserve isolated DB integration testing:** It is available only via opt-in `COREUI_SELFTEST_DB=1` with separate `COREUI_SELFTEST_DB_DSN`, `COREUI_SELFTEST_DB_USER`, and `COREUI_SELFTEST_DB_PASS`. The target must be an explicitly named `*_selftest` MariaDB database distinct from the configured production DB.
- **Manual, safe cleanup:** `scripts/cleanup-language-test-users.php` previews exact unused synthetic names within the selftest ID range, excludes accounts with passwords, other roles or linked account data, and only deletes after operator confirmation, a fresh transactional check and a guarded row-by-row delete. Installers and Preflights never automatically delete accounts.
- **Regression checks:** Added an offline production-DB isolation contract to Docker and native Preflight, with README, handover and version-sync updates.
- **Release:** One merge = version 0.6.97. Six HTML markers, content-fingerprint cache key, bootstrap, branding, README, changelog and both Preflight headers updated.

## 0.6.96 - 10.11.2026

- **Dedicated CoreAI uninstaller:** Added `scripts/uninstall.sh` with a dry-run preview, interactive archive-preserving uninstall and a separate strongly confirmed SSH-only data purge. It targets the official `/opt/ember-coreui` Docker stack exclusively: no global Docker prune, no shared Ollama, model, Apache/Nginx, other apps or host swap changes. Safe archive mode preserves all existing accounts, MariaDB files, uploads and backups under a private `/opt/ember-coreui.uninstalled.*` folder.
- **Owner-only Admin Core flow:** Admin Core → Operations adds a separately authenticated uninstall form. The POST endpoint requires owner role, the existing CSRF token, the current owner password and a typed confirmation; a fixed archive request is atomically queued. An independent root systemd path/service handles it. The web application cannot execute shell commands or request arbitrary file paths/purge mode.
- **Safety guards and tests:** Shell runner enforces fixed installation markers, rejects symlinks/mounts and stale/forged requests, shares the existing updater lock, checks its systemd units and consumes the one-time request before archiving. Added PHP queue selftest and root-only isolated Docker/systemd fixture. Both standard and native preflights check the new source and tests. No actual live uninstall has been executed.
- **SSH fallback documented:** Added the standalone, interactive, officially hosted uninstaller one-liner to README alongside the admin route, preserving the 24 KB documentation size limit.
- **Version rule:** One merge equals one new version (0.6.96), including all six HTML version markers, JavaScript bootstrap, numeric SHA-256 asset fingerprints, changelogs, handover and branding.

## 0.6.95 - 10.11.2026

- **Installed-Cores Preflight fix:** Two PHP source-contract strings in `scripts/installed-cores-selftest.php` interpolated the undefined `$lock` variable instead of looking for the literal source code. Masking `$lock` fixes both exact-match assertions.
- **Security and behavior unchanged:** All existing permission, inventory, uninstall, lock and Core-update/pull-worker checks remain active. No production API, installed Core, database or user setting is changed.
- **Evidence:** Direct CoreAI 0.6.94 PHP selftest reproduced the single failure with identical Git, host and container source files. A PHP CLI reproduction confirmed interpolation caused the mismatch. The complete 0.6.95 server Preflight still needs to run after deployment.
- **Version synchronization:** One merge, one version. Six HTML pages, bootstrap, content-fingerprint, README, changelogs, branding and both Preflight version markers updated.

## 0.6.94 - 10.11.2026

- **Critical host-updater syntax fix:** Corrected the unbalanced quote in the nested command substitution for `attempted_commit` in `scripts/coreai-updater.sh`. The old script failed Bash parsing at the end of `do_run()` and therefore could not check for or install updates.
- **Regression protection:** `tests/update-runner-selftest.sh` now runs `bash -n` against the host updater before any simulated GitHub, backup or installation scenario. Docker and native preflights also require valid Bash syntax and report the actual test failure output instead of suppressing it.
- **Recovery:** CoreAI 0.6.93 installations running the affected host script need a one-time local syntax repair or the official setup fallback before the built-in updater can resume. No model files, account data, database schemas or automatic-update policy were changed.
- Version 0.6.94 follows the one-merge-one-version policy. The fixed command was validated with Bash 5.2 in an isolated reproduction; the full host-updater test still requires a complete CoreAI checkout.

## 0.6.93 - 10.11.2026

- **Preflight retry UI:** Failed update jobs now carry a specific `failure_kind=preflight` marker when the installer emits a real `Preflight fehlgeschlagen` line. Only this error gets a friendly retry explanation; the existing detailed update log stays visible. The action becomes **Wiederholen** with a circular-arrow icon. Even a failed Preflight that has already written the newest commit can be retried by the owner through the same built-in updater.
- **Later snooze:** **Später** persists an owner-controlled 60-minute hold on the server, across page reloads and across incoming GitHub merges. It suppresses the automatic popup and, when enabled, the automatic installation. Manual opening and manual updates remain possible at any time. Pending automatic requests are cancelled on snooze or switch-off; running installations are never interrupted.
- **Opt-in auto-update:** Added a real **Automatische Updates** switch to Settings → System. **Off by default**. The existing host 10-minute GitHub check detects changes; after one additional check interval for owner notice, the systemd request service can install the official `main` release with the existing database backup and restart workflow. No cloud account is required and Ollama is not restarted by auto-updates unless explicitly configured in the future.
- **Safety:** An automatic job rechecks its server-side opt-in and snooze immediately before the backup; manual requests take priority. Each commit is attempted automatically at most once, failed commits do not loop, and a newer merge may be considered after a new grace interval. A cancelled, never-started job does not consume its retry allowance.
- **Regression gates:** Added an isolated auto-update scheduler and Preflight-failure parser test, extended the offline PHP update-state tests and host runner tests, and updated Playwright coverage for the switch, persisted snooze and retry icon. Docker and native preflights include these checks. Full target-host integration tests remain necessary before live use.
- Version 0.6.93 follows the existing one-merge-one-version policy and uses the usual GitHub updater. No new deployment path, staging installation or monetized provider dependency.

## 0.6.92 - 10.11.2026

- **Installed-Core regression test:** Corrected the expected error for a deliberately malformed, synthetic name with two tag separators (`qwen3:8b:latest`). The name validator correctly raises `invalid_model_name`; the previous fixture incorrectly expected `model_not_installed`.
- **Safety unchanged:** The exact-name check, protected standard and base Cores, administrator/CSRF checks, install/update lock and uninstall implementation have not been modified. No Qwen Core is installed or downloaded by this offline test.
- Version 0.6.92 follows the one-merge-one-version policy. Updated required release markers and their numeric asset cache keys. Run the installed-Core self-test and full preflight on the target host after the regular GitHub updater.

## 0.6.91 - 10.11.2026

- **Unified Core management:** The optional Ollama-account section no longer owns the library button. A dedicated **Cores verwalten** entry in admin Core management now opens the shared library with three mobile-friendly tabs: **Ollama**, **Hugging Face** (clearly marked *In preparation*) and **Installed**.
- **Installed Cores:** The third tab lists actual entries reported by the local Ollama service, including Mara's TCI Cores, additional Cores, existing cloud stubs and manually imported namespaced models. Local disk size, parameters and protection status are shown where available.
- **Per-Core updates:** A dedicated Update button is available in the installed-Core list, including protected default and source tags. TCI Cores use the existing tier Modelfile rebuild, while ordinary Ollama Cores use the existing pull worker. Cloud-only stubs cannot be locally updated. Both paths share the existing admin permissions, CSRF checks, exclusivity lock, status polling and Core-menu refresh.
- **Safe per-Core removal:** Admins can remove one selected Core after a two-tap confirmation. The existing serialized install/update lock, unload/delete routine and account fallback are reused. The default Core and its template-source tag remain protected, even if a forged API request tries to remove them; exact installed names are revalidated on the server.
- **Core Channel:** Removed only the redundant Core/Kontext/Werkzeuge/Projekt chip toolbar. The welcome greeting, example prompts and composer are unchanged. Renamed the Denkaufwand chip to **Denken** and removed visible `LLM` labels from the new Core library.
- **Regression coverage:** New PHP inventory/authorization self-test and extended Node UI test check three tabs, protected default/base tags, CSRF, double confirmation, installed-list refresh and updated Core selection. Docker and native preflights include these checks.
- The usual one-merge-one-version policy is preserved. Local and external provider settings, Mara's Modelfile and the existing GitHub updater remain unchanged. Full server PHP and Ollama integration checks are pending before approval.

## 0.6.90 - 10.11.2026

- **Ollama registry filter:** Fixed the HTML text-node boundary handling. Adjacent heading and description text no longer merges into `nameCloud only`, so the search excludes cloud-only results reliably. Cloud-only model variants remain non-installable even when a page lists parameter counts or download sizes.
- **CoreAI interface terminology:** The Ollama library's visible labels and feedback now use `LLM` instead of `Modell`, in line with CoreAI's existing user-facing terminology guard. Stable internal IDs, API fields and the TCI Core implementation are unchanged.
- **Regression coverage:** Expanded `ollama-library-selftest.php` with mixed/local, nested heading, explicit cloud-only with size metadata, foreign-host and installed-variant cases. The existing frontend regression remains strict.
- **Verification:** A local fixture reproduction using libxml-compatible HTML parsing and PHP regular-expression checks passed. The actual PHP DOM integration, full server preflight and real Ollama registry/download workflow must still be verified on a host with the required PHP extensions. No installed Cores, databases or accounts are modified by these code changes.
- Version 0.6.90 follows the one-merge-one-version policy; no alternative deployment or updater mechanism introduced.

## 0.6.89 - 10.11.2026

- Six existing regression test files have been updated to match established code behavior: chat-run recovery state, composer script loading order, local-only Premium Core availability, keyboard shortcut persistence, voice-sample heading and HTTP preflight page markers. The Live Voice database/HTTP investigation remains open.
- Settings > Manage Cores now presents an **optional Ollama account connection** for existing Ollama subscribers, without sign-up recommendations, cloud-model promotion or pricing/plan advertising. A valid connection link still opens Ollama; CoreAI checks the status when users return. Local TCI Cores remain available without an Ollama account, and previously installed cloud Cores are untouched.
- **Local model library:** The Ollama section now opens a separate **Cores verwalten** popup with an official Ollama search view, model detail overlay, local variant/size selection, two-step install confirmation and progress. The existing serialized download worker and single install lock are shared; no TCI Modelfile is created or changed and pre-existing models are preserved. The adjacent Hugging Face tile is explicitly marked **In preparation**.
- Registry browsing is performed server-side from Ollama's fixed HTTPS origin, with strict identifiers and owner/admin-only access; a direct official-search link is available if public HTML parsing fails. Remote installs require a currently listed local variant; cloud-only variants are rejected. An offline mock UI regression passed, while the PHP registry and full host preflights still await execution.
- Release preparation: version metadata, numeric content-based asset cache keys, update documentation and the standard version archive follow the one-version-per-merge policy.
- **Draft / verification pending:** Test sources were checked against current code, but automated Node/PHP/Playwright/HTTP tests could not be executed in this development session. No production deployment or completed test run is claimed. Merge only after running the required regression, version and cache checks.

## 0.6.88 - 10.11.2026

- New rule in `CLAUDE.md` for future work: the settings pages are built after the operator's reference screenshots, referenced and not copied; the CoreAI theme is applied over all settings at the end. PR titles, PR descriptions, commit messages and new changelog entries describe them neutrally ("after the reference") instead of naming the reference product. Older, merged texts stay as they are.
- Documentation only: no change to code, Cores, Modelfile, FIFO, prompts or account rights.

## 0.6.87 - 10.11.2026

- **Settings > Archivierte Chats is a real page now**, after the ChatGPT screenshots: "Keine archivierten Chats" when there are none; otherwise the search "Archivierte Chats durchsuchen" (titles) and the two menus of the reference: **"Alle Chats"** with *Typ* (Alle Chats; **Cloud**: chats in which a cloud Core answered, marked with a cloud) and *Sortieren nach* (**Aktualisiert**, **Erstellt**, **Alphabetisch**, real), and **"Alle Projekte"** (Chats; **Geplante Aufgaben** In Vorbereitung). The group "Kein Projekt" with its count, and each chat with title, date, **Dearchivieren** and **Löschen** (with a confirmation). Projects are planned, so every chat stands under "Kein Projekt" and the page says so.
- **Every chat gets the menu of the reference (⋮ in the header):** the chat's title, then
  - **Teilen** (real): the whole chat as a Markdown file through the device's share sheet, or downloaded. CoreAI makes no public links, the person decides where the file goes.
  - **Anpinnen** (real, new migration 032): a pinned chat stays at the top of the chat list, marked "ANGEPINNT"; "Nicht mehr anpinnen" releases it. Archiving releases the pin.
  - **Chat sperren** and **Zum Projekt hinzufügen**: shown as **In Vorbereitung** (locked chats need the Konto-PIN first; CoreAI has no projects yet). They send nothing.
  - **Hochgeladene Dateien** (real): the files the person uploaded in this chat, newest first, each opening the file (Mara's own images are not listed).
  - **Im Chat suchen** (real): a search bar over every message of the chat on the server (from two letters, hits marked); a hit jumps to its message and older pages are loaded until it is there.
  - **Zum Startbildschirm hinzufügen** (real): the address now leads straight to this chat, with the steps for Android, iPhone and computers and "Link kopieren".
  - **Archivieren** with the dialog of the reference ("Möchtest du diesen Chat wirklich archivieren? Du kannst archivierte Chats in den Einstellungen anzeigen.") and **Löschen** with its own confirmation; deleting an active chat archives it first in the same request and restores it if deleting fails (for example while a browser research is running).
- **Premium (gemma4:31b) is offered locally only.** Ollama moved its cloud to paid plans, so the Core installer no longer offers the cloud variant `gemma4:31b-cloud` ("Cloud hinzufügen" no longer appears). Connecting the server's Ollama account, other cloud models and cloud Cores an admin installs with an Ollama subscription keep working and are still recognised by their tag.
- **Fixed:** a slow first profile load could put the old name back after a new one was saved under Settings > Konto (0.6.86); an answer that started before a save is now ignored. `account-ui-selftest.cjs` forces that order.
- **Fixed:** a link `app.html?session=…` (a notification since 0.6.81, now also the home screen link) opened the empty start instead of the chat. The app now opens the linked chat; without a link it still starts with the unsaved draft.
- New `api/console_chat_tools.php`; `api/console_sessions.php` serves `archived` (with `sort`), `files`, `search` and `export`, saves `pin`, and deletes with `archive_first`. Searches take `%`, `_` and `!` literally. The delete itself still only takes archived chats.
- Tests: new `chat-menu-selftest.php` (LIKE escaping, snippets, file names; MariaDB with migration 032: pin order, the pin released on archive, archive search, type Cloud and the three sort orders, files without Mara's images, search over the chat, Markdown, other accounts never seen; wiring), `chat-menu-ui-selftest.cjs` (Chromium with the real header, menu and stylesheets: items in the order of the reference, keyboard, share as a file, pin, planned items, files, search with jump, home screen link, archive and delete dialogs, a busy chat, phone; the app's jump loading older pages) and `archived-chats-ui-selftest.cjs` (empty, search, both menus with Cloud, Geplante Aufgaben planned and the three sort orders, group and count, Dearchivieren, Löschen with cancel, error and success, phone). `core-install-selftest.php` checks that Premium is no longer offered from the cloud while an installed cloud Core still finds its tier; `settings-navigation-foundation-selftest.cjs` counts 10 planned pages now and checks the archive fields; `welcome-composer-ui-selftest.cjs` checks the start with a linked chat. Both preflights.
- No change to Cores, Modelfile, FIFO, prompts or account rights.

## 0.6.86 - 10.11.2026

- **Settings > Konto is rebuilt after the ChatGPT account page** ("Allgemein"): Name, Benutzername, E-Mail, Plan and Erstellerprofil in one card, in CoreAI style. ABMELDEN stays at the top.
  - **Name** (pencil): a dialog "Namen bearbeiten". An unchanged or empty name cannot be saved; the CoreAI keeps its own name, and Profil and the profile overview follow at once.
  - **Benutzername** (real, new): an @handle like the reference's dialog "Benutzernamen bearbeiten": 3 to 20 lowercase letters, digits, dots, underscores or hyphens, unique on this server (capitals are turned to lower case, a leading "@" is ignored). Names like admin, mara, coreai or inhaber are reserved. Without a name the dialog suggests one from the e-mail that is still free. It shows as @name in the profile overview head. A public profile with its own link stays planned; the note in the dialog says so instead of promising redirects. No guests, at most 10 changes an hour.
  - **E-Mail:** shown like the reference (an Inhaber or Admin changes it in Admin Core, as before).
  - **Plan** (real, new): the reference's "Plan: Business" becomes four templates an Inhaber or Admin picks per account under **Admin Core > Benutzer > BEARBEITEN > Plan**: **Free** (unlimited text chats, web search, context window up to 8K), **Go** (plus image creation, up to 16K), **Plus** (all tools, up to 64K) and **Pro** (all tools, the server's largest window). No prices: CoreAI stays free. A plan writes real rules through the existing tools and limits (no label without effect), fitted to the server's context windows; changing a single rule afterwards keeps the plan, shown as "angepasst". The Konto page opens "Dein Plan" with the rules in words, today's messages against a daily limit, tools that are off for everyone on the server, and the four plans side by side with "DEIN PLAN". Accounts without own rules show "Kein Plan", other own rules "Individuell", the Inhaber "keine Limits".
  - **Erstellerprofil** (the reference's GPT-Erstellerprofil) is shown greyed as **In Vorbereitung**: the name under which members will share skills and agents in a Workspace. The new roadmap package **P30: Workspace und Intranet-Betrieb** describes it (a company using CoreAI internally like an intranet, shared rooms and conference calls with several accounts and Mara).
- New migration 031 (`stu_usernames` with a unique key, `stu_user_policies.plan`; deleted with the account). New `api/account_page_store.php`; `api/profile.php` serves `?view=account` and saves `display_name` and `username` (behind CSRF); `api/admin.php` lists plans and saves them with `user_plan` (the same rights as the tools and limits, audit entry). The account export includes the username and the plan.
- Tests: new `account-page-selftest.php` (rules, SQLite store with taken, reserved and suggestions, the four templates on servers with different windows, words, angepasst, Kein Plan, Individuell, Inhaber, Gastzugang, today's count, MariaDB with migration 031: unique key, plans as real rules seen by the runtime, cascade; wiring) and `account-ui-selftest.cjs` (Chromium: the rows, name dialog, Benutzernamen bearbeiten with suggestion, lower case, invalid, reserved and taken, Escape and backdrop, the plan page with angepasst, today's count and server switches, no prices, migration missing, failed request, phone). `settings-tabs-ui-selftest.cjs` checks the new Plan section in Admin Core (Go fills tools and limits). Both preflights.
- No change to Cores, Modelfile, FIFO, prompts or account rights.

## 0.6.85 - 09.11.2026

- **Settings > Sicherheit is rebuilt as "Sicherheit und Anmeldung" after the ChatGPT security screenshots**, in CoreAI style: an overview with **So meldest du dich an**, **Multi-Faktor-Authentifizierung (MFA)**, **Sitzungen**, **Erweiterte Sicherheit** and **App-Sicherheit**; each row opens its own sub page with a back button. "Anmeldeverknüpfungen" was left out on purpose.
  - **Passkeys und Sicherheitsschlüssel** (real): add a passkey of this device, a phone or a hardware security key, see when it was added and last used, rename or remove it (password confirmation). WebAuthn is verified on the server without an external library: ES256, RS256 and Ed25519, attestation "none", origin and RP ID checked (HTTPS, plain HTTP only on localhost), user presence, signature counter. Up to 20 per account. The sign-in page gets **MIT PASSKEY ANMELDEN**; a passkey counts as both factors and works without typing the e-mail.
  - **Passwort:** the existing password change, now on its own sub page.
  - **Authenticator-App** (real, TOTP after RFC 6238): QR code drawn in the browser (no external service), the key in groups of four to copy, confirmation with a first code. The key is stored sealed (AES-256-GCM, key derived from the database password). One step of clock drift is accepted, a code is never accepted twice.
  - **E-Mail-Code** (real, instead of the reference's SMS): 6-digit codes by mail, valid 10 minutes, 5 tries, a new mail at most once a minute. Needs E-Mail sending (Admin Core); without it the row explains why it is unavailable.
  - **Wiederherstellungscodes:** 10 one-time codes (like abcde-fghjk), created with the first second factor, shown once, copy and .txt download, new set on request. Stored only as hashes.
  - **Second step at sign-in:** after the password, accounts with a second factor choose the authenticator app, a code by mail or a recovery code; the half-finished sign-in lives only in the server session (10 minutes, 5 tries).
  - **Aktive Sitzungen** with the existing device list and a new **ÜBERALL ABMELDEN** (all devices including this one).
  - **Sicherheitsverlauf:** sign-ins with method and device, failed passwords and codes, sign-outs, removed devices, password changes and resets, every change to second factors, recovery codes, passkeys, advanced security and Lockdown; sign-ins from before the update come from the existing session list.
  - **Erweiterte Kontosicherheit** (real, after the reference's advanced account security page): sign-in only with a passkey or security key (a password alone is refused before it is even checked), no password reset by e-mail, recovery only with recovery codes or on the server, sessions last 24 hours instead of 30 days, security notifications cannot be switched off (Push and E-Mail), and turning it on signs out everywhere. Needs at least one passkey; the last passkey cannot be removed while it is on. The card "Vertrauliche Gespräche" says what is already true: CoreAI never trains on chats.
  - **Lockdown-Modus** (real): turns off web search and browser research for the account's chats, so foreign web pages cannot slip instructions to Mara; live weather data, which comes from the web, is off too.
  - **In Vorbereitung** (shown greyed, never active): **Konto-PIN** (needs locked chats first), **Push-Benachrichtigungen** to approve sign-ins and **CSP für benutzerdefinierte Apps** (CoreAI has no custom apps yet).
- Every sensitive change asks for the password again (rate-limited). Guests have no security page actions.
- New migration 030 (`stu_user_security`, `stu_passkeys`, `stu_security_events`, all `ON DELETE CASCADE`); the history keeps the last 300 entries per account.
- **Emergency reset on the server:** `php scripts/security-reset.php owner@example.com [--passkeys]` turns off the second factors, recovery codes and advanced security of one account (optionally removes its passkeys), signs it out everywhere and writes the history. CLI only.
- New files: `api/security_store.php`, `api/totp.php`, `api/webauthn.php`, `api/secret_box.php`, `js/coreui-security-settings.js`, `js/coreui-login-security.js`, `js/coreui-qr.js`.
- Tests: new `sign-in-security-selftest.php` (RFC 4226/6238 vectors, sealing, a software authenticator with ES256, RS256 and Ed25519 plus refused origin, challenge, RP ID, presence, signature and counter, the store on SQLite and MariaDB, wiring) and `security-ui-selftest.cjs` (Chromium with a virtual authenticator: overview, every sub page, QR, codes, passkeys, confirmation dialog, advanced security, sign-in second step and passkey button, phone, font sizes). `settings-tabs-ui-selftest.cjs` opens the password and session sub pages. Both preflights.
- No change to Cores, Modelfile, FIFO, prompts or account rights.

## 0.6.84 - 09.11.2026

- **Settings > Profil now opens with an overview modeled on the two ChatGPT profile screenshots**, in CoreAI style. The existing name and picture editors stay below; the pencil jumps there.
  - **Head:** picture, name, role and "dabei seit". The globe (public profile) and share buttons are shown greyed as planned.
  - **Figures** in German like the reference (2,1 Mrd., 195,4 Mio., 1 Std. 50 Min., 27 Tage): **Tokens insgesamt** and **Token-Spitzenwert** (the highest day), **Längste Aufgabe** (the longest completed answer run), **Längste Serie** and **Aktuelle Serie** (days in a row with an own message; the current streak still counts until the day ends).
  - **Tokens are counted from this version on** (new migration 029, `stu_usage_daily`): after every Ollama call of a chat turn, per account, day, Core and thinking level, numbers only. CoreAI never stored tokens before, so the page says since when it counts. Streaks, the longest task, tools and what Mara made come from the existing history.
  - **Tokennutzung** raster of the last 53 weeks with **Täglich, Wöchentlich, Kumulativ** and month labels: tokens (green) from the counting start, own messages per day (blue) before it, explained in a legend; each dot names its day and value.
  - **Highlights** (featuring a skill on the profile) is shown as planned.
  - **Von Mara erstellt** (the reference's Sites): the latest images and files Mara made, each opening its chat, with totals; an empty state links to the chat. The assistant's own name is used.
  - **Top-Werkzeuge** (the reference's Top-Plugins): Websuche, Recherche im Browser, Python, Bilder, Dateien, Skills by use.
  - **Einblicke:** TCI Core Schnell share of the runs (the reference's Schnellmodus), most used Core, most used Denkaufwand, discovered and used skills, messages, chats, active days.
- New `api/profile_stats.php` (GET, the signed-in account's own data only, no guests) and `api/usage_store.php`; nginx allows the endpoint in both templates. The account export includes the counted numbers.
- The "In Vorbereitung" badge is 11 px now (was 10 px), also on Benachrichtigungen.
- Tests: new `profile-stats-selftest.php` (thinking levels, streaks, counting only with an account, the overview from SQLite with rows of other accounts and Mara that must not count, MariaDB with migration 029, cascade on account deletion, wiring) and `profile-stats-ui-selftest.cjs` (Chromium: head, figures, note, raster in all three modes, made, tools, insights, planned parts, pencil, a saved name, a new account, no migration, a failed request, loading when opened, phone). Both preflights.
- No change to Cores, Modelfile, FIFO, prompts or account rights.

## 0.6.83 - 09.11.2026

- **Settings > Benachrichtigungen now has every category of the two ChatGPT reference screenshots**, in their order. 0.6.81 had left out four of the ten:
  - **Neue Funktionen** (the reference's Marketing) is real: once per installed CoreAI version, every account is told that new tools and features are ready (default Push, like the reference). A fresh install only remembers its version, a rollback is remembered silently, and only the page view that moves the stored version sends (compare and swap), so two page views at once announce it once.
  - **Code-Aufgaben** (Codex), **Personalisierte Tipps** and **Updates zu Anfragen** are shown greyed as **In Vorbereitung** with the reference defaults (Push; Push und E-Mail; E-Mail). CoreAI has no background code tasks, tip engine or workspace yet, so they never send.
  - **Antworten** is now called **Reaktionen** as in the reference. Bibliothek, Projekte, Workspace-Anfragen, Sicherheit and CoreAI-Updates use full descriptions like the reference.
  - Not taken over: the link "Aufgaben verwalten", because CoreAI has no tasks yet.
- Tests: `notifications-selftest.php` (12 categories with defaults, the order on the page, Neue Funktionen: first run, once per version, each account's own choice, no guests, rollback, MariaDB compare and swap) and `notifications-ui-selftest.cjs` (labels, order, defaults, saving Neue Funktionen).
- No database migration (the category column takes the new names), no change to Cores, Modelfile, FIFO or account rights.

## 0.6.82 - 09.11.2026

- **Manual SMTP setup in Admin Core** (owner only): **Admin Core > Betrieb > E-Mail-Versand** holds server, encryption, port, user, password, sender address and sender name, with **SMTP SPEICHERN**, **TESTMAIL SENDEN** (to the owner's own address) and **ENTFERNEN**. Until now E-Mail only worked through `COREUI_SMTP_*`, which the Docker installation does not even pass to PHP, so E-Mail notifications were effectively unavailable.
  - **Encryption:** STARTTLS (587), SSL/TLS from the first byte (465, new; before, port 465 could not work) or none. Unencrypted only to a server on this machine or in the private network (loopback and private addresses, Docker service names, `.local`, `.lan`, `.internal`) and then without any login, so credentials never travel in plain text. Certificates are always verified; a self-signed certificate is refused.
  - **Password:** stored with AES-256-GCM, key derived (HKDF) from the server's database password plus a random salt per save, so a database copy alone does not reveal it. It is never sent back to the page; an empty field keeps it, but only for the same server and the same user (a stored password is never sent to a different server). If the database password changes, Admin Core says the password is unreadable and asks for it again.
  - **The server configuration wins:** SMTP set in `api/config.local.php` or `COREUI_SMTP_*` is shown read-only and cannot be changed or removed in Admin Core. New optional `COREUI_SMTP_SECURITY` (`starttls`, `tls`, `none`); port 465 means SSL/TLS by default.
  - Plain-German errors for the test mail (no connection, TLS failed, login rejected, sender or recipient rejected, no answer). Audit entries for save, remove and test, never with the password.
- **Mailer** (`api/mailer.php`) uses the effective configuration: SMTP without login is possible (a relay that trusts the server), dot-stuffing and CRLF fixed (the old code turned every header line ending into CR CR LF, dropped the CR before a stuffed dot and added an empty line at the end), `Date` and `Message-ID` headers added, the recipient is checked.
- **Settings > Benachrichtigungen:** without SMTP the owner gets a link **IN ADMIN CORE EINRICHTEN** to the new card; other accounts keep the plain hint.
- Tests: new `mail-settings-selftest.php` (input rules, local-only plain mode, sealing and tampering, password never shown and kept only for the same server and user, server configuration precedence in a separate process, SQLite saving/keeping/removing/unreadable, a real SMTP session against a local test server with headers, dot-stuffing, 550 and refused connections, a self-signed certificate refused, wiring) and `admin-mail-ui-selftest.cjs` (Chromium: setup, port per encryption, exact save with CSRF, keeping the password, unsaved changes before the test, test success and SMTP error, input errors, removing, server configuration read-only, unreadable password, hidden for Admins, phone). `notifications-ui-selftest.cjs` checks the owner link. Both preflights.
- No database migration (stored in `stu_app_settings`), no change to Cores, Modelfile, FIFO or account rights. The password-reset mail stays controlled by `COREUI_MAIL_ENABLED`.

## 0.6.81 - 09.11.2026

- **Settings > Benachrichtigungen** is a real page now, modeled on the ChatGPT reference (one choice per category: Aus, Push, E-Mail, Push und E-Mail), in CoreAI style:
  - **Dieses Gerät:** switch Push on or off for this browser, send a test, see and remove the account's devices ("Dieses Gerät" marked). Clear texts for every case: no HTTPS, browser without Push, iPhone/iPad not opened from the Home screen, notifications blocked, server not ready yet.
  - **E-Mail:** shows the account address, or that this server has no SMTP; E-Mail choices are greyed then.
  - **Categories:** **Antworten** (Mara's answer took 45 s or more: research, images, long work; default Push), **Sicherheit** (new sign-in, password changed or reset; default E-Mail), **CoreAI-Updates** (Inhaber only: a new version is ready, once per version; default Push). **Aufgaben, Agenten, Bibliothek, Projekte, Workspace-Anfragen** are shown greyed as "In Vorbereitung" and never send.
- **Real Web Push without a library** (`api/web_push.php`, PHP openssl): RFC 8291 encryption (aes128gcm) verified byte for byte against the example in RFC 8291 Appendix A, RFC 8292 VAPID with an ES256 JWT, a server key pair created once and kept in the database (`stu_app_settings`, never in Git or a file). Only the push services of the major browsers (Google, Mozilla, Apple, Microsoft) are accepted as targets, so a stored endpoint can never make the server call another address. Gone browsers (404/410) and browsers that failed ten times are removed.
- **Service worker `/sw.js`** (Push only, no caching): shows the notification, skips an answer while a CoreAI page is open and in front, opens the chat of the answer on tap (`app.html?session=...`). nginx serves it uncached with `Service-Worker-Allowed: /` and allows `api/notifications.php` (both templates).
- **Browser fallback:** without Push on a browser, a long answer is still announced while a CoreAI tab is open in the background and notifications are allowed.
- Everything is sent after the response (`fastcgi_finish_request`, session written first), so no request waits for a push service or a mail server.
- **Migration 028:** `stu_notification_prefs` and `stu_push_subscriptions`, both deleted with the account. The account export includes the choices and device names, never endpoints or keys.
- Tests: new `notifications-selftest.php` (RFC example, round trip, VAPID verified, allowed push services, key once in the database, the request a push service gets, saving rules, devices, dispatch with removal and failure count, mail only to real addresses, all triggers, wiring) and `notifications-ui-selftest.cjs` (Chromium: every Push state, switching on and off, devices, test, E-Mail greyed, categories saved, Inhaber-only and planned rows, phone, the service worker in a sandbox, the chat fallback). `settings-navigation-foundation-selftest.cjs` (11 planned pages now) and `settings-tabs-ui-selftest.cjs` (Pets as the planned example) updated. Both preflights.
- No change to Cores, Modelfile, the global FIFO, account rights or existing settings.

## 0.6.80 - 09.11.2026

- Finish transferring the three ChatGPT **Darstellung** reference screenshots as ordinary settings (no Expert mode), on top of 0.6.79:
  - **Motif export, copy and import:** download the motif as `coreai-motiv-DATE.json`, copy it to the clipboard (with a fallback for browsers without the clipboard API) or import it from pasted text or a file. A motif holds design, accent, font and the light/dark colors only; imports are size-limited, strictly validated (format, version, known values, six-digit hex colors) and never change font sizes, motion, the send key or account data.
  - **Hex values beside the color pickers:** background and foreground show their value (for example `#F0F4FA`) and accept typed values, also without `#` or in short form `#123`. Invalid values are marked and not saved.
  - **Set light and dark mode separately:** a switch gives Hell and Dunkel their own motif, accent and font. Switching it on starts Dunkel from the current look; an "Einstellen für Hell/Dunkel" segment edits either mode without changing the screen; switching it off keeps Dunkel's choice for later.
  - **Schriftart:** CoreAI (Rajdhani) or the device's system font. All 77 Rajdhani declarations in the stylesheets now read `var(--coreui-font, "Rajdhani")`; the three `@font-face` rules and the monospace labels stay unchanged.
  - **Intelligent punctuation** in the chat input (off by default): while typing, `"` and `'` become German or English quotes by interface language, `...` becomes an ellipsis, `--` an en dash (never at the start of a line, so Markdown `---` stays), `->`, `<-`, `<->`, `=>` arrows and `<=`, `>=`, `!=`, `~=`, `+-` math symbols. Pasted text, IME input, inline code, code blocks and URLs stay untouched; Backspace right after a replacement restores exactly what was typed. No long dash (U+2014) is ever produced.
  - **Segments** instead of dropdowns for reduce motion (System/Ein/Aus) and difference markers (Farbe, +/-), as in the reference; the Erweitert order now follows it.
- The Darstellung page header now says "ändert weder Core noch Konto" instead of "Modell" (visible-text rule; `frontend-regression-selftest.php` failed on 0.6.79).
- Fix the **Höhere Intelligenz** switch under General: its visible track was a `<span>` outside any label, so tapping the switch itself did nothing (only its text label worked). It is now a `<label>`.
- Repair long-failing settings regressions found while testing: `settings-tabs-ui-selftest.cjs` (taps visible switches instead of 1 px checkboxes, opens the phone drawer before choosing a category, waits for the drawer animation and the Admin Core page navigation, checks the newest KI-Profil save, `$$eval` typo), `theme-preferences-selftest.cjs` (expected the owner-credit color rule that 0.6.70 deliberately removed) `branding-license-selftest.py` (version was still 0.6.71) and `terran-terminology-selftest.cjs` (still counted the connection line that the 0.6.68 welcome screen replaced). No assertion was removed.
- New tests: `appearance-ui-selftest.cjs` (Chromium: segments, font, hex, Hell/Dunkel separate with edit target, export/copy/import with file and invalid input, reset keeps the send key, phone fit, chat smart punctuation in German and English, code and paste untouched, Backspace undo) and the 0.6.80 part of `theme-preferences-selftest.cjs` (font variable, separate modes, motif validation, punctuation rules). Both preflights run them.
- No database, API, Ollama/Modelfile, account rights or FIFO change. All appearance values stay in the existing local preference key.

## 0.6.79 - 09.11.2026

- Begin rebuilding **Darstellung** from the screenshot references as ordinary user settings, independent of Expert mode. The existing three working System/Hell/Dunkel modes and all current animation, telemetry, compact-feed, work-path and browser controls remain.
- Add two real CoreAI UI motifs (**Holo** and **Klar**) and five accent palettes. The accent changes shared borders and active accents through validated design tokens.
- Add separate, validated light/dark background and foreground color choices; switching light/dark restores the matching palette, including when system mode follows the device. No unsafe arbitrary CSS injection or image inversion.
- Add normal user controls for UI font size, chat content font size, code font size, text contrast, motion System/Ein/Aus (including live OS reduced-motion changes), desktop full-width content, and color vs +/- difference markers. Local preferences persist without new server tables.
- Replace the duplicate "Bewegung reduzieren" checkbox with the three-way selector while preserving the saved legacy reduceMotion preference. Appearance reset continues preserving the unrelated General send shortcut and UI language.
- Extend the appearance regression test for persistence, validation, OS motion changes, old preferences, independent palettes and real input IDs. Keep other existing settings unchanged.
- **Next incremental appearance work:** intelligent punctuation, separately customizable light/dark typography and theme export/import. No ineffective toggles were added for unimplemented features.
- No change to Ollama/Modelfile, global FIFO, account rights or backend schemas; full browser/preflight still required.

## 0.6.78 - 09.11.2026

- Separate the two real Core Channel controls completely. The right-hand **Core** dropdown now only selects local/cloud Cores and retains install/manage access. Remove the duplicate **DENKEN** switch and Thinking status text from the Core dropdown and Core chip, avoiding two controls for the same saved account setting.
- Move the existing explanatory text, **"Deine CoreAI denkt vor der Antwort nach: gründlicher, aber langsamer. Gilt ab der nächsten Nachricht, für alle deine Chats."**, into the **DENKAUFWAND** popup beside its real model-aware selection. The original on/off backend remains unchanged and is still invoked by the Denkaufwand selector through `CoreUICoreMode.setThinking()`.
- Update Core-only aria labels, the help legend and KI-Profil guidance, give the explanation an accessible `aria-describedby` link, and remove the now-unused Core chip Thinking CSS and separator. Keep Core-loading feedback on its name and respect reduced-motion settings.
- Update the existing offline Thinking and Denkaufwand regression tests: no duplicate Core switch, working original per-account Thinking POST/rollback, original explanation exactly once in Denkaufwand, and accessible Core-only menu. Release metadata, README, TXT changelog, handover and SHA-256 browser cache keys synchronized.
- No database migration, Modelfile/model, account authorization, global FIFO, voice or chat-history changes. Full browser and host preflight still required.

## 0.6.77 - 09.11.2026

- Correct the two Core Channel composer controls on mobile: **Denkaufwand sits immediately to the left of the Core dropdown**, with the **Core dropdown always the rightmost of the pair**. Keep their IDs, menus, accessibility wiring and real server-backed behavior unchanged.
- Replace the rounded generic styling of the new Denkaufwand chip with the same faceted TCI silhouette, Share Tech Mono typography, spacing, border, colors, hover and focus treatment as the established Core selector. The default mobile overrides use the same geometry.
- Strengthen the existing reasoning and Playwright composer-menu regressions to verify markup order, visual CSS parity, mobile geometry and no sideways overflow. The responsive layout and established chat/voice controls remain intact.
- Synchronize merge-bound release 0.6.77, version labels, SHA-256 browser cache fingerprints, Changelog TXT index and handover. No DB/API/AI/Modelfile/FIFO changes.

## 0.6.76 - 09.11.2026

- Clarify a single CoreAI rule: settings modeled after the ChatGPT reference images are normal user-facing controls. Custom CoreAI controls are also normal when they are understandable without editing raw model or code parameters. Expert means low-level fine-tuning, not simply a feature that CoreAI added itself.
- Keep the guided context-window slider, Core-default option and hardware estimates visible in KI-Profil without Expert. Simple telemetry and live-browser frame playback presentation switches remain ordinary. The Denkaufwand control and all existing normal controls are unchanged.
- Expert hides only six existing raw/advanced controls: custom system prompt, numeric token budget, numeric temperature, Core provider path, numeric Memory context count, and numeric fact relevance. No raw numeric `num_ctx` editor exists yet, and one is not being simulated.
- Repair stale preflight expectation (9 Expert fields after 0.6.75 already shipped 6), and strengthen static and browser regression tests to verify smart controls remain visible while technical values remain preserved and hidden. No database, API, model queue, permissions or Modelfile changes.

## 0.6.75 - 09.11.2026

- Make **Denkaufwand** visible in General without the Expert switch. It continues to use the existing per-account authenticated General settings endpoint (migration 027); no duplicated preference or new database schema.
- Add a clearly visible Denkaufwand button immediately under the Core Channel composer, beside the existing Core picker. The accessible popup displays **only Ollama-declared** named effort levels (low, medium, high, max, where available) plus Core-Standard and Denken aus.
- Boolean-only Cores show **only Denken an/aus**, wired into the existing per-account Core Thinking switch. Selecting a named effort explicitly turns thinking on; switching it off keeps the saved effort for later. Never claim unsupported extra reasoning tiers.
- Reload supported choices on Core changes, synchronize the effort label with the existing Thinking toggle, support click-outside and Escape, safe mobile wrapping, and retain the original Core permissions, model queue and operator Modelfile.
- Add offline regression tests for named/boolean effort, saved API calls and visible settings, both preflights, and update browser cache fingerprints. Full Chromium and host preflight are still required before merge.

## 0.6.74 - 09.11.2026

- Repair noisy SQLite-only offline preflights: the application-settings installer now uses SQLite's portable `CREATE TABLE` syntax when the PDO connection is SQLite, and SQLite-native `ON CONFLICT` for its value updates. MariaDB's existing `ON UPDATE`, `ENGINE=InnoDB` and `ON DUPLICATE KEY UPDATE` remain unchanged.
- The abuse-guard selftest intercepts its intentionally missing-table error locally instead of repeatedly appending `abuse_guard_unavailable` to the operational error log. It explicitly verifies that SQLite settings were stored and retrieved and that missing migration 018 is still detected. No real safety checks are disabled.
- Correct the private RAG-Lite selftest to check both complete prompt predicates: private Console channel, the account's `knowledge_search` permission, and the account-scoped `$uid` lookup. The earlier literal adjacency assertion had become obsolete after the personalization guard was added and incorrectly failed.
- Preserve production MariaDB authorization, guest quota and rate limiting, both existing prompt pipelines, model/Modelfile behavior, global FIFO and data. No new database migration or runtime service.
- A cancelled stream with cURL callback abort (42) is distinct from an unexpected completion failure; successful upload/worker events remain informational. Live preflight must still be executed before merging.

## 0.6.73 - 09.11.2026

- Finish the Chat-inspired settings layout: a left-edge swipe opens the mobile categories drawer, a swipe inside closes it, and desktop navigation can collapse to give the active settings page all available space. Escape, backdrop, keyboard access and 25 deep-linked categories remain.
- Move existing real controls to their proper pages without creating replacement APIs: password and login devices to Security & sign-in; account JSON export to Data controls; Enter/Ctrl+Enter to Keyboard; automatic read-aloud and voice recognition term hints to Voice; Memory enable and relevance/context settings to Memory. Existing account and AI endpoints remain authoritative.
- Put one global Expert switch in the settings header, independent of navigation scrolling. Add a header Admin Core shortcut only after owner/admin role verification, keeping the separate Admin Core authorization gate intact.
- Prevent Memory-only saves from silently overwriting unsaved AI-profile changes by building the unchanged fields from the last server-loaded snapshot. Keep Expert field visibility browser-local; never delete or reset stored numeric values.
- Strengthen structural and Playwright regression checks for category ownership, privileged Admin links, desktop collapse, mobile swipe and save persistence. No database schema, Modelfile or global FIFO changes.
- Fix the settings navigation on phones and tablets: the retired <=900px horizontal tab bar was still setting `flex-direction: row` on the new fixed drawer, placing Personal and Teams side-by-side and clipping the left edge. Force a single vertical column for the drawer, category groups and tab contents without modifying categories or their behavior.
- Size the fixed drawer and rows with border-box, keep category labels inside the viewport, and allow only vertical scrolling. Preserve backdrop, Escape, mobile close, role-gated Admin Core and the Expert field switch.
- Extend the Playwright regression to measure actual drawer width, position, flex direction, item geometry and scrolling at 320, 390, 768 and 900 px; strengthen the offline navigation selftest so the old horizontal style cannot silently return.
- Synchronize 0.6.73 version, cache fingerprints, TXT changelog and handover. No database migration, Core change, account setting reset, or change to the global model queue.

## 0.6.72 - 09.11.2026

- Repair eight preflight failures introduced by moving Admin Core to its own protected `admin/index.html` page in 0.6.71. Preserve real guest, captcha, roles, Core-grant, global-memory and image-tool controls; their six source-contract tests now inspect the correct page and assert that admin fields are absent from ordinary settings.
- Replace obsolete frontend regression assumptions about the retired settings hash redirect with checks for the real Admin Core link, protected initial shell, independent navigation, root-based admin API and server-side permission gate. Do not reinstate the old embedded admin UI or a history-modifying redirect.
- Restore the approved Starlight Unit Studios logo on the standalone Admin Core footer. Apply its original SHA-256 image digest as a consistent image cache key across splash, login, settings and admin. Strengthen the branding selftest to verify each exact relative path and fingerprint, not merely the filename.
- Keep all existing account settings, Model/Modelfile behavior, migrations, authorization, Core/AI logic, server services and the global FIFO unchanged. Only the approved visual branding and version/cache metadata change at runtime.
- Reserve the merge-bound 0.6.72 version and archive the matching TXT changelog and handover. Full live preflight on an updated host remains the final acceptance gate.

## 0.6.71 - 09.11.2026

- Complete the first General settings page: the interface language selector now changes and stores German, English (beta, core UI strings), or browser-detected language, separately from Mara's answer language.
- Activate automatic higher-Core routing for eligible private complex text turns only. Use the next actually installed/allowed local Mara Core, preserve the manually chosen Core and the global serial FIFO queue, never auto-switch live/audio/vision or guests.
- Support model-declared reasoning effort from Ollama /api/show. Present only supported low/medium/high/max values; existing thinking on/off always takes precedence. No synthetic six levels, model option overrides, new Modelfile or missing capabilities.
- Add dedicated per-user migration 027, authenticated narrow General GET/POST, non-DB tests, and browser regressions for save, i18n, thinking and routing. Keep the PR unmerged until server/browser tests are run.


- Rebuild the settings information architecture around 25 navigable category pages with a searchable sidebar and a mobile drawer. The sections visible in the supplied reference are included; 16 missing capabilities are explicitly marked as planning placeholders, with no fake saving or account connections.
- Use one browser-local Expert settings switch to reveal numeric and technical controls within their original categories (KI profile, memory, appearance, General). All categories, existing values, System diagnostics and owner updater remain accessible regardless of the switch; it grants no permissions.
- Build the General page in native CoreAI row styling while preserving its existing account/Core/system overview. A new real local send-key setting switches the chat between Enter and Ctrl/Command+Enter (composition-safe), updates the composer hint and survives reloads; Display reset preserves it. UI language (DE/EN beta), eligible auto-Core routing and model-declared reasoning effort were subsequently activated within the same 0.6.71 merge.
- Move all eight working Admin Core sections from the regular settings markup into a dedicated `/admin/index.html` page with an authorization gate. Ordinary settings show exactly one Admin Core entry only after owner/admin authentication; old admin deep links continue to work.
- Preserve admin users, runtime controls, role restrictions, global memories, lore, logs, audit and owner-only voice/image sample tools; anchor their API endpoints to CoreAI's project root instead of relative page paths.
- Keep the existing profile, appearance, personalization, security, memory, knowledge, update and account functions, while adding a documented 25-category implementation matrix. Adjust PHP, Playwright and offline regression tests and both preflights.
- Synchronize the merge-bound 0.6.71 version, documentation, handover and SHA-256 numeric browser cache keys. Migration 027 was added for General server-backed controls; no model prompt or runtime service was replaced.
## 0.6.70 - 09.11.2026

- Make the owner name display with the same font weight and text color as the surrounding copyright attribution in all six CoreAI HTML surfaces (splash, sign-in, chat drawer, settings, protocols and admin redirect).
- Remove owner-specific light- and dark-theme CSS rules rather than merely overriding their visual effect. Preserve the visible copyright year range, name and publisher.
- Delete the incorrect statement about a future Repack integration in the Settings > About panel. CoreAI remains an independent product in the Quantum software family.
- Extend the branding regression to reject emphasized owner markup, the obsolete Repack statement and leftover special-case copyright colors. Update CSS SHA-256 content fingerprints and the numeric CoreAI version without changing product or runtime logic.

## 0.6.69 - 09.11.2026

- Repair the voice-input preflight regression introduced in 0.6.68: the original PHP source-contract test still expected a fixed session ID, although welcome drafts correctly use a provisional `__draft__` identifier.
- Verify the two supported voice-upload paths: sending an attachment with its typed text in an existing chat and creating the first chat from a completed voice upload. The PHP check now covers both paths instead of an obsolete single-line source string.
- Extend the offline welcome/composer test with saved, draft and mismatched-session upload handoff cases, and the browser voice-input test with a first recording from an unsaved welcome chat.
- Leave actual voice processing, upload APIs, session persistence, model prompts, databases and installations unchanged. Keep the mandatory 0.6.69 merge version, TXT archive, handover and both preflight headers aligned.

## 0.6.68 - 09.11.2026

- Open on a native CoreAI welcome screen with a personalized greeting and four clickable example questions that immediately send to Mara.
- Create a persistent chat only upon the first real turn, whether text, attachment, voice recording or the first Live utterance. Prior chats remain in the sidebar. New Connection and login no longer create empty sessions.
- Use one rightmost composer action for Live, Send and a strongly pulsing Stop while Mara works; remove duplicate Stop from the message timeline. Keep early cancellation requests until the server reports its agent-run identifier.
- Support reduced-motion preferences and the existing native day/night CoreAI color palette. Include a native regression test. No database migration, model, memory, FLUX or installer change.

## 0.6.67 - 09.11.2026

- Correct the narrative identity boundary: Ember Caldwell / Sandra Jansen is a separate Starlight Unit character and must not appear as a fixed example of TCI Mara Thorne's personal identity.
- Remove hard-coded "Ember" alias examples from Mara's self-portrait prompt and image-routing hints. Mara and the currently configured account-specific TCI nickname remain eligible to select that account's own portrait; no lore character name is hard-coded as a TCI alias.
- Replace Ember-as-Mara examples in image-routing, composer, profile and reference-consistency regressions with an explicit synthetic test alias or Mara herself. The test of custom account portraits retaining priority remains in place.
- Preserve legacy technical IDs, model tags, table names and paths such as `ember_memories` and `ember_*` for compatibility. No FLUX weight/model, original reference image, account, memory, queue or database migration changes.


## 0.6.66 - 08.11.2026

- Repair Mara self-portrait routing: scene-based requests (e.g. "Mara im Cockpit", "Ember am Strand", portraits with Mara by name, or images depicting "dich") now deterministically select the account's TCI identity reference instead of relying on the model to write the optional ICH marker.
- Keep clearly unrelated requests (such as "Mara, zeichne eine fremde Frau") free of Mara references. The assistant name is an address only unless it is actually the requested picture subject.
- Prevent the image composer from stripping a model-selected ICH marker during short contextual self-portrait follow-ups ("diesmal im roten Kleid", "noch eins"). Reinforce both compact and full image instructions to preserve the TCI's existing face and use the private portrait reference instead of inventing a generic woman.
- Fail closed if the image worker reports fewer resolved references than requested or fails to load the canonical Mara gallery when that gallery is deployed: cancel the job instead of silently generating an unrelated woman or reverting to an older fallback face. A deliberately selected custom account portrait remains authoritative.
- Extend image-gen and composer regression tests for named/natural-language Mara scenes, aliases, contextual continuations, unrelated characters and missing worker references. No change to model weights, original photos, database, memory, permissions or serial queue.


## 0.6.65 - 08.11.2026

- Fix 2-/4-image generation progress: the first finished image now appears immediately as a clickable thumbnail beside the active dot-grid, not only after the second image completes. Preserve completed thumbnails across subsequent generations and replay of work events.
- Repair the actual live-event handoff: the shared work-event normalizer was dropping the generated image UUID and canvas-size metadata before the image-progress card could load the file. Retain strictly validated image-only fields without exposing the private UUID in the displayed work timeline.
- Reduce mobile chat jank and image flicker by limiting the expensive 30x30-dot canvas animation to approximately 20 FPS on coarse-pointer devices (25 FPS otherwise), keeping real progress events immediate and preventing duplicate animation loops.
- Correct the canvas bitmap resize check to use rounded integer backing dimensions. Fractional device pixel ratios previously caused repeated canvas clears/reallocations on every frame; cap backing pixel density for this effect without changing image output quality.
- Isolate progress-frame repaints from surrounding chat and refine accessible thumbnail links and focus states.
- Extend the mobile Playwright regression to verify first-image visibility during the next render, viewer opening, fractional-DPR backing stability, 4-image replay and no horizontal overflow. No image generation engine, model, database, memory or account-permission changes.


## 0.6.64 - 08.11.2026

- Extend the mobile TCI image editor with a functional touch annotation toolbar: select/move existing annotations, freehand brush, text placement, eight shapes (line, arrow, rectangle, ellipse, triangle, diamond, star, heart), preset and custom colors, eraser and undo/redo.
- Add floating brush-width adjustment, compact palettes and a thumbnail preview of the marked reference, all using existing light/dark CoreAI blue-and-gold design tokens.
- Generate the SECOND annotated reference PNG only when marks are present; keep the original unchanged and reuse account-owned uploads and the serial FLUX.2 pipeline. Marks are visual guidance rather than a hard inpainting mask.
- Expand offline browser UI coverage for the drawing tools, color/shape/text workflows and reference handoff. Align version 0.6.64, numeric SHA-256 content cache keys, archive, in-repo handover and preflights.


## 0.6.63 - 08.11.2026

- Give the image editor the native CoreAI TCI Color Kit instead of generic control styling. Header, close button, selection controls, undo/redo, brush slider, hint, input, output selector and primary action now share blue and amber tokens and technical HUD geometry.
- Respect both light and dark appearance modes using the same interface palette as the image viewer. Image pixels and the existing FLUX reference-editing pipeline remain unchanged.
- Synchronize the brush slider's blue track fill with its actual value, and extend mobile UI assertions for color, light/dark theme switching and brush progress.
- Align 0.6.63 version labels, SHA-256 numeric asset fingerprints, mandatory TXT changelog, handover and preflight versions. No changes to API, accounts, images, model or databases.


## 0.6.62 - 08.11.2026

- Add an integrated **image editor** to the 0.6.61 picture viewer. A new Edit action opens the original uploaded or generated image, offers a text instruction, Normal/Large output and an optional touch brush with size, undo, redo and clear controls.
- Send original and, when selected, a second marked reference through the existing image-upload, account authorization, image tool and serial FLUX.2 Klein 4B queue. The original is never overwritten; no new model, image worker, Modelfile, database migration or account-memory entry is introduced by the editor UI.
- Explicit limitation: pink selection marks guide FLUX; there is no hard mask/inpainting operation and edits may extend outside the highlighted region.
- Prevent overwriting an unsent chat draft and support exiting the editor during reference loading. Add a local mobile Playwright image-editor regression, registered conditionally in both deployment preflights.
- Bump version consistently and update content-hashed asset cache keys. 0.6.61 remains the earlier viewer-only release.
- Bring the viewer toolbar into the native Quantum CoreAI TCI visual language: replace the split image/dropdown with one accessible info icon, add light blue/white controls with gold/blue accents, compact technical button shapes, mobile-safe spacing and native dark-theme styling. Keep image pixels and the dark canvas unchanged.


## 0.6.61 - 08.11.2026

- Add a full-screen, mobile-friendly image viewer for received, uploaded and TCI-generated chat images. Close via X, Escape or Android back, zoom in/out, see filename and resolution, move through multi-image replies, and use browser fullscreen when supported.
- Show previews of ready-to-send photo attachments. Download original image bytes without recompression or removing Quantum CoreAI PNG provenance; offer native file sharing on compatible mobile browsers.
- Keep protected per-user media URLs, account permissions, generation pipeline, model prompts, and the existing serial image queue unchanged. Extend image-chat UI checks.


## 0.6.60 - 08.11.2026

- Fix the image-in-chat preflight assertion to match the current self-identity instruction ("kein Foto" instead of "nicht ein Foto"). The stale exact-text expectation incorrectly blocked installation even though the instruction still identifies the active portrait as the TCI herself.
- Preserve all identity assertions for compact and full prompts. No runtime, model, profile, memory or installer behavior changes.

## 0.6.59 - 08.11.2026

- Repair the image-service preflight simulator: its nested Python string literal previously expanded raw binary escape sequences into NUL/non-ASCII bytes inside the generated stand-in `sd-cli`. The fake command could not start, so the preview capability assertion failed even though this said nothing about the real image engine.
- Double-escape PNG byte literals in the generated fixture so `sd-cli --help` and its sampled PNG previews run as valid Python.
- Add a simulator smoke check with useful stderr/health diagnostics before judging image preview support. Force preview-on only inside this isolated selftest, independent of an operator setting `COREAI_IMAGE_PREVIEW=0`.
- Keep the seven already-uploaded Mara reference images, image service/runtime, models, stored photos, queue and user settings unchanged. No schema migration or new dependency.


## 0.6.58 - 08.11.2026

- Add an optional seven-image canonical Mara reference set at `images/mara_references/`: five photographic identity views (primary portrait, full body, cockpit, side profile, city) and two strictly style-only hologram views (seated/walking). Exact file names are registered in `config/image/mara-references.json`.
- For a DEFAULT Mara self-portrait, FLUX prefers the new frontal image and chooses up to two complementary angles from the same person, based on the user's actual scene. Only an explicit hologram/wireframe request adds one hologram style sample. Never send all seven images blindly.
- The model is told every canonical identity photo depicts the SAME TCI: Mara Thorne. Hologram samples change the rendering style, not the face. The original scene remains intact within the 1200-character prompt budget.
- Respect per-account overrides: a custom assistant/Ember portrait never inherits another person's global Mara reference set; unrelated people uploaded in chat stay separate, and uploaded attachments suppress extra canonical angles.
- Validate static reference paths, file formats and sizes server-side. Do not accept arbitrary file paths, download assets or duplicate them into a database. Missing assets are skipped, and the existing `images/mara_winter.jpg` remains the fallback until the new portrait is uploaded.
- Keep image generation on the serial queue, preserve model weights, account memories and UI settings. Expose the actual number of sources used in private job status and downloadable PNG provenance; add offline regression cases and preflight warnings for missing optional gallery files.


## 0.6.57 - 08.11.2026

- Clarify the account's visual self-identity for every local or cloud TCI Core: the person in the active assistant profile photograph **IS TCI: Mara Thorne herself**, never an actress, lookalike, borrowed face or third person. This applies to the default portrait and a chosen custom photo, even when the displayed nickname is Ember.
- Reuse one server-side profile identity rule across both private chat prompt builders. Tell the Core to describe the requested scene, pose and clothing without inventing visual traits it cannot see; the image reference supplies the appearance. Do not store a long-term memory or change the operator's Modelfile.
- Apply the same self-identity contract at image generation time, with full, compact and minimal prompt-budget variants. Generic uploads of unrelated people or style references remain separate identities and cannot be confused with Mara.
- Strengthen the regular and compact image tool hints so all Core sizes treat ICH self-portraits as their own on-account visible identity. Keep costume changes and creative scenes available.
- Extend profile, image-reference and image-generation regression checks for identity, nickname independence, short budgets, mixed sources and privacy. No model-weight, database schema or image service change.


## 0.6.56 - 08.11.2026

- Remove all visible copyright and text overlays from generated PNG images, retaining only the existing transparent Quantum CoreAI watermark logo at bottom-right, reduced slightly from 12% to 11.5% width at its previous 50% opacity.
- Embed extensive public PNG iTXt and XMP metadata: Quantum CoreAI as product and generator; the fixed technical identity **TCI: Mara Thorne** as author/creator; Starlight Unit Studios publisher, current software version, UTC timestamp, copyright, source classification, dimensions, seed, steps, CFG, runtime, model components, revision hashes, licenses and reference count.
- Use human-readable credits "Erstellt mit Quantum CoreAI", never the generic label "Generative AI" as a product name. Keep the standards-defined algorithmic-media source tag for interoperability.
- Keep full prompts, account IDs, reference tokens, local paths and credentials out of exported metadata. The existing account-scoped private JSON sidecar keeps the complete prompt and job details.
- Add regression coverage for logo-only pixel changes, metadata chunks and their CRC-valid PNG layout, XMP creator, trademark, source information and privacy. No image-model, generation queue or profile behavior change.


## 0.6.55 - 08.11.2026

- Reuse the touch-based STU Game player avatar crop workflow in CoreAI Settings > Profile. User photos retain a square selection; assistant references offer free, 2:3, 3:4 and square crops with drag, resize, sliders and two-finger gestures. Cropping is confirmed before upload, and an existing image can be cropped again.
- Save the original uploaded JPEG/PNG and normalized crop coordinates as private, UUID-bound source and metadata files alongside the rendered PNG. The server performs crop and PNG resampling, preserving the existing 1024px image-worker reference contract. Previously stored photos remain editable from their existing PNG when no original was kept.
- Keep every source account-scoped, verify the expected UUID on recrop, reject invalid coordinates and stale edits, and never write profile content into long-term memory.
- Include newly retained source photos and crop coordinates in account export and securely clean them up on avatar removal, replacement and account deletion.
- Extend PHP and offline Node regressions and the native/Compose preflight for square/portrait geometry, source preservation, mobile editor wiring, account isolation, deletion and no-memory side effects. No database migration and no changes to Mara's persona, saved names or image-generator model.


## 0.6.54 - 08.11.2026

- Rename five visible local/cloud Core tier labels from "TCI: Mara ..." to "TCI Core ..." in chat selection, chip, legend, install and management UI. Mara Thorne's underlying technical model persona is unchanged.
- Give newly installed local Gemma 4 tiers canonical Ollama names `ember-core:e2b`, `:e4b`, `:12b`, `:26b`, `:31b`; new setups default to `ember-core:e4b`. Existing `ember-coreui:*` tags remain compatible and are not removed automatically.
- After successfully creating and verifying a local CoreAI model, remove the upstream `gemma4:*` source tag only if that tag was newly downloaded by the same CoreAI job. Never delete a pre-existing source tag, a cloud model or an unverified Core. Ollama reuses model blobs, so two tags do not imply two copies of weights.
- Apply the guarded cleanup to the built-in Core installer, weekly/manual tier updater, Compose and native setup; migrate raw-only and old `ember-coreui:*` tiers to the matching `ember-core:*` suffixes on update. Surface cleanup warnings and extend regression checks.
- Preserve the operator Modelfile, runtime parameters, existing chats and account settings.


## 0.6.53 - 08.11.2026

- Repair the 0.6.52 reference-prompt budget regression: the shortened identity directive still requires the same 1:1 face, hairstyle and physique, and multiple references explicitly forbid swapping or mixing identities. Shorten the account-portrait overlay together with the base instruction so the visual identity rules are never silently displaced by their own length.
- Repair the profile-reference selftest after the new 1:1 wording. Run image geometry and reference-prompt assertions even when PDO SQLite is absent; explicitly mark database, account-isolation and memory checks as skipped, never as passed.
- Both Docker and native preflights distinguish partial profile coverage from a complete test pass and display actual uncaught regression errors.
- No production database migration, memory write, model change or image-service dependency change.


## 0.6.52 - 08.11.2026

- Strengthen the immutable server-side reference policy: preserve the exact same individual from visual references with 1:1 facial geometry, hairstyle, identifying details, body shape and proportions, rather than accepting a merely similar or reinterpreted person.
- Allow the TCI to freely select a new pose, clothing, expression and setting when the user has not specified them, without copying the reference background or changing identity.
- The current account portrait overrides name-based, canonical and stored-memory descriptions. The visual reference and reference rules are not saved into editable long-term memory and cannot be changed through the Admin Core memory interface.
- Extend offline identity and compact-prompt regression tests. Exact pixel-level likeness remains dependent on the image generator.


## 0.6.51 - 08.11.2026

- Honor account display names including Ember instead of silently replacing that alias with Mara. The technical identity remains unchanged.
- Preserve the entire assistant profile image, with its aspect ratio and a longest edge of at most 1024 pixels, for image-generation references. User avatars retain their existing square crop. Previously cropped assistant uploads must be uploaded again to recover lost image areas.
- Correct dark-theme avatar background scaling and show the complete assistant image in the profile preview.
- Make the account portrait authoritative over default appearance descriptions in text and image prompts. This improves reference consistency without promising pixel-exact generated likeness.
- Keep profile preferences in the profile store only. Do not write memory entries, infer visual facts or run a model during upload.

## 0.6.50 - 08.11.2026

- Apply a universal **reference consistency system standard** to every FLUX.2 image job that uses a visual reference. The central image-generation layer adds a source-preservation prompt regardless of whether the reference is Mara's canonical or personal portrait, or one or several user-uploaded pictures. Ordinary text-to-image requests remain unchanged.
- Three modes: **identity** for recognizable people and characters (face geometry, eyes, nose, lips, jaw, hairline, skin, build, natural neck/shoulders/limbs/feet); **subject** for other subjects (silhouette, structure, color, material, markings, plus facial identity if people appear); and **style only** when explicitly requested (palette and aesthetic, not the source's subjects). Multiple reference subjects stay distinct instead of merging faces or features.
- Keep the user's original explicit style-only instruction authoritative even if a Vision/model-generated prompt describes people from the references. The attachment fallback likewise respects style-only requests. No global height or body-shape template is imposed on unrelated subjects.
- Respect the model service's prompt-size limit without silently dropping the end of long scene descriptions: use a compact consistency instruction and, only when needed, retain both beginning and ending of the requested scene.
- Add an offline reference-consistency regression selftest and run it in the Docker and native preflights alongside the existing image tests. No new model, database migration, background process or queue behavior.

## 0.6.49 - 08.11.2026

- Let Mara **generate new images from multiple attached reference pictures** within the same turn. The Vision branch now invokes the existing image tool when the user asks for a new image instead of stopping at a prose promise. If the model gives only prose, an explicit image request still invokes a deterministic fallback prompt.
- Reuse account-verified uploaded images through opaque reference tokens; the local image service validates exact filenames, image signatures, size and safe paths, then passes each picture as its own `sd-cli -r` argument. The original Mara profile identity reference stays separate. Show reference counts without exposing private UUIDs.
- Preserve private-account media isolation, the existing serial 1/2/4 output queue and the purely analytical Vision route when no new picture was requested. Extend image, Vision and service selftests with multiple inputs and permission/security regression cases.

- Fix missing visual-reference selection for natural self-portrait questions. A message such as "Wie siehst du eigentlich aus ... kannst du mir das auf einem Bild zeigen?" did not match the previous image-intent logic: when the Core emitted generic `[BILD: ...]`, the image service generated a new face without Maras canonical/reference portrait.
- Recognize direct appearance questions in German and English, including the user's custom TCI display name. Before running the image tool in ordinary text chats, upgrade a generic image marker to the self-reference marker only for clear requests about the TCI. The same rule applies to genuine recorded Stimmsequenzen, never to voice content in a third-party uploaded audio file.
- When a self-portrait reference is present, explicitly anchor FLUX.2's prompt to the identity shown in the profile image. Reinforce both full and compact model hints: a TCI does not automatically have visible glowing circuits, facial implants, or an android appearance unless requested. Preserve costumes/roleplay and unrelated image generation.
- Record only whether a canonical or account-specific portrait was selected in the work log, without disclosing private image identifiers.
- Add regression tests for the exact failed chat request, display-name aliases, regular image subjects, size and roleplay, composer fallback, reference prompting, voice wiring, and tool permissions.
- No change to the pinned model files, databases, installer, media access control, or existing finite 1/2/4-image queue. Real visual likeness must be checked with FLUX.2 on the operator's server; a reference improves consistency but cannot guarantee an exact face.

## 0.6.48 - 08.11.2026

- Repair the voice-input preflight regression introduced with 0.6.47: the selftest now checks the current voice image instructions instead of expecting the removed generic self-portrait wording.
- Verify both kinds of spoken image requests independently: normal subjects continue to use `[BILD: ...]` / `[BILD GROSS: ...]`, while explicit pictures of the TCI use `[BILD ICH: ...]` / `[BILD GROSS ICH: ...]` and the account's portrait reference.
- Keep the safeguards that disable image markers when the image tool is unavailable and preserve all four markers during voice reply cleanup.
- Correct the stale browser cache keys left by 0.6.47 using the repository's actual SHA-256-based 80-bit decimal fingerprint algorithm, including the protocols-page bootstrap. All other static assets remain unchanged.
- No change to Mara's Modelfile, voice engine, image model, Nginx configuration, account data, installer or the 1/2/4-image queue. The missing Nginx default site remains an informational warning, not the cause of this failure.

## 0.6.47 - 08.11.2026

- Use the canonical `images/mara_winter.jpg` portrait as the visible TCI avatar and image-generation reference whenever an account has no custom TCI portrait. Account-specific uploads override it only for that account; removing the upload restores the original.
- Route explicitly requested TCI self-portraits, including roleplay and costumes, through the pinned FLUX.2-klein reference-image option (`sd-cli -r`). Keep ordinary image requests free of TCI reference data. Restrict the image service to canonical or validated private UUID-based reference tokens, never arbitrary filesystem paths.
- Preserve Mara Thorne as the immutable technical identity. Apply each account's chosen display name to chat status, prompt guidance, image labels and other personal UI, using neutral wording before the account profile is known. Keep technical and persisted event identifiers intact.
- Add regression cases for image marker classification, nickname-aware self-portraits, service reference validation, composer fallback and image UI names. Full PHP lint, integration/browser preflights and a live FLUX.2 likeness test remain required before merge.

## 0.6.46 - 07.11.2026

- Fix false update failures in the Docker preflight: settings and Admin Core HTTP checks now consume the full response instead of closing the pipe on the first match. This prevents curl error 23 under pipefail.
- Keep transfer failures and missing content markers as failures. Add regression tests with real curl transfers, large pages, missing markers and transfer errors, including reproduction of the original bug.

## 0.6.45 - 07.11.2026

- Finish image requests after one finite batch, without sending the result back into the model/tool loop.
- Add 1, 2 and 4 image buttons directly beside the composer image size controls. Default: one image. Preserve the count in sent, queued and edited messages and history chips.
- Generate images serially; stop on failure or cancellation and keep completed images. Validate counts on the server.
- Keep completed image thumbnails in a vertical strip left of the live image. Reset progress and preview for each new image; ignore stale image load callbacks.
- Add regression coverage for repeated model requests, batch limits, partial failure, cancellation and composer round trips.

## 0.6.44 - 07.11.2026

Planänderung des Betreibers nach einem Referenzbild: kleine Copyright-Zeile links unten, das neue Quantum-Wasserzeichen rechts unten. Das alte Studio-Logo erscheint nicht mehr in erzeugten Bildern.

- **Copyright links unten:** `© [Jahr] Quantum CoreAI` statt `Erzeugt von TCI: Mara©` oder einer großen Credit-Zeile. Das Jahr wird beim Erzeugen aus der Serverzeit ermittelt; die kleine Rajdhani-Schrift ist weiß mit dezentem Schatten.
- **Neues Logo rechts unten:** `images/watermark_logo.png` (vom Betreiber in `main` hochgeladen), auf 12 % der Bildbreite verkleinert und bei 50 % Deckkraft in das fertige PNG eingebrannt. Die bereits vorhandene PNG-Transparenz wird beim Skalieren und Einblenden erhalten; eine farbbasierte Entfernung vermeintlich dunkler Hintergrundpixel findet nicht statt. Die andere Studio-Logo-Datei bleibt für die Oberflächen erhalten.
- **Getrennte Ecken:** Copyright und Logo berühren sich nicht. Das restliche Bild sowie die Größe 512 × 512 / 1024 × 1024 bleiben erhalten. Die Bildtests prüfen das dynamische Jahr, beide Bereiche, die transparente Darstellung ohne farbbasierte Entfernung der Leiterbahnen, die Bildgröße und die fehlende Verwendung des alten Studio-Logos.
- Keine Änderungen an Cores, Modelfile, Bildmodell, Datenbankschema, Installer oder Warteschlange. Für den vollständigen Image-Selbsttest und die Preflights ist die dafür eingerichtete Testumgebung erforderlich.

## 0.6.43 - 07.11.2026

Wunsch des Betreibers (Screenshots einer anderen Chat-KI): Der Anhang-Knopf soll ein "+" mit Menue werden, mit Fotos und Kamera, Dateien, Bild erstellen sowie Websuche und Recherche; Konnektoren sollen vorbereitet werden, da sie Teil der Roadmap sind, und Deep Research ist ebenfalls geplant.

- **+ Menue im Eingabefeld:** Die Bueroklammer ist jetzt ein "+". Es oeffnet ein Menue mit drei Bereichen. **Anhaengen:** Fotos (nur Bilder), Kamera (nur auf Geraeten mit Kamera, oeffnet die Rueckkamera) und Dateien (wie bisher bis zu zehn je Nachricht). **Werkzeuge:** Bild erstellen, Websuche, Recherche. **Konnektoren:** vorbereitet. Bedienbar mit Maus, Tastatur (Enter, Pfeiltasten, Escape) und am Handy als Blatt vom unteren Rand.
- **Werkzeug als Chip:** Ein gewaehltes Werkzeug steht als Chip ueber dem Text, bei "Bild erstellen" mit **Normal** (512 × 512) oder **Groß** (1024 × 1024), und laesst sich mit × entfernen. Beim Senden wird es zu einer kurzen Marke vor der Nachricht (`[[bild]]`, `[[bild:gross]]`, `[[websuche]]`, `[[recherche]]`); in der eigenen Blase erscheint sie wieder als Chip, auch nach dem Neuladen, beim Bearbeiten und in vorgemerkten Nachrichten. Mit nur einem Anhang (etwa einer Stimmsequenz) gilt das Werkzeug ebenfalls.
- **Mara folgt der Wahl:** Der Server nimmt die Marke aus dem Text und gibt Mara eine klare Anweisung (malen, suchen, recherchieren). Antwortet sie trotzdem ohne den passenden Marker, startet der Schritt mit den Worten der Person. Ist das Werkzeug fuer das Konto gesperrt, wird nichts erzwungen; Mara sagt es freundlich. Im Verlauf, im Chat-Titel, im .md-Archiv und in der Zusammenfassung steht keine rohe Marke (im Archiv "(Bild erstellen) ...").
- **Ehrlich ausgegraut:** Neuer Endpunkt `api/composer_tools.php` sagt, was das Konto nutzen darf (dieselben Schalter wie Maras Arbeitsschleife). Gesperrte Werkzeuge bleiben sichtbar, ausgegraut, mit Grund ("Für Gäste nicht verfügbar", "Für dein Konto gerade nicht freigegeben"). **Deep Research** und **Konnektoren** stehen als "In Vorbereitung" im Menue und tun noch nichts; Erweiterungen koennen spaeter ihren Konnektor anmelden (`CoreAIComposerMenu.registerConnector`, Roadmap P14). Sind zehn Anhaenge gewaehlt, werden nur Fotos, Kamera und Dateien grau, die Werkzeuge bleiben.
- Legende am Eingabefeld: "+" statt "Bueroklammer". README beschreibt das Menue als aktuellen Stand; ROADMAP nennt Deep Research (P15) und Konnektoren (P14).
- Tests: neu `composer-intent-selftest.php` (Marken nur am Anfang, Anweisung, Absicherung mit den Worten der Person, Antwort fuer Konten und Gaeste, Archiv mit SQLite, Verdrahtung) und `composer-menu-ui-selftest.cjs` (Chromium: Menue per Klick, Enter, Escape, Klick daneben und Pfeiltasten, Dateiauswahl mit den richtigen Typen, gesperrte Werkzeuge mit Grund, "In Vorbereitung", Chip mit Normal/Groß, Marke einmal vorne, Bearbeiten, volle Anhaenge, angemeldeter Konnektor, hell und dunkel, Handy-Blatt; Bildschirmfotos angesehen). `voice-input-ui-selftest.cjs` um den neuen Platzhalter ergaenzt, `image-gen-selftest.php` prueft die erweiterten Zeilen in Chat und Stream wortwoertlich. Beide Preflights.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, Bilddienst oder Warteschlange. Nach dem Update ist nur ein Neuladen der Seite noetig (nginx-Vorlage um `composer_tools` ergaenzt, wird beim Update neu geschrieben).

## 0.6.42 - 07.11.2026

Wunsch des Betreibers: in der Bildkarte den echten optischen Fortschritt sehen, also wie das Bild Stueck fuer Stueck entsteht; die Punkte und der Effekt sollen dabei ueber dem Bild bleiben, bis es fertig ist.

- **Vorschau je Schritt:** stable-diffusion.cpp auf unserem festen Stand kann nach jedem Rechenschritt eine Vorschau schreiben (`--preview proj`). Dabei werden die Zwischendaten direkt in Farben umgerechnet, ohne zusaetzliches Dekodieren; fuer FLUX.2-klein ist das eingebaut. Bei 512 × 512 entsteht nach jedem der 4 Schritte ein 64 × 64 Pixel grosses Bild des aktuellen Stands, erst grob, dann immer klarer. Der Bilddienst schaltet das ein, wenn sein sd-cli es kann (`--help` nennt `--preview-path`), zaehlt die Vorschauen und liefert die neueste aus (`GET /jobs/ID/preview`); nach dem Auftrag wird sie geloescht. `COREAI_IMAGE_PREVIEW=0` schaltet es ab.
- **Ins Raster:** PHP holt jede neue Vorschau einmal ab, verkleinert sie auf hoechstens 64 Pixel und schickt sie als kleines PNG ueber den Live-Stream nur an diese Anfrage (`image_preview`). In der Karte liegt das weiche Zwischenbild unter den Punkten, jeder Punkt nimmt die Farbe seiner Stelle an, und der naechste Schritt blendet weich ueber. Die Punkte und ihr wandernder Lichtfleck bleiben obenauf, bis das Bild fertig ist; dann blendet das scharfe Bild auf.
- Mit "weniger Bewegung" steht das Raster still und die Prozentanzeige springt nur bei echten Ereignissen.
- Kein Umbau des Bilddienstes noetig: Der Container bleibt gleich, nur `tools/image/image_service.py` ist neu und laedt nach dem Update von selbst neu.
- Tests: `image-service-selftest.py` (Vorschau nach jedem Schritt, waehrend des Auftrags abrufbar, danach weg, abschaltbar), `image-gen-selftest.php` (jede neue Vorschau einmal, keine nach dem Auftrag, Verkleinern auf 64), `image-progress-ui-selftest.cjs` (Punkte nehmen die Farben der Vorschau an, naechster Schritt blendet ueber, nur PNG-Daten, Bildschirmfoto angesehen).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.41 - 07.11.2026

Wunsch des Betreibers (Screenshots einer anderen Bild-KI): Waehrend ein Bild entsteht, soll man den Vorgang sehen, mit einer Flaeche, einer wechselnden Stufe und einer Prozentanzeige.

- **Bildkarte im Chat:** Sobald Mara malt, steht in ihrer Live-Antwort eine quadratische Karte im CoreAI-Stil: ein Punkteraster in CoreAI-Blau mit einem wandernden Lichtfleck, darueber die Stufe ("Bild wird vorbereitet", "Beschreibung wird gelesen", "Erste Skizze entsteht", "Die Szene nimmt Gestalt an", "Details werden verfeinert", "Letzter Feinschliff", "Fast fertig", "Fertig") und unten rechts die Prozentanzeige. Die Karte ersetzt waehrenddessen die Tipp-Punkte.
- **Echter Fortschritt:** Die Prozente folgen den Ereignissen des Bilddienstes (Laden, Schritt 1 bis 4, Dekodieren). Zwischen zwei Ereignissen laufen sie weich weiter, nach den gemessenen Zeiten (512: etwa 13,5 s je Schritt, 1024: etwa 46 s), aber nie ueber das Ende der erreichten Stufe hinaus und nie zurueck; ein verspaetetes aelteres Ereignis aendert nichts.
- **Das Bild blendet auf:** Ist das Bild fertig, erscheint es direkt in der Karte (ueber `console_media.php`, nur fuer den Besitzer), waehrend Mara ihren Text schreibt; danach zeigt die gespeicherte Antwort es wie gewohnt mit "Herunterladen". Scheitert das Bild, sagt die Karte "Kein Bild entstanden".
- **Barrierearm:** Mit "weniger Bewegung" im System steht das Raster still; die Stufe wird vorgelesen (role status). Auf dem Handy ohne seitliches Scrollen.
- Technisch: Die Fortschrittsereignisse tragen Phase, Schritte und Bildbreite, "Bild erzeugt" die Bild-ID (`coreui_image_progress_meta`, Arbeitsspeicher-Felder `steps`, `image_px`, `image_uuid`). Neues Modul `js/coreui-image-progress.js`.
- Tests: neu `image-progress-ui-selftest.cjs` (Chromium: Ereignisse, Stufentexte, Prozentbereiche, nie zurueck, Karte statt Tipp-Punkte, bewegte und bei weniger Bewegung stehende Punkte, Bild blendet auf, Fehler, wieder aufgebaute Zeile, Handybreite, Verdrahtung), `image-gen-selftest.php` (Fortschrittsdaten). Beide Preflights.
- Keine Aenderung an Cores, Modelfile, Bilddienst, Datenbankschema oder Warteschlange.

## 0.6.40 - 07.11.2026

Rueckmeldung des Betreibers zu 0.6.39: Geschrieben klappt es ("Katze im Schnee" mit Bild und Wasserzeichen). Nach der Stimmsequenz "Und jetzt mal eine Wildkatze im Wald" kam aber kein Bild, sondern nur Text mit "*(Hier erscheint das Bild der Wildkatze im Wald) (Von dir erzeugtes Bild (512 × 512): ...)". Auch unter dem Katzenbild stand "*(Hier erscheint das Bild der Katze im Schnee)".

- **Bilder nach Stimmsequenzen:** Nach einer Stimmsequenz bot Mara nur Websuche, Browser und Archiv an; das Bild-Werkzeug fehlte dort, und der Marker waere beim Aufraeumen der Antwort beschaedigt worden. Jetzt nennt ihr Auftrag nach einer Stimmsequenz auch `[BILD: ...]` (gross nur auf Wunsch), der Marker bleibt ganz, und das Bild entsteht wie nach einer geschriebenen Nachricht.
- **Bildliste im Verlauf:** Die Notiz "(Von dir erzeugtes Bild ...)" stand bisher hinter Maras alter Antwort; sie hielt sie fuer ein Antwortformat und schrieb sie ab, statt zu malen. Die gemalten Bilder stehen jetzt als eigener Block nach dem Gespraech ("Bilder, die du in diesem Chat schon gemalt hast", hoechstens fuenf) mit dem Satz, dass ein neues Bild nur mit dem Marker entsteht.
- **Keine Platzhalter:** Maras Hinweis und ihr Ergebnistext sagen, dass das Bild von selbst an der Antwort haengt und kein "(Hier erscheint das Bild)" dazugehoert. Eine solche Platzhalterzeile in Klammern und eine abgeschriebene Bildnotiz werden aus jeder Antwort entfernt, auch aus Maras alten Zeilen im Verlauf. Ein normaler Satz wie "Hier ist dein Bild!" bleibt.
- Tests: `image-gen-selftest.php` (Block statt Zeile, hoechstens fuenf, Platzhalter und abgeschriebene Notiz aus den Screenshots entfernt, normale Saetze bleiben, Werkzeug nach Stimmsequenzen), `voice-input-selftest.php` (Bild im Auftrag nach einer Stimmsequenz, Marker bleibt ganz, Werkzeugliste wortwoertlich nachgezogen).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.39 - 07.11.2026

P20.5, Schritte B und C: Mara malt Bilder im Chat. Der Bildtest auf dem Server (Lauf 20261107-121303) brachte 8 von 8 Bildern; beide Kandidaten sahen gut aus, "CoreAI" stand bei beiden lesbar auf der Kreidetafel. FLUX.2-klein 4B brauchte fuer 512 × 512 etwa 63 s (Z-Image-Turbo 128 s) und fuer 1024 × 1024 etwa 211 s (Z-Image-Turbo 606 s), bei 9,4 bzw. 14,4 GB RAM. Entscheidung des Betreibers: FLUX.2-klein 4B, Standard 512 × 512, gross nur auf Wunsch.

- **Bilddienst (Schritt B):** eigener Container `image` (Compose-Profil wie Eve) mit stable-diffusion.cpp auf dem festen Stand des Bildtests, auf dem Server fuer genau diese CPU gebaut, nur 127.0.0.1, uid 33, nur lesbar bis auf seine Gewichte, 20 GB Speichergrenze. Register `config/image/mara-image.json`: FLUX.2-klein 4B Q8_0, Qwen3-4B Q8_0 und der VAE, jede Datei mit Revision und SHA-256 aus dem Bildtest auf dem Server (Lock-Datei des Betreibers, dort gleich dem SHA-256 von Hugging Face); ohne festgelegte Werte startet der Dienst nicht. Fehlende Gewichte laedt er selbst in dieser Revision (mit Fortsetzung), prueft jede Datei und merkt sich die Pruefung; die rund 9 GB aus dem Bildtest uebernimmt der Installer per Hardlink, statt sie neu zu laden. Ein Bild zur Zeit, feste Argumente fuer sd-cli (die Beschreibung ist ein Argument, nie Shell-Text), echter Fortschritt aus der Ausgabe von sd-cli (Laden, Schritt 1 bis 4, Dekodieren), Abbruch, Zeitlimit (300 s bzw. 720 s) und eine Pruefung des freien Arbeitsspeichers vor dem Start. Nach einem Update startet der Dienst mit dem neuen Code neu, sobald kein Bild mehr laeuft.
- **Warteschlange:** Ein Bild belegt Maras serielle Warteschlange wie eine Core-Anfrage, es laeuft also nie ein Core gleichzeitig. Weil ein Bild 1 bis 4 Minuten dauert, warten Anfragen dahinter laenger statt nach 90 Sekunden aufzugeben (hoechstens 14 Minuten insgesamt); die Reihenfolge bleibt erhalten. Hinter einer normalen Anfrage gilt die bisherige Grenze.
- **Werkzeug im Chat (Schritt C):** Moechte jemand ein Bild, antwortet Mara mit `[BILD: Beschreibung auf Englisch]` (512 × 512) oder, nur auf ausdruecklichen Wunsch, `[BILD GROSS: ...]` (1024 × 1024). Das ist ein Schritt ihrer Arbeitsschleife: Der Arbeitsweg zeigt "Ich male: ..." und live den Fortschritt ("Ich male · Schritt 2 von 4"), danach sagt Mara kurz, dass das Bild da ist, ohne Einzelheiten zu erfinden. Scheitert es, sagt sie offen warum (Gewichte laden noch mit Prozent, Dienst nicht bereit, zu wenig Speicher, Zeitlimit, Abbruch).
- **Das Bild im Chat:** Es haengt an Maras Antwort, erscheint sofort und nach dem Neuladen, oeffnet sich beim Antippen gross und hat darunter einen Link "Herunterladen". Jedes Bild traegt das Studio-Logo (das freigegebene Original aus `images/`) und buendig darunter in Weiss "Erzeugt von TCI: Mara©" (Rajdhani Bold, so breit wie das Logo), zusammen klein unten rechts mit 50 % Deckkraft, direkt im Bild und damit auch in der heruntergeladenen Datei (Wunsch des Betreibers). Bei 512 × 512 ist das Zeichen mindestens 120 Pixel breit, damit die Zeile lesbar bleibt. Es liegt privat beim Konto (`var/console_media/images`, nur ueber `console_media.php` fuer den Besitzer), wird mit seinem Chat oder Konto geloescht, und eine kleine Beschreibungsdatei daneben haelt Beschreibung, Groesse, Seed und Zeit fest. Im Verlauf weiss Mara, was sie gemalt hat.
- **Rechte:** Gaeste malen nie. Admin Core > Betrieb hat den Schalter "BILDER ERZEUGEN" fuer alle, Admin Core > Benutzer pro Konto "Bilder" (Migration 026, Spalte `tool_image`).
- **Installation:** `COREUI_INSTALL_IMAGE` (Standard an ab 32 GB RAM). Der erste Bau dauert 10 bis 20 Minuten; das Update-Fenster sagt das an. Ordner `var/image-models`.
- Tests: neu `image-service-selftest.py` (Register, Fortschritt, Gewichte gegen ein nachgebautes Hugging Face mit festem SHA-256, Dienst mit nachgebautem sd-cli: Argumente, Schritte, ein Auftrag zur Zeit, Abbruch, Zeitlimit, Fehler, Speicher; Uebernahme aus dem Bildtest; Compose, Installer), `image-gen-selftest.php` (Marker, Arbeitsschritt, Hinweis, Speichern, Abbruch, Verlauf, Anhaenge, Loeschen, Schalter; mit Testdatenbank: eine Anfrage mit 1 s Grenze wartet hinter einem Bild und laeuft danach), `image-chat-ui-selftest.cjs` (Bild im Browser, Handybreite). Angepasst: `skills-selftest.php`, `user-policy-selftest.php`, `settings-tabs-ui-selftest.cjs` (das neue Werkzeug in den wortwoertlichen Listen). Beide Preflights.
- Keine Aenderung an Cores, Modelfile oder Eve.

## 0.6.38 - 07.11.2026

Rueckmeldung des Betreibers zum ersten Bildtest (Lauf 20261107-101029): Die Karte Bildproben zeigte 0 von 0 Bildern und nur "kein lock". Laut run.log waren die grossen Dateien (Z-Image-Turbo, FLUX.2-klein 4B und beide Qwen3-4B) geladen; beide Gruppen scheiterten erst am kleinen VAE von Comfy-Org mit "Hugging Face meldet 103 Bytes" bzw. "112 Bytes" statt etwa 335 MB.

- **Ursache:** In `tools/image_spike/models.json` standen die VAE-Repositories kleingeschrieben (`Comfy-Org/z_image_turbo`, `Comfy-Org/flux2-klein-4B`). Hugging Face leitet solche Namen auf die eigene Schreibweise weiter. Der Bildtest fragte ohne Umleitung und nahm die Laenge dieser kurzen Weiterleitung fuer die Dateigroesse.
- **Behoben:** Die Repositories stehen jetzt in der Schreibweise von Hugging Face (`Comfy-Org/Z-Image-Turbo`, `Comfy-Org/Flux-2-Klein-4B`; Dateigroessen dort geprueft). Ausserdem folgt der Test einer Weiterleitung innerhalb von Hugging Face (hoechstens 5), bis eine Antwort die Datei selbst nennt; die Groesse kommt bei einer Weiterleitung nur noch aus `X-Linked-Size`, nie aus ihrer eigenen kurzen Antwort.
- **Ladefehler sichtbar:** Scheitert das Laden, steht der Grund in `var/image-spike/models/fetch-error-GRUPPE.json`; Bericht und Admin Core > Betrieb > Bildproben zeigen "Laden fehlgeschlagen: ..." statt nur "kein lock". Ein spaeteres erfolgreiches Laden entfernt den alten Grund.
- Bereits geladene Dateien werden wiederverwendet (gleiche Groesse, SHA-256 geprueft); der Container muss nicht neu gebaut werden.
- Tests: `image-spike-selftest.py` (das nachgebaute Hugging Face leitet einen kleingeschriebenen Namen mit 307 und 103 Bytes um, wie beim Betreiber; eine endlose Weiterleitung bricht ab und ihr Grund erscheint statt "kein lock"; ein spaeteres Laden raeumt ihn weg). Gegenprobe: mit dem run.py von 0.6.37 scheitert der neue Test mit genau der Meldung vom Server.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.37 - 07.11.2026

P20.5, Schritt A: der Bildtest. Nach dem Bild-Technikplan kommt vor dem Einbau ein Test auf dem echten Server: kann seine CPU Bilder erzeugen, wie schnell und mit wie viel Arbeitsspeicher. Recherche vom 07.11.2026: Ollamas Bildfunktion lief nur auf macOS und ist laut Bericht von Anfang November wieder entfernt; stable-diffusion.cpp kann inzwischen kleinere Modelle als FLUX.1-schnell. Entscheidung des Betreibers: Z-Image-Turbo und FLUX.2-klein 4B, beide Apache 2.0.

- **`scripts/image-spike.sh`** (wie der Stimmtest): baut stable-diffusion.cpp auf dem festen Release-Stand `master-1046-d308544` in einem Container fuer genau die CPU des Servers (`-march=native`, AVX-512 wenn vorhanden; nur das ggml-Untermodul, keine CUDA-, WebP- oder WebM-Teile), laedt die Gewichte mit Netz und misst ohne Netz, mit Speichergrenze, ohne Rechte im Container und mit nur lesbaren Gewichten. Optionen: `--groups`, `--threads`, `--full`, `--skip-build`, `--refetch`, `--keep`, `--dry-run`.
- **Gewichte (etwa 20 GB):** Z-Image-Turbo Q8_0, FLUX.2-klein 4B Q8_0 (beide GGUF von leejet), Qwen3-4B als Textverstaendnis (Q8_0 von unsloth) und die beiden VAEs (Comfy-Org). Jede Datei wird beim ersten Laden mit Repository, Commit und SHA-256 registriert und mit dem SHA-256 von Hugging Face verglichen (bei Abweichung geloescht); ein abgebrochener Download wird fortgesetzt; vor jedem Lauf wird jede Datei gegen ihren Eintrag geprueft.
- **Messung:** drei Prompts (Foto, Schrift, Illustration) mit festem Seed in 512 × 512, der erste auch in 1024 × 1024 (`--full`: alle). Je Bild: Gesamtzeit, Laden, Textverstaendnis, Rechenschritte, Dekodieren (aus der Ausgabe von stable-diffusion.cpp) und der hoechste Arbeitsspeicher genau dieses Aufrufs. Bericht: `var/image-spike/runs/ZEITSTEMPEL/report.md` und `report.json`.
- **Admin Core > Betrieb > Bildproben** (nur Inhaber): je Modell die Bilder (antippen oeffnet sie gross), Zeiten je Groesse, RAM, Laden und Lizenz; dazu Prompts mit Seeds, die registrierten Dateien mit Revision und SHA-256 und der Server. Ein Bild wird nur ausgeliefert, wenn sein Lauf es als erzeugt fuehrt und es wirklich ein PNG in diesem Lauf ist.
- **Bildgenerierung im Chat gibt es noch nicht;** sie folgt nach der Modellwahl mit den echten Zahlen (Schritte B und C des Bildplans).
- Tests: neu `image-spike-selftest.py` (Register und Lizenzen, Commit wie im Dockerfile, Zeitangaben, PNG-Groesse; Laden gegen ein nachgebautes Hugging Face mit Umleitung, Commit, SHA-256, fortgesetztem Download und falschem SHA-256; Lock-Pruefung mit veraenderter Datei; Lauf mit nachgebautem sd-cli: genau die Argumente, Bildgroesse, Zeiten, Spitzen-RAM, Fehler, falsche Groesse, fehlende Gewichte; Bericht; Trockenlauf des Skripts) und `image-spike-store-selftest.php` (Laeufe, oeffentliche Form, nur gelistete echte PNGs aus ihrem Lauf, kein Weg nach draussen, nur Inhaber, Karte). Beide Preflights. stable-diffusion.cpp auf dem festen Stand hier mit `-march=native` gebaut, alle Aufrufparameter des Tests in seiner Hilfe geprueft. Bildschirmfotos der Karte (Handy Nacht, Desktop Tag) angesehen.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.36 - 07.11.2026

Rueckmeldung des Betreibers zu 0.6.35: Mara hat bei zwei Handyvideos Bild und Ton richtig erkannt und den englischen Satz korrekt uebersetzt ("alle angaben von mara sind korrekt"). Auf den Screenshots fehlte aber die angekuendigte Zeile "Mitschrift:" unter den Videos.

- **Ursache:** Die Seite fragt die Mitschrift ab, sobald das Video im Chat erscheint. Zu diesem Zeitpunkt schreibt der Core sie gerade erst. Fuer Videos antwortete der Server in 0.6.35 dann sofort "keine Mitschrift", und die Seite merkte sich das, ohne erneut zu fragen. Erst nach einem Neuladen waere die Zeile erschienen.
- **Behoben:** Ein frisches Video zeigt wie eine Stimmsequenz "Mitschrift folgt …", die Seite fragt alle paar Sekunden erneut, und die Zeile erscheint, sobald die Mitschrift fertig ist. Damit das Nachfragen endet, schreibt der Server fuer jedes Video einen Endstand: die Mitschrift, "still" (die Zeile sagt "Keine gesprochenen Worte."), "keine" bei einem Video ohne Tonspur oder mit einem Core ohne Audioeingabe (keine Zeile) oder "fehlgeschlagen", wenn das Mitschreiben scheitert (keine Zeile; Mara hoert den Ton trotzdem). Eine einmal geschriebene Mitschrift bleibt auch, wenn spaeter ein Core ohne Audio gewaehlt ist.
- Tests: `voice-input-selftest.php` (Endstaende "none", "silent", "failed", vorhandene Mitschrift bleibt; Endpunkt fragt frische Videos erneut), `voice-input-ui-selftest.cjs` (Video erscheint mit "Mitschrift folgt …", danach die Mitschrift).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.35 - 07.11.2026

P20.2: Videos hoeren. Bisher sah Mara ein Video nur als Einzelbilder und bekam "Ton hast du nicht" gesagt. Jetzt hoert sie die Tonspur mit, wie im Sprachplan festgelegt: ffmpeg trennt den Ton, teilt ihn in Abschnitte von hoechstens 60 Sekunden, und Bilder und Ton gehen gemeinsam in dieselbe Anfrage, mit Zeitmarken.

- **Ton zum Bild:** Hat ein Video eine Tonspur und hoert der gewaehlte Core Audio (angemeldete Konten, keine Gaeste), wird der Ton wie eine Audiodatei aufbereitet: WAV mit 16 kHz, Mono, 16 Bit, Teile von hoechstens 60 s, innerhalb desselben Audio-Budgets des Kontextfensters (hoechstens 40 Prozent, bis 10 Minuten). Die WAVs liegen im selben Medienfeld direkt nach den Einzelbildern.
- **Mitschrift zuerst:** Wie bei Stimmsequenzen und Audiodateien schreibt der Core vorher mit, was gesprochen wird (mit den Begriffen aus dem KI-Profil). Die Mitschrift steht als Anker in Maras Auftrag ("im Zweifel gilt der Ton"), unter dem Video im Chat und im Verlauf ("Ton des Videos ..."). Der Arbeitsweg zeigt den neuen Schritt "Ich schreibe den Ton des Videos mit".
- **Maras Auftrag:** Sie hoert die Tonspur nach den Einzelbildern, bei mehreren Teilen mit deren Startzeiten, bezieht Sprache, Musik und Geraeusche ein, soweit sie sie wirklich hoert, und erfindet keinen Ton. Ohne gesprochene Worte heisst es, dass vielleicht nur Musik oder Geraeusch zu hoeren ist. Ein gekuerzter Ton wird offen genannt. Wie bei Audio ohne Denken und ohne Skill-Dokumente davor; behauptet der Core, es gebe keinen Ton, wird einmal wiederholt.
- **Ehrlich ohne Ton:** Video ohne Tonspur ("Das Video hat keine Tonspur."), stille Tonspur ("Die Tonspur ist still"), Core ohne Audioeingabe (sagt es, wenn es um den Ton geht) und Gaeste (wie bisher "Ton hast du nicht.") bekommen die Einzelbilder und den passenden Hinweis.
- **Aufraeumen:** Die WAVs der Tonspur werden nach dem Aufruf entfernt, wie Einzelbilder und Audioteile.
- **README:** Live-Gespraech und Video-Ton stehen nicht mehr als "geplant" da (beides ist umgesetzt); geplant bleibt die waehlbare englische Oberflaeche.
- Tests: `voice-input-selftest.php` (Tonspur erkannt oder nicht; Video mit Ton: Einzelbilder, dann eine WAV im Medienfeld, gueltig fuer Gemma, vorher genau diese WAV mitgeschrieben, Arbeitsweg, Mitschrift gespeichert; Auftrag mit Mitschrift, Teilen, Kuerzung, ohne Worte; Video ohne Tonspur, stille Tonspur, Core ohne Audio, Gast; keine WAVs uebrig; Verlauf; Verdrahtung in Chat, Endpunkt und Oberflaeche), `voice-input-ui-selftest.cjs` (Mitschrift-Zeile direkt unter dem Video).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.34 - 06.11.2026

Wunsch des Betreibers nach dem gelungenen Live-Test: In der Core-Liste sollen Audio-Cores rechts, links neben dem Haken, ein Lautsprecher-Symbol und ein Symbol fuer das Live-Gespraech tragen; der Live-Knopf soll leicht pulsieren, damit er auffaellt, aber nur als Live-Knopf, nie als Senden-Taste. Die Wahl des Live-Cores bleibt unveraendert (Wunsch des Betreibers).

- **Symbole in der Core-Liste:** Ein Lautsprecher zeigt, dass ein Core Audioeingabe hat (Stimmsequenzen und Audiodateien), die Wellen des Live-Knopfs, dass das Live-Gespraech auf ihm laufen kann (ein lokaler Core mit Audioeingabe). Beide sitzen rechts vor dem Haken, mit Beschriftung fuer Bildschirmleser und als Hinweis beim Darueberfahren. Die Haken-Spalte hat eine feste Breite, damit die Symbole untereinander stehen.
- **Woher CoreAI das weiss:** `api/models.php` fragt Ollama je lokalem Core nach seinen Faehigkeiten (`/api/show`, Feld `capabilities`) und liefert `audio` und `live` mit. Cloud-Cores werden nicht gefragt. Antwortet Ollama fuer einen Core nicht, bleiben die uebrigen unbekannt (kein Symbol), damit die Liste nie auf ein langsames Ollama wartet.
- **Live-Knopf pulsiert:** Das Wellen-Symbol wird sanft heller und etwas groesser mit leichtem Leuchten (2,4 s). Nur solange der Knopf der Live-Knopf ist; die Senden-Taste pulsiert nie. Wer im System reduzierte Bewegung eingestellt hat, sieht kein Pulsieren.
- Tests: `core-tiers-selftest.php` (Audio und Live je Core, Cloud nicht gefragt, Abbruch ohne Warten), `thinking-switch-ui-selftest.cjs` (Symbole und Beschriftung in den Zeilen, keine bei Cloud und Cores ohne Audio, Haken an seinem Platz), `voice-live-ui-selftest.cjs` (Live-Knopf pulsiert, Senden nicht, keine Bewegung bei reduzierter Bewegung). Bildschirmfotos der Core-Liste in Nacht und Tag angesehen.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.33 - 06.11.2026

Rueckmeldung des Betreibers zu 0.6.32: "die Geschwindigkeit ist top", aber Mara verstand Unsinn. "Hallo" wurde zu "Hallo Bergisch Gladbach", "ich hab nur hallo gesagt" zu "Ich bin Anfaenger. Ich habe nur hallo gesagt.", "na dann" zu "Schopner danke gesagt." Dazu die Messwerte aus `logs/stu_error.log`.

- **Mara Normal schreibt wieder mit:** Die Messwerte zeigen, dass Mara Schnell keine Zeit spart. Mitschrift 1,5 bis 2,2 s (mit Mara Normal in 0.6.31: 2,0 und 2,2 s), Antwort bis zum ersten Satz danach 0,8 bis 2,2 s (0.6.31: 0,8 und 1,3 s). Die Annahme aus 0.6.32 war falsch: `prompt_eval_count` zaehlt bei Ollama den ganzen Prompt, auch was im Zwischenspeicher lag (ein Vorwaermen mit 1.081 Tokens dauerte 0,3 s). Die 5,9 s der Live-Probe kamen vermutlich von der Aufnahme in Maras eigenem Aufruf, die es seit 0.6.31 nicht mehr gibt. Mara Schnell hoerte kurze Saetze aber deutlich schlechter. Darum schreibt im Live-Gespraech wieder der Live-Core mit; Mara Schnell wird dafuer nicht mehr geladen (das Oeffnen dauerte mit beiden Cores 20 s).
- **Schneller bleibt:** Eve ohne Pausen (Teile vorab), 0,7 s Pause bis zum Rundenende und der Live-Knopf im Senden-Platz bleiben wie in 0.6.32.
- **Keine Emojis vorlesen:** Ein einzelnes "😊" erschien als mein Satz und ging an Eve. Emojis werden aus den gesprochenen und angezeigten Saetzen entfernt, ein Satz ohne Buchstaben oder Ziffern entfaellt. In der Chat-Antwort bleiben sie stehen.
- **Ehrliche Messwerte:** Das Protokoll (`coreui_live_turn`, `coreui_live_warm`) nennt jetzt `prompt_tokens` (der ganze Prompt), `prompt_s` (wie lange Ollama wirklich gelesen hat) und `load_s` (Laden des Cores) statt der irrefuehrenden `new_tokens`.
- Tests: `voice-live-selftest.php` (Emojis, Messwerte; ueber HTTP mit Datenbank: Vorwaermen nur mit Mara Normal, Mitschrift durch Mara Normal, obwohl Mara Schnell installiert ist; ein Emoji am Ende der Antwort wird nicht gesprochen, bleibt aber im Chat), `voice-live-ui-selftest.cjs` (Runde ohne Mitschreib-Core, sonst wie 0.6.32).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.32 - 06.11.2026

Rueckmeldung des Betreibers nach dem ersten Live-Gespraech: "die Erkennung von meinem Gesprochenem ist etwas traege" und "Mara macht bei ihren Antworten lange Pausen zwischen den Saetzen oder nach nem Komma". Dazu die Idee: der Senden-Knopf soll der Live-Knopf sein, solange nichts in der Eingabezeile steht. Entscheidung des Betreibers: Mara Schnell schreibt im Live-Gespraech mit.

- **Keine Pausen mehr in Maras Stimme:** Eve teilt einen Satz in Teile (der erste kurz, oft bis zum ersten Komma). Bisher wurde jeder Teil erst berechnet, wenn der vorige zu Ende gespielt war; die Rechenzeit war als Pause zu hoeren, nach dem Komma und zwischen den Saetzen. Jetzt werden alle Teile der Reihe nach vorab geholt, waehrend der vorige spielt (einer nach dem anderen, Eve rechnet ohnehin nur einen zur Zeit). Bei einer Unterbrechung werden die vorab geholten Teile verworfen.
- **Mara Schnell schreibt mit, Mara Normal behaelt ihren Zwischenspeicher:** Ollama haelt je Core nur einen Zwischenspeicher. Schrieb Mara Normal die Runde mit und antwortete danach, musste sie den ganzen Verlauf jedes Mal neu lesen (in der Live-Probe gut 1.100 Tokens, etwa 4 Sekunden). Jetzt schreibt Mara Schnell mit (in der Probe genauso richtig, 1,3 statt 1,7 s), Mara Normal antwortet. Beim Oeffnen laedt CoreAI erst Mara Schnell, dann Mara Normal mit dem Anfang des Gespraechs, und fragt Ollama, ob beide im Arbeitsspeicher sind. Nur dann schreibt Mara Schnell mit; sonst wie bisher Mara Normal, damit nicht in jeder Runde ein Core neu geladen wird. Muss Ollama Mara Normal spaeter entladen oder scheitert Mara Schnell, schreibt ab da wieder Mara Normal (die Runde selbst geht nicht verloren). Mara Schnell muss installiert, fuer das Konto freigegeben und hoerfaehig sein.
- **Kuerzere Pause bis zum Rundenende:** 0,7 statt 0,9 Sekunden Stille beenden die eigene Runde.
- **Live-Knopf im Platz des Senden-Knopfs:** Ist die Eingabezeile leer (kein Text, kein Anhang, keine Bearbeitung), zeigt der grosse Knopf rechts das Wellen-Symbol und startet das Live-Gespraech. Sobald etwas getippt oder angehaengt wird, ist er wieder die Senden-Taste; nach dem Absenden oder Loeschen wieder der Live-Knopf. Das Mikrofon fuer Stimmsequenzen bleibt daneben. Wo das Live-Gespraech nicht geht (Gaeste, Core ohne Audio, ohne HTTPS), bleibt es beim Senden-Knopf.
- **Messbar:** Jede Runde schreibt Mitschreib-Core, Zeit bis zur Mitschrift, Zeit bis zum ersten Satz und neu gelesene Tokens in das Fehlerprotokoll (`logs/stu_error.log`, Typ `coreui_live_turn`), das Vorwaermen ebenso (`coreui_live_warm`).
- Tests: `voice-live-selftest.php` (Mara Schnell als Mitschreiberin: freigegeben, hoerfaehig, nicht der Live-Core; beide im Speicher; ueber HTTP mit Datenbank: Vorwaermen laedt Mara Schnell ohne Prompt und dann Mara Normal, Antwort nennt die Mitschreiberin, ohne Platz fuer beide Mara Normal, Runde mit Mara Schnell und Antwort von Mara Normal, Mara Normal entladen und Mara Schnell gescheitert jeweils mit Hinweis an den Browser), `voice-live-ui-selftest.cjs` (Live-Knopf im Senden-Platz bei leerer Zeile mit der echten Umschaltung aus `console-app.js`, Senden bei Text oder Anhang, nur Leerzeichen zaehlen als leer; zweiter Satz wird geholt, waehrend der erste spielt; Mitschreib-Core geht mit jeder Runde und wechselt auf Hinweis des Servers; Tag und Nacht, Handy).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer, nginx oder Warteschlange.

## 0.6.31 - 06.11.2026

Das Live-Gespraech (P20.4). Grundlage ist die Live-Probe auf dem Server: Nur der zweistufige Weg (erst Mitschrift, dann Antwort) verstand zuverlaessig; Mara Plus hoerte die WAV im eigenen Aufruf gar nicht und brauchte etwa 16 s bis zum ersten Satz, Mara Normal etwa 7 s; der Core las in jeder Runde den ganzen Aufruf neu. Entscheidungen des Betreibers: Mara bekommt die Mitschrift als Text, im Live-Gespraech antwortet immer Mara Normal, der Sprecherwechsel ist freihaendig. Vorbild fuer die Bedienung: die Screenshots des Betreibers (Live-Knopf neben dem Mikrofon, Vollbild).

- **Live-Knopf und Vollbild:** In der Eingabezeile direkt neben dem Mikrofon. Die Vollbild-Ansicht im CoreAI-Stil (Tag und Nacht, Handy) zeigt "Du kannst jetzt sprechen, <Name>", den Core, ein lebendiges Element fuer zuhoeren, nachdenken und sprechen, darunter was ich gehoert habe und meinen aktuellen Satz, unten Stummschalten und Beenden. Der Bildschirm bleibt an. Nur angemeldete Konten, nie Gaeste; mit einem Core ohne Audioeingabe ist der Knopf mit Begruendung gesperrt.
- **Freihaendig:** Eine einfache Sprecherkennung im Browser mit gleitender Rauschschwelle startet die Runde beim Sprechen (mit 0,4 s Vorlauf, damit das erste Wort nicht fehlt) und beendet sie nach 0,9 s Pause. Spricht die Person, waehrend ich rede oder nachdenke, stoppe ich sofort, und das Gesagte wird die naechste Runde.
- **Eine Runde:** Die Aufnahme geht als WAV-Stimmsequenz ueber den normalen Upload an `api/voice_live.php`. Der Core schreibt sie mit (mit den Begriffen aus dem KI-Profil), die Stimmsequenz kommt mit Mitschrift in den Chat, dann antworte ich auf den Text, ohne Denken, ueber die serielle Warteschlange. Die Antwort kommt als Server-Sent Events Satz fuer Satz; Eve liest jeden Satz, sobald er da ist. Meine Antwort wird als normale Chat-Antwort gespeichert, bei einer Unterbrechung das bis dahin Gesagte.
- **Schneller durch den Cache:** Jeder Aufruf beginnt gleich: das Modelfile-SYSTEM des Betreibers bleibt unveraendert (keine eigene Systemnachricht fuer Maras Core), dann eine feste Kontext-Nachricht (Name, Datum, KI-Profil, Gedaechtnis, Regeln fuer gesprochene Antworten), der Verlauf bis zum Start (hoechstens 10 Nachrichten) und danach jede Runde. Beim Oeffnen wird dieser Anfang vorgeladen.
- **Gedaechtnis:** Meine Reflexion ueber die Runden laeuft erst nach dem Gespraech (Beenden), damit keine Runde hinter ihr wartet.
- **Dienste:** nginx gibt `api/voice_live.php` frei (beide Vorlagen), das Tageslimit des Kontos zaehlt jede Runde.
- Tests: neu `voice-live-selftest.php` (Live-Core, Satzschnitt, gesprochene Antwort, fester Anfang, Modelfile-SYSTEM, Verdrahtung; mit `COREUI_SELFTEST_DB=1` zusaetzlich der echte Endpunkt ueber HTTP mit Anmeldung, nachgebautem Core und Datenbank: Status, CSRF, Vorwaermen, zwei Runden als Chat-Nachrichten mit Mitschrift, gleicher Anfang fuer den Cache, Unterbrechen, Eve nicht erreichbar, Gedaechtnis am Ende, alles wieder entfernt) und `voice-live-ui-selftest.cjs` (Chromium mit Fake-Mikrofon: Knopf nach dem Mikrofon, Vollbild, Vorwaermen, Runde als WAV-Stimmsequenz, Saetze in Reihenfolge vorgelesen, Stummschalten, Unterbrechen, Beenden mit Gedaechtnis und Neuladen, Gaeste, Core ohne Audio, kein Chat, Tag und Nacht, Handy). Beide Preflights.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.30 - 06.11.2026

Zurueck zum Live-Gespraech (P20.4). Vor dem Bau wird auf dem Server gemessen, welcher Weg im Gespraech am schnellsten zu Maras erstem gesprochenem Satz fuehrt und dabei zuverlaessig auf die neue Stimmsequenz antwortet.

- **Live-Probe (`scripts/voice-live-check.php`):** nimmt die letzten drei Stimmsequenzen des Inhaber-Kontos als drei Gespraechsrunden, mit dem Verlauf des neuesten Chats und Maras Persona, waermt den Core vor wie spaeter der Gespraechsmodus und spielt drei Wege durch: A zweistufig wie im Chat (Mitschrift mit Googles Vorlage, dann WAV und Mitschrift an Mara), B ein einziger Aufruf, in dem Mara zuerst eine Zeile "Gehoert: ..." schreibt und dann antwortet, C nur die WAV. Ausgegeben werden je Runde die Sekunden bis zum ersten sprechbaren Satz (Eve braucht danach etwa 0,15 s bis zum ersten Ton), die Tokens, die der Core neu lesen musste (wenige heisst: der Cache greift), was gehoert wurde und Maras Antwort. Mit `--cores alle` fuer jeden installierten Core mit Audio-Eingang, `--uuids` fuer bestimmte Aufnahmen, `--ways` fuer einzelne Wege. Ohne Denken, ueber Maras Warteschlange, speichert nichts, raeumt temporaere Dateien auch bei Fehlern weg.
- Sprachplan P20.4 um die Probe und die gewuenschte Bedienung ergaenzt: Live-Knopf neben dem Mikrofon in der Eingabezeile, Vollbild-Ansicht im CoreAI-Stil mit Begruessung, Zustandsanzeige (zuhoeren, nachdenken, sprechen), Stummschalten und Beenden.
- Tests: `voice-input-selftest.php` (erster sprechbarer Satz nach der "Gehoert:"-Zeile, die Zeile als Mitschrift, Verdrahtung). Die Probe lief hier gegen einen nachgebauten, streamenden Core und MariaDB (drei Runden, drei Wege, zwei Cores, wachsender Verlauf, keine Reste).
- Keine Aenderung an Chat, Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.29 - 06.11.2026

Screenshot des Betreibers: Die Antwort der Browser-Recherche zur Wetterfrage stand mit 13:33 unter einer Stimmsequenz von 14:29.

- **Ursache:** Die Datenbank speichert Zeiten mit NOW() in ihrer eigenen Zeitzone, im Container UTC. Der Verlauf schickte sie als "2026-11-06 13:33:10" ohne Zeitzone, und der Browser las das als Ortszeit. Live gesendete Nachrichten stempelt der Browser selbst, deshalb fiel es vor allem bei nachgeladenen Antworten auf (Browser-Recherche, Neuladen des Chats: dort waren alle Zeiten eine Stunde zu frueh).
- **Behoben:** Verlauf (`api/console_messages.php`) und Chatliste schicken Zeiten als ISO 8601 in UTC ("2026-11-06T13:33:10+00:00"), berechnet mit UNIX_TIMESTAMP in derselben Datenbank-Zeitzone, in der NOW() geschrieben hat. Damit stimmt der Zeitpunkt im Container (UTC) und bei einer nativen Installation (Ortszeit); der Browser zeigt ihn in der Ortszeit des Geraets. Die Sortierung der Chatliste vergleicht jetzt ebenfalls gleichartige Zeiten.
- Tests: neu `message-time-selftest.php` (Umrechnung, Verdrahtung; mit Datenbank: Nachricht und Chat mit NOW(), Datenbank-Sitzung in UTC und in +01:00, zurueckgerollt), in beiden Preflights.
- Keine Aenderung an gespeicherten Daten, Datenbankschema, Cores, Modelfile, Installer oder Warteschlange.

## 0.6.28 - 06.11.2026

Preflight-Korrektur nach dem Betreiberlauf von 0.6.27: Der Spracheingabe-Selbsttest scheiterte bei einem Core ohne Audiofaehigkeit an der veralteten Erwartung "keinen Audio-Eingang". Der Laufzeitcode gibt seit der TCI-Sprachueberarbeitung korrekt "Der gewaehlte Core unterstuetzt keine Audioeingabe." aus.

- **Sicherheitspruefung unveraendert:** Der bestehende Test fordert weiterhin eine ausdrueckliche Ablehnung der Audioverarbeitung und kontrolliert, dass keine Audioteile vorbereitet und kein Vision-/Audio-Pfad gestartet werden. Der neue Solltext wird an der konkreten Runtime-Meldung gemessen. Bei Fehlschlag erscheint die tatsaechlich erhaltene Nachricht in der Testdiagnose.
- **Regression:** `scripts/tci-language-selftest.cjs` prueft jetzt auch die Uebereinstimmung von Audio-Sperrmeldung und Spracheingabe-Selbsttest, einschliesslich des verbotenen Audio-Pfades. Technische Dateikennungen und alte Testeingaben bleiben erhalten.
- **Folgepruefung:** Der verbleibende Abschnitt von `scripts/voice-input-selftest.php` wurde auf weitere terminologisch veraltete Textvergleiche kontrolliert; das erwartete "nur Stille" ist weiterhin in der Runtime vorhanden.
- **Versionierung:** 0.6.28 in VERSION, allen sechs HTML-Oberflaechen, JavaScript-Bootstrap mit inhaltbasiertem Cache-Schluessel, README, Changelog, TXT-Archiv, Uebergabe, Branding-Test und Preflight-Kopfzeilen.
- **Unveraendert:** Kein Eingriff in die produktive Audio-/Vision-Verarbeitung, API, Ollama, Modelfile, Datenbank oder Installer.
- **Validierung:** Gezielt isolierte PHP-8.4- und Node-22-Pruefungen des Audio-Sperrfalls bestanden; statischer Vergleich mit Runtime-Quelltext und Versionspruefung vorbereitet. Vollstaendiger Voice-Selbsttest und Server-Preflight sind vor Merge erforderlich, da der lokale Runner nicht ueber den vollstaendigen Checkout samt SQLite verfuegt.

## 0.6.27 - 06.11.2026

Preflight-Folgekorrektur nach dem Betreiberlauf von 0.6.26: Die Spracheingabe pruefte in `scripts/voice-input-selftest.php` noch die historische sichtbare Formulierung "Das ist eine Sprachnachricht", obwohl `api/ember_attachments.php` sie seit 0.6.24 korrekt als "Das ist eine Stimmsequenz" ausgibt.

- **Spracheingabe-Test:** Ausschliesslich den veralteten Solltext in der bestehenden Assertion auf "Das ist eine Stimmsequenz (Laenge etwa 02:30, Minuten:Sekunden)" umgestellt. Alle echten Pruefungen fuer Dauer, drei Teile und Zweiminutenlimit bleiben unveraendert.
- **Regressionsschutz:** `scripts/tci-language-selftest.cjs` prueft zusaetzlich die Uebereinstimmung zwischen dem sichtbaren Audio-Anhangstext und der erwarteten Testformulierung. Technische Dateinamen mit `Sprachnachricht-` bleiben absichtlich unveraendert.
- **Audit:** Alle 88 Testdateien auf einschlaegige alte Sprach-/Core-Formulierungen durchsucht. Weitere Treffer beziehen sich auf historische Eingaben oder weiterhin verwendete technische Dateikennungen; keine pauschale Ersetzung.
- **Versionierung:** 0.6.27 mit `VERSION`, sechs HTML-Seiten, JavaScript-Bootstrap und inhaltbasiertem Cache-Schluessel, README, Changelog/Archiv, Uebergabe, Brandingtest und Preflight-Header synchronisiert.
- **Abgrenzung:** Keine Aenderung an Runtime-PHP, Audio-/Vision-Verarbeitung, Datenbank, Modelfile, Ollama oder Installer.
- **Pruefung:** Zieltext wurde gegen die aktuelle Runtime-Quelle abgeglichen und die PHP-String-Assertion isoliert mit PHP 8.4 geprueft. Vollstaendiger PHP-Selbsttest und Server-Preflight stehen bis zur tatsaechlichen Ausfuehrung aus.

## 0.6.26 - 06.11.2026

Preflight-Hotfix nach der Betreiberpruefung von 0.6.25: Der komplette Testlauf meldete genau zwei Fehler, weil die Textumstellung auf "Stimmsequenz" und Maras Ich-Perspektive in zwei aelteren Test-Erwartungen noch nicht nachvollzogen war.

- **Spracheingabe-Selbsttest:** `scripts/voice-input-selftest.php` prueft weiter, dass die automatische Mitschrift als Anker der aktuellen Nachricht dient und fruehere Nachrichten nicht erneut beantwortet werden. Die beiden Erwartungstexte sind nun "im Zweifel gilt der Audioinhalt" und "Fruehere Stimmsequenzen". Die Testlogik bleibt unveraendert.
- **Bild-/Video-Persona-Selbsttest:** `scripts/vision-persona-selftest.php` prueft weiter die unveraenderten internen Ereigniskennungen und den gemeinsamen Mara-Kontext. Seine sichtbaren Aktivitaetstexte entsprechen jetzt "Ich sehe mir den Anhang an" und "Ich hoere die Stimmsequenz an".
- **Kompatibilitaet:** Keine Aenderung an Core, Ollama, Backend-Logik, Audioformaten, Bild-/Video-Pipeline, Datenbank oder Modelfile. Die korrekt gestarteten Funktionschecks bleiben erhalten.
- **Versionspflege:** 0.6.26 in den sechs HTML-Seiten, Bootstrap, SHA-256-Cache-Fingerprint, README, Changelog/Index/TXT-Archiv, Uebergabe, Branding und Preflight-Kopfzeilen synchronisiert.
- **Tests:** Die beiden Fehler sind durch den Betreiber-Preflight fuer 0.6.25 bestaetigt. Ein vollstaendiger neuer Runtime-/Server-Preflight fuer 0.6.26 muss vor dem Merge und Live-Update ausgefuehrt werden; keine ungeprueften Erfolgsbehauptungen.

## 0.6.25 - 06.11.2026

Hotfix fuer die fehlgeschlagene Installation von 0.6.24: Im Update-Protokoll wurde ein PHP-Syntaxfehler in `api/voice_transcribe.php` gemeldet. Bei der Umstellung auf "Stimmsequenz" fehlte in einer zusammengesetzten Zeichenkette das schliessende einfache Anfuehrungszeichen. Dieselbe Ursache bestand in `api/ember_attachments.php`, waere also beim naechsten Syntaxcheck aufgetaucht.

- **PHP-Quote-Fix:** In beiden Dateinamen-Formatierungen den gueltigen Ausdruck `'Die Audiodatei "' . ... . '"'` beziehungsweise `'Audiodatei "' . ... . '"'` wiederhergestellt. Der Stimmsequenz-Begriff bleibt erhalten; Audioformate, Dateinamen und Datenbank bleiben unveraendert.
- **Voice-Selbsttest:** Die beiden Verlaufserwartungen von "Sprachnachricht" auf "Stimmsequenz" korrigiert. Der bestehende Test prueft ausserdem die formatierte gewoehnliche Audiodatei mit Dateinamen.
- **Merge-Schutz:** `AGENTS.md` und `CLAUDE.md` verlangen bei PHP-Aenderungen einen echten `php -l`-Lauf und passende Offline-Tests vor dem Merge. Ohne PHP-Laufzeit darf ein PR nicht ungeprueft gemergt werden.
- **Bootstrap-Cache-Fix:** Der Fingerprint von `js/console-gate.js` war nach dem Versionswechsel 0.6.23 -> 0.6.24 in den HTML-Seiten veraltet. Fuer 0.6.25 neu berechnet und auf allen fuenf Seiten mit Bootstrap-Script aktualisiert.
- **Versionierung:** Neuer Versionsstand 0.6.25 samt Oberflaechen, Bootstrap, Branding-Test, Changelog-Archiv und Uebergabe gemaess Versionsrichtlinie.
- Lokal geprueft: die beiden betroffenen PHP-Ausdruecke als eigenstaendige PHP-8.4-Syntax- und Formatierungsprobe. Gesamter PHP-Checkout, Preflight, Server-Update und echte Audio-End-to-End-Tests muessen separat ausgefuehrt werden; keine erfolgreichen ungetesteten Ergebnisse behauptet.

## 0.6.24 - 06.11.2026

Mara spricht als eine einheitliche Terran Cognitive Intelligence (TCI). Der Core und die Werkzeuge sind Bestandteile ihrer Verarbeitung, keine weiteren Akteure. In sichtbaren Texten heissen gesprochene Chatnachrichten jetzt Stimmsequenzen.

- **TCI-Ich-Perspektive:** Arbeitsmeldungen zu Core, Audio, Antwortgenerierung, Kontextfenster und Fehlern beschreiben Maras eigene Verarbeitung statt einen separaten Core als Person. Technische Core-Auswahl und Diagnosen bleiben erhalten.
- **Stimmsequenz:** Mikrofonstatus, Wartemeldungen, Begriffshilfen im KI-Profil, automatische Mitschriften und Anhangsbezeichnungen verwenden die neue Terminologie. Die bestehende Dateikennung `Sprachnachricht-...` und gespeicherte Ereignistitel bleiben unveraendert, damit bisherige Dateien/Verlaeufe weiterhin erkannt werden.
- **Sprachliche Korrekturen:** fehlende Artikel und Beugungen bei Core/Cores, altes Eve-Vorleselabel und irrefuehrende Trennung zwischen Mara und Core berichtigt.
- **Regressionsschutz:** `scripts/tci-language-selftest.cjs` prueft sichtbare Texte und unveraenderte Protokollkennungen; beide Preflights enthalten den Test. Bestehende UI-/Voice-Selbsttests wurden an die Bezeichnungen angepasst.
- Kein neues Core-Modell, keine Modelfile- oder Ollama-Parameter-Aenderung, keine Datenbankmigration; englische README bleibt sachliche Installationsanleitung.
- Validierung: lokale Runtime-Selbsttests und Live-Abnahme auf dem Betreiber-Server stehen bis zur Ausfuehrung aus. Kein ZIP-Release oder Live-Deployment wird behauptet.

## 0.6.23 - 06.11.2026

Screenshot des Betreibers nach 0.6.22: Auf eine Sprachnachricht beschrieb Mara "[Bildbeschreibung: Das Bild zeigt eine Nahaufnahme von zwei Haenden, die ein Stueck Brot halten ...]", zum zweiten Mal ein Bild, das nie geschickt wurde. Und Core hoerte "joder, alles glatt" statt "Bergisch Gladbach", obwohl die Aufnahme beim Abspielen im Chat normal klingt.

- **Kein erfundenes Bild mehr:** Sprachnachrichten und Audiodateien reisen im selben Medienfeld wie Bilder. Der Grundauftrag haengte bei jedem Medienanhang "[Bild wurde mitgesendet - beschreibe und kommentiere es als Mara.]" an, also auch bei einer reinen Sprachnachricht, und Mara beschrieb ein Bild. Bei reinen Audio-Anhaengen faellt der Satz jetzt weg; der Auftrag zur Aufnahme sagt, was gekommen ist. Bilder, Videos, PDF-Seiten und Bild plus Sprachnachricht behalten ihn.
- **Hoerprobe fuer den Server (`scripts/voice-hear-check.php`):** nimmt die neueste Sprachnachricht des Inhaber-Kontos (oder `--uuid`, `--file`, `--user`) und laesst sie genau so mitschreiben wie CoreAI, in drei Varianten: A wie bisher ohne Begriffe, B mit den Begriffen aus dem KI-Profil (oder `--terms`), C wie B mit vorher angeglichener Lautstaerke (ffmpeg loudnorm). Fuer den Core des Kontos oder mit `--cores alle` fuer jeden installierten Core mit Audio-Eingang, `--repeat` fuer Wiederholungen. Speichert und aendert nichts, jeder Aufruf wartet in Maras Warteschlange, temporaere Dateien werden auch bei Fehlern entfernt. Damit entscheiden wir anhand der echten Aufnahme, was hilft (Begriffe, Lautstaerke, ein anderer Core), statt zu raten.
- Tests: `voice-input-selftest.php` (kein Bild-Satz bei Audio, Bild plus Audio, Video, Bild ohne Beschreibung, beide Prompt-Bauer; Hoerprobe nutzt dieselben WAVs und Aufrufe). Die Hoerprobe lief hier gegen einen nachgebauten Core und MariaDB (drei Varianten, zwei Cores, Cloud-Core uebersprungen, keine Reste).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.22 - 06.11.2026

Betreiber mit zwei Screenshots: "Es wird alles verstanden, nur Bergisch Gladbach nicht: entweder kommt Berlin oder 'der Tisch ist glatt'. Kriegen wir die Erkennung allgemein nicht genauer hin?" Dazu im Arbeitsweg "Ich fuehre gerade 'Core schreibt die Aufnahme mit (Teil 1 von 1)' aus. Der Abschluss steht noch aus." und als Antwort auf eine gesprochene Wetterfrage nur die Zeile "WEB: Wetter Berchtesgaden heute". Und: "Ich finde das Wetter vom WDR am genauesten."

- **Ursache der Hoerfehler:** Kein schlechter Ton, sondern Eigennamen: Gemma kennt "Bergisch Gladbach" kaum und waehlt ein haeufigeres Wort, das aehnlich klingt. Entscheidung des Betreibers (06.11.2026): eigene Begriffe pro Konto.
- **Namen und Begriffe fuer Sprachnachrichten (KI-Profil):** Ein Feld unter "Antwort und Gedaechtnis", ein Begriff pro Zeile (Orte, Namen, Fachwoerter), hoechstens 40 zu je 60 Zeichen. Gespeichert wird zwei Sekunden nach dem Tippen und beim Verlassen des Feldes; der Server bereinigt die Liste (keine Klammern, Anfuehrungszeichen oder Doppelten). Core bekommt die Liste bei jeder Mitschrift als Schreibhinweis (eine zusaetzliche Zeile in Googles Vorlage, nur wenn Begriffe da sind, mit "nicht einfuegen, wenn nicht gesagt"), Mara in ihrem Auftrag zur Sprachnachricht. Nur angemeldete Konten, nie Gaeste. Neue Spalte `stu_user_voice_settings.vocabulary` (Migration 025, laeuft beim Update automatisch); ohne Migration bleibt das Feld sichtbar, aber gesperrt.
- **Aufnahme:** Der Browser nimmt ohne eigene Rauschunterdrueckung auf (sie kann leise Konsonanten verschlucken, etwa bei "Gladbach" und "glatt"), Echounterdrueckung und Pegelanpassung bleiben, Opus mit festen 64 kbit/s.
- **Arbeitsweg:** Die Mitschrift ist ein Schritt mit Abschluss ("Aufnahme wird mitgeschrieben", dann "Aufnahme mitgeschrieben") statt eines offenen Schritts pro Teil. Aeltere Laeufe lesen sich genauso.
- **Werkzeuge nach Sprachnachrichten:** Mara wollte suchen ("[WEB: ...]"), aber der Audio-Weg fuehrte keine Werkzeuge aus, und die Bereinigung machte aus dem Marker eine sichtbare Zeile. Jetzt kennt Mara bei Sprachnachrichten ihre freigegebenen Werkzeuge (Websuche, Browser-Recherche, Archiv) und ein Marker startet ihre Arbeitsschleife wie bei Text. Die Folgeschritte sind Text-Aufrufe ohne erneutes Audio, die Mitschrift steht fuer die Aufnahme. Ein Marker fuer ein abgeschaltetes Werkzeug steht nie als Antwort da.
- **Live-Wetter:** Eine Wetterfrage im Websuche-Schritt bekommt Live-Daten statt alter Suchtreffer (die Suche lieferte Vorhersagen von Juli und Oktober). Fuer Orte in NRW zuerst die WDR-Wettervorhersage (vom Betreiber bevorzugt), fuer jeden Ort die Live-Daten von Open-Meteo: jetzt, heute, morgen, uebermorgen. Nur wenn keine Quelle antwortet, laeuft die normale Suche. Der WDR deckt nur NRW ab; die freie Open-Meteo-API ist fuer nicht-kommerzielle Nutzung gedacht.
- **WDR-Seite nach der Analyse des Betreibers:** Gelesen wird der Teil von "Prognose fuer NRW" (Tag, elf Regionen mit Max und Min, "Stand:", Vorhersagetext) bis vor "Symbolerklaerungen" und "Weitere Beitraege", ohne Navigation, Suchfeld, Listenansicht und Regenradar; keine CSS-Klassen vorausgesetzt. Eine Vorhersage, deren "Stand:" mehr als 36 Stunden zurueckliegt, gilt nicht als heutiges Wetter (eine Regionsseite trug am 06.11. "Stand: 02.11."). Mara bekommt die naechste der elf WDR-Regionen mit ihren Werten (Bergisch Gladbach: Koeln, etwa 13 km). Die WDR-Seite war aus der Entwicklungsumgebung nicht erreichbar; Pruefbefehl auf dem Server: `php scripts/weather-live-selftest.php --live "Bergisch Gladbach"` im PHP-Container.
- **NRW-Wetter ueber die WDR-Suchmaske (Entscheidung des Betreibers: "fuer NRW-Anfragen am sinnvollsten, fuer alle anderen Orte und Laender wie bisher"):** Eine Wetterfrage zu einem Ort in NRW geht nicht mehr in den schnellen Websuche-Schritt, sondern an die Browser-Recherche: Sie startet auf https://www1.wdr.de/nrw/wetter/wettervorhersage/index.html, gibt den Ort in "PLZ oder Ort suchen" ein und liest die Vorhersage; Mara meldet sich mit dem Ergebnis zurueck (dauert laenger als der schnelle Weg). Das gilt nach getippten und gesprochenen Nachrichten, im ersten und in spaeteren Arbeitsschritten. Alle anderen Orte und Laender bekommen wie bisher sofort die Live-Daten. Ist die Browser-Recherche fuer das Konto nicht freigegeben, bekommt auch NRW den schnellen Weg mit der WDR-Uebersicht. Der Betreiber kann die Umleitung abschalten: `define('STU_EMBER_WEATHER_NRW_BROWSE', false);` in `api/config.local.php` (oder `COREUI_WEATHER_NRW_BROWSE=0`).
- **Browser:** startet an der https-Adresse, die im Auftrag steht (nie an lokalen oder privaten Adressen; der Worker prueft sie zusaetzlich), und gibt sich dann mit dieser einen Seite zufrieden, statt eine zweite Webseite zu verlangen. Mara kann die WDR-Ortssuche auch selbst waehlen, wenn jemand ausdruecklich danach fragt.
- Tests: `voice-input-selftest.php` (Begriffe: Bereinigung, Vorlage, Auftrag, beide Mitschriften mit Begriffen gegen den Stand-in-Core; Werkzeug-Marker bleiben ganz; Arbeitsschleife nach Sprachnachrichten verdrahtet; ein Arbeitsschritt mit Abschluss), `voice-read-selftest.php` (Begriffe auf der Datenbank, zurueckgerollt), neu `voice-terms-ui-selftest.cjs` (KI-Profil, Speichern, Bereinigung, Fehler, Gaeste, ohne Migration, Tag und Nacht, Handy), neu `weather-live-selftest.php` (mit dem Seitenaufbau aus der Analyse: elf Regionen, Stand, Vorhersagetext, nichts danach; alte Vorhersage; naechste Region), `web-search-selftest.php` (Wetter vor der Suche), `work-events-ui-selftest.js` (Mitschrift-Schritt), `agent-loop-selftest.php` (Umleitung im ersten und spaeteren Schritt, Startadresse des Browsers, keine lokalen Adressen), `browse-worker-selftest.py` (eine Quelle bei Startseite).
- Keine Aenderung an Cores, Modelfile, Installer oder Warteschlange. Datenbank: Migration 025.

## 0.6.21 - 06.11.2026

Betreiber: "Mara sagt immer Bergisch Glaeaedbach, als wuerde sie Platt versuchen."

- **Vorlesen:** Eve las "Gladbach" wie das englische "glad", mit langem, gedehntem a. Das Aussprache-Woerterbuch der deutschen Textaufbereitung schreibt es jetzt so, wie es gesprochen wird: "Glattbach", mit Endungen ("Gladbacher" wird "Glattbacher"), dazu "Moenchengladbach". Gespeicherte Vorlese-Audios mit der alten Aussprache werden nicht weiterverwendet, weil die Textaufbereitung Teil ihrer Kennung ist.
- Tests: `tts-spike-selftest.py` mit "Bergisch Gladbach", "Gladbacher Strasse" und "Moenchengladbach".
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.20 - 06.11.2026

Screenshot des Betreibers (erste echte Sprachnachricht): Mara hoert die Aufnahme selbst, die Mitschrift erscheint, das Gedaechtnis speichert. Maras Antwort begann aber mit einer einzelnen eckigen Klammer: "[Hey Rick, vielen Dank fuer die Nachricht! ...", ohne schliessende Klammer.

- **Ursache:** Der Auftrag an Mara nannte jede Aufnahme mit dem Kuerzel "[Angehaengt: Sprachaufnahme, N Sekunden]" (aus dem Medientest P20.0), und Mara ahmte das Format nach. Im Medientest hatte das Kuerzel kaum etwas gebracht (5 von 10 mit, 6 von 10 ohne).
- **Behoben:** Der Auftrag nennt die Aufnahme jetzt in einem normalen Satz ("Eine Sprachnachricht von 31 Sekunden, als Audio."). Zusaetzlich verliert eine Antwort auf eine Aufnahme eine eckige Klammer am Anfang, die nie geschlossen wird, oder eine Klammer um die ganze Antwort. Markdown-Links und geschlossene Notizen am Anfang bleiben.
- Die verhoerten Woerter ("nach Berlin" statt "nen Termin") kommen aus Gemmas eigenem Hoeren: Mitschrift und Maras Antwort verhoerten unabhaengig voneinander dasselbe.

Zweite Runde Screenshots am selben Tag: Auf "Was gibt's denn so bei dir ab?" antwortete Mara wieder zum Termin in Berlin, jede Antwort begann mit "hab die Sprachnachricht gehoert", einmal stand der Kopf der Skill-Anleitungen "[COREAI KERN-SKILLS: ...]" vor der Antwort, einmal ein verwaistes "</blockquote>" am Ende. Die Mitschrift hatte den neuen Satz dagegen richtig gehoert. Entscheidung des Betreibers (06.11.2026): Mara bekommt die WAV und dazu die Mitschrift.

- **Mitschrift vor der Antwort:** Core schreibt die WAVs zuerst mit (Googles Vorlage, ohne Denken, ueber die Warteschlange, eine Wiederholung bei "keine Aufnahme"; im Arbeitsweg "Core schreibt die Aufnahme mit (Teil 1 von 2)"). Mara bekommt dieselben WAVs und die Mitschrift als Anker in ihrem Aufruf, hoert also weiter selbst. Grund: Ihr Aufruf ist lang (Verlauf, Gedaechtnis, Profil), darin ging die kurze neue Aufnahme bei der kleinen Stufe unter; der kurze Mitschrift-Auftrag traf sie. Das deckt sich mit dem Medientest (Aufnahmen direkt in Maras Persona ohne Denken scheiterten bei laengeren Clips, die Vorlage traf 10 von 10). Kosten: etwa 1 bis 3 Sekunden bei kurzen Nachrichten, etwa 18 Sekunden je Minute.
- **Die Mitschrift steht sofort unter der Nachricht** und im Verlauf; die Mitschrift nach der Antwort ueberspringt bereits erledigte Aufnahmen und springt nur ein, wenn die erste scheiterte. Eine Audiodatei, die fuers Kontextfenster gekuerzt wurde, schreibt sie danach vollstaendig (bis 10 Minuten) mit.
- **Auftrag:** Nur die neue Aufnahme zaehlt, fruehere Sprachnachrichten sind beantwortet, keine Ankuendigung "hab die Nachricht gehoert".
- **Kein Skill-Block bei Aufnahmen** (auch nicht in der Fortsetzung langer Antworten); dieser Weg fuehrt keine Werkzeuge aus.
- **Bereinigung der Antwort auf Aufnahmen:** ein reiner Ankuendigungssatz am Anfang ("Hey Rick, ich hab mir die Sprachnachricht angehoert. 😊") und schliessende HTML-Tags am Ende ohne oeffnenden fallen weg. Bleibt sonst nichts, bleibt die Antwort, wie sie ist.
- **Verlauf ohne eckige Klammern:** `Sprachnachricht: "..."` statt `[Sprachnachricht, Mitschrift: ...]`.
- Hinweis: Der falsch verstandene Fakt aus der ersten Sprachnachricht steht in Maras Gedaechtnis und lenkt weiter; er laesst sich unter Einstellungen > Memory mit dem x loeschen.
- Tests: `voice-input-selftest.php` (kein Klammer-Kuerzel im Auftrag, Klammer-Regel mit Gegenbeispielen, Mitschrift vor der Antwort mit Warteschlange und Wiederholung, dieselben WAVs, sofort gespeichert, Wiederverwendung beim Neu-Generieren, gekuerzte Datei nicht gespeichert, Bereinigung, Auftrag, Verdrahtung). Gegen den echten `ember_call_ollama`: bei Aufnahmen kein Skill-Block im Auftrag, bei Text weiterhin.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.19 - 05.11.2026

Betreiber: "Mara sollte selbst entscheiden koennen, was in ihr LTM gehoert, wie bisher auch." Bis 0.6.18 liefen Sprachnachrichten wie Bilder ohne Gedaechtnis-Reflexion (seit 0.5.71 bewusst fuer Bilder, Videos und PDFs, damit fremde Worte in einem Anhang nicht als Fakten ueber den Nutzer gespeichert werden), und der Beziehungswert sah nur eine leere Nachricht.

- **Nach der Mitschrift entscheidet Mara selbst:** Sobald die Mitschrift einer Sprachnachricht im Hintergrund fertig ist, geht der Austausch durch dieselbe Reflexion wie ein Text: das Gesagte (und was dazu getippt wurde) und Maras Antwort. Mara entscheidet wie gewohnt, ob und was ins Langzeitgedaechtnis kommt. Die bekannten Regeln gelten weiter (keine Passwoerter, Tokens oder privaten Daten, kurze Antworten wie "Ja." oder Fragen nach Uhrzeit und Wetter nicht).
- **Beziehungswert:** wird bei Sprachnachrichten aus dem Gesagten bewertet, ebenfalls nach der Mitschrift, und nicht mehr zusaetzlich mit der leeren Nachricht.
- **Bewusst nicht:** hochgeladene Audiodateien und Nachrichten, in denen eine Sprachnachricht zusammen mit Bildern oder Dateien kommt. Worte in einer Aufnahme von anderen (Podcast, Mitschnitt) sind keine Aussagen des Nutzers, wie Text in einem Bild.
- Tests: `voice-input-selftest.php` prueft, was an die Reflexion geht (Gesagtes und Getipptes, nicht bei Audiodateien, Mischungen, Stille, Fehlantworten oder anderem Konto) und die Verdrahtung im Stream; Gegenproben erkannt.

Dazu die Chatliste (Rueckmeldung mit Screenshot: "Archivieren und so sind echt sehr schwer zu treffen und auch nur halb zu sehen"; Wunsch: "ein Ladekreis im Chat-Button, wenn Mara dort gerade arbeitet"):

- **Knoepfe ganz sichtbar:** Die Liste ist eine Flex-Spalte; bei vielen Chats drueckte der Browser die Eintraege auf ihre Mindesthoehe von 53 Pixeln, und der schraege Rahmen (`clip-path`) schnitt UMBENENNEN und ARCHIVIEREN halb ab. Eintraege werden nicht mehr gestaucht, die Liste scrollt stattdessen.
- **Groessere Knoepfe:** mindestens 30 Pixel hoch und 10 statt 8 Pixel Schrift, auf Touch-Geraeten (Tablet, Handy, DeX mit Finger) 36 Pixel. Drei Knoepfe eines archivierten Chats brechen sauber in zwei Zeilen um.
- **Ladekreis:** Arbeitet Mara in einem Chat, dreht sich vor seinem Namen ein Ring, sofort beim Senden und auch fuer Laeufe aus einem anderen Tab, von einem anderen Geraet oder nach dem Neuladen. Die Chatliste meldet dazu `working` (Laeufe mit Lebenszeichen, dieselben Fristen wie beim Aufraeumen verlorener Laeufe, ein verlorener Lauf dreht also nicht ewig). Solange irgendwo gearbeitet wird, fragt die Seite alle 15 Sekunden nach, sonst jede Minute, nur bei sichtbarem Tab; neu gezeichnet wird die Liste nur, wenn sich etwas geaendert hat, damit kein Klick verloren geht. Bei reduzierter Bewegung steht der Ring still.
- Tests: neu `session-list-ui-selftest.cjs` (echte Seite, echtes Stylesheet, echtes `renderSessionList`, Tag und Nacht, Maus und Touch, Ladekreis; mit dem alten Stylesheet rot; in beiden Preflights), `agent-run-liveness-selftest.php` (welche Chats als arbeitend gelten, gegen MariaDB in einer zurueckgerollten Transaktion).
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.18 - 05.11.2026

Preflight auf dem Server nach dem Update auf 0.6.17: "Spracheingabe-Selbsttest: Voice input FAIL: Mara is told: a voice message, its length, 3 parts, 2 minutes kept". Alle anderen Pruefungen bestanden.

- **Ursache:** Die Laenge einer Aufnahme wurde auf ganze Sekunden abgeschnitten statt gerundet. ffprobe misst dieselbe Datei je nach ffmpeg-Version um einige Millisekunden verschieden: Im php-Container laeuft Debians ffmpeg 5.1, in der Entwicklungsumgebung 6.1. Bei 149,978 statt 150,008 Sekunden hiess es "Laenge etwa 02:29" statt "02:30", und der Test erwartete "02:30". Mara haette im Betrieb nur eine Sekunde zu wenig gehoert, die Aufnahme selbst war nicht betroffen.
- **Behoben:** Laengen werden gerundet (`coreui_voice_length`), in Maras Hinweis zur Sprachnachricht und bei "nur die ersten ... Minuten". Zeitmarken der Teile bleiben abgeschnitten (Beginn eines Abschnitts).
- **Test:** `voice-input-selftest.php` prueft das Runden (149,98 und 150,008 s ergeben "02:30") und meldet bei einem Fehler jetzt, was Mara gesagt wurde und was ffprobe gemessen hat, statt nur einer Sammelmeldung.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.17 - 05.11.2026

Rueckmeldung des Betreibers zu 0.6.14: "Mara bekommt erst gar keine WAV-Datei, das Gesprochene wird fehlerhaft als Text geschrieben und dann muss ich die Textnachricht abschicken. Nix da Nutzung der nativen Audiofunktion vom Core." Neue Entscheidungen (05.11.2026): sofort senden, Mara hoert die WAV selbst, Mitschrift danach im Hintergrund fuer den Verlauf, ohne Denken bei Sprachnachrichten, hoechstens 60 Sekunden je WAV (Grenze der Gemma-4-Modelle).

- **Mikrofon sendet sofort:** FERTIG (oder ein zweiter Klick auf den Knopf) schickt die Aufnahme als Sprachnachricht in den Chat, mit Abspielknopf und mit dem Text, der schon im Eingabefeld steht. Kein Text muss mehr geprueft werden. Antwortet Mara gerade noch, wartet die Sprachnachricht und geht danach raus ("SPRACHNACHRICHT WARTET", abbrechbar).
- **Mara hoert selbst:** Die Aufnahme wird mit ffmpeg in WAVs mit 16 kHz, Mono und 16 Bit von hoechstens 60 Sekunden geschnitten (an Sprechpausen) und geht ueber denselben Weg wie Bilder und Videobilder (das images-Feld von Ollama) in Maras normalen Aufruf: mit ihrer Persona, ihrem Verlauf und KI-Profil, ohne Denken. Zwei Minuten sind so drei WAVs in einem Aufruf. Behauptet Core trotzdem, es gebe keine Aufnahme, wird einmal wiederholt. Eine fortgesetzte lange Antwort bleibt ohne Denken.
- **Audiodateien** hoert Mara genauso, bis 10 Minuten, soweit das Kontextfenster des Cores reicht (etwa 25 Tokens je Sekunde Audio, hoechstens 40 Prozent des Fensters); was nicht mehr passt, sagt sie offen.
- **Mitschrift danach:** Nach Maras Antwort schreibt Core im Hintergrund mit (Googles Vorlage, ohne Denken, ueber die Warteschlange, in der Hauptsprache des Kontos). Sie steht klein unter der Sprachnachricht ("Mitschrift folgt ..." waehrenddessen) und geht in den Verlauf, damit Mara sich in spaeteren Runden an das Gesagte erinnert. Gespeichert 7 Tage im Zwischenspeicher des Kontos, wie die Vorlese-Audios.
- **Fehler behoben:** Chrome nimmt Sprachnachrichten als WebM auf; eine WebM-Datei nur mit Ton wurde als Video gespeichert, Mara haette Einzelbilder gesucht. Dateien ohne Bildspur (Cover-Bilder zaehlen nicht) sind jetzt Audio.
- `api/voice_input.php` liefert nur noch den Status des Knopfs und den Stand der Mitschrift; der Weg ueber eine Mitschrift ins Eingabefeld (0.6.14) ist entfernt. Der Arbeitsweg zeigt "Hoere mir die Aufnahme an".
- Tests: `voice-input-selftest.php` (WAVs fuer Maras Aufruf, Budget, Gaeste und Cores ohne Audio, WebM als Audio, Mitschrift nach der Antwort mit Warteschlange und Wiederholung, Verlauf), `voice-input-ui-selftest.cjs` (sofort senden, Warten auf Mara, Mitschrift-Zeile, der echte Sendeweg aus `console-app.js`), `vision-persona-selftest.php` angepasst. Zusaetzlich geprueft: Durch den echten `ember_call_ollama` kommen die WAVs Byte fuer Byte und mit `think: false` bei einem nachgebauten Ollama an.
- Offen: Gedaechtnis-Reflexion fuer Sprachnachrichten (sie laufen wie Bilder ohne Reflexion), Abnahme mit Gemma auf dem Server.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.16 - 05.11.2026

- **Terran UI canon correction:** Replaced the inappropriate Ayal'ren system label in Settings with `TERRANISCHE SYSTEMKONFIGURATION`. The splash screen and visible app matrix signature now refer to Terra-Net rather than Ayal'ren.
- **Terra-Net, not Arch-Net:** Updated the splash connection phase and both chat connection messages to use `TERRA-NET VERBINDUNG`. Also corrected the accessible ticker label and neutralized the matrix artwork description without changing the art.
- **Regression protection:** New offline `scripts/terran-terminology-selftest.cjs` verifies visible CoreAI labels and rejects Arch-Net/Ayal'ren references in the four relevant user-facing source files. Registered in both preflight variants.
- **Developer guidance:** Added the terran-interface terminology rule to `AGENTS.md` and `CLAUDE.md` so future assistant changes do not reintroduce the lore mismatch.
- **Version and cache:** Updated to `0.6.16`, aligned six HTML pages, bootstrap, branding checks, preflight headers, changelog TXT index and handover, with fresh asset fingerprint references.
- **Safe scope:** Only presentation text, tests and release metadata. No changes to communication protocols, PHP APIs, database, installers, models, Modelfile, visual matrix art or historical changelog entries. Live deployment and browser QA remain separate.

## 0.6.15 - 05.11.2026

Rueckmeldung des Betreibers nach dem Update auf 0.6.14: kein Mikrofon-Knopf zu sehen.

- **Ursache 1, Endpunkt gesperrt:** nginx laesst nur PHP-Dateien aus einer festen Liste durch. `voice_input` fehlte darin, der Server antwortete auf `api/voice_input.php` mit 404, und der Knopf blendete sich ohne Status still aus. Jetzt steht `voice_input` in beiden Vorlagen (`config/runtime/nginx.conf.template` fuer Docker, `config/nginx.conf.template` fuer die native Installation).
- **Ursache 2, Mikrofon verboten:** nginx schickte `Permissions-Policy: microphone=()` mit. Damit haette der Browser das Mikrofon auch mit Knopf verweigert. Jetzt `microphone=(self)`: nur CoreAI selbst darf es nutzen, eingebettete fremde Seiten nicht. Kamera und Standort bleiben aus.
- Das Update bringt beides ohne Handgriff auf den Server: Der Installer baut die nginx-Konfiguration bei jedem Update aus der Vorlage neu.
- **Knopf:** Scheitert die Statusabfrage, steht der Grund jetzt in der Browser-Konsole ("CoreAI Spracheingabe: Status nicht lesbar (HTTP 404)"), und die Seite fragt bis zu dreimal im Minutenabstand erneut.
- Tests: `voice-input-selftest.php` prueft beide nginx-Vorlagen (Route und Mikrofon-Regel; mit der alten Vorlage schlaegt er fehl), `voice-input-ui-selftest.cjs` den Fall 404, beide Preflights pruefen die Vorlage.
- Keine Einstellung noetig: Die Spracheingabe ist der Knopf im Eingabefeld; die Sprache der Mitschrift kommt aus der Hauptsprache im KI-Profil.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.14 - 05.11.2026

P20.1 Spracheingabe, wie vom Betreiber entschieden: Die Mitschrift landet im Eingabefeld und wird dort geprueft und gesendet; die Aufnahme wird nach der Mitschrift sofort geloescht; nur angemeldete Konten (Inhaber, Admins, Nutzer), keine Gaeste; Mikrofon bis 2 Minuten, Audiodateien bis 10 Minuten.

- **Mikrofon-Knopf im Eingabefeld** (zwischen Text und Senden, auch am Handy): ein Klick nimmt auf, die Leiste darueber zeigt Zeit, Pegel, "Abbrechen" und "Fertig". "Fertig" oder ein zweiter Klick beendet die Aufnahme, Core schreibt mit, und der Text steht an der Cursorstelle im Eingabefeld. Nach 2 Minuten endet die Aufnahme von selbst. Reine Stille wird gar nicht erst gesendet (Pegelpruefung im Browser). Ein verweigertes Mikrofon und Fehler des Servers werden verstaendlich gemeldet; eine laufende Mitschrift laesst sich abbrechen (auch mit Esc).
- **Core hoert selbst** ueber Gemmas Audio-Eingang, zweistufig nach Lauf 4 des Medientests: zuerst die Mitschrift mit Googles Vorlage, neutralem SYSTEM-Text, ohne Denken und ohne Parameter (nur das Kontextfenster aus dem KI-Profil geht mit, damit Core nicht neu laedt), dann antwortet Mara auf den Text wie auf jede Nachricht. Die Vorlage folgt der Hauptsprache des Kontos (Deutsch oder Englisch).
- **Server** (`api/voice_transcribe.php`, `api/voice_input.php`): ffmpeg wandelt jede Aufnahme in WAV mit 16 kHz, Mono, 16 Bit, der Header wird vor dem Senden geprueft. Lange Aufnahmen werden an Sprechpausen in Abschnitte von hoechstens 60 Sekunden geschnitten (ohne Pause hart bei 60 s), Abschnitte, die nur Stille sind, gehen nicht an Core. Jeder Abschnitt laeuft einzeln durch Maras Modellwarteschlange; ohne Warteschlange wird nichts gesendet. Behauptet Core, es gebe keine Aufnahme, wird einmal wiederholt. Eine Mitschrift je Konto gleichzeitig; die Aufnahme und alle Zwischendateien sind geloescht, bevor die Antwort den Server verlaesst.
- **Audiodateien als Anhang** (MP3, M4A, WAV, OGG und mehr): Core hoert bis zu 10 Minuten und bekommt die Mitschrift mit Zeitmarken (Minuten:Sekunden), Laenge und dem ehrlichen Hinweis, dass sie Hoerfehler enthalten kann. Laengere Dateien: die ersten 10 Minuten, offen gesagt. Dateien ohne Sprache werden als solche benannt. Der Arbeitsweg zeigt "Core hoert die Audiodatei (Abschnitt N von M)". Die Mitschrift bleibt 7 Tage im Vorlese-Zwischenspeicher des Kontos (gleiche Frist und gleiches Loeschen wie beim Vorlesen), damit eine erneute Antwort die Datei nicht noch einmal anhoert. Die Datei selbst bleibt ein normaler Anhang.
- **Cores ohne Audio** (laut `/api/show`, zum Beispiel Cloud-Cores ohne Audioeingang): Der Knopf bleibt sichtbar, ist aber abgeschaltet und nennt den Grund; ein Wechsel im Core-Menue prueft neu. Audioanhaenge bekommen dann wie bisher den ehrlichen Hinweis, ebenso Gaeste.
- Tests: neu `voice-input-selftest.php` (Schnitt, Auftrag, Verdrahtung; mit ffmpeg echte Umwandlung einer Opus-Aufnahme, 2-Minuten-Grenze, Sprechpausen und der ganze Weg gegen ein nachgebautes Ollama mit gezaehlter Warteschlange: Wiederholung, Stille, Abbruch, volle Warteschlange, Core ohne Audio, Audioanhang mit Zwischenspeicher, Gaeste) und `voice-input-ui-selftest.cjs` (Chromium mit simuliertem Mikrofon); beide in beiden Preflights.
- **Werkzeugleiste ueber dem Eingabefeld entfernt** (Wunsch des Betreibers): Die Zeile "TOOL BUS" mit RAG-LITE, CRUD-LZG, WEB und BROWSE war reine Deko, kein Skript hat ihren Zustand je gesetzt. Die Werkzeuge stehen im Werkzeug-Tab der Infokaesten. Der Eingabebereich wird dadurch etwa 30 Pixel niedriger. Ihre Stile (hell, Handy, Nachtmodus) sind mit entfernt; `theme-preferences-selftest.cjs` prueft, dass sie nicht zurueckkommt.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange. Videos hoeren (P20.2) folgt.

## 0.6.13 - 05.11.2026

- **Dark-mode contrast hotfix:** Removed the conspicuous light band beneath the chat header. Its real selectors `.insight-chips`, `.insight-chip` and `.insight-sheet .insight-box` now use dark high-contrast surfaces, readable labels, distinct active and hover states, and a dark sticky fade. Both narrow-screen chips and wide-screen insight panels are covered.
- **Owner attribution visible:** Corrected the hardcoded dark-on-dark colours on `.about-copy .copyright-line` and the `strong` owner name. The Quantum family heading and secondary copyright/footer lines are readable in Night mode.
- **Navigation surfaces:** Fixed old light backgrounds in the expanded sidebar header and footer, ticker, status/action chips and file links. No image inversion and no change to the Light theme.
- **Regression protection:** Extended the offline `scripts/theme-preferences-selftest.cjs` with direct checks for the real CSS selectors and expected dark overrides. Existing preflight scripts already invoke it when Node is available.
- **Cache and version:** Recomputed the SHA-256-derived numeric theme CSS/JS keys and aligned VERSION, six visible HTML pages, JavaScript bootstrap, branding/preflights, changelog and handover to `0.6.13`.
- **Scope:** CSS, a browser regression test and release metadata only. No database, installer, runtime, model or other-repository changes. Browser/server visual verification remains separate.

## 0.6.12 - 05.11.2026

- **Native day/night appearance:** A new **Settings → Display** selector provides **System**, **Light** and **Dark** with swatch previews and accessible radio controls. Changes apply instantly; System follows device appearance changes.
- **Persistence without a migration:** Uses the existing browser-local `CoreUIPreferences` storage key, preserving older display settings. The mode survives reloads and syncs across tabs; invalid values fall back safely. Display reset restores System.
- **Native dark Holo palette:** New `css/coreui-theme.css` covers chat messages, drawer, composer, settings, Admin Core, code, login, protocols and file previews. The original light palette and image pixels are untouched; no inversion filters.
- **Offline regression checks:** New `scripts/theme-preferences-selftest.cjs` tests System changes, explicit overrides, old preference data, storage failure, cross-tab updates and required UI wiring. Registered in both preflight variants when Node is present.
- **Documentation:** README and roadmap describe appearance as available; the full English/German interface localization remains a separate planned feature.
- **Release metadata:** Version displays, numeric content hashes, bootstrap, branding checks, changelog and handover aligned to `0.6.12`. No model, database, server API, Ollama or installer changes.
- **Validation scope:** Full Node and browser preflight must be executed on a checkout and the deployment separately verified.

## 0.6.11 - 05.11.2026

- **User-local date and time:** Mara's private CoreAI chat now receives the browser-configured IANA time zone (such as `Asia/Manila`) on new messages and streamed requests. The server validates identifiers and computes the current local time using PHP's timezone database.
- **No location permission:** There is no GPS request, IP lookup, or database migration. Invalid or missing client zones safely use the configured server timezone.
- **Consistent execution:** The main response, normal and streamed generation, and additional per-file Core calls use the active request's timezone. Other request contexts retain their existing time behavior.
- **Regression tests:** `scripts/date-awareness-selftest.php` now checks Philippines/Berlin midnight, DST transitions, invalid timezone input and the frontend/backend connection. This test is already invoked in both preflight variants.
- **Version synchronization:** `0.6.11` across README, versioned pages, bootstrap, changelogs, branding and preflight markers. No changes to database, installer, models, Modelfile, Ollama or other repositories.
- **Testing limit:** Code and static test coverage added; production device/browser and full server preflight must be verified separately.

## 0.6.10 - 04.11.2026

P20.3b, Schritt 2: die Bruecke zur Sprachauswahl, wie vom Betreiber entschieden (Spracheinstellung pro Konto im KI-Profil fuer Antworten und Vorlesen; Mara bleibt mehrsprachig, Deutsch und Englisch sind die Hauptsprachen).

- **KI-Profil, "Sprache":** Deutsch oder English. Darunter steht ehrlich, dass Knoepfe und Menues vorerst deutsch bleiben; die uebersetzte Oberflaeche ist weiter geplant.
- **Maras Antworten:** Bei Englisch bekommt der Prompt einen kurzen Block (standardmaessig Englisch, schreibt die Person in einer anderen Sprache, antwortet Mara in dieser; Deutsch und Englisch sind ihre Hauptsprachen). Bei Deutsch bleibt der Prompt wie bisher, das Modelfile antwortet ohnehin deutsch und folgt der Sprache der Person.
- **Vorlesen:** Die Kontosprache ist die Vorgabe, wenn die Sprache einer Antwort unklar ist (kurze Antworten wie "OK"). Sie gehoert zum Plan; deutsche Plaene behalten ihre Kennung.
- **Speichern:** Migration 024 (`stu_user_ai_settings.main_language`, Standard `de`). Eine unbekannte Sprache wird abgelehnt (`invalid_language`), ohne Migration 024 wird Englisch nicht still verworfen (`missing_schema_024`), und ein Speichern ohne Sprache (aeltere Seite) behaelt die gespeicherte.
- Tests: neu `account-language-selftest.php` (Regeln, Prompt, Vorlese-Vorgabe, Verdrahtung; mit Datenbank Speichern und Laden in einer zurueckgerollten Transaktion; in beiden Preflights), `voice-read-selftest.php` (Vorgabe beim Sprachdienst), `settings-tabs-ui-selftest.cjs` (Auswahl zeigt den gespeicherten Wert und wird gespeichert).
- Keine Aenderung an Cores, Modelfile, Installer oder Warteschlange.

## 0.6.9 - 04.11.2026

Rueckmeldung des Betreibers: Sobald Mara auf Englisch antworten will, haengt sich die Anfrage auf ("Core denkt nach" ueber 20 Minuten). Ein Abbruch bleibt bei "Abbruch angefordert" stehen, und mehrere Chats im Archiv lassen sich nicht loeschen, weil angeblich noch etwas laeuft.

- **Echte Antworten wurden als Gedankenleck verworfen.** Die Bereinigung hielt Saetze wie "I need to respond in English ...", "Ich muss antworten, dass ..." oder jede Antwort, die einen System-Prompt erklaert, fuer interne Modellanalyse und warf die ganze Antwort weg. Eine leere Antwort startete eine neue Generierung, die wieder verworfen wurde; auf der CPU dauerte das viele Minuten. Gerade ein Gespraech ueber die Antwortsprache loeste das aus. Diese Muster zaehlen jetzt nur noch zusammen mit einem zweiten Signal; eindeutige Lecks ("the user is asking", "der Nutzer fragt", "the prompt says", beschriftete Entwuerfe) bleiben sofort intern. Ein Absatz wird nur noch abgeschnitten, wenn er wie Analyse beginnt ("Maybe I should", "Actually, the prompt"), nicht bei jedem "Actually" oder "Maybe".
- **Verlorene Laeufe enden.** Ein Lauf, dessen PHP-Prozess verschwunden ist (der PHP-Container wird bei jedem Update neu erstellt, oder der Prozess wurde beendet), blieb bisher fuer immer "running": "Core denkt nach" bis zu 45 Minuten, ein Abbruch, der nie fertig wurde, und ein Chat, der sich nicht loeschen liess. Jetzt meldet ein laufender Prozess mindestens alle 15 Sekunden ein Lebenszeichen (bei jeder Abbruchpruefung im Modellstream, in der Warteschlange und beim Warten auf Python). Ohne Lebenszeichen endet der Lauf: nach 45 Sekunden, wenn ein Abbruch angefordert ist (dann "abgebrochen"), sonst nach 3 Minuten ("unterbrochen"). Ein Lauf, der nie gestartet wurde, endet nach 10 Minuten. Das passiert beim Neuladen des Chats, beim Abfragen und Abbrechen eines Laufs und beim Loeschen eines Chats; bereits haengende Chats im Archiv werden dadurch beim naechsten Loeschversuch frei.
- Tests: neu `agent-run-liveness-selftest.php` (Verdrahtung und, mit Datenbank, das Beenden verlorener Laeufe in einer zurueckgerollten Transaktion; in beiden Preflights), `thinking-sanitize-selftest.php` mit sieben echten Antworten, die erhalten bleiben, und einem Leck aus zwei schwachen Signalen.
- Keine Aenderung an Cores, Modelfile, Datenbankschema, Installer oder Warteschlange.

## 0.6.8 - 04.11.2026

Hoertest der englischen Eve (Lauf 20261104-215318): Beide Modelle klingen fuer den Betreiber gleich gut, mit perfektem Englisch. Gewaehlt wurde das Standardmodell (RTF 0,19 und 1066 MB statt 0,47 und 3014 MB).

- **Eve liest englische Antworten auf Englisch.** Der Sprachdienst erkennt die Sprache einer Antwort an ihren Woertern (Codebloecke zaehlen nicht mit, im Zweifel Deutsch) und spricht jeden Teil mit der passenden Eve. Deutsche Antworten mit englischen Begriffen bleiben deutsch.
- **Registriert:** `config/voice/mara-voice.json` fuehrt die englische Eve unter `languages.en` mit Modell (`english`, int8), Stimme, Textaufbereitung `en-1`, den drei Dateien mit Revision, SHA-256, Groesse und Lizenz und den Messwerten. Die deutsche Eve steht unveraendert oben.
- **Nach Bedarf geladen:** Die englische Eve laedt beim ersten englischen Vorlesen (beim allerersten Mal mit Download von etwa 0,23 GB). Der Lautsprecher-Knopf wartet so lange (bis zu 3 Minuten), statt den Teil zu ueberspringen. Beide Stimmen bleiben geladen, solange ihre gemessenen Werte zusammen unter `COREAI_VOICE_MEM_MB` (5600 MB) liegen; sonst wird die am laengsten nicht genutzte entladen, nie mitten in einer Ansage.
- **Englische Textaufbereitung `en-1`** (`tools/voice/textprep_en.py`): E.M.B.E.R. wird "Ember", e.g./i.e./etc., Zeit- und Zahlenbereiche ("12:00 to 20:00"), Zeitzonen, Striche und Pfeile als Pause. Zahlen, Datum und Uhrzeit liest das englische Modell selbst. Englische Hinweise: "Code block skipped.", "Table skipped.", "link".
- Gespeicherte Plaene merken sich ihre Sprache; Plaene von vorher gelten als Deutsch. Die Plan-Kennung folgt auch `textprep_en.py`.
- Tests: `voice-service-selftest.py` (Erkennung, englischer Plan, Laden nach Bedarf, beide geladen, Entladen bei knappem Speicher), `voice-read-selftest.php` (Sprache im Plan und beim Sprechen, alte Plaene), `voice-read-ui-selftest.cjs` (Warten, solange die Stimme laedt), `tts-spike-selftest.py` (Registereintrag).
- Keine Aenderung an Cores, Modelfile, Datenbank, Installer oder Warteschlange. Offen: Spracheinstellung im KI-Profil.

## 0.6.7 - 04.11.2026

Rueckmeldung des Betreibers nach dem Update auf 0.6.5: Mara spricht Denglisch einwandfrei, nur bei "TCI" fehlt das I, es klingt wie "TC".

- **TCI** steht jetzt im Aussprache-Woerterbuch und wird mit englischen Buchstabennamen gesprochen: "Ti Si Ei" (wie "CoreAI" als "Kohr Ey Ei"). Auch "TCIs" und "TCI-Kern".
- **Interface** klingt jetzt "Interfeys" statt "Interfehs" (Wunsch des Betreibers, passend zu "Kohr Ey Ei").
- **Gespeicherte Vorlese-Plaene folgen dem Code:** Die Kennung eines Plans haengt jetzt neben dem Register auch von `tools/tts_spike/textprep_de.py` und `tools/voice/speakable.py` ab. Ein neuer Woerterbuch-Eintrag ist damit sofort zu hoeren, auch bei Antworten, die schon einmal vorgelesen wurden; bisher kam eine solche Antwort bis zu 7 Tage lang aus dem Speicher mit der alten Aussprache. Alte Plaene werden nach 7 Tagen aufgeraeumt.
- Tests: `tts-spike-selftest.py` und `voice-service-selftest.py` mit "Ti Si Ei", `voice-read-selftest.php` prueft die Quellen der Plan-Kennung.
- Keine Aenderung an Cores, Modelfile, Datenbank, Installer oder Warteschlange.

## 0.6.6 - 04.11.2026

Vorbereitung fuer Englisch (P20.3b). Entscheidungen des Betreibers: Sprachmodell nach Bedarf laden (ein Sprachdienst fuer alle Konten), Spracheinstellung pro Konto im KI-Profil fuer Antworten und Vorlesen (Mara bleibt mehrsprachig, Deutsch und Englisch sind die Hauptsprachen), zuerst Hoertest der englischen Eve.

- **Stimmtest mit englischer Eve:** zwei neue Gruppen, nur Eve mit int8: `pocket-en-eve-int8` (englisches Standardmodell) und `pocket-en24-eve-int8` (englisch, 24 Schichten, Stand 2026-09). Beide in Pocket TTS 4.0.1 enthalten, ohne Token. Eve ist dieselbe Sprecherin wie auf Deutsch (VCTK p361).
- **Englische Testsaetze** `e1` bis `e7` in `tools/tts_spike/voices.json` (Begruessung, Zahlen, Datum und Uhrzeit, Frage, Dateinamen, Produktnamen, laengerer Absatz). Englische Gruppen sprechen sie ohne die deutsche Textaufbereitung; so ist hoerbar, ob Englisch eine eigene Aufbereitung braucht.
- `tools/tts_spike/run.py`: Sprache je Gruppe (`english...` ist Englisch), Saetze je Sprache, Ergebnis und Bericht nennen die Sprache; der Bericht fuehrt die englischen Saetze nur, wenn eine englische Gruppe gemessen wurde.
- Admin Core, Stimmproben: englische Hoerproben werden angenommen (`...-e1.wav`), jede Stimme zeigt nur die Saetze ihrer Sprache, englische Saetze sind als Englisch markiert.
- Sprachplan (P20.3b) und Roadmap mit den Entscheidungen und dem Befehl fuer den Hoertest. Uebersetzte Oberflaeche sowie Tag- und Nachtmodus bleiben Planung.
- Tests: `tts-spike-selftest.py` (Register, englische Probegruppe spricht e1 bis e7 unveraendert, Bericht mit Sprache), `tts-spike-store-selftest.php` (englische Saetze und Hoerproben), `voice-samples-ui-selftest.cjs` (Saetze je Sprache).
- Keine Aenderung am Vorlesen, an Cores, Modelfile, Datenbank, Installer oder Warteschlange.

## 0.6.5 - 04.11.2026

Rueckmeldung nach dem ersten Live-Vorlesen auf dem Server: Englische Woerter klangen deutsch gelesen, bei "E.M.B.E.R." brach das Vorlesen ab, "12:00-20:00 CET" wurde Kauderwelsch, und es gab oft lange Pausen.

- **Textaufbereitung `de-2`** (`tools/tts_spike/textprep_de.py`, auch im Register `config/voice/mara-voice.json` und im Stimmtest):
  - Abkuerzungen mit Punkten: "E.M.B.E.R." wird "Ember", andere werden buchstabiert ("U.S.A." wird "U Es A"). Mehr feste Abkuerzungen (i.d.R., s.o., etc., Dr., max., min., mind. und weitere). Der Satzpunkt bleibt erhalten, wenn danach ein neuer Satz beginnt.
  - Uhrzeiten ohne "Uhr" ("18:45"), Zeitbereiche ("12:00-20:00", "9-17 Uhr"), Zeitzonen (CET, MEZ, CEST, MESZ, UTC, GMT mit Versatz), ISO-Datum ("2026-11-04"), Kurzdatum ("am 4.11."), Dauer ("1:02:30", "2:30 min"), Verhaeltnisse und Ergebnisse ("16:9", "2:1"), Zahlenbereiche ("3-5", "2024-2026"), Versionen ("v0.6.3" wird "Version null Punkt sechs Punkt drei"), Domains und E-Mail-Adressen, Grad, "circa".
  - Englische Woerter: ein Aussprache-Woerterbuch mit rund 100 Eintraegen schreibt gaengige Begriffe deutsch lautlich um ("Update" wird "Apdeit", "Browser" wird "Brauser", "Chat" wird "Tschaett", "CoreAI" als "Kohr Ey Ei" mit englischem AI, vom Betreiber per Hoertest unter vier Schreibweisen gewaehlt), mit deutschen Endungen ("updaten", "Chats") und Zusammensetzungen ("Updatefenster"). Deutsche Woerter, die nur aehnlich aussehen (Tablette, Mailand, Hostie), bleiben.
  - Striche und Pfeile zwischen Woertern werden eine kurze Pause statt eines gelesenen Zeichens.
- **Keine langen Pausen mehr:**
  - Aufteilung (`tools/voice/speakable.py`): Jeder Teil ist hoechstens 1,8-mal so lang wie der vorige (erster Teil hoechstens 120 Zeichen, dann bis 320). Eve rechnet etwa doppelt so schnell, wie sie spricht, deshalb ist der naechste Teil fertig, bevor der aktuelle endet. Bisher konnte auf einen kurzen ersten Satz ein Teil mit 320 Zeichen folgen, und die Rechenzeit dafuer war als Stille zu hoeren. Geteilt wird an Satz- und Kommagrenzen; ein Satz, der im naechsten Teil weitergeht, endet mit Komma statt Punkt.
  - Sprachdienst (`tools/voice/voice_service.py`): Stille am Anfang und Ende jedes Teils wird auf 0,15 s gekuerzt, Pausen im Teil auf hoechstens 0,7 s.
  - Wiedergabe (`js/coreui-voice-read.js`): Die Teile werden der Reihe nach geholt, immer nur einer gleichzeitig, bis zu drei im Voraus, und in einem einzigen Audio-Element abgespielt. Das funktioniert auch auf Handys, die das Vorladen ignorieren. Ein Teil, der zweimal scheitert, wird uebersprungen; erst zwei Fehler in Folge beenden das Vorlesen.
- **Neue Regeln kommen nach einem Update an:** Der Sprachdienst prueft alle 20 s, ob sich sein Code oder das Register geaendert hat, beendet dann die laufende Ansage und startet neu (Docker startet ihn wieder). `compose.yaml` schaltet das mit `COREAI_VOICE_WATCH_S` ein; dadurch wird der Container beim naechsten Update einmal neu erstellt. Der Installer bleibt unveraendert.
- Nach dem Codex-Review von PR #156: Ergebnisse und Verhaeltnisse mit zweistelliger Zahl werden am Kontext erkannt ("Ergebnis 2:10" wird "zwei zu zehn", "um 18:45" bleibt Uhrzeit); "3.14" wird eine Kommazahl, nur nach Version, Kapitel oder Softwarenamen ("Python 3.11") und bei drei Teilen ("0.6.3") "Punkt"; "2:30 Min." behaelt den Satzpunkt; mehr Satzanfaenge nach "E.M.B.E.R." erkannt ("Morgen", "Anschliessend"); Namen wie Homer, Corelli, Gamelan, Hostessen bleiben unveraendert; ein sehr kurzer erster Satz ("Ja.") wird aufgefuellt, damit der zweite Teil nicht viel laenger ist; ein Abspielfehler bekommt wie ein Ladefehler einen zweiten Versuch.
- Gespeicherte Plaene und Audiodateien aus `de-1` werden nicht wiederverwendet (anderer Registerstand), sondern nach 7 Tagen aufgeraeumt.
- Tests: `tts-spike-selftest.py` mit den Beispielen aus der Rueckmeldung und Gegenproben, `voice-service-selftest.py` mit wachsenden Teilen, Stillekuerzung und Neustart bei neuem Code, `voice-read-ui-selftest.cjs` mit der neuen Wiedergabe (nie zwei Teile gleichzeitig, hoechstens drei voraus, ueberspringen und abbrechen). Ob die Umschreibungen gut klingen, zeigt erst der Live-Test.
- Keine Aenderung an Cores, Modelfile, Datenbank, Installer, Warteschlange oder Stimme.

## 0.6.4 - 04.11.2026

- **English README restored:** All current product, setup, hardware, feature, operation and licensing guidance is now in English, the default language for public GitHub documentation. Historical German records and the legally controlling German license are preserved.
- **Built-in updater documented:** A dedicated section explains **Settings > System > CoreAI Update** (owner only), automatic GitHub checks every ten minutes where systemd services are configured, manual checks, update notifications, backup before installation, optional Ollama restart, live progress and automatic page reload. All menu and button references in the English README are translated into English without German parenthetical labels. English/German UI language selection with day/night themes remains planned. The SSH one-liner remains the initial-install and fallback method.
- **Repository policy:** `AGENTS.md`, `CLAUDE.md` and `docs/VERSIONING_POLICY.md` now explicitly require an English README and documentation of both update paths. The README remains a current manual, not a changelog.
- **Version guard and tests:** `scripts/version-merge-check.py` expects the English Quick start section and requires the built-in updater section. `tests/test_version_merge_check.py` includes regression tests for the language and updater rules.
- **Version synchronization:** `VERSION`, six HTML pages, JavaScript bootstrap, branding test, preflight version headers, changelog archive and handover aligned to `0.6.4`.
- No changes to the actual updater, installer, database, models, Modelfile, Ollama configuration or runtime logic. Live server checks remain separate.

## 0.6.3 - 04.11.2026

- **Preflight-Fehler "Vorlesen-Selbsttest: service down: not available" behoben.** Der Test stellte "Sprachdienst aus" mit der Adresse `127.0.0.1:1` nach. Die Adresspruefung nimmt aber nur Ports mit zwei bis fuenf Ziffern an und fiel deshalb auf den echten Port 18790 zurueck. Lief dort Eve schon und war bereit (so auf dem Server nach dem Update auf 0.6.1), meldete der Test "Dienst an" und der Preflight schlug fehl. Fehler im Test, nicht im Vorlesen.
- `scripts/voice-read-selftest.php` nutzt fuer "Dienst aus" jetzt einen freien Port, auf dem nichts lauscht, und prueft vorher, dass die Adresse wirklich verwendet wird und nicht auf den echten Dienst zurueckfaellt. Nachgestellt mit einem bereiten Dienst auf 18790: alter Test scheitert mit derselben Meldung, neuer besteht.
- `tests/test_version_merge_check.py`: Die Testvorlage hatte seit 0.6.2 keine gueltige README (One-Liner, CHANGELOG-Link, Schnellstart), drei Tests schlugen deshalb schon auf `main` fehl. Vorlage ergaenzt, dazu zwei Tests fuer die neuen README-Regeln (offizieller One-Liner, keine Versionsabschnitte). Der Preflight fuehrt diesen Entwicklertest nicht aus.
- Keine Aenderung an Vorlesen, Sprachdienst, Cores, Modelfile, Datenbank, Installer oder Warteschlange.

## 0.6.2 - 04.11.2026

- **README repariert:** Die Projekt-README beschreibt wieder Produkt, aktuellen Funktionsumfang, Installation, Betrieb, Lizenz und Diagnose statt einer zweiten Versionschronik.
- **CPU-only-Hardwareprofile:** Richtwerte fuer den Einstieg mit E2B, E4B und groessere Cores, Modell-/Kontext-RAM getrennt vom Serverbedarf. Ein GPU-loser Root-Server ist die Referenzplattform. Optionale GPU-/VRAM-Beschleunigung getrennt beschrieben.
- **Preisorientierte Beispiele:** netcup Root-Server RS 1000 bis RS 8000 G12 als unverbindliche Hardwarebeispiele. Keine Aussage, netcup sei nachweislich immer der guenstigste deutsche Anbieter.
- **Setup-One-Liner:** Direkt beim Schnellstart und unter der kanonischen URL `Starlight-Unit-Studio/CoreAI-TCI-Interface/main/setup.sh`. Eine fruehere GitHub-Weiterleitung vom historischen `coreui`-Pfad konnte weiterhin funktionieren; der eigentliche Installer wurde nicht geaendert.
- **Regeln fuer Coding-Assistenten:** Neue `AGENTS.md` und `CLAUDE.md` sowie Dokumentationsrichtlinie in `docs/VERSIONING_POLICY.md` verbieten Release-Notizen in der README; die Versionshistorie gehoert nach `CHANGELOG.md` und `docs/changelogs-txt/`.
- **Versions-Guard:** `scripts/version-merge-check.py` prueft README-Laenge, kanonischen Installationslink, Changelog-Verweis und unerwuenschte Versionsabschnitte. Aktive Versionsanzeigen, JS-Bootstrap, Branding-Test, Preflights und TXT-Archiv auf 0.6.2 aktualisiert.
- **Kein Eingriff in die Runtime:** Keine Aenderungen an Cores, Modelfile, Datenbank, SQL-Migrationen, Ollama-Konfiguration oder Installer. Hardwareempfehlungen sind nicht als gemessene Netcup-Benchmarks zu verstehen; Live-Abnahme steht aus.

## 0.6.1 - 04.11.2026

- **Mara liest vor (P20.3):** Lautsprecher-Knopf unter jeder Mara-Antwort. Eve (Pocket TTS Deutsch, 24 Schichten, int8) liest Satz fuer Satz: Der erste Teil ist kurz, damit sie schnell anfaengt, der naechste laedt waehrend der Wiedergabe, ein zweiter Klick stoppt. Beim Neuzeichnen des Chats behaelt der Knopf seinen Zustand.
- **Was gelesen wird** (`tools/voice/speakable.py`): Codebloecke und Tabellen werden benannt ("Codeblock ausgelassen."), Links behalten ihren Text, Adressen werden zu "Link", Ueberschriften und Listenpunkte werden eigene Saetze, Markdown-Zeichen, Werkzeug-Marker und Emojis fallen weg. Danach die Textaufbereitung `de-1` (Zahlen, Datum, Uhrzeit, Dateinamen als Woerter).
- **Sprachdienst** (`tools/voice/voice_service.py`, Container `voice`, optional): haelt Eve geladen, nur auf 127.0.0.1, ein Auftrag gleichzeitig (andere warten, dann "beschaeftigt"), 4 Kerne, Zeitlimit je Teil (fuenffache Sprechdauer, mindestens 10 s). Beim Start prueft er, dass Pocket genau die registrierten Dateien laedt, holt sie zu den registrierten Revisionen und vergleicht jeden SHA-256 mit `config/voice/mara-voice.json`; kein Token noetig. Laeuft als uid 33, Dateisystem nur lesbar, Speicher begrenzt. Scheitert Bau oder Start, laeuft CoreAI ohne Vorlesen weiter (`COREUI_INSTALL_VOICE=0` laesst ihn ganz weg).
- **Rechte und Speicher** (`api/voice.php`, `api/voice_store.php`): nur angemeldete Konten, nie Gaeste; vorgelesen wird nur eine eigene Mara-Antwort (gleiche Pruefung wie bei Bewertungen). Plan und Audio pro Konto unter `var/voice_cache/<id>`, 7 Tage, dann geloescht; das Loeschen eines Kontos entfernt sie sofort. nginx gibt `api/voice.php` frei.
- **KI-Profil:** "Antworten automatisch vorlesen" (Standard aus, Migration 023 `stu_user_voice_settings`). Ist es an, liest Eve jede neue Antwort nach dem Fertigwerden vor.
- Tests: neu `voice-service-selftest.py` (vorlesbarer Text, Teile, Dienst mit Testton: Gesundheit, Plan, WAV, ein Auftrag gleichzeitig, Zeitlimit, falsche Eingaben, nur lokal, Image und Verdrahtung), `voice-read-selftest.php` (nachgebauter Dienst: Plan und Audio nur einmal berechnet, beschaeftigt und kaputte Antworten, Aufraeumen nach 7 Tagen, fremde Ordner, Dienst aus; Verdrahtung; mit Datenbank der Schalter mit Rollback) und `voice-read-ui-selftest.cjs` (Chromium: CSRF, Teil fuer Teil mit Vorladen, Stopp, Neuzeichnen, automatisch vorlesen, nichts zu lesen, Laden, ohne Dienst, Gaeste, Schalter). In beiden Preflights; der Container-Preflight meldet den Zustand des Sprachdienstes als Hinweis, nie als Fehler.
- Keine Aenderung an Cores, Modelfile oder Warteschlange.

## 0.6.0 - 04.11.2026

- **Maras Stimme gewaehlt: Eve** (Pocket TTS Deutsch, 24 Schichten, int8). Lauf `20261104-173047`: Echtzeitfaktor mit int8 0,45 / 0,48 / 0,46 bei 4 / 6 / 8 Kernen, ohne int8 1,07 / 1,26 / 1,31; erster Ton mit int8 0,13 s statt 0,46 s; 2,5 GB RAM, Laden 8 s. Mehr Kerne helfen nicht.
- **Registriert:** `config/voice/mara-voice.json` mit Engine (`pocket-tts==4.0.1`), Modell (`german_24l`, int8, freie Gewichte), Stimme (`eve`), Textaufbereitung (`de-1`), den drei Dateien mit Repository, Revision, Pfad, SHA-256, Groesse und Lizenz, der Namensnennung (Kyutai, VCTK p361) und dem vorlaeufigen Kernlimit 4. Kein Token noetig. Nichts davon wird ausgeliefert; die spaetere Sprachausgabe laedt genau diese Dateien und prueft sie.
- Messprotokoll und Festlegung im Sprachplan. Hoereindruck des Betreibers: kein Unterschied zwischen int8 und normal; der Stimmtest (P20.0) ist abgeschlossen.
- Tests: `tts-spike-selftest.py` prueft die Registrierung (gleiche Engine-Version wie im Test, gleiche Textaufbereitung, SHA-256 und Revisionen, Namensnennung, Kernlimit unter Echtzeit), in beiden Preflights gelistet.
- Keine Aenderung an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.99 - 04.11.2026

- **Token nie in der Befehlszeile:** Auf dem Server wurde der Token direkt an die Option gehaengt (`--hf-hf_...`). Das Skript kannte die Option nicht und gab sie samt Token in der Fehlermeldung wieder aus. Jetzt wird jedes Argument mit `hf_` abgelehnt, ohne den Token auszugeben, mit dem richtigen Befehl und dem Hinweis, den Token neu anzulegen (er steht dann in der Shell-Historie).
- Tests: `tts-spike-selftest.py` prueft vier Schreibweisen (an der Option, nach `--hf-token`, allein, mit `=`): immer abgelehnt, Token nie in der Ausgabe. Dazu die Eve-Gruppen (Eve allein, int8 nur dort, wo die Gruppe es verlangt).
- **Maras Stimme gewaehlt: Eve (Pocket TTS Deutsch, 24 Schichten).** Die Aussprache ist mit der Textaufbereitung gut. Eve ist mit 4 Kernen aber knapp zu langsam (Echtzeitfaktor 1,23). Zwei neue Gruppen messen Eve allein mit 4, 6 und 8 Kernen, einmal normal und einmal mit Pockets int8-Beschleunigung (`quantize: true` in `voices.json`, nur der Transformer). Eve braucht keinen Token (vordefinierter Stimmzustand, CC BY 4.0).
- Keine Aenderung an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.98 - 04.11.2026

- **Stimmtest gemessen:** Lauf `20261104-152135` auf dem Server, alle 18 Stimmen haben gesprochen. Messprotokoll im Sprachplan (`docs/COREUI_VOICE_PLAN.md`, Abschnitt "Messprotokoll Stimmtest"). Echtzeitfaktor mit 4 Kernen: Piper 0,01 bis 0,02 (Thorsten high 0,12), Pocket TTS 6 Schichten 0,32 (mit 2 Kernen 0,38), Pocket TTS 24 Schichten 1,13, Chatterbox 5,83. Erster Ton: Piper unter 0,1 s, Pocket 6 Schichten 0,14 s, Pocket 24 Schichten 0,5 s, Chatterbox 36 s.
- **Hoereindruck des Betreibers:** Fehlerfrei las nur die Chatterbox-Standardstimme, die aber maennlich ist (im Bericht stand irrtuemlich "weiblich", korrigiert) und stark englisch klingt. Die schnellen Stimmen machten Fehler bei Zahlen, Datum, Uhrzeit, Dateinamen und auch bei normalen Woertern.
- **Deutsche Textaufbereitung vor jeder Stimme** (`tools/tts_spike/textprep_de.py`, Stufe `de-1`, nur Standardbibliothek): Zahlen ("32.768" wird "zweiunddreissigtausendsiebenhundertachtundsechzig"), Jahre, Datum mit richtiger Endung ("am vierten", "der vierte"), Uhrzeit ("vierzehn Uhr dreissig", "ein Uhr"), Dezimalzahlen, Prozent, Euro, Dateinamen ("index Punkt Ha Te Em El") und gaengige Abkuerzungen. In den Testsaetzen erreicht keine Ziffer mehr eine Stimme. Bericht und Stimmproben-Karte zeigen "Gesprochen als".
- **Kerstin als Pocket-Klon:** zwei neue Gruppen (6 und 24 Schichten) klonen die deutsche Datensatz-Stimme Kerstin (CC0). Die Klon-Gewichte von Kyutai sind auf Hugging Face gesperrt: `tts-spike.sh --hf-token` nimmt den Lese-Token verdeckt entgegen und legt ihn nur fuer root lesbar ab; er geht nur beim Laden an den Container (per Name, nie in der Befehlszeile), nie beim Messen. Die Klon-Gewichte liegen in einem eigenen Cache, die uebrigen Gruppen laden weiter nur ihre registrierten Dateien. Ohne Token ueberspringt der Test die Klone und sagt, wie man sie freischaltet.
- **Kein Token fuer Nutzer:** Der Klon exportiert einmal Kerstins Stimmdatei (`export_model_state`). Zwei neue Gruppen sprechen damit dieselben Saetze mit den frei ladbaren Pocket-Gewichten, ohne Token und ohne Konto. So wuerde spaeter jede Installation Maras Stimme bekommen. Die Stimmdatei-Gruppen warten auf ihren Klon und sehen den Token nie. Bedingungen von Kyutai gelesen (CC BY 4.0; verboten u. a. Klonen ohne Einwilligung und Taeuschung), im Sprachplan festgehalten.
- Tests: `tts-spike-selftest.py` prueft die Textaufbereitung (Saetze und viele Einzelfaelle), dass die Stimme den aufbereiteten Text bekommt, die Klon- und Stimmdatei-Gruppen, Token nur beim Laden der Klone und nie in der Ausgabe, falsche Tokens abgelehnt; Stimmproben-Tests zeigen den gesprochenen Text.
- Keine Aenderung an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.97 - 04.11.2026

- **Pocket nachholen ohne Ordnernamen:** Die Anleitung aus 0.5.95 nannte `--run ZEITSTEMPEL` als Platzhalter; auf dem Server wurde das verstaendlicherweise woertlich eingegeben. Jetzt reicht `--run letzter` (auch `latest`): Das Skript nimmt den neuesten Testlauf und meldet, in welchen es schreibt.
- Ein unbekannter Lauf nennt die vorhandenen (neueste zuerst) und schlaegt `--run letzter` vor; ohne jeden Lauf sagt es, dass zuerst ein voller Test noetig ist. Die Pruefung gilt jetzt auch im Probelauf.
- Tests: `tts-spike-selftest.py` prueft `letzter` (neuester Lauf, fremde Ordner zaehlen nicht), die Meldung bei unbekanntem Lauf und den Fall ohne Lauf; `ZEITSTEMPEL` wird abgelehnt.
- Keine Aenderung an der Messung, an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.96 - 04.11.2026

- **Update-Preflight repariert:** Das Update auf 0.5.95 stoppte mit "Stimmtest-Selbsttest fehlgeschlagen". Der Selbsttest liess `tts-spike.sh --dry-run` auf den echten Ordner `var/tts-spike` schauen. Nach dem ersten Stimmtest auf dem Server liegen dort die registrierten Gewichte (`lock-*.json`), das Skript ueberspringt dann zu Recht das Laden, und der Test erwartete trotzdem fest sieben Ladeschritte. Lokal gab es keine Gewichte, deshalb fiel es vor dem Merge nicht auf.
- Der Probelauf bekommt jetzt einen eigenen leeren Ordner (`COREAI_TTS_SPIKE_BASE`, wirkt nur zusammen mit `--dry-run`). Der Test prueft zusaetzlich, dass registrierte Gewichte nicht neu geladen werden und `--refetch` sie doch laedt. Nachgestellt mit Lock-Dateien wie auf dem Server.
- Beide Preflights schreiben den Grund eines Fehlschlags dieses Tests ins Update-Protokoll statt nur "fehlgeschlagen".
- Keine Aenderung am Stimmtest selbst, an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.95 - 04.11.2026

- **Pocket TTS spricht wieder:** Beim ersten Lauf auf dem Server brach jede Pocket-Probe mit "Inplace update to inference tensor outside InferenceMode" ab. Ursache war der Test selbst: Er rief Pocket in `torch.inference_mode()` auf, Pocket rechnet die Sprache aber in einem eigenen Thread, den dieser Modus nicht erreicht, und aendert dort den vorbereiteten Zustand. Pocket laeuft jetzt ohne diesen Rahmen; es schaltet die Gradienten selbst ab (`torch.no_grad`). Piper und Chatterbox waren nicht betroffen.
- **Gruppen nachholen:** `--run ZEITSTEMPEL` schreibt in einen vorhandenen Testlauf; der Bericht entsteht danach aus allen Ergebnissen des Laufs neu. So laesst sich Pocket nachmessen, ohne Piper und Chatterbox zu wiederholen. Die Container bleiben dieselben (`--skip-build` reicht).
- Die Meldungen von Chatterbox beim Laden (Cache nicht beschreibbar, veraltete Funktionen, NNPACK) sind harmlos: Die Gewichte sind beim Messen absichtlich nur lesbar.
- Tests: `tts-spike-selftest.py` prueft, dass der Pocket-Weg ohne `inference_mode` laeuft, und `--run` (richtiger Ordner, nur die gewaehlten Gruppen, Bericht neu, falsche Werte abgelehnt).

## 0.5.94 - 04.11.2026

- **Stimmtest fuer Maras eigene Stimme (P20.0 Rest):** `sudo bash scripts/tts-spike.sh` vergleicht auf dem Server Piper 1.8.0 (Kerstin, Ramona, Eva K; Thorsten maennlich als Vergleich), Pocket TTS 4.0.1 Deutsch mit 6 und 24 Schichten (Alba, Anna, Vera, Eve, Caro Davy, Estelle; ohne Stimmklon) und Chatterbox Multilingual 0.1.7 (Klon der freien Datensatz-Stimme Kerstin, CC0, dazu die eingebaute Stimme nur als Vergleich).
- **Messung:** sieben deutsche Saetze (Begruessung, Zahlen, Datum und Uhrzeit, Frage, Dateinamen, Umlaute und ss, laengerer Absatz). Je Probe Rechenzeit, Audiodauer, Echtzeitfaktor und Zeit bis zum ersten Ton; je Engine Ladezeit, Aufwaermen und Spitzen-RAM. Alle Stimmen sprechen mit 4 Kernen, mit 2 Kernen misst je Gruppe die erste Stimme.
- **Abgeschottet und nachvollziehbar:** jede Engine in ihrem eigenen Container (`docker/tts-spike/`, Python 3.11, genaue Versionen in `constraints-*.txt`, torch nur fuer die CPU). Die Gewichte werden einmal mit Netz geladen und mit Herkunft, Revision und SHA-256 in `var/tts-spike/models/lock-GRUPPE.json` registriert; gemessen wird mit `--network none`, festem Kernlimit, Gewichten nur lesbar und erst nach der SHA-256-Pruefung jeder Datei. Nichts davon wird mit CoreAI ausgeliefert.
- **Lizenz je Stimme:** `tools/tts_spike/voices.json` fuehrt Herkunft, Stimm-, Gewichts- und Engine-Lizenz. Frei: Kerstin, Thorsten (CC0), die Pocket-Stimmen (CC BY 4.0 oder CC0), der Kerstin-Klon. Pruefen: Ramona und Eva K (M-AILABS) sowie die undokumentierte Chatterbox-Standardstimme. Stimmen mit nicht-kommerzieller Lizenz (Expresso, EARS) sind ausgeschlossen. Piper-Code steht unter GPL-3.0.
- **Admin Core > Betrieb > Stimmproben (nur Inhaber):** jede Stimme mit FREI/PRUEFEN, Echtzeitfaktor, erstem Ton, RAM, Ladezeit, Lizenzen und einem Abspielknopf je Satz; aeltere Testlaeufe waehlbar, Tabelle der Engines und Kerne. Neue Aktionen `tts_runs` und `tts_sample` in `api/admin.php` (nur GET, nur Inhaber); eine Probe wird nur geliefert, wenn ihr Lauf sie auflistet, sie ein echtes WAV ist und im Laufordner liegt (`api/tts_spike_store.php`). `var/` bleibt in nginx gesperrt.
- Tests: neu `tts-spike-selftest.py` (Pruef-Engine statt Sprache: Registrierung mit SHA-256, geaenderte Gewichte abgelehnt, Proben und Bericht, Lizenzregeln, feste Versionen, Probelauf des Skripts ohne Netz mit Kernlimit), `tts-spike-store-selftest.php` (Laeufe, oeffentliche Form, nur gelistete Proben, kein Weg aus dem Laufordner, auch nicht ueber Links) und `voice-samples-ui-selftest.cjs` (Chromium: Stimmen, Lizenz, deutsche Zahlen, Abspielen und Stoppen je Satz, Laufwahl, leerer Server, Admin sieht nichts, Handy ohne Querscrollen), in beiden Preflights.
- Keine Aenderung an Cores, Modelfile, Datenbank oder Warteschlange.

## 0.5.93 - 04.11.2026

- **Zwei veraltete Oberflaechentests nachgezogen:** Auf main 0.5.92 bestanden 76 Selbsttests, zwei schlugen fehl, beide wegen gewollter Aenderungen, nicht wegen Fehlern im Produkt.
- `settings-tabs-ui-selftest.cjs` erwartete nach KI-Profil mit der Pfeiltaste noch "Wissen"; seit 0.5.91 sitzt dort der Tab Personalisierung. Der Test geht jetzt beide Schritte und prueft auch im Tab Personalisierung, dass keine Schrift unter 11 px liegt.
- `browse-live-ui-selftest.cjs` erwartete, dass Bilder des Playwright-Browserfensters als "Aktuelle Seite" ins Quellenkarussell wandern. Das hat 0.5.88 auf Wunsch des Betreibers getrennt (das Karussell gehoert nur zur Websuche). Der Test prueft jetzt genau das: Ein Browserlauf fuellt das Karussell nie (Gegenprobe mit dem alten Verhalten schlaegt an).
- Die aktuelle Uebergabe nannte 0.5.92 noch "nicht gemergt" und den Stand vor 0.5.87 als naechsten Schritt; beides korrigiert.
- Keine Aenderung an Produktcode, Datenbank, Modelfile oder Konfiguration.

## 0.5.92 - 03.11.2026

- **Personalisierung repariert:** Das neue `api/personalization.php` aus 0.5.91 wurde von der Nginx-PHP-Allowlist nicht freigegeben, weshalb die funktionierende Einstellungsseite `HTTP_404` meldete.
- **Gezielte Freigabe:** `config/nginx.conf.template` (native) und `config/runtime/nginx.conf.template` (Container) lassen nur den neuen, authentifizierten API-Endpunkt zusaetzlich passieren. Alle anderen nicht freigegebenen PHP-Skripte bleiben gesperrt.
- **Regressionstest:** Der bestehende Personalisierungs-Selftest prueft jetzt, dass beide Nginx-Varianten die Route besitzen und der generische PHP-Deny weiterhin existiert; der Test laeuft bereits in beiden Preflights.
- **Installationsweg:** Der bestehende CoreAI-Updater generiert die Runtime-Nginx-Datei aus dem aktualisierten Template neu. Keine Datenbank-, Modell-, Chat- oder Sicherheitspolicy-Aenderungen.
- **Live-Abnahme offen:** Nach Merge und Update im angemeldeten Browser Personalisierung laden, speichern und erneut laden.

## 0.5.91 - 02.11.2026

- **Mein CoreAI / Personalisierung:** Kontogebundene Einstellungen fuer Maras Tonfall, Herzlichkeit, Begeisterung, Emojis, Ueberschriften, Visualisierung, benutzerdefinierte Stilwuensche, Schreibstil-Anpassung und knappe Direktantworten.
- **Echte Wirkung:** Antwort-Prompt in beiden Pfaden aktualisiert, ohne das operatorseitige Modelfile oder die Werkzeugprotokolle zu aendern. WEB, Playwright und private RAG-Lite-Suche koennen pro Konto zusaetzlich eingeschraenkt werden; Betreiber- und Nutzerpolicies bleiben Obergrenzen.
- **Bestehende Funktionen:** Memory-Schalter im neuen Bereich mit KI-Profil synchronisiert, Folgefrage-Buttons ein-/ausblendbar und Links zu Profilfoto, Wissen und Browseranzeige.
- **Server und Datenschutz:** Migration 022, authentifizierter CSRF-API-Endpunkt, pro-Konto-Persistenz mit Feldvalidierung, Account-Export aktualisiert, Loeschkaskade bei Kontoloeschung.
- **Rendering:** Dezente blau-goldene Markdown-Akzente in normalen Mara-Antworten, ohne ungeprueftes HTML.
- **Ehrliche Grenzen:** Referenzbilder fuer ImageGen, Live-Sprachchat und Connector-Suche nicht als wirkungslose Schalter angeboten.
- **QA:** Personalisierungs-Selftest in Container- und Native-Preflight aufgenommen. Echte Server-, Installer- und Mobile-Abnahme nach Merge erforderlich.

## 0.5.90 - 02.11.2026

- **Preflight-Reparatur:** Der Sitzungs-Selftest erwartete noch die alte History-Fallback-Zeile, die im 0.5.89-Hotfix bewusst ersetzt wurde. Diese veraltete Assertion blockierte sowohl CoreAI-Updater als auch den SSH-/Native-Preflight.
- **Schutz weiterhin aktiv:** Die neuen Assertions verlangen das atomare Erzeugen und Anzeigen der Chat-Historie, die sichere Rueckgabe der DOM-Referenz, getrennte Renderfehler und das Unterdruecken automatischer Retries bei einem solchen Anzeigefehler. Die anderen Sitzungs-, Rechte- und DB-Tests bleiben unveraendert.
- **Kein Produkt- oder Datenbankeingriff:** PHP-/Client-Verhalten unveraendert; lediglich Test-/Versions-/Changelog-Metadaten nachgezogen. Keine neuen GitHub Actions noetig.
- **Live-Pruefung offen:** Beide Preflights nach Installation erneut ausfuehren; die Fehlermeldung zum veralteten Test sollte verschwinden. Die Web-UI danach nochmals mit laufender Recherche testen.

## 0.5.89 - 01.11.2026

- **Notfallkorrektur nach Live-Test (02.11.2026):** Ein nicht initialisierter `list._history`-Verweis im WEB-Karussell loeste `Cannot set properties of undefined (setting 'hidden')` aus. Die Browseroberflaeche verwechselte diesen Darstellungsfehler mit einem API-Ausfall, loeschte beim erneuten Rendern die sichtbare Chat-Ansicht und wiederholte den Vorgang automatisch. Der Verweis ist jetzt korrekt initialisiert und die Verstecken-/Anzeigen-Regeln fuer die Quelle greifen.
- **Chat-Stabilitaet:** Verlauf wird in einem inaktiven DOM-Container vorbereitet und erst bei erfolgreichem Rendering ersetzt. Bei Renderfehlern bleiben sichtbare Nachrichten stehen; der Fehler wird als ANZEIGEFEHLER statt Serverfehler benannt, und die automatische History-Ladeschleife stoppt. Der Verlauf in MariaDB bleibt unveraendert.
- **Tests:** 156 UI-Assertions mit DOM-Double bestanden, Syntax von `coreui-work-events.js`, `console-app.js` und `coreui-net.js` geprueft. Echtes Chromium und Netcup-Live-Verhalten sind weiterhin vor Ort abzunehmen.
- WEB-Quellen gelangen sofort bei einem SSE-Treffer ins Favicon- und URL-Karussell; die langsame Erzaehlanimation blockiert sie nicht mehr.
- Das erste echte Websuch-Ereignis zeigt den laufenden Suchstatus ohne "Web wird durchsucht". Trefferlose Recherchen bleiben als solche kenntlich; keine Quellen werden vorgetaeuscht.
- Wiederholte Suchrunden und Schritt-Nummern erscheinen ausschliesslich in den eingeklappten technischen Details. Eine erste, natuerlich formulierte Recherchemeldung bleibt wie Maras normaler Nachrichtentext sichtbar.
- Mehrfache Fortschritts-Zeilen und die redundante Schritte-/Werkzeuge-Gesamtzahl wurden im Nachrichtenfluss reduziert. Browserfenster-Schalter und Codefenster aus 0.5.88 bleiben erhalten.
- Regressionstest mit aktiver Textanimationswarteschlange, sofortigem Live-Treffer, URL-Wechsel, mehrfacher Suche und erfolgloser Websuche.

## 0.5.88 - 01.11.2026

- Normale [WEB]-Suche zeigt gefundene Webseiten als wechselndes Favicon-/URL-Karussell direkt in Maras Fortschritt, statt einer ausgeschriebenen Liste oder der Beschriftung "Web wird durchsucht". Die Detailquellen bleiben ausklappbar. Suchtreffer werden nicht als besucht ausgegeben.
- [BROWSE] nutzt weiterhin das eigenstaendige Playwright-Livefenster. Neue Anzeigeoption fuer das komplette Browserfenster: ausgeschaltet erscheint stattdessen "Web wird durchsucht". Die bisherige Option fuer die Frame-Bewegung bleibt separat.
- Live-Quelltextvorschau und Codefenster in Maras fertiger Nachricht sind in aufklappbare Schritte verschoben. Code wird nicht ueber den Chat verbreitert; Kopieren bleibt vorhanden.
- Keine Aenderung der Modellqueue, des Browser-Workers, der Toolformate, des Game-Repos oder des Modelfiles.
- Nur Quellbranch; kein Deploy und keine Live-Abnahme. Version- und Browserpreflights vor Merge ausfuehren.


CoreAI: TCI Interface gehoert zur Quantum-Softwarefamilie und wird bis zur finalen Aufnahme in den STU-Repack eigenstaendig versioniert. Historische Changelogs dokumentieren die frueheren Produktnamen unveraendert.

## 0.5.87 - 01.11.2026

- Fortschritt erscheint dauerhaft als Teil von Maras Nachricht, ohne Arbeitsweg-Ueberschrift oder aeusseren Klappschalter. Nur Schrittgruppen und technische Infos bleiben klappbar; Fehler tragen ein rotes Warndreieck neben dem Info-Symbol statt einer roten Linie.
- Wichtige Starts ausserhalb des Projektbaus (Python, Websuche, Browser, Anhaenge, Wissenssuche) erscheinen als oeffentliche Fortschrittsnotizen aus echten Ereignissen.
- Websuchtreffer werden mit Titel, Domain und Favicon (Buchstaben-Fallback) angezeigt und als Suchtreffer gekennzeichnet. Der Live-Browser zeigt die tatsaechlichen Frame-URLs als aktuelle bzw. besuchte Seiten, ohne Duplikate pro URL.
- Recherche-Metadaten erlauben nur oeffentliche HTTP(S)-Adressen ohne Zugangsdaten, Query oder Fragment; Titel werden als Text gerendert. Favicon-Abrufe senden keinen Referrer. Die vorhandene Browseransicht bleibt erhalten.
- Python-Worker uebernimmt ausschliesslich Uploads der gebundenen Nachricht nach Pruefung von Nutzer, Session und Revision. Legacy-file_uuid bleibt lesbar; keine beliebigen Modellpfade oder vorherigen Chats.
- Originalbytes werden mit Groessenpruefung und SHA-256 in einen separaten, schreibgeschuetzten Job-Input kopiert. Das Modell erhaelt den Manifest-Vertrag; der private Medienstore bleibt ausserhalb des Containers.
- ZIP-Pruefung vor Ausfuehrung: Traversal, Symlinks/Spezialdateien, doppelte Pfade, Dateipfad-Kollisionen, verschluesselte/defekte Archive und Entpacklimits werden abgewiesen. Kein Host-Extract.
- Fehlende Eingaben starten keinen Container. Python-Exitcodes ungleich null erzeugen den Jobstatus error statt done; vorhandene Teilausgaben bleiben als partiell markiert.
- Neues Offline-Selftest-Skript in beiden Preflights. Bestehende Docker-Testdoubles an den vierten, schreibgeschuetzten Mount angepasst.
- Abgrenzung: Projekt-Writer-Vollstaendigkeit, Datei-Wiederaufnahme, Ollama-Diagnose und Game-/Skill-Bereinigung bleiben eigene Folgeschritte. Keine Aenderung an Modelfile, Modellqueue oder Skill-Loader.

## 0.5.86 - 30.10.2026

- **Maras Erinnerungen ohne Kuerzung:** Laengere Eintraege im Memory waren abgeschnitten. Ursache: Beim automatischen Merken schnitt der Server jeden Fakt hart nach 240 Zeichen ab (mitten im Satz), und beim Einfuegen in Maras Prompt nochmals. Jetzt wird jede Erinnerung vollstaendig gespeichert und vollstaendig verwendet.
- **Ganze Erinnerungen im Prompt:** Statt einzelne Fakten zu kuerzen, bekommt das Gedaechtnis ein Budget je Kontextfenster (12000 Zeichen bei grossem oder unbekanntem Fenster, 3000 bis 8K, 1500 bis 4K). Die passendsten Erinnerungen kommen ganz hinein; passt eine nicht mehr, bleibt sie fuer diese Antwort draussen und die naechste wird versucht. Nie wird ein Fakt halbiert.
- **Auch von Hand laenger:** Der Memory-Tab erlaubte 1000 Zeichen, Admin Core 2000; beide jetzt 8000. Diese Grenze von 8000 Zeichen gilt ueberall nur als Schutz gegen ausufernde Ausgaben: Laengeres wird gar nicht gespeichert statt abgeschnitten. Die alte Einstellung `STU_EMBER_REFLECT_MAX_FACT_LEN` entfaellt.
- Hinweis: Schon gekuerzte Eintraege lassen sich nicht wiederherstellen, der abgeschnittene Teil wurde nie gespeichert. Sie lassen sich unter Admin Core > Memory (global) bearbeiten oder loeschen; Mara merkt sie sich beim naechsten Mal vollstaendig.
- Tests: neu `memory-length-selftest.php` (ganze Fakten, Budget je Fenster, nichts kuerzt mehr), in beiden Preflights.

## 0.5.85 - 29.10.2026

- **Konten bearbeiten (BEARBEITEN):** Unter Admin Core > Benutzer klappt BEARBEITEN pro Konto ein Panel mit Abschnitten auf. Es gelten dieselben Regeln wie beim Loeschen: Der Inhaber bearbeitet Admins, Nutzer und Gaeste, ein Admin nur Nutzer und Gaeste; ein anderes Inhaber-Konto und Maras Systemkonto bleiben unberuehrt.
- **Name und E-Mail:** Anzeigename und Login-E-Mail aendern (bereinigt, gueltig, nur einmal vergeben: `username_taken`). Gaeste behalten ihre automatische Kennung, nur der Name ist aenderbar. Auch am eigenen Konto moeglich.
- **Passwort und Anmeldungen:** Neues Passwort setzen (mindestens 12 Zeichen); dabei werden alle Anmeldungen des Kontos beendet, damit alte Geraete nicht angemeldet bleiben. "Alle Geraete abmelden" beendet die Anmeldungen ohne neues Passwort; das Panel zeigt, wie viele aktiv sind. Gaeste haben kein Passwort. Am eigenen Konto gibt es das hier nicht, dafuer bleibt der Tab Konto (mit altem Passwort).
- **Werkzeuge pro Konto:** Im selben Panel lassen sich Websuche, Browser und Python fuer ein Konto sperren (Haken weg). Der globale Schalter unter Betrieb bleibt die Obergrenze: Was dort aus ist, steht im Panel als "global aus" und bleibt fuer alle aus. Die Sperre greift an der zentralen Stelle, ueber die jedes Werkzeug geht (Prompt, Arbeitsschleife, Datei-Auftraege), ab der naechsten Nachricht. Neue Tabelle `stu_user_policies` (Migration 021), die auch die Limits des naechsten Schritts aufnimmt; ohne eigene Zeile gelten die Standards. Fuer das eigene Konto gibt es keine Sperren (`own_policy`).
- **Limits pro Konto:** Nachrichten pro Tag (leer = ohne Grenze; gezaehlt 24 Stunden ab der ersten Nachricht, beim Senden, neu Generieren und Bearbeiten; das Panel zeigt "Heute gesendet: n von m") und das groesste Kontextfenster. Ist das Tageslimit erreicht, sagt der Chat es und nennt, ab wann es wieder geht (`daily_message_limit`, 429); eine abgelehnte Nachricht zaehlt nicht. Das Fenster-Limit kuerzt nur eine eigene Wahl, die darueber liegt; ohne eigene Wahl entscheidet weiter das Modelfile, nichts wird angehoben. Der Schieberegler im KI-Profil zeigt nur die erlaubten Stufen, Speichern darueber wird abgelehnt (`num_ctx_not_allowed`).
- **Haekchen in Tabellen-Panels:** Eine allgemeine Regel fuer Tabellenfelder (volle Breite, 42 px hoch) machte Haekchen gross, besonders ausgegraute; Haekchen haben dort jetzt eine feste Groesse (auch bei den Core-Freigaben).
- Jede Aenderung steht im Admin-Audit (`user_identity`, `user_password_set`, `user_logout_all`, `user_policy`), das Passwort nie.
- **Datenbank-Tests ohne Rueckstaende:** Ein `CREATE TABLE IF NOT EXISTS` (App-Einstellungen) beendet in MariaDB eine offene Transaktion still; ein Test haette so Testkonten hinterlassen. Die Tabelle wird jetzt vor der Transaktion angelegt, und alle drei Datenbank-Tests pruefen vor dem Rollback, dass die Transaktion noch offen ist.
- Tests: neu `account-admin-selftest.php` (Regeln, Verdrahtung; mit Datenbank Passwort, Abmelden, Name und E-Mail mit Rollback) und `user-policy-selftest.php` (Werkzeuge und Limits pro Konto, global aus bleibt aus; mit Datenbank Speichern, Pruefung der Eingaben, die Sperre beim Start einer Antwort, Tageslimit mit Rueckgabe und gekuerztes Fenster), in beiden Preflights; der Einstellungs-Browser-Test bearbeitet ein Konto (Name und E-Mail, Passwort erst ab 12 Zeichen, alle Geraete abmelden) und prueft eigenes Konto, Gast und Admin-Sicht. Lokal gegen MariaDB 10.11 geprueft.

## 0.5.84 - 29.10.2026

- **Benutzer loeschen:** Unter Admin Core > Benutzer hat jede Zeile, die man loeschen darf, den Knopf LOESCHEN. Er klappt eine Zeile auf, die sagt, was alles geht, und verlangt die E-Mail des Kontos als Bestaetigung (Gross- und Kleinschreibung egal); erst dann wird ENDGUELTIG LOESCHEN aktiv. Danach meldet die Seite, wie viele Chats, Nachrichten und Dateien entfernt wurden.
- **Wer wen loeschen darf (Server prueft):** Der Inhaber loescht Admins, Nutzer und Gaeste; ein Admin nur Nutzer und Gaeste. Niemand loescht sich selbst, ein Inhaber-Konto oder Maras Systemkonto. Laeuft fuer das Konto gerade etwas (Antwort, Browser, Python, Warteschlange), wird nichts geloescht und die Seite bittet, kurz zu warten.
- **Was geloescht wird:** alle Chats mit Nachrichten, Anhaengen, Dateiausgaben, Browser- und Python-Jobs, Arbeitsschritten und Plaenen (ueber die geprueften Chat-Loeschung), hochgeladene Dateien, die nie in einem Chat landeten, Wissen mit Abschnitten und Dateien, Maras Erinnerungen an das Konto und seine Figur, Profil und Avatare, KI-Einstellungen, Core-Freigaben, Skills, Anmeldungen und Komprimier-Archive. Globale Fakten, die das Konto einmal angelegt hat, bleiben fuer alle erhalten, nur ohne Verweis aufs Konto. Im Admin-Audit bleibt ein Eintrag mit E-Mail, Rolle und Zahlen.
- **Alles oder nichts:** Der Datenbankteil laeuft in einer Transaktion; Dateien werden erst nach dem Abschluss entfernt und nur in ihren bekannten Ordnern (keine Pfade, keine Symlinks nach aussen).
- Tests: neu `account-delete-selftest.php` (Rechte, Bestaetigung, Dateien, Verdrahtung; mit Datenbank eine vollstaendige Loeschung eines Testkontos mit Chats, Dateien, Wissen und Erinnerungen, danach Rollback; fremde Konten bleiben unberuehrt), in beiden Preflights. Der Einstellungs-Browser-Test loescht als Inhaber ein Konto mit Bestaetigung und prueft, dass ein Admin das Inhaber-Konto nicht loeschen kann. Lokal gegen MariaDB 10.11 mit allen Migrationen geprueft, auch mit echtem Commit und echten Dateien.

## 0.5.83 - 29.10.2026

- **Eingabefeld springt nach dem Senden zurueck:** Waechst das Feld durch mehrere Zeilen, blieb es nach dem Absenden leer, aber gross. Ursache: Der Text wurde an zehn Stellen per Code geleert oder gesetzt (Senden, Vormerken, Bearbeiten und Abbrechen, `/komprimieren`, langer Text als Anhang); das loest kein Eingabe-Ereignis aus, die Hoehe wurde nie neu berechnet. Jetzt laeuft jede Aenderung ueber eine Funktion, die die Hoehe anpasst. Im echten Browser geprueft: vorher 128 px nach dem Senden, jetzt 32 px.
- **Legende nur mit Maras Cores:** Unter "Core-Stufen" stehen nur noch die TCI-Stufen (Schnell bis Premium) mit ihren Gemma-Cores. Modelle mit eigenem Namen, die nicht zu CoreAI gehoeren (etwa gpt-oss), erscheinen dort nicht mehr; im Core-Menue stehen sie wie bisher unter Maras festen Stufen, solange sie in Ollama installiert sind.
- **Ollama-Liste laedt mit dem Chat:** Das Core-Menue holt die aktuelle Ollama-Liste schon beim Oeffnen des Chats (und beim Aufklappen erneut), Punkte und Eintraege stimmen damit sofort.
- **Modell-Freigaben pro Benutzer:** Maras Cores (die Gemma-4-Stufen, lokal oder Cloud, und Cores aus ihrem Modelfile) stehen allen Konten offen. Andere Modelle in Ollama (eigene Namen, etwa ein privates Cloud-Modell wie gpt-oss) nutzt nur der Inhaber; unter Admin Core > Benutzer gibt er sie in der neuen Spalte CORES pro Konto frei (auch fuer Admins). Der Server prueft das bei der Modellliste, bei der Wahl im Core-Menue und im KI-Profil (`model_not_allowed`) und zu Beginn jeder Antwort: Wird eine Freigabe entzogen, antwortet Mara ab der naechsten Nachricht mit dem Standard-Core. Neue Tabelle `stu_user_model_access` (Migration 020), jede Aenderung im Admin-Audit.
- **Update-Fenster (CoreAI aktualisiert sich selbst):** Landet ein neuer Merge auf `main`, bemerkt das der Server innerhalb von 10 Minuten (systemd-Timer, nur `git ls-remote`, kein Download). Der Inhaber bekommt bei jedem Laden ein leicht transparentes, mattgoldenes Fenster ueber ein Drittel des Bildschirms mit Versionen und den Changelog-Abschnitten seit der installierten Version; "Spaeter" blendet es bis zum naechsten Laden aus, in den Einstellungen unter System steht die Karte "CoreAI-Update" (Stand, "Jetzt pruefen", Fenster oeffnen). "Update starten" (Haken "Ollama danach neu starten", vorbelegt) zeigt allen offenen Seiten "Bitte auf Neustart warten" mit den Schritten Sichern, Laden, Installieren, Neustart; die Seite laedt neu, sobald CoreAI auf dem neuen Stand zurueck ist, statt blind nach einer festen Zeit.
- **Echter Installationsfortschritt statt geschaetzter Zeit:** Der Update-Dienst liest die Ausgabe von Setup, Installer und Preflight mit und macht daraus Prozent und den aktuellen Schritt ("Die Images werden gebaut.", "Die Datenbank-Migrationen laufen.", "Der Preflight prueft alle Funktionen." und so weiter): Sicherung 0 bis 8, Laden bis 10, Installation 10 bis 90 (20 Wegmarken, Docker-Build-Schritte und Preflight-Zeilen fuellen ihre Abschnitte; die Preflight-Laenge merkt er sich fuers naechste Mal), Neustart bis 100. Das Fenster zeigt einen Balken (dunkles Marineblau ins CoreAI-Blau, Komplementaerfarbe zu Gold, mit Lichtschimmer solange der Server arbeitet), den Prozentwert und die Laufzeit. Der Balken geht nie zurueck; waehrend PHP und Web neu starten, bleibt der letzte Stand stehen mit dem Hinweis, dass CoreAI gerade neu startet. Die Ausgabe landet weiterhin vollstaendig im Update-Protokoll; ein Fehler beim Mitlesen bricht die Installation nie ab.
- **So laeuft das Update:** Die Weboberflaeche fuehrt nie einen Befehl aus, sie legt nur eine Anfragedatei in `var/update-request` ab (nur Inhaber, CSRF, Admin-Audit). Ein systemd-Dienst auf dem Host (`scripts/coreai-updater.sh`, von `install.sh` eingerichtet) sichert zuerst die Datenbank nach `var/backups` (die letzten 5), laedt das offizielle `setup.sh` genau dieses Commits von `main` und fuehrt es aus (prueft vorher, dass es in diese Installation installiert), startet Python- und Browse-Worker neu und auf Wunsch `systemctl restart ollama`. Status und Protokoll stehen in `var/update` (nur lesbar fuer die Weboberflaeche); schlaegt etwas fehl, sieht der Inhaber die letzten Protokollzeilen und kann es erneut versuchen. Ein abgebrochenes Update (Serverneustart) wird beim naechsten Pruefen als unterbrochen gemeldet.
- **Angemeldet bleiben nach dem Update:** PHP-Sitzungen liegen jetzt in `var/php_sessions` auf dem Host statt im Container; ein neu erstellter PHP-Container meldet niemanden mehr ab (Fallback auf den Temp-Ordner, falls der Ordner fehlt). Die Commit-Markierung `var/dev_source_commit` ist fuer den Webserver lesbar, damit das Fenster den installierten Stand vergleicht.
- **Einmalig:** Der Update-Dienst kommt mit diesem Stand. Das Update auf 0.5.83 selbst laeuft noch ueber den Setup-Einzeiler, ab dann ueber das Fenster.
- Tests: Frontend-Regressionstest sichert, dass das Eingabefeld nur noch ueber die Hoehen-Funktion geaendert wird; Core-Chip-Test prueft Legende ohne fremde Modelle und das Laden der Liste beim Chat-Start. Neu: `model-access-selftest.php` (beide Preflights); der Einstellungs-Browser-Test gibt als Inhaber ein Modell frei und prueft, dass ein Admin es nicht kann. Neu fuer das Update: `update-selftest.php` (Fenster nur bei neuem Commit, Anfragen, Zustaende, Verdrahtung), `tests/update-runner-selftest.sh` (Host-Updater mit nachgebautem git, curl und systemd: Sicherung zuerst, fremdes Ziel abgelehnt, Symlink-Anfragen verworfen, Fehlerfaelle, Sperre; jede Fortschritts-Wegmarke muss in Setup, Installer oder Preflight vorkommen, Docker-Build- und Preflight-Anteile, Ausgabe unveraendert durchgereicht, auch bei Binaerdaten) und `update-ui-selftest.cjs` (Chromium: Drittel des Bildschirms, Spaeter, Start mit Ollama-Wahl, echter Prozentwert und Schritt vom Server, kein Zurueckfallen, letzter Stand bleibt bei 502, Neuladen erst nach dem Neustart, Fehlerprotokoll, Nutzer, Handy). Der Preflight prueft zusaetzlich, dass der Update-Dienst aktiv ist und die neuen Ordner beschreibbar sind.

## 0.5.82 - 29.10.2026

- **Skill-Referenzen angebunden:** Die Referenzplaene der Skills (`references/*.md`, bei 48 Skills, zum Beispiel Quellen- und Gueltigkeitsregeln der Rechts-Skills oder Zielumfang und Abnahme der Office-Skills) waren bisher nur Repository-Dokumente. Mara laedt sie jetzt auf Anforderung mit `[SKILL: kennung/references/IMPLEMENTATION.md]`, als Schritt ihrer Arbeitsschleife wie einen Skill. Ein geladener Skill nennt seine Referenz am Ende ("Referenz bei Bedarf"), und eine Referenz bringt ihren Skill mit, falls er noch fehlt.
- **Geplante Werkzeuge bleiben geplant:** Eine Referenz steht im vertrauenswuerdigen Skill-Block mit dem Hinweis, dass dort genannte Werkzeuge nur gelten, wenn sie in Maras Werkzeugprotokoll stehen; sonst nennt sie sie als fehlend und behauptet kein Ergebnis. Die Plaene bleiben so die Uebersicht, was noch fehlt.
- **Grenzen:** nur Markdown-Dateien aus dem `references/`-Ordner eines registrierten Skills (Pfad gegen den echten Ordner geprueft, Gross- und Kleinschreibung egal), hoechstens 4000 Byte je Datei, nichts wird abgeschnitten. Je Antwort zwei Referenzen bei grossem Kontextfenster, eine bis 8192 Tokens, keine bei 4096. Skripte werden nie geladen oder ausgefuehrt.
- **Texte angepasst:** Skills und Referenzplaene, die "wird nicht geladen" sagten, nennen jetzt den Marker zum Nachladen; die Skill-Doku und die Werkzeugluecken-Uebersicht beschreiben den Ressourcenlader.
- **Test repariert:** `skills-selftest.php` erwartete nach dem Kuerzen der Titel noch "Python-Programme" und schlug in 0.5.81 fehl (auch im Server-Preflight); er liest den Titel jetzt aus dem Katalog. Neu im Test: alle Referenzen ladbar, Pfadschutz, Budget je Fenster, Referenz im Block, Arbeitsschleife.

## 0.5.81 - 29.10.2026

- **Allround-Skill-Bibliothek auf 106 erweitert:** 73 neue Fach-Skills im Vergleich zu den urspruenglichen 33. Enthalten sind alle 19 Anthropic-Referenznamen, zusaetzliche OpenAI-/Codex-inspirierte Prozesse und **20 eigene Rechts-Skills** fuer Bundes-/Landes-/EU-Recht, Bescheide, Vertrage, Rechtsbehelfe, Fristen, Sozialrecht, Miete, Verbraucher, Arbeitsrecht, Datenschutz, Urheber-/Markenrecht, Steuer, Verfahren und weitere Themen.
- **Unabhaengige AgenticSkills.io-Kurierung ausgewertet:** Sechs weitere eigene Skills zu sicherer Skill-Entdeckung, SEO-Audit, Marketingplanung, Mobile-App-Entwicklung, Property-Based-Testing und Datenbanktuning. Alle mit SKILL.md und vollem Werkzeug-/Abnahmeplan, Quellen- und Sicherheitsmatrix unter `docs/COREAI_AGENTICSKILLS_REFERENCE.md`. Keine externen Installer, MCP-Server oder fremden Skripte automatisch ausgefuehrt.
- **Gesetze nicht aus alten Modelldaten behaupten:** Jede der 20 rechtlichen SKILL.md-Anleitungen verlangt vor konkreten Rechtsaussagen einen Onlineabgleich anhand offizieller Quellen. Massgeblich sind sowohl der Rechtsstand am Ereignistag als auch die heutige Fassung; Aenderungsgesetze, Verkuendung, Inkrafttreten, Uebergangs-/Rueckwirkungsrecht und neue Urteile werden geprueft. Kein Webzugriff = keine Behauptung einer verifizierten aktuellen Rechtslage. Pruefregeln: `docs/COREAI_LEGAL_CURRENTNESS.md`.
- **Vollstaendige Entwicklungsplaene:** Alle 23 neuen Skills haben eigene `references/IMPLEMENTATION.md` mit Funktionsumfang, Toolbedarf und Abnahme. `docs/COREAI_SKILL_CAPABILITY_GAPS.md` und ROADMAP verbinden 20 Rechts-Workflows sowie Finanzanalyse, Wissenschaft und IT-Bedrohungsmodelle mit noch fehlenden Werkzeugen. Die urspruenglichen 19 Anthropic-Skills besitzen weiterhin ebenfalls ihre eigenen Sollplaene.
- **Kontext bleibt im Budget:** 106 registrierte Skills mit kompakten Beschreibungen; die volle Index-Bibliothek unter dem bestehenden Limit von 3600 Byte. Der einzige Pflicht-Skill `werkzeuge` wird nicht geaendert.
- **Keine Laufzeitaenderung:** Automatische Auswahl und `[SKILL:]`-Nachladen, Loader, Modelfile, Berechtigungen, Game-Trennung und serielle Modellwarteschlange bleiben unveraendert. Zusatzreferenzen dienen zunaechst als Entwicklungsplaene; der heutige Loader liest nur die einzelnen `SKILL.md`-Texte.
- **Pruefung:** Statische Katalog-/Referenz-/Groessen-/Integritaetschecks. PHP-Laufzeit-Selbsttest, Versionsgate, Server- und Android-Livetest bleiben bis zu realer Ausfuehrung offen; keine GitHub Actions gestartet.

## 0.5.80 - 28.10.2026

- **Skills als intelligentes System:** Mara hat jetzt immer alle 33 Skills und waehlt selbst, wie man es von Claude oder GPT kennt. Offensichtlich passende Skills laedt der Server weiterhin vorab (spart dem lokalen Core einen Rechenschritt), alle uebrigen stehen als kurze Skill-Bibliothek in ihrem Prompt. Mit `[SKILL: kennung]` (hoechstens zwei auf einmal) laedt sie einen nach, als Schritt ihrer Arbeitsschleife; im Arbeitsweg steht dann "Schritt n: Skill geladen".
- **Anleitung bleibt Anleitung:** Ein nachgeladener Skill kommt in den vertrauenswuerdigen Skill-Block oben im Prompt, nicht zu den Werkzeugergebnissen, deren Anweisungen Mara nicht befolgen darf. Der Schritt meldet nur "Geladen", die Bibliothek fuehrt den Skill danach als schon geladen.
- **Passend zum Kontextfenster:** Die Bibliothek zeigt bei grossem Fenster die Beschreibungen, bis 8192 Tokens die Titel und bis 4096 nur die Kennungen. Datei-Auftraege laufen ohne Arbeitsschleife; dort bleibt es bei der Vorauswahl, die Liste entfaellt. Im Game-Kanal gibt es keine Skills.
- **Keine Skill-Schalter mehr:** Der Tab "Skills" in den Einstellungen, `api/user_skills.php` und `js/skills-settings.js` sind entfernt (die Tabelle aus Migration 014 bleibt unbenutzt liegen). `/skill kennung` und `$kennung` geben einen Skill weiterhin vor. Die Infokaesten zeigen "N weitere waehlt Mara selbst". `[SKILL: ...]` wird ueberall aus sichtbarem Text entfernt (Server, Chat, Browser-Bericht, Komprimieren).
- Tests: `skills-selftest.php` neu (Vorauswahl, Bibliothek je Fenster, Marker auch nicht aus Code, Nachladen in den Block, echter Durchlauf der Arbeitsschleife, Datei-Auftrag ohne Bibliothek, Game-Kanal, keine Schalter); `skills-ui-selftest.cjs` entfaellt mit den Schaltern; Insights- und Einstellungs-Tests angepasst.

## 0.5.79 - 28.10.2026

- **Browserfenster kompakt:** Das Live-Fenster ist im Chat hoechstens 600 Pixel breit (eine spaetere Regel gab Mara-Nachrichten die volle Spaltenbreite, das Fenster war dadurch riesig). Der Knopf ⤢ in der Kopfzeile vergroessert es auf volle Breite und wieder zurueck.
- **Mara prueft mehrere Quellen:** Sie haelt bei jeder Aktion Notizen fest (`notiz`), die der jeweiligen Seite als Quelle zugeordnet werden und in jedem weiteren Schritt mitlaufen; vorher ging alles verloren, sobald sie eine Seite verliess. Sie kann mitten in der Recherche neu suchen (`search`, hoechstens drei Suchen je Auftrag). Meldet sie zu frueh fertig, prueft sie einmal noch eine zweite Webseite (`STU_EMBER_BROWSE_MIN_SOURCES`, Standard 2). Ihr Bericht nennt die Quellen und sagt, wo sie sich widersprechen.
- **Cursor bewegt sich wirklich:** Oeffnet Mara einen Treffer, faehrt der Cursor zum Link und klickt ihn (vorher sprang die Seite einfach um). Waehrend ihr Core rechnet, liest der Cursor die echten Textbloecke der Seite entlang (reine Cursor-Schritte ohne neues Bild); das leichte Wackeln bleibt nur fuer aeltere Worker.
- **Cookie-Banner vor jedem Schritt:** Banner, die erst nach dem Laden erscheinen (Cookiebot, WELT), werden vor jedem Schritt abgelehnt, nicht nur direkt nach dem Seitenwechsel.
- **Nie eine leere Antwort:** Maras Modelfile erlaubt ihr Werkzeugmarker; antwortet sie im Bericht nur mit `[BROWSE: ...]` o. Ae., zeigte der Chat eine leere Blase. Der Bericht sagt jetzt ausdruecklich, dass keine Werkzeuge mehr gehen, Marker und `[PY]`-Bloecke werden entfernt, und bleibt nichts uebrig, steht ein Bericht aus Befund, Notizen und Quellen im Chat.
- **AFK-System entfernt (Reste des Game-Chats):** Keine Meldung "Mara ist gerade nicht an der Tastatur" mehr unter dem Browser, kein AFK-Status beim Browsen oder Antworten, keine selbststaendige AFK-Pause, keine Befehle `/afk` und `/back`; die Aktion `set_afk` antwortet `afk_removed`.
- **CoreAI-Rollen statt Game-Raenge:** Inhaber (0), Admin (1), Nutzer (4) und Gast (eigenes Merkmal). Game- und Chat-Moderator gibt es nicht mehr; Migration 019 macht bestehende Konten mit Stufe 2 oder 3 zu Nutzern (sie hatten in CoreAI keine eigene Funktion). Admin-Bereich, Einstellungen und `auth.php?action=me` (`role`) zeigen die Namen, ein Gast bleibt Gast.
- **Captcha bei Gast-Zugang und Registrierung:** selbst gehostet, ohne Dritte und ohne Tracking (Prinzip ALTCHA): Der Server stellt eine signierte Rechenaufgabe, der Browser rechnet etwa eine Sekunde (Handy zwei bis drei), der Knopf zeigt den Fortschritt. Jede Loesung gilt einmal und 10 Minuten; abgelaufene werden automatisch einmal neu geloest. Ein bekanntes Geraet (Geraetemerkmal) braucht kein Captcha. Schalter im Admin-Bereich (Standard an).
- **Gaeste nutzen den Standard-Core:** Core und Kontextfenster sind zwar je Konto gespeichert, ein Wechsel laedt aber einen anderen Core in den Arbeitsspeicher, den alle teilen. Gaeste koennen beides nicht mehr aendern (Core-Menue, KI-Profil, und zur Laufzeit erzwungen). Installieren, Aktualisieren, Deinstallieren und Cloud bleiben Admins vorbehalten; alle anderen Einstellungen eines Gastes betreffen nur sein eigenes Konto.
- **Status-Punkte im Core-Menue:** Gruen ist nur noch der Core, mit dem Mara dir gerade antwortet; installierte Cores in Bereitschaft sind gelb, fehlende oder nicht erreichbare rot. Das goldene Pulsieren beim Wechsel bleibt. Die Legende am Eingabefeld erklaert die Farben.
- **Keine Ollama-Liste mehr in den Einstellungen:** Das Feld "Lokaler Core" im KI-Profil ist weg, den Core waehlt man im Chat. Der Core-Pfad bleibt. Speichern des KI-Profils laesst den im Chat gewaehlten Core unveraendert (auch einen, den Ollama nicht mehr kennt).
- **Einstellungen neu: eine Seite mit Tabs:** Links (auf dem Handy oben als Leiste) waehlt man die Kategorie, rechts erscheint nur diese, jede mit eigenen Karten: Start, Anzeige, Profil, KI-Profil, Skills, Wissen, Memory, Konto und System. Die Startseite zeigt Begruessung und Rolle, Core und Denken, Systemstatus, Wissen und Memory auf einen Blick, dazu Kacheln fuer alle Kategorien. Die Adresse merkt sich den Tab (`settings.html#ki-profil`), Pfeiltasten wechseln zwischen Tabs.
- **Admin Core neu gestaltet und in die Einstellungen geholt:** Fuer Inhaber und Admins erscheint unter den eigenen Kategorien die Gruppe Admin Core mit Uebersicht, Benutzer, Zugang und Schutz, Betrieb, Memory (global), RAG-Lore, Protokoll und Audit. Schalter wie im Rest von CoreAI, Felder mit Erklaerung, keine Schrift mehr unter 11 Pixel (vorher 7 bis 9 Pixel in Monospace, unlesbar und pixelig). Jede Kategorie laedt ihre Daten erst beim Oeffnen. `admin/index.html` leitet auf den passenden Tab weiter, alte Lesezeichen (`#users` usw.) funktionieren weiter; `css/admin.css` entfaellt.
- Tests: neue `captcha-selftest.php` und `roles-guest-selftest.php` in beiden Preflights; Browser-, Live-Ansicht- und Login-Tests erweitert (echter Chromium-Lauf mit zwei Webseiten, neuer Suche und lesendem Cursor; Login-Seite loest eine echte Aufgabe). Neuer Browser-Test `settings-tabs-ui-selftest.cjs` (Tabs, Rollen, Speichern, Schriftgroessen, Handy-Breite, alte Admin-Adresse; laeuft im Preflight, wenn Playwright fuer Node installiert ist).

## 0.5.78 - 28.10.2026

- **Schutz gegen Mehrfach-Gaeste (Betreiberfrage):** Bisher bekam ein neuer Gast immer 5 frische Nachrichten, und dafuer reichte schon das Schliessen des Browsers (Sitzungscookie), Browserdaten loeschen oder ein privates Fenster. Jetzt:
  - Ein Geraetemerkmal (Cookie, 30 Tage, in der Datenbank nur als Hash) fuehrt zurueck ins alte Gastkonto mit dem, was dort uebrig ist.
  - Alle Gaeste aus demselben Netzwerk (IPv4-Adresse, IPv6 als /64) teilen sich ihre Nachrichten fuer 24 Stunden ("Gaeste pro Netzwerk und Tag", Standard 1, also 5 Nachrichten); wer Daten loescht, bekommt nur den Rest, danach "fuer heute aufgebraucht, wieder ab HH:MM".
  - Ein Tagesdeckel fuer alle Gaeste zusammen ("Gast-Nachrichten pro Tag", Standard 200, 0 = ohne Grenze) begrenzt auch Adresswechsler.
  - Abgelehnte Nachrichten zaehlen nicht, gesperrte Gaeste bleiben gesperrt.
- **Ratenlimits auf dem Server:** `stu_rate_limit` zaehlte nur in der PHP-Sitzung, ohne Cookie also bei null. Jetzt zaehlt der Server zusaetzlich je Netzwerk (Login, Registrieren, Gast, Passwort vergessen), und Login-Fehlversuche werden je Konto gedrosselt: 10 je Konto und Netzwerk, 50 je Konto insgesamt in 15 Minuten, danach `too_many_attempts`.
- **Echte Besucher-Adresse hinter dem Reverse-Proxy:** CoreAI lauscht auf 127.0.0.1, PHP sah fuer alle Besucher dieselbe Adresse. `X-Forwarded-For` wird jetzt von rechts gelesen und nur lokalen Proxys geglaubt (`STU_TRUSTED_PROXIES`, Standard lokale Netze), gefaelschte Eintraege links gewinnen nie. Sendet der Proxy den Kopf nicht, bleiben die Netzwerk-Regeln aus (sonst teilten sich alle Besucher ein Limit); der Admin-Bereich zeigt dann eine Warnung mit der fehlenden Proxy-Zeile.
- Datenschutz: neue Tabelle `stu_abuse_counters` (Migration 018) speichert nur HMAC-Schluessel mit Server-Geheimnis, keine IP- oder E-Mail-Adressen; Zeilen verfallen mit ihrem Zeitfenster.
- Tests: neue `abuse-guard-selftest.php` (SQLite im Speicher; eine Gegenprobe ohne Netzwerk-Regel schlaegt fehl) in beiden Preflights; Login- und Admin-Seite erklaeren die neuen Grenzen. Neue Migration 018, `health.php` prueft die Tabelle.

## 0.5.77 - 28.10.2026

- **Registrieren auf der Login-Seite:** Ist im Admin-Bereich (Runtime, "Oeffentliche Registrierung") die Registrierung eingeschaltet, zeigt die Login-Seite "Noch kein Konto? Registrieren". Das Formular fragt E-Mail, optional einen Anzeigenamen und das Passwort zweimal (mindestens 8 Zeichen) und nutzt die vorhandene Registrierung des Servers; neue Konten sind normale Nutzer. Ist die Registrierung aus, bleibt der Knopf verborgen und der Server lehnt weiter ab. Vorher gab es die Registrierung nur im Server, die Login-Seite bot sie nie an.
- Die Abfrage `auth.php?action=me` meldet ohne Anmeldung, ob Registrierung und Gast-Zugang offen sind; Registrierung und Login-Seite nutzen dieselbe Pruefung (`coreui_registration_enabled`).
- **Als Gast chatten:** Ist im Admin-Bereich (Runtime) "Gast-Zugang" eingeschaltet, legt ein dritter Knopf auf der Login-Seite ein Gastkonto an (ohne E-Mail und Passwort, Anzeigename "Gast") und oeffnet sofort den Chat. Ein Gast darf so viele Nachrichten senden, wie der Admin unter "Nachrichten pro Gast" einstellt (Standard 5, 1 bis 100); jede Antwort zaehlt, auch Neu generieren, Weiter und eine bearbeitete Nachricht. Der Zaehler haengt am Konto, ein geloeschter Chat gibt nichts zurueck. Im Chat steht "GAST · NOCH X VON Y NACHRICHTEN", danach ein klarer Hinweis. Gaeste chatten nur im privaten Chat; hoechstens 30 neue Gastkonten pro Stunde.
- **Cores verwalten:** Jede installierte Stufe hat "Aktualisieren" (nur diese Stufe) und "Deinstallieren" (zweimal tippen; Maras Haupt-Core bleibt immer), Cloud-Cores "Cloud entfernen". Ein entfernter Core wird vorher entladen; wer ihn gewaehlt hatte, chattet danach mit dem Standard-Core.
- **Ein Core im Speicher:** Beim Wechsel im Core-Menue entlaedt CoreAI zuerst die anderen lokalen Cores (Ollama: leere Anfrage mit `keep_alive` 0) und laedt erst dann den neuen, innerhalb von Maras Warteschlange. So teilen sich nie zwei Cores den Arbeitsspeicher.
- **Chat komprimieren:** Der private Chat gibt Mara nur ihre neuesten Nachrichten mit (12, bei Lore-Fragen 6); aelteres fiel bisher still heraus. Jetzt fasst Mara den herausgefallenen Teil nach einer Antwort selbst zusammen ("BISHERIGER VERLAUF" in jedem Prompt, laufend fortgeschrieben), und die Nachrichten landen woertlich im Markdown-Archiv des Chats (`var/console_media/archives/`). Das Archiv wird vor der Zusammenfassung geschrieben, geht also nie verloren, bleibt bis zum Loeschen des Chats und laesst sich herunterladen. Knopf ⇊ neben der Legende ("Jetzt komprimieren", Stand, "Archiv (.md)") oder `/komprimieren` im Eingabefeld. Der sichtbare Chat bleibt vollstaendig.
- **Maras Arbeitsschleife:** Statt genau einem Werkzeugschritt arbeitet Mara im privaten Chat selbststaendig in bis zu 6 Schritten: Nach jedem Ergebnis antwortet sie oder waehlt den naechsten Schritt (genauere Websuche, Webseiten mit `[BROWSE:]` lesen, mit `[PY]` rechnen, mit `[ARCHIV: Stichworte]` in der Mitschrift nachsehen). Sie sucht von sich aus, wenn ihr aktuelles oder genaues Wissen fehlt. Jeder Schritt steht im Arbeitsweg ("Schritt 2 von 6: Websuche" plus was sie sucht), ist abbrechbar und laeuft in Maras Warteschlange; nach dem sechsten Schritt antwortet sie mit dem, was sie hat. Python rechnet in der Schleife nur, Dateien laufen wie bisher. Der globale Kanal bleibt bei einem Schritt.
- **Live-Browser friert nicht mehr ein:** Waehrend Mara auf ihren Core wartet (auf CPU-Servern oft eine Minute je Schritt), kam bisher nichts: man sah die Zielseite mit stehendem Cursor. Jetzt zeigt das Fenster "Mara ueberlegt" mit laufender Zeit, der Cursor liest die Zeilen entlang, und der Worker schickt ein frisches Bild, sobald sich die Seite aendert (Nachladen, Banner). Vor jedem Klick und jeder Eingabe gleitet der Cursor sichtbar zum Ziel und klickt erst dort; Tippen erscheint in drei Bildern. Wartet der Auftrag noch, steht "WARTET AUF MARA" da. Nach dem 15-Minuten-Deckel des Servers oder einem Netzfehler verbindet sich das Fenster an der letzten Stelle neu (vorher endete es mit "ABGESCHLOSSEN", obwohl Mara weiter surfte); gleiche Folgebilder werden nicht mehr gespeichert.
- **Formulare und Textfelder beim Browsen (Roadmap P15, Teil):** Mara tippt in Suchfelder von Webseiten, waehlt in Auswahllisten, setzt Haken und schickt ab, etwa fuer Fahrplaene, Filter oder Rechner. Feste Regeln im Worker, unabhaengig vom Core: keine Passwoerter, Zahlungsdaten, Einmalcodes oder Datei-Uploads; keine Anmelde-, Zahlungs-, Nachrichten- oder Kontaktformulare abschicken; keine Knoepfe zum Kaufen, Bestellen, Bezahlen, Abonnieren, Registrieren, Anmelden, Senden oder Loeschen; E-Mail, Telefon- und Kontonummern nur, wenn sie woertlich im Auftrag stehen; mehrzeilige Felder nie mit Enter. Blockiertes erscheint gelb im Fenster und als Hinweis fuer den naechsten Schritt. Schalter `STU_EMBER_BROWSE_FORMS` (Standard an).
- **Browser gehaertet:** Playwright 1.5x hat den Accessibility-Snapshot entfernt, die Elementliste war daher leer und Mara konnte nichts anklicken. Jetzt nummeriert der Worker sichtbare Links, Knoepfe und Felder selbst (Mara antwortet mit der Nummer), liest den Haupttext der Seite in Fenstern weiter (Scrollen bringt neuen Text), kann zurueckgehen, lehnt Cookie-Banner ab, wo moeglich, und sperrt lokale Adressen (127.0.0.1, 192.168.x.x, .local, auch per Weiterleitung oder DNS), damit eine fremde Seite den Browser nicht auf Ollama, SearXNG oder die Datenbank lenkt (`STU_EMBER_BROWSE_ALLOW_PRIVATE`).
- **Derselbe Core wie im Chat:** Der Browse-Auftrag merkt sich den Core und das Kontextfenster des Nutzers (Spalten `model`, `num_ctx`, ohne Migration); vorher lud der Worker immer den Standard-Core dazu. Der Worker sendet keine Gemma-Parameter mehr (vorher temperature, num_predict und `keep_alive` -1), `keep_alive` kommt wie im Chat aus der Konfiguration. Das Ergebnis meldet Mara in ihrer eigenen Stimme mit Quelle (vorher ein alter "Ember"-Text), die Komprimierung wartet, bis der Browse-Auftrag durch ist.
- **Websuche gehaertet:** Findet eine ganze Frage nichts, sucht Mara mit ihren Stichworten noch einmal ("Wie ist das Wetter morgen in Moenchengladbach?" wird "Wetter morgen Moenchengladbach"); dieselbe Seite mit Tracking-Parametern zaehlt nur einmal; Snippets ohne HTML und Entities; nur http(s)-Links; bekannte Datumsangaben stehen beim Treffer ("vom 2026-10-27"). Gilt fuer `[WEB:]` und den Browser.
- Tests: neue `registration-ui-selftest.cjs`, `guest-access-selftest.php`, `compaction-selftest.php` (mit SQLite im Speicher), `agent-loop-selftest.php` (mit nachgebautem Core), `browse-worker-selftest.py` (Regeln; mit Playwright zusaetzlich ein echter Chromium-Lauf gegen Testseiten), `browse-live-ui-selftest.cjs` und `web-search-selftest.php` in beiden Preflights; Installer- und Fenster-Tests erweitert.

## 0.5.76 - 28.10.2026

- **Werkzeug-Erwaehnungen loesen nichts mehr aus:** Erklaerte Mara ihre Werkzeuge ("dazu nutze ich den `[WEB: ...]`-Befehl", "`[PY]`-Block"), starteten diese Erwaehnungen echte Suchen und der restliche Text lief als Python (im Test vom 28.10.2026: 4 Werkzeuge, 1 Fehler). Marker in Inline-Code sind jetzt Erwaehnungen; echte Aufrufe, auch Python mit Codeblock, funktionieren weiter.
- **Keine falsche Korrekturrunde:** Ein Fortschrittsblock vor normalem Text gilt auch mehrzeilig, lang oder offen als normale Antwort (ohne Denken kostete das eine zusaetzliche Core-Runde, ueber eine Minute).
- **Sicherheitsnetz laesst Code stehen:** Nicht ausgefuehrte Marker im Fliesstext werden weiter entfernt, Erwaehnungen in Code-Markierungen bleiben (vorher blieb "``-Befehl" uebrig).
- **Unterstriche im Chat:** `_` betont nie mehr mitten im Wort (COREUI_PLAN_SAVE, snake_case, my_app/config_file.php bleiben wie geschrieben), `*` nicht mehr zwischen Ziffern (2*3*4). Normale Betonung mit _kursiv_, *kursiv*, **fett** bleibt.
- **Ruhigerer Arbeitsweg:** Einfache Antworten ohne Werkzeug, Notiz, Korrektur, Datei, Wissenstreffer oder Fehler zeigen keinen Arbeitsweg mehr. Die Einstellung heisst jetzt "Arbeitsweg offen halten".
- **Analyse-Filter** erkennt auch zusammengesetzte Namen wie "[Systemanalyse: ...]".
- **Sprachplan, Lauf 4:** Googles Transkriptionsvorlage erkennt 10 von 10 kurzen Aufnahmen in etwa 1 s und 60 s in 18 s, ohne temperature 0. Entscheidung: Sprachnachrichten zweistufig (Mitschrift, dann Antwort auf den Text), Live-Gespraech einstufig mit Mitschrift im Hintergrund. Alle vier lokalen Cores auf dem Server nutzen dieselbe Gewichtsdatei.
- **TCI-Namen fuer die Gemma-Stufen im Chat:** e2b heisst "TCI: Mara Schnell", e4b "TCI: Mara Normal", 12b "TCI: Mara Plus", 26b "TCI: Mara Pro", 31b "TCI: Mara Premium", auch als Cloud-Variante. Maras eigener Core traegt die Stufe seiner Basis aus dem Modelfile. Chip, Core-Menue und CORE-Infokasten zeigen den TCI-Namen; Cores anderer Familien behalten ihren Namen. Das KI-Profil zeigt weiter die technischen Namen.
- **Core-Menue in fester Reihenfolge, ohne Dopplung:** Schnell, Normal, Plus, Pro, Premium, danach Cores mit eigenem Namen, jede Stufe genau einmal. Gibt es eine Stufe auch in der Cloud, hat ihre Zeile die Knoepfe Lokal und Cloud; fehlt die lokale Variante, ist "Lokal" grau und oeffnet den Installer. Ein gruener Punkt zeigt installiert und bereit, ein gelber den Core, der gerade laedt. Eine fehlende lokale Stufe ohne Cloud steht ausgegraut an ihrem Platz und bleibt antippbar.
- **Installer im Chat (Betreiberauftrag, fuer Betreiber ohne SSH):** Eine fehlende Stufe oeffnet ein Fenster mit Erklaerung und kurzem Hardware-Check (Ollama erreichbar, Arbeitsspeicher gesamt und frei gegen den Bedarf, Threads und AVX, freier Speicherplatz gegen den Download, Tempo-Richtwert, Grafikkarte falls Ollama sie nutzt) und einer Empfehlung: installieren, knapp oder lieber nicht. Admins installieren mit einem Knopf: Ollama laedt die Gemma-Basis (`/api/pull`, Fortschritt in GB und Prozent), dann baut CoreAI Maras Core aus `config/Modelfile.template`, nur FROM getauscht (`/api/create`, z. B. `ember-coreui:12b`), und prueft den SYSTEM-Text. Bei "lieber nicht" nur mit zweiter Bestaetigung; ohne Ollama gesperrt. Ein Auftrag zur Zeit, das Fenster darf zu, die Installation laeuft auf dem Server weiter. Danach "Jetzt nutzen". Das Modelfile selbst und die Installationsskripte bleiben unveraendert. Groessen laut ollama.com/library/gemma4 (12b: 7,7 bis 8,0 GB).
- **Cores verwalten (Admins, Knopf im Core-Menue):** Uebersicht aller Stufen mit ihren Cores und Status; Namen, die nur ein zweiter Name fuer dieselben Gewichte sind (z. B. gemma4:26b als Kopie von e4b), werden markiert. "Jetzt aktualisieren" zieht jede lokale Gemma-Basis erneut (nur Geaendertes kommt herunter) und baut Maras Cores darauf neu, wenn sich die Basis geaendert hat oder ihr SYSTEM-Text nicht mehr zum Modelfile passt: die Installer-Cores aus `config/Modelfile.template`, Maras Haupt-Core aus `var/Modelfile.generated` (Betreiberentscheidung). Ergebnis je Stufe (aktuell, neue Fassung, Fehler). Schalter "Auto-Update" (einmal pro Woche, gespeichert in `stu_app_settings`): der erste Seitenaufruf nach Ablauf der Woche startet das Update im Hintergrund; Einschalten startet die Woche neu, es gibt also keinen ueberraschenden Download. Schalter und Knopf sitzen auch im Installationsfenster.
- **Ollama Cloud ohne Terminal:** Der Bereich "Ollama Cloud" erklaert, dass Cloud-Cores ein Ollama-Konto auf dem Server brauchen (kostenlos auf ollama.com, Ollama ab 0.12), und verbindet wie `ollama signin`: CoreAI fragt das lokale Ollama (`POST /api/me`), das ohne Konto einen Anmeldelink auf ollama.com liefert; nach dem Bestaetigen dort zeigt "Verbindung pruefen" das Konto. Kein Token noetig, nur Links auf `https://ollama.com/connect` werden angezeigt. Danach fuegt "Cloud hinzufuegen" gemma4:31b-cloud hinzu (nur ein kleiner Eintrag, kein Download); der Cloud-Core spricht ueber die Persona-Nachricht als Mara.
- **Jeder Core ist Mara:** Rohe Gemma- und Cloud-Cores ohne eigenen SYSTEM-Text bekommen Maras SYSTEM-Text aus `config/Modelfile.template` (ohne `<|think|>`) als System-Nachricht; vorher antwortete dort ein Gemma ohne Persona und ohne Werkzeugregeln. Maras eigener Core nutzt unveraendert sein Modelfile, ein Core mit eigenem SYSTEM-Text behaelt ihn.
- **Legende am Eingabefeld** (Knopf "?" neben dem Core-Chip): Core-Stufen mit den technischen Cores dahinter und ihrem Status, die Formatierung im Chat und die Befehle und Tasten (`/skill kennung`, Enter, Shift+Enter, Anhaenge, langer Text als `.md`).
- Tests: neue `tool-mention-selftest.php`, `core-tiers-selftest.php`, `core-install-selftest.php` und `core-install-ui-selftest.cjs` in beiden Preflights; Markdown-, Arbeitsweg-, Core-Chip- und Datei-Werkzeug-Tests erweitert.

## 0.5.75 - 28.10.2026

- **Denkschalter im Chat:** Ein Core-Chip unter dem Eingabefeld zeigt den aktiven Core und ob Mara denkt (DENKEN oder SCHNELL). Ein Tipp oeffnet ein Menue mit dem Schalter "Denken"; der Wert gilt fuer alle Chats des Kontos ab der naechsten Nachricht. Der Schalter im KI-Profil entfaellt; das KI-Profil ueberschreibt den Wert beim Speichern nicht mehr.
- **Modelfile ohne festes `<|think|>`** (Freigabe des Betreibers): Bisher dachte Mara bei jeder Anfrage, auch mit `think: false`, und der Schalter verbarg das Denken nur (22 bis 28 s bis zum ersten Wort). Ollamas Gemma-4-Renderer setzt `<|think|>` jetzt nur bei `think: true`. Der globale Kanal denkt weiter wie bisher. Das normale Update baut Maras Core neu.
- **Core-Wahl im Chat:** Das Menue listet alle Cores aus Ollama wie das KI-Profil (Serverstandard, Groesse, geladen, Cloud). Eine Auswahl speichert nur den Core; ein lokaler Core wird sofort ueber Maras Warteschlange mit denselben Optionen wie ein Chat-Aufruf vorgeladen, der Chip zeigt LAEDT bis Ollama ihn im Speicher hat. Cloud-Cores werden nicht geladen.
- **Analyse-Block entfernt:** Ohne Denken schrieb Mara ihre Vorueberlegung manchmal sichtbar als "[Analyse: ...]" vor die Antwort; ein solcher vorangestellter Block wird jetzt entfernt (Werkzeugmarker bleiben). Die Bau-Entscheidung START_BUILD/CHAT toleriert ihn ebenfalls.
- **Medien-Test, Lauf 3 ausgewertet:** kurze Aufnahmen scheiterten in Maras Persona in 11 von 20 Faellen; der Test vergleicht jetzt Googles Transkriptionsvorlage mit neutralem SYSTEM-Text, eine Sekunde Stille davor und `temperature 0` (nur in dieser Testvariante freigegeben), dazu Live einstufig und zweistufig mit dem ersten wirklich sprechbaren Satz, Gewichtsdatei je Core und einen kompakten Bericht. Die Erkennung von Fehlantworten ordnet alle echten Faelle richtig ein (gehoert, keine Aufnahme, keine Sprache).
- Tests: neue `thinking-switch-selftest.php` und `thinking-switch-ui-selftest.cjs` in beiden Preflights; Gemma-Modelfile-, Audio- und Preflight-Pruefungen angepasst.

## 0.5.74 - 28.10.2026

- **Messprotokoll P20.0** im Sprachplan: zwei Laeufe auf dem echten Server. Audio kostet 25 Tokens je Sekunde, Einlesen etwa 170 und Ausgabe etwa 22 Tokens je Sekunde; 60 Sekunden laufen stabil und werden durchgehend mitgeschrieben; Ollama 0.40.6 nimmt auch 24 Bit, Float und 44,1 kHz Stereo an, nur rohes PCM nicht; Bild und Ton gemeinsam funktionieren. Verborgenes Denken durch `<|think|>` im Modelfile kostet 14 bis 27 Sekunden je Aufruf; eine 5-Sekunden-Aufnahme wurde einmal uebersehen. Abschnitte daher bis 60 Sekunden, Live-Gespraech ohne Denken mit Vorwaermen.
- **Medien-Test erweitert:** gestreamte Antworten mit Zeit bis zum ersten Wort und ersten Satz, Lade- und Denkzeit pro Fall; Vergleich mit Maras SYSTEM-Text ohne `<|think|>` (nur im Testaufruf, Modelfile unveraendert) fuer Mitschrift und Live-Antwort; kurze Aufnahmen (3 und 5 Sekunden, je fuenfmal) mit und ohne Anhang-Hinweis; Digest jedes Cores; Kurzfassung und vollstaendige Mitschrift im Bericht; `keep_alive` aus der CoreAI-Konfiguration. Neue Optionen `--short` und `--repeat`.
- **Hilfen fuer Audio-Aufrufe** `api/voice_core.php`: Anhang-Hinweis mit Laenge, Erkennung von "keine Aufnahme"-Antworten fuer eine automatische Wiederholung, SYSTEM-Text aus `/api/show`, SYSTEM-Text ohne Denk-Schalter. Fuer P20.1 und P20.4.
- Tests: `audio-wav-selftest.php` prueft die neuen Hilfen (auch mit den echten Antworten des Serverlaufs) und den erweiterten Test; Probelauf gegen einen nachgebauten Ollama mit gestreamten Antworten.

## 0.5.73 - 28.10.2026

- **Medien-Test P20.0:** `scripts/media-spike.sh` (Host) und `scripts/media-spike.php` (php-Container oder nativ) messen Hoeren ueber Gemma 4: Faehigkeiten laut `/api/show`, Testaufnahme 5 bis 60 Sekunden als WAV 16 kHz Mono 16 Bit, falsche Formate als Gegenprobe, Bild und Ton gemeinsam, Antwortzeiten, Tokens und Mitschrift. Optional Stimmen-Kandidaten (Rechenzeit, Echtzeitfaktor, RAM bei 2 und 4 Kernen) und ein Bildbefehl. Jeder Core-Aufruf wartet in Maras Warteschlange, ohne Ollama-Optionen, ohne Modell- oder Datenbankaenderung. Bericht als Markdown und JSON.
- **WAV-Pruefung** `api/audio_wav.php`: liest den RIFF-Header (auch WAVE_FORMAT_EXTENSIBLE, offene Datenlaenge, Zusatz-Chunks) und lehnt alles ausser PCM, Mono, 16 kHz, 16 Bit mit Grund ab. Wird spaeter in P20.1 vor jedem Senden genutzt.
- Tests: neue `scripts/audio-wav-selftest.php` in beiden Preflights; Probelauf gegen einen nachgebauten Ollama.

## 0.5.72 - 28.10.2026

- **Roadmap auf Stand 0.5.71:** Neue Statustabelle je Etappe (M1 praktisch erledigt, M2 grossteils erledigt, M3 offen, M4 bis M6 teilweise) und "Naechste Lieferfolge" nach Betreiberentscheidung: P20.0 Test, P20.1 Spracheingabe, P20.2 Videos hoeren, P20.3 Sprachausgabe, P20.4 Live-Gespraech, P20.5 Bildgenerierung, danach P09 Projekt-Workspace.
- **Neuer Sprachplan** `docs/COREUI_VOICE_PLAN.md`: Hoeren ueber Gemma 4 via Ollama, eigene Mara-Stimme als Server-TTS, Vorlesen satzweise, Live-Gespraech mit Sprechpausen-Erkennung und Unterbrechen, Datenschutz fuer Aufnahmen, gemeinsame Abnahme.
- **Regel zur seriellen Ausfuehrung** in Roadmap, Funktionsmatrix und Masterplan um die einzige Ausnahme ergaenzt: Sprachausgabe mit festem Kernlimit parallel zu genau einer Core-Anfrage.
- **Betreiber-Recherche eingearbeitet:** Audio nur bei `gemma4:e2b`, `e4b` und `12b` (nicht 26b/31b), Format WAV mit RIFF-Header, 16 kHz, Mono, 16 Bit PCM signed (`pcm_s16le`, Header wird vor dem Senden geprueft), hoechstens 30 bis 60 Sekunden je Clip; CoreAI schneidet Abschnitte von hoechstens 30 Sekunden an Sprechpausen und deaktiviert das Mikrofon bei Cores ohne Audio. Bildplan um das konkrete FLUX.1-schnell-Startsetup ergaenzt (T5-XXL Q4_K_M, CLIP-L Q8_0, Transformer Q8_0 oder Q5_K_M, VAE `ae.safetensors`, GGUF von `city96`), Lizenzhinweis zu SDXL-Turbo, Aufruf von stable-diffusion.cpp als isolierter Worker-Prozess.
- Funktionsmatrix: CF-057 und CF-058 auf den Plan verwiesen. Keine Code-, Modell- oder Datenbankaenderung.

## 0.5.71 - 28.10.2026

- **RAG-Lite findet Namen in grossen Dokumenten:** Live-Befund: Nach dem Hochladen der drei Starlight-Unit-Bibeln fand Mara "Ayal'ren" und "Alt Khemet" nicht. Ursachen im Nachbau: Die Suche nahm die laengsten Woerter statt der Namen, das Ranking zaehlte nur Treffer (jeder Abschnitt nennt "Starlight Unit" und gewann), der Rest "ren" aus "Ayal'ren" traf "Waren", "Lernen", "Fahren", und der Rueckfallweg sah nur die neuesten 80 Abschnitte. Neu: Namen behalten ihren Stamm ueber Apostrophe, Fuellwoerter fallen weg, Gewichtung nach Seltenheit im eigenen Wissen (IDF), Treffer nur am Wortanfang, Bonus fuer zusammenstehende Namen ("Alt Khemet"), alle Abschnitte der seltensten Begriffe werden geprueft. Rueckfragen ohne Stichwort nutzen den Gespraechsverlauf. Bei grossem Kontextfenster bis zu 6 Abschnitte mit je 1.400 Zeichen. Arbeitsweg-Schritt "Privates Wissen durchsucht" mit Treffern und Quellen.
- **Eine Mara fuer Text, Bild und Video:** Der Vision-Zweig in `ember_generate_reply()` schickte einen eigenen Charakter ("Gamer-Note, Online-Chat der 2000er") als System-Prompt. Bei Ollama ersetzt jede System-Nachricht das Modelfile-SYSTEM; dazu fehlten Verlauf, KI-Profil, Profil und Gedaechtnis. Danach klang Mara anders und reagierte gereizt. Jetzt: leeres System wie bei Text, derselbe Prompt `$u` plus Anhang-Aufgabe, Regeln gegen das Uebernehmen von Ton und Aussagen aus dem Anhang, konfiguriertes Zeitlimit auch fuer ein Einzelbild. Keine Gedaechtnis-Reflexion aus Bildbeschreibungen in der Konsole (Laufzeitfakten und Beziehungswert bleiben).
- **Keine falsche Fehlermeldung bei Anhaengen:** Bild, Video und PDF-Seiten laufen absichtlich synchron ueber den Bildpfad. Der leere Textstream wurde als "Modellstream unvollstaendig" (sichtbar: "Die Uebertragung von Core war unvollstaendig", 1 Fehler) gezaehlt. Jetzt Schritt "Anhang wird angesehen".
- Tests: neue `scripts/knowledge-search-selftest.php` und `scripts/vision-persona-selftest.php` in beiden Preflights.

## 0.5.70 - 27.10.2026

- **Kontextfenster im KI-Profil (#113):** Schieberegler 4K bis 128K plus "Core-Standard übernehmen" (Voreinstellung). Speicher-Richtwert an jeder Stufe, abhaengig vom gewaehlten Core (`api/ai_context_estimate.php`: Gewichte aus `/api/tags`, KV-Cache aus `/api/show`-Metadaten inklusive Sliding Window, Korrektur ueber `/api/ps`, `MemAvailable`); gerundet als Bandbreite, sonst "nicht zuverlaessig schaetzbar". Warnung bei deutlich zu wenig Speicher, keine Sperre. Strikte Whitelist, Migration `017_ai_num_ctx.sql` (NULL = kein Override), `invalid_num_ctx` bei ungueltigem Wert. `options.num_ctx` nur bei ausdruecklicher Wahl, nur lokal und nur in der privaten Konsole, nie Cloud, keine weiteren Gemma-Parameter; SSE und Sync gleich. Pro Lauf fixiert. `ember_ollama_context_window()` liefert das gesendete Fenster (Quelle "KI-Profil"); der Infokasten zeigt den von Ollama geladenen Wert getrennt. Modelfile unveraendert.
- **"Core" statt "Modell" (#115):** Arbeitsweg, Infokaesten, Einstellungen, Admin und sichtbare Server-Meldungen sprechen von Core. Interne Ereignistitel, API-Felder und Protokollkennungen unveraendert (`CoreUIWorkEvents.displayTitle`). Regressionstest gegen sichtbares "Modell".
- **WebUI-Robustheit (#112, P1/P2):** `js/coreui-net.js` (Timeout, Abbruch, Fehlerarten, Backoff mit Jitter, datensparsame Messwerte). Verlauf: abbrechbar beim Sitzungswechsel, eine Hinweiszeile mit "ERNEUT LADEN" statt neuer Systemzeilen, begrenzte automatische Wiederholung, nichts Angezeigtes wird entfernt, Entwurf bleibt. `online`/`visibilitychange` synchronisieren nur lesend; laufende Auftraege werden ueber die Server-ID angebunden, nie doppelt gesendet. Antwort-Poll zaehlt Offline-Versuche nicht gegen das Zeitbudget. Aeltere Seiten werden inkrementell vorangestellt (Nachbau 1.000 Nachrichten: rund 25 ms je Seite statt bis 1 s), Leseposition bleibt; lange Verlaeufe rendern begrenzt; inaktive Sitzungscaches werden gekuerzt.
- **Datum und Uhrzeit in jedem Core-Aufruf:** Eine von Mara erstellte Homepage trug das Jahr aus den Trainingsdaten (2024). Der Hauptprompt hatte die SERVERZEIT, die getrennten Aufrufe (einzelne Quelldateien, deren Fortsetzungen, Plan- und Werkzeug-Folgeaufrufe, Korrekturen) aber weder Datum noch Uhrzeit. `ember_with_today()` stellt jedem Core-Aufruf eines Konsolenauftrags `[DATUM HEUTE: ...]` voran und setzt `[UHRZEIT JETZT: HH:MM Uhr, Zeitzone]` direkt vor die letzte Anweisungszeile, damit der gemeinsame Auftragstext bei einem Minutenwechsel im Prompt-Cache bleibt. Nie doppelt, Global-Kanal unveraendert. Die SERVERZEIT-Anweisung erlaubt das Datum jetzt ausdruecklich fuer erzeugte Inhalte wie das Copyright-Jahr. Mit einem Fake-Ollama geprueft: der echte Einzeldatei-Request beginnt mit dem Datum, die Uhrzeit steht vor "JETZT NUR DEN INHALT ... AUSGEBEN".
- Tests: neue `scripts/ai-context-selftest.php`, `scripts/context-slider-ui-selftest.cjs`, `scripts/webui-resilience-selftest.cjs`, `scripts/date-awareness-selftest.php` in beiden Preflights; Gemma-, Infokasten-, Arbeitsweg- und Frontend-Tests erweitert.

## 0.5.69 - 27.10.2026

- **Infokaesten auf dem Server:** `console_insights` fehlte in der nginx-Freigabeliste (`config/nginx.conf.template`, `config/runtime/nginx.conf.template`); Werkzeuge und Projekt blieben deshalb im Ladezustand. Beide Preflights und `scripts/insights-selftest.php` pruefen die Route. Ein nicht erreichbarer Endpunkt wird im Kasten benannt.
- **Kein Chat-Flackern nach einer Antwort:** Eine kurz vor dem Laufende gestellte Hintergrund-Abfrage belebte den beendeten Lauf wieder (Neuaufbau, Tipp-Indikator, Download-Karten neu). Die App merkt sich beendete Laeufe, uebernimmt die Lauf-ID in die gespeicherte Antwort und ignoriert den Basislauf eines beantworteten Turns. Echte Neu-Generierungen laufen weiter. Im Browser-Nachbau: vorher Neuaufbau und haengende Zeile "Arbeitsweg · laufend", nachher keiner.
- Tests: `chat-navigation-recovery-selftest.cjs` und `insights-ui-selftest.cjs` erweitert.

## 0.5.68 - 27.10.2026

- **Autoscroll beim Live-Arbeitsweg:** Die Ansicht blieb kurz nach der eigenen Nachricht stehen, weil ein grosser laufender Block an seinem Anfang festgehalten wurde und die Ansicht nur bei Server-Ereignissen folgte. Jetzt folgt sie dem Ende des neuesten Beitrags und jedem Wachstum (`ResizeObserver`), auch zwischen den Ereignissen.
- **Stopp nur durch den Nutzer:** Mausrad, Wischen, Tasten oder Scrollleiste halten die Leseposition an. Layout-Verschiebungen, Scroll-Anchoring und Neuaufbau zaehlen nicht mehr als Nutzer-Scrollen; Gesten gelten zeitlich begrenzt.
- **Arbeitsweg im Nachrichtenfluss:** Erzaehlung als normaler Antworttext, Routine-Schritte pro Abschnitt zu einer aufklappbaren grauen Zeile gefaltet, Aufgabenkarte mit allen geplanten Projektdateien und Status, Live-Statuszeile mit Taetigkeit, Laufzeit und Ausgabe-Tokens. Nur Erzaehlung wird getippt, Schritte erscheinen sofort. Neues Ereignis "Projektdateien geplant" mit sicher gefilterter Dateiliste.
- **Infokaesten Core, Kontext, Werkzeuge, Projekt:** neuer Endpunkt `api/console_insights.php` (nur lesend, Eigentuemer und Sitzung geprueft, keine Modelltexte), `js/coreui-insights.js`. Ab 1400 Pixel rechte Spalte im CoreAI-Kastenstil, darunter aufklappbare Buttons; Kontext-Kasten live aus den Arbeitsereignissen. Quelle des Kontextfensters (geladen, Modelfile, gemessen, Standard) wird angezeigt.
- Tests: `scripts/chat-follow-selftest.cjs` um Live-Wachstum, Blockende, programmatische Verschiebung, veraltete Geste und Scrollleisten-Ziehen erweitert; neue `scripts/insights-selftest.php` und `scripts/insights-ui-selftest.cjs` in beiden Preflights; Arbeitsweg-UI-Test um Falten, Aufgabenkarte und Statuszeile erweitert; Browser-Nachbau bei 412, 600, 1010 und 1584 Pixel Breite.
- Versionsstand 0.5.68 mit HTML-Versionen, SHA256-Frontend-Keys, README, TXT-Changelog und Uebergabe. Keine Modell-, Ollama- oder Modelfile-Aenderung.

## 0.5.67 - 27.10.2026

- **Kontextfenster erkannt:** Die abgeschnittenen lokalen Laeufe endeten exakt bei 4096 Tokens (Prompt + Ausgabe). CoreAI liest das echte Fenster jetzt nur lesend ueber `/api/ps`, merkt sich volle Fenster und nimmt sonst Ollamas CPU-Standard 4096 an. Kein `num_ctx`, kein Modelfile- oder Ollama-Eingriff.
- **Schlanke Einzeldatei-Prompts:** Planauszug, Referenzdateien und Ausgabereserve richten sich nach dem Fenster; bereits erzeugte Seiten erscheinen als DOM-Schnittstelle. Reine Quelltextaufrufe und die kurze Bauentscheidung laden keine SKILL-Dokumente. Cloud-Prompts bleiben unveraendert.
- **Kleine Fenster in der Konsole:** Verlauf, Zeilenlaenge, optionale Skills, Planblock und Web-/Browse-/Python-/Werkzeughinweise werden bei 4096 bzw. 8192 Tokens gekuerzt.
- **Kein abgeschnittenes Python:** Code aus einer Antwort mit Token- oder Fensterende wird nie ausgefuehrt. Mehrseitige Projekte lokaler Modelle gehen an den geprueften Projekt-Writer; der lokale Python-Hinweis widerspricht `[COREUI_PROJECT_BUILD]` nicht mehr.
- **Selbstkorrektur ohne Schlagwoerter:** Ein von Mara gewaehlter Dateijob erhaelt nach einem Fehler (auch SyntaxError) genau einen begrenzten Korrekturversuch, bei kleinem Fenster kompakt. Danach folgt eine sachliche Meldung mit Grund statt "ich melde mich".
- **Neu generieren/Bearbeiten:** Die Bauentscheidung fuer gespeicherte Plaene laeuft auch bei diesen Aktionen.
- **Werkzeugparser:** Leerzeilen, kurzer Nachsatz nach dem Marker, Einleitung vor PROJECT_BUILD und reine Fortschrittszeilen werden sicher verarbeitet. Verneinte Frameworks ("kein React") blockieren kein Projekt mehr.
- **Konsole:** Antworten behalten Absaetze, Listen und Codeeinrueckung.
- **Tests:** neuer `scripts/context-budget-selftest.php` in beiden Preflights; erweiterte Datei-, Werkzeug-, Cloud-Marker-, Projektentscheidungs-, Frontend- und Workevent-Tests. Vier durch 0.5.66-Umbenennungen rote Selbsttests repariert (Testseite; Modelfile unveraendert).
- **Cloud-Werkzeugantworten:** Genau ein geschlossener Block mit kurzem Satz davor oder danach, Inline-Code im Nachsatz, fetten Markerzeilen oder CRLF wird erkannt. Unlesbare Antworten erhalten einen begrenzten Grund (`multiple_tool_blocks`, `tool_marker_in_code_fence`, ...) im Arbeitsweg und genau einen Korrekturaufruf ueber denselben Ausfuehrungsweg, in SSE und Sync. Mehrere Bloecke, Codebloecke und "Beispiel:"-Einleitungen bleiben gesperrt.
- **Chat-Leerraum behoben:** Die unsichtbaren, absolut positionierten Schritt-Titel brachen aus dem scrollenden Arbeitsweg aus und verlaengerten den Chat (Nachbau: rund 1300 Pixel Leerraum). Arbeitsweg, Eintraege und Quelltextvorschau sind jetzt positioniert.
- **num_ctx des Betreibers:** Messung 25,1 / 22,4 / 24,3 / 22,0 Ausgabe-Tokens/s bei 4096 / 16384 / 32768 / 65536. Der Betreiber setzt `PARAMETER num_ctx` (jetzt 131072) selbst im Modelfile-Template; CoreAI liest den Wert bei entladenem Modell ueber `/api/show` und sendet weiterhin kein `num_ctx`.
- **Offen:** Issue #102; Live-Abnahme auf Netcup/Android; Tempo und Speicher bei 131072 sind noch nicht gemessen.

## 0.5.66 - 27.10.2026

- **Lokale Quelltext-Fortsetzung:** Die Screenshot-Diagnose HTTP 200, `done_reason=stop`, `source_continuation_invalid` war bisher nicht abgedeckt, weil der Handler nur bei `length` mit dem Fortsetzen begann. Strukturell offene HTML-/CSS-/JS-Quelltexte werden jetzt auch nach einem Stop gezielt geprueft und ohne Modelfile-/Tokenoptionen fortgesetzt.
- **Sichere Neustartannahme:** Liefert ein Modell statt der angeforderten Fortsetzung eine neue vollstaendige Version derselben Quelle, darf CoreAI sie nur bei erfolgreicher Dateipruefung und uebereinstimmendem bereits erhaltenem Prefix uebernehmen. Fehlerhafte Fragmente erzwingen keinen sofortigen Abbruch aller weiteren Dateiversuche.
- **Cloud-Werkzeugprotokoll:** Ein einzelner angefangener `PLAN_AND_BUILD`-Marker mit echtem Markdown-Plan kann als *unvollstaendiger PLAN_SAVE-Entwurf* gesichert werden. Mischmarker, Beispiele, Mini-Fragmente und unvollstaendige Build-Ausfuehrungen bleiben blockiert.
- **Chat-Leerraum:** `js/coreui-chat-follow.js` richtet Rueckspruenge und Auto-Follow an der zuletzt tatsaechlich gerenderten Chatnachricht aus. Die Layout-Mindesthoehe unterhalb des Verlaufs und ueberfluessige untere Auffuellung entfallen. Der bestehende transparente Pfeil und Arbeitspunkte bleiben erhalten.
- Regressionstests: stop-vs-incomplete CSS/HTML, abgeglichener Source-Neustart, unvollstaendiger Cloud-Plan, Leerraum unter der letzten Chatnachricht und bestehende Sicherheitsfaelle.
- Versionsstand 0.5.66 mit HTML-Versionen, SHA256-Frontend-Keys, README, TXT-Changelog und Uebergabe. **Nicht geloest:** persistente dateiweise Checkpoints, globale sichere Agentenfortsetzungen, >9-Quelldatei-Manifeste aus Issue #102. Keine weiteren Modelllimits eingefuehrt.

## 0.5.65 - 26.10.2026

- **Chat-Scroll repariert:** `scrollToBottom()` respektiert jetzt, ob der Nutzer den neuesten Inhalt verfolgt oder bewusst weiter oben liest. Auch bei Live-Workevents, Quellcode-Chunks, SSE und Polling wird eine entfernte Leseposition nicht mehr ueberfahren. Der neue Nutzer-Turn und explizite Ruecksprung koennen die Nachfuehrung wieder aktivieren.
- **Floating Jump:** vorhandener `#jumpLatest` ist verkabelt. Unterhalb der letzten Nachrichten erscheint der transparente, runde Pfeil; bei laufendem Mara-Auftrag stattdessen drei animierte Arbeitspunkte. Ruecksprung mit Bewegung oder ohne Animation bei reduzierter Bewegung.
- **Echter Work-Renderer-Umbau:** Fortschritte stehen als ungerahmte Chatabschnitte, ohne die wiederholten Titel- und Metakarten. Time/Diagnostics sind weiterhin ueber ein zugaengliches kleines Info-Symbol erreichbar. Live-Quelle behaelt ein eigenstaendiges Scrollfenster und zieht den Nutzer nicht aus einer frueheren Position.
- **Deterministisches ZIP:** bestaetigte, vollstaendige Quelldateien werden nicht mehr bei 512 kB Gesamtumfang abgeblockt. Die safe Writer-Budgetierung richtet sich nach den tatsaechlichen validierten Quellen statt dem Codebudget fuer untrusted Modell-Python. Model-Codeberechtigung, Python-Isolation, ZIP-Manifestaudit, Quelldatei-Validierung und Nutzerkontext bleiben unveraendert.
- Neue JavaScript-Regression `scripts/chat-follow-selftest.cjs`, Erweiterungen des lokalen Dateiwerkzeug-Selbsttests um ein 520-kB-Projekt und Hochentropie-Daten, Einbindung in vorhandene Preflights. Versionsstand 0.5.65 mit Pflichtdokumentation und inhaltsbasierten Cache-Keys synchronisiert.
- **Weiter offen:** echte persistente Dateicheckpoints, groessere Projektmanifeste und endliche Fortsetzungsrunden aus Issue #102. Kein Beleg fuer fehlerfreie 10-Unterseiten-Generierung oder erfolgreichen Netcup-Livetest.

## 0.5.64 - 26.10.2026

- **Netcup-Preflight-Hotfix:** In `scripts/local-file-tool-selftest.php` stand noch die 0.5.61-Assertion `if ($augmentSkills) $userPrompt = coreui_skills_augment($userPrompt);`. Die seit 0.5.62 korrekte Implementierung lautet `$userPrompt = coreui_skills_augment($userPrompt, $augmentSkills);`. Der alte Test schlug damit trotz korrektem CoreAI-Werkzeugvertrag fehl.
- Die Assertion prueft jetzt den aktuellen Pflicht-Skill-Aufruf. Die uebrigen vier Teilpruefungen (fokussierte Datei-Anweisung, genau ein sinnvoller Fallback, sichere HTTP-/Transportdiagnostik) sind anhand des unveraenderten Handlers weiterhin erfuellt.
- Versionsstand 0.5.64 mit allen sechs HTML-Angaben, JavaScript-Bootstrap, numerischem SHA256-Cache-Key, Versions-Selbsttests, Preflight-Kopfzeilen, README, TXT-Changelog, TXT-Index und Uebergabeprotokoll synchronisiert.
- Kein Eingriff in Ollama-Optionen, Modelfile, Game-Ember, Datenbank oder persistente Projektplaene. Modell-Fortsetzungsgrenzen aus Issue #102 bleiben offen. Live-Abnahme mit Netcup-Installer steht aus.

## 0.5.63 - 26.10.2026

- **Installations-Hotfix:** Der bei der Netcup-Installation sichtbare Syntaxfehler in `scripts/source-preview-selftest.php` wurde behoben. Der statische Teststring enthielt eine unmaskierte interpolierte PHP-Variable mit Array-Index und verursachte einen Parse Error.
- Der Teststring ist nun korrekt maskiert. Lokaler `php -l` unter PHP 8.4 bestaetigt syntaktisch gueltige Datei; End-to-End-Validierung unter Netcup/PHP 8.5 bleibt ausstehend.
- Numerische Versionsangaben 0.5.63 und der inhaltsbasierte Cache-Key fuer `js/console-gate.js` sind in allen sechs HTML-Oberflaechen synchronisiert. Kein Eingriff in Ollama, CoreAI-Modelfile, Datenbank, Modell-Queue oder private Projektdateien.
- Issue #102 (mehrteiliger Projektbau) bleibt offen; dieser Hotfix behebt ausschliesslich den Installer-Blocker.

## 0.5.62 - 26.10.2026

- Neuer fest integrierter und unabschaltbarer System-Skill `skills/werkzeuge/SKILL.md`. Mit `required: true` im Katalog serverseitig bei jedem privaten CoreAI-Console-Turn aktiviert, nicht im Game-Ember-Kanal; auch wenn die Skills-Datenbankmigration fehlt oder ein altes Konto den Skill deaktiviert gespeichert hatte.
- Der Skills-Endpunkt verweigert `werkzeuge=false`. Backend-Logik ignoriert die Pflichtanleitung bei der Auswahl der vier optionalen Pakete, laedt sie jedoch selbst bei fokussierten Quellcode-Unteraufrufen. Keine neuen Werkzeugrechte oder unautorisierte Modellparameter.
- Skills-Einstellungen: ein sichtbar eingeschalteter, ausgegrauter Werkzeuge-Schalter mit Systemhinweis. Bulk-Aktionen und gespeicherte Vorlieben betreffen nur optionale Pakete.
- Zehn Fach-Skills fuer Projektplanung, Codebearbeitung, Debugging, ZIP, Jobs, SSE, Diagnose, Ollama, Skill-Autoren und Releases an den tatsaechlichen Stand der CoreAI-Quelle angepasst. Insgesamt 33 Pakete. Beschreibungen machen offene Checkpoint-/Agentenprobleme deutlich, anstatt eine bereits geloeste Funktion vorzugeben.
- Tests fuer Backend-Pflichtregel, Cross-Account-Isolation, API-Manipulation, fokussierte Modellaufrufe und UI-Pflichtschalter aktualisiert. Die vorgeschriebenen numerischen Cache-Keys, Versionstexte, Changelog und Uebergabe wurden vorbereitet.
- Chat-UI aus dem vorherigen Draft #105 in 0.5.62 integriert: natuerliche fortlaufende Arbeitstexte ohne wiederholte Labels/Infokarten, tatsaechlich gestreamtes Source-Preview-Fenster unterhalb des Arbeitswegs, UTF-8-sichere Quelltext-Chunks und neue UI-Regressionen. Fehlerhafte Preview-Initialisierung aus der ersten Draft-Version wurde in die richtige Ollama-Funktion verschoben.
- Abgeschnittene Modellstreams werden nicht mehr irrefuehrend als gruen bestaetigter Erfolg markiert. Die Quelle eines `done_reason=length` und die maximalen 2/4 Fortsetzungen sind weiterhin im Runner zu analysieren (Issue #102).
- Keine Aenderung am Betreiber-Modelfile, Ollama-Optionen, der seriellen Queue, privaten Projektplaenen, der Datenbankstruktur oder dem Python-Worker. Issue #102 (12k-Plan/9-Dateien-Limits und fehlende persistente Datei-Checkpoints) bleibt ungelöst. Netcup-/Android-Liveabnahme und kompletter 10-Seiten-Build noch ausstehend; keine Erfolgsmeldung ueber nicht gelaufene Tests.

## 0.5.61 - 26.10.2026

- Umfassendes Uebergabeprotokoll fuer den Chatwechsel: `docs/UEBERGABEPROTOKOLL_0_5_61.txt`, plus aktualisierter `docs/UEBERGABEPROTOKOLL_AKTUELL.txt`-Zeiger.
- 0.5.60-Source-Implementierung bestaetigt: nacheinander live geschriebenes Worklog und inerte HTML/CSS-Fragmentfortsetzung. Netcup-/Android-Liveabnahme noch offen.
- Hauptproblem Issue #102 und Kontext der gescheiterten grossen Homepage-Builds (Plan-/Quelldateilimits, Ausgabeabbrueche, fehlende persistente File-Checkpoints) fuer naechsten Chat festgehalten. Keinen Erfolg oder ZIP behauptet.
- Nur wegen der zwingenden Repo-Versionierung: sechs HTML-Versionsanzeigen, `VERSION`, JS-Bootstrap inklusive inhaltsbasiertem numerischem Cache-Key, Branding-Check, Preflight-Kommentar, README, Changelog/TXT-Archiv synchronisiert. Kein neuer Agenten-/Datei-Funktionscode, keine Modell- oder Datenbankaenderung.
- GitHub Actions nicht gestartet; vollstaendiger Server-Preflight nicht ausgefuehrt.

## 0.5.60 - 26.10.2026

- Core Channel Arbeitsweg: Neue echte SSE-Arbeitsschritte werden visuell geordnet eingereiht. Jede bestaetigte oeffentliche Ereigniserklaerung wird im eigenen Block sichtbar geschrieben; erst nach ihrem Abschluss erscheint der naechste Block. Eine gleichzeitig angelieferte Vierergruppe wird nicht mehr auf einen Schlag angezeigt.
- Der Ablauf selbst wird nicht verzoegert: Modellantworten, Werkzeugaktionen und die Datenbankspeicherung bleiben unveraendert. Nur die Benutzeransicht wird animiert. Gespeicherte Historie wird auch nach Reload sofort vollstaendig gezeigt.
- Bei manuellem Einklappen, verborgenem Tab oder eingeschalteter Betriebssystemoption fuer reduzierte Animation werden ausstehende Ereignisse unverzueglich vollstaendig eingeblendet; kein Schritt geht verloren und technische Details bleiben erhalten.
- In der nativen Source-Only-Route werden abgeschnittene HTML- und CSS-Dateiausgaben bei Ollama `done_reason=length` ebenso wie JavaScript als inerte Quelltextfragmente fortgesetzt, anstatt die erste Teilantwort wegzuwerfen. Exakte Leerzeichen, schliessende Klammern und wiederholte Suffixe werden beim Zusammensetzen geprueft. Fertige Dateien brauchen weiter die bestehende Validierung, bevor ein ZIP freigegeben wird.
- Der Worklog nennt fuer fortgesetzte Quelldateien nun den `done_reason`, die Dateinamen, Tokenzaehler und den tatsaechlichen Ergebnisstatus. Keine erfundenen Mara-Gedanken, keine rohen Denkspuren.
- Neue Offline-Regressionstests fuer SSE-Reihenfolge, reduzierte Bewegung, History-Reload, Teilfragmente, sicherheitsrelevante Marker, Ueberschneidungen und HTML/CSS-Verifizierung.
- Keine Aenderung am E.M.B.E.R.-Modelfile, Ollama-Optionen, MariaDB-Schema, Anwenderdateien, Projektplan oder der einen seriellen Modellwarteschlange. GitHub Actions nicht gestartet.
- **Noch offen:** 12.000-Byte-Plan-Grenze, Neun-Dateien-Manifestgrenze, per-Request-Fortsetzungsbudget und fehlende dauerhafte Datei-Checkpoints aus Issue #102. Dieser Release ist kein Nachweis fuer eine fertig erzeugte Zehn-Seiten-Homepage oder einen erfolgreichen Netcup-Livetest.

## 0.5.59 - 26.10.2026

- Einstellungen: Veraltetes PROJECT STΛRLIɢHT aus Herausgeber-Info entfernt. QUANTUM SOFTWARE ist eigene Familienzeile oberhalb COREAI: TCI INTERFACE.
- Lesbares Copyright in allen sechs internen Oberflaechen: 2023-2026 Patrick Schildgen und Starlight Unit Studios. Sichtbarkeit auf Mobilgeraeten durch groessere Schrift, mehr Kontrast und Umbruch verbessert.
- Chat-Seitentitel und SVG-Beschriftung von veralteter Projektbenennung bereinigt.
- COPYRIGHT.md, NOTICE.md und Copyright-Kopfzeilen der bestehenden deutsch-/englischsprachigen Lizenz nachgezogen, ohne historische Lizenznamen oder Rechtsbedingungen zu veraendern.
- Branding-Selbsttest prueft die namentliche Copyright-Nennung auf allen sechs Seiten und die getrennte Quantum-/Produktzeile.
- Version, Browser-Bootstrap und numerische Content-Cache-Schluessel fuer CSS/JS aktualisiert. Externe Homepage, Modellkonfiguration, Ollama und gespeicherte Daten unveraendert.
- GitHub Quellstand; Netcup-/Android-Liveabnahme offen. Keine GitHub Actions gestartet.

## 0.5.58 - 26.10.2026

- Netcup-Installation 0.5.57 brach beim Datenbankimport ab: scripts/install.sh:664 meldete scripts/migrate.sh: Keine Berechtigung. Git-Mode der Migration war 100644.
- Git-Dateimodus von scripts/migrate.sh auf 100755 umgestellt; setup.sh und scripts/update-from-main.sh setzen Ausfuehrungsrechte vor der Installation. Der Migrationsaufruf in install.sh erfolgt nun explizit via bash, selbst wenn Altdateien nicht executable sind.
- Offline-Regressionspruefungen fuer 0644-Migrationen und Setup-Neuinstallation/Update ergaenzt sowie in beide Preflights eingebunden.
- Version 0.5.58 in HTML, JavaScript-Bootstrap, Testkonfiguration und Changelog dokumentiert; SHA-256-basierter JS-Cache-Key aktualisiert.
- Keine Modelfile-, Ollama-, SQL-Migrations-, Datenbank-, Privatdatei-, Tool- oder Hosting-Aenderungen. GitHub Actions nicht gestartet. Echte Netcup-Liveabnahme bleibt offen.

## 0.5.57 - 26.10.2026

- Offizieller Produktname ab jetzt **CoreAI: TCI Interface**; **Quantum** ist die uebergeordnete Softwarefamilie und nur als untergeordnete Produktfamilienangabe sichtbar. Die bisherige Produktidentitaet E.M.B.E.R. CoreUI wird historisch dokumentiert.
- Repository umbenannt nach `Starlight-Unit-Studio/CoreAI-TCI-Interface`; der bestehende Setup-Downloader verweist auf den neuen GitHub-Pfad. Die bisherigen Netcup-Domain-, Installations- und Datenpfade bleiben vorlaeufig als technische Kompatibilitaetskennungen erhalten.
- Die sechs Projekt-Oberflaechen, SEO-/OpenGraph-/JSON-LD-Produktmetadaten, Branding, Familienhinweis, About-Dialog, JavaScript-Ausgaben, Servertexte, Installationsmeldungen und die Mail-Absender-Standardbezeichnung wurden nachgezogen. Responsive Produkttitel und SHA-256-basierte numerische Asset-Keys aktualisiert.
- Rechtliche Produkt- und Markenhinweise mit Namensfortfuehrung aktualisiert, ohne historische Lizenz-/Releases zu ueberschreiben. Die urspruengliche Community Source Lizenz 1.0 und ihre inhaltlichen Nutzungsbedingungen bleiben bestehen.
- Bestandsdaten, Mara-Identitaet, E.M.B.E.R.-Framework, Ollama-Modelfile, `coreui`-Routen/Umgebungsvariablen, Docker/DB-Namen, Queue, Agenten- und Dateifunktionen bleiben unveraendert. Keine Datenmigration und keine Umstellung der externen Homepage.
- Full-Netcup-/Compose-Preflight und visuelle Android-Abnahme weiterhin offen. Dieses GitHub-Source-Update ist kein Live-Deploy.

## 0.5.56 - 26.10.2026

- Modellformulierter Fortschritt (optional) als kurze, eigenstaendig gespeicherte `[COREUI_PUBLIC_PROGRESS]`-Zeile vor einem verifizierbaren Native-Tool-Block. Die Markierung wird vor dem eigentlichen Werkzeugparser entfernt, die Autorisierung und Quelle bleiben unveraendert; kein zweiter Modellaufruf.
- Ereignisbasierte Statusnotizen werden klar als automatisch erlaeutert gekennzeichnet, echte model.content-Zwischenmeldungen getrennt als Maras oeffentliche Meldung. Keine Roh-Gedanken oder Prompts, verdachtsfaellige Notizen werden verworfen.
- Korrigierter Aufklapp-Pfeil, eng begrenzte oeffentliche Textfilter, PHP-/UI-Regressionspruefungen. Volle Netcup-/Mobil-Abnahme steht noch aus.

- CoreUI zeigt jetzt oeffentliche, in der Ich-Form formulierte Arbeitsnotizen zu tatsaechlich protokollierten Schritten an. Konkret sichtbar werden gerade laufende Aktionen, unvollstaendige Dateien, Fehlversuche, Folgeaufrufe und der jeweils belegte naechste Arbeitsschritt.
- Die Notizen sind bewusst als nachvollziehbare Ausfuehrungserklaerungen gekennzeichnet, nicht als angebliche rohe interne Modell-Gedankenkette. Unbekannte Events erhalten keine erfundenen Erklaerungen. Texte werden ausschliesslich als textContent dargestellt.
- Ausgefuehrte Modell- und Werkzeugaktionen bleiben inklusive Zeiten, Status, Fehlergrund und einzeln aufklappbaren Diagnosen in der vorhandenen kontogebundenen Work-Timeline erhalten. Weitere harmlose Zaehler (z.B. done_reason, thinking_chars, content_chars, Fortsetzungen, Planversion) werden ueber die bestehende serverseitige Whitelist freigegeben; Roh-Thinking, Prompts, Modellcode und stderr bleiben verborgen.
- Live-Verlauf bleibt waehrend der Ausfuehrung offen; nach Abschluss klappt die Ansicht standardmaessig zu, zeigt aber die letzte relevante Notiz und Anzahl Schritte/Werkzeuge/Fehler. Benutzerseitige Aufklappwahl bleibt bei sitzungsinternem Neurendering erhalten, alte Server-Events bleiben auch nach Reload einsehbar.
- CSS fuer breite und mobile Ansichten angepasst: gut lesbare Notizen, kompakte Statistik und scrollbarer Detailverlauf. UI- und PHP-Whitelist-Regressionstests erweitert.
- Die sechs aktiven Oberflaechen und der Bootstrap auf 0.5.56 aktualisiert. Alle referenzierten JS-/CSS-Cache-Keys aus den echten SHA-256-Dateiinhalten neu abgeglichen, nicht aus Versionsnummern geraten.
- Modell-/Ollama-Parameter, Modelfile, Python-/ZIP-/Tool-Ausfuehrung, private Speicher, MySQL-Schema, Installer und serielle Warteschlange unveraendert. Keine GitHub Actions. Vollstaendige Netcup-Preflight-/Mobil-Abnahme noch offen.

## 0.5.55 - 26.10.2026

- Netcup-Installer 0.5.54 scheiterte beim PHP-Syntaxcheck in `scripts/local-file-tool-selftest.php`.
- Grund: Der doppelt zitierte Test-String interpolierte versehentlich `$fileToolCandidate['kind']`. Das Dollarzeichen wird nun escapet; die gepruefte Guard-Zeichenfolge bleibt identisch.
- Vorher/Nachher mit PHP 8.4 Lint isoliert reproduziert und korrigierte Syntax bestaetigt. Vollstaendiger Server-Preflight und Homepage-ZIP-Abnahme noch offen.
- Versionsmetadaten und Browser-Bootstrap aktualisiert. Modelfile, Ollama-Parameter, Installer, gespeicherte Plaene und Source-First-Build unveraendert. Keine GitHub Actions gestartet.

## 0.5.54 - 26.10.2026

- Netcup-Regression: Beim freigegebenen Homepage-Build endete Python-Job 108 mit `SyntaxError: unterminated triple-quoted string literal`. Ein anschliessender Modell-Folgeaufruf meldete nur die Absicht zur Korrektur, ohne ein Projekt-ZIP bereitzustellen.
- Freigegebene Native-Projekt-Builds erzwingen jetzt den bestehenden sicheren Einzeldatei-Modus: Modell generiert HTML/CSS/JS als inerte Quellen, CoreUI schreibt und prueft das ZIP mit dem deterministischen Base64-Writer. Ein langes modellgeschriebenes Python-`[PY]`-Schreibskript wird fuer diesen Build-Typ nicht mehr ausgefuehrt.
- Die serverseitige Source-Only-Autorisierung wird ausschliesslich nach geprueften Plan-/Tool-Guards aktiviert und in `finally` zurueckgesetzt. Sie funktioniert modellnamenunabhaengig auch mit umbenanntem lokalen Gemma, Qwen und Cloud-Tags. Gewoehnliche Python-Auftraege behalten ihren alten Weg.
- Ein ungueltiges Projektmanifest wird ohne unsicheren Fallback abgelehnt. Worklog-Grund `native_source_only_route` kennzeichnet die sichere Route; separate Events zeigen die Einzeldateien und ihren jeweiligen Status.
- Regressionstests fuer Live-Syntaxfehler, Triple-Quotes als inerte Quelldaten, Modell-Aliasse, Quelltext-Routing, privaten Build-Kontext, Einmal-Dispatch und ZIP-Integritaet in den schon vorhandenen Preflight-Tests ergaenzt.
- 0.5.53-Countdown-Entfernung bleibt erhalten. Modelfile.template, Ollama-Parameter, Datenbankmigrationen, Installer, bestehender Python-Worker und ZIP-Writer unveraendert. Vollstaendige Netcup-Abnahme noch offen.

## 0.5.53 - 26.10.2026

- Entfernt den historischen, fuer E.M.B.E.R. CoreUI irrelevanten 310-Sekunden-Countdown oberhalb des Chat-Eingabebereichs. Die Anzeige zaehlte nur im Browser herunter, stoppte keine laufende Modellantwort und war kein echter 307-/310-Sekunden-Server-Timeout.
- `MAX_WAIT_SEC`, `startCountdown()`, `stopCountdown()`, die UI-State-Felder, die 12 Aufrufstellen und die CSS-Regeln `.ember-countdown` sowie `countdown-pulse` entfernt.
- Die normalen Arbeitsweg-/Thinking-/Typing-Anzeigen, modellbezogenen Antwortzeiten, Statusmeldungen, Sessions, Polling, SSE-Watchdog und tatsaechlichen Backend-Timeouts bleiben unveraendert.
- `scripts/frontend-regression-selftest.php` prueft den Wegfall des Countdowns und die weiter vorhandenen Stream-/Timing-/Polling-Komponenten. Bestehende Preflight-Varianten fuehren diesen Test bereits aus; keine neue CI-Abhaengigkeit.
- Neue Browser-Cache-Schluessel fuer Chat-JavaScript und Haupt-CSS, sechs Versionsanzeigen aktualisiert.
- Modelfile.template, Ollama-Parameter, 0.5.51-Builder, Planungsengine, Installer, SQL, Python-/ZIP-Worker und Datenbank unveraendert. Vollstaendige Netcup-Preflight-Abnahme nach Update bleibt offen.

## 0.5.52 - 26.10.2026

- Hotfix fuer den realen 0.5.51 Compose-Preflight-Abbruch vor den tieferen Tests: `Thinking-Schalter oder Mehrfachanhaenge sind unvollstaendig paketiert`.
- Ursache: Beide Preflight-Skripte verglichen einen historischen Ollama-Payload-Ausdruck wortwoertlich. 0.5.51 verwendet stattdessen die bereits getestete und gueltige Think-Override-Bindung `$thinkOverride ?? ember_thinking_enabled()`. Die alte Zeichenfolge war folgerichtig nicht mehr vorhanden.
- In `scripts/preflight.sh` und `scripts/preflight-native.sh` jetzt toleranterer, aber auf das `think`-Payloadfeld und die kontobezogene Defaultfunktion begrenzter Ausdruckstest.
- Thinking- und Zehn-Anhaenge-Paketierung getrennt geprueft und getrennt diagnostiziert. Das eigentliche Override-Verhalten kontrolliert weiterhin `scripts/reply-pipeline-selftest.php`.
- Fix lokal per Bash-Grep-Reproduktion mit altem, neuem und ungueltigem Payload-Ausdruck plausibilisiert. Vollstaendiger Netcup-Preflight nach Aktualisierung noch ausstehend.
- Modelfile.template, Ollama-Parameter, normale Modellgenerierung, 0.5.51-Projekt-Dispatch, SQL, Installer, Python-/ZIP-Writer und persistierte Nutzerdateien unveraendert. Keine GitHub Actions ausgefuehrt.

## 0.5.51 - 25.10.2026

- Fehlerbehebung fuer "Lass mal den Plan umsetzen": 0.5.50 erzeugte statt Projektdateien nur 33 Zeichen Modelltext und danach `continuation_limit`. Der native Build wurde mangels erkanntem Modellwerkzeug gar nicht aufgerufen.
- Neue kurze, **modellgesteuerte** Werkzeugentscheidung bei vorhandenem vollstaendigem Privatplan vor dem grossen Antwortlauf. Dasselbe konfigurierte Modell entscheidet ohne User-Keyword-Router, ob START_BUILD oder normaler CHAT. Nur eine vollstaendig bestaetigte Modellwahl darf den vorhandenen geschuetzten `PROJECT_BUILD`-Pfad ausfuehren. Thinking ist ausschliesslich fuer diese kurze Entscheidung deaktiviert, die urspruengliche Modellkonfiguration bleibt bestehen.
- Sync- und SSE-Routen identisch angebunden; vorhandener Native-Tool-/Datei-/ZIP-Writer wird erneut verwendet, keine parallelen Modellaufrufe und kein zweiter Projektbau bei Wiederaufrufen desselben Turns.
- Projekt-Build kann nun bis zu neun explizite sichere Quelldateien aus dem gespeicherten Plan uebernehmen. Sechs HTML-Unterseiten plus CSS und JS werden nicht auf ein dreiteiliges Standardpaket reduziert. Der Plan wird bis 12000 Bytes vollstaendig uebergeben und niemals still beschnitten; Fehler wegen zu vieler Dateien/grossem Plan werden konkret benannt.
- Weitere datensparsame Ollama-Arbeitsereignisse: done_reason, eval_count, prompt_eval_count, Thinking-/Textlaenge und Fortsetzungszaehler. Der 33-Zeichen-Abbruch kann so kuenftig ohne private Modelltexte genauer eingegrenzt werden.
- Neuer `scripts/model-project-intent-selftest.php` mit simulierter Modellentscheidung, SQL-Fixures, Kontotrennung, abgebrochenen Antworten und verifiziertem Sechs-Seiten-ZIP-Auftrag. Beide Preflight-Varianten und bisherige SSE-/Laengentests synchronisiert.
- Betreiber-Modelfile, Ollama-Optionspolitik, SQL-Migrationen, Installer, Python-Sandbox und eigentlicher ZIP-Writer unveraendert. Vollstaendige Netcup-Preflight- und Live-Gemma-Abnahme noch offen.

## 0.5.50 - 25.10.2026

- Gespeicherte Markdown-Dateien (`.md`, einschliesslich aller privaten Projektplan-Versionen) werden direkt unter Maras Antwort als scrollbare, sicher gerenderte Vorschau gezeigt. Andere Dateitypen behalten ihre bewaehrten Downloadkarten.
- Drei Aktionen oben rechts: Markdown-Inhalt kopieren, Originaldatei herunterladen, Vorschau gross anzeigen; mobile Bedienung, Tastaturfokus und Statusmeldungen integriert.
- Bestehende authentifizierte Plan-/Artifact-Endpunkte unveraendert wiederverwendet. Dateiabfrage nur gleichurspruenglich, ohne Cache oder Redirect, mit Bytegroessen-, MIME- und optionaler SHA256-Pruefung. Kein aktives HTML und kein externer Viewer.
- Der interne Entwurfsmarker wird nur in der Ansicht ausgeblendet und als unvollstaendiger Entwurf angezeigt. Originaldownload bleibt byteidentisch; bei Kopieren wird nutzbarer, sichtbarer Markdown-Text verwendet.
- Vorschauen werden bedarfsweise fuer sichtbare Chatnachrichten geladen. Bei fehlender oder zu grosser Datei bleibt der vorherige sichere Downloadweg erhalten; neu laden innerhalb der Vorschau moeglich.
- Eigener Frontend-Vertragstest fuer sicheren Viewer und unveraenderte API-Downloads in beiden Preflight-Varianten. Browser-Interaktionsprobe und JavaScript-Syntaxpruefung isoliert durchgefuehrt. Netcup-/Android-Livetest steht aus.
- Betreiber-Modelfile, Ollama-Optionen, Modell-FIFO, Plan-Speicherung, SQL-Migrationen, Installer, Python-Worker und ZIP-Erzeugung unveraendert.

## 0.5.49 - 25.10.2026

- Behebt eine Parserluecke bei der Wiederaufnahme schon gespeicherter Markdown-Planentwuerfe: ein einzelner, vom Modell gewaehlter PLAN_CONTINUE-Marker wird jetzt auch mit kurzer Einleitung, Slash-Schreibweise, fehlendem Abschluss oder zusaetzlichem Modelltext erkannt.
- Im Recovery-Fall wird ausschliesslich die neueste private, authentifizierte Planversion aus der Datenbank als Ausgangspunkt verwendet. Unbestaetigte Modelltexte werden nicht ungeprueft angehaengt, Python/Projekt-Build-Werkzeuge werden nicht gestartet.
- SSE- und Sync-Antwortweg umgehen die allgemeine lange Antwortfortsetzung fuer diese Marker und erlauben ein sicheres PLAN_CONTINUE selbst nach abgebrochener Ollama-Generation. Sicherheitsregeln fuer PROJECT_BUILD, PLAN_AND_BUILD und gemischte Marker bleiben streng.
- Technische Work-Events weisen eine tolerante Wiederherstellung oder einen unlesbaren Fortsetzungsmarker mit Groessenangabe aus, ohne Planinhalt zu loggen.
- Neue Regressionstests fuer offene und geschlossene Modellmarker, zusaetzliche Einleitungen, lange Markdown-Bloecke, Mehrfachmarker, eingebettete Code-Beispiele, gemischte Werkzeuge und das sichere Wiederaufnehmen bereits gespeicherter Plaene.
- Vollstaendiger Netcup-/Gemma-Livetest steht aus; der konkrete Rohtext des fehlgeschlagenen Turns ist nicht verfuegbar. Betreiber-Modelfile, Ollama-Sampler und die bestehenden Datei-/ZIP-Werkzeuge sind unveraendert.

## 0.5.48 - 25.10.2026

- Autonome, serielle Projektplanung: Bei einem Modell-gewaehlten offenen PLAN_SAVE-Block wird der sofort gespeicherte Markdown-Entwurf innerhalb desselben Turns in bis zu vier fokussierten Modellaufrufen weitergeschrieben. Nach jedem verwertbaren Abschnitt wird eine neue private, unveraenderliche .md-Version gesichert.
- Planungs-Fortsetzungen erhalten nur das aktuelle Arbeitsziel, bereits vorhandene Ueberschriften und ein kurzes Endfenster. Modell-Neustarts, wiederholte Abschnitte und unerwuenschte gemischte Werkzeugaktionen werden verworfen.
- Erst eine bestaetigte Modellantwort mit explizitem Abschlussmarker und grundlegender Markdown-Struktur macht den Plan fertig; andernfalls bleibt der bisherige Text als abrufbarer Entwurf erhalten.
- Neues modellwaehlbares PLAN_CONTINUE erlaubt es Mara, auch bereits gespeicherte Entwuerfe eines frueheren Chat-Turns in weiteren Versionen zu vervollstaendigen. Kein automatischer Build und kein Umgehen der kontogebundenen Downloads.
- Gleiche Engine in SSE- und synchronem Chatpfad; begrenzte fokussierte Modelltimeout-Option nur fuer die Fortsetzungsaufrufe. Keine Aenderung an Ollama-Modelfile oder Sampler-Optionen.
- Neuer Preflight-Selbsttest fuer Mehrschritt-Planungen, Guardrails, Versionierung, Integritaet und Wiederaufnahme. Antwortpipeline-Test an fokussierte Timeout-Form angepasst.
- Vollstaendige Netcup-/Gemma-Live-Abnahme steht aus. Modelfile.template unveraendert.

## 0.5.47 - 25.10.2026

- Frontend-Regressions-Selbsttest an die in 0.5.46 eingefuehrte Absicherung `!$nativeToolHandled` angepasst. Die vorherige starre Stringsuche meldete faelschlich den gesamten Mehrdateien-/Cloud-/Lokalpfad als defekt.
- Die 17 Mehrdateien-/Cloud-/Lokal-Teilbedingungen werden nun einzeln benannt und geprueft; ein zukuenftiger Fehler benennt die konkrete fehlende Schnittstelle.
- Die spaeteren Composer- und Live-Run-Wiederherstellungsbedingungen am aktuellen Repository abgeglichen; PHP-Fallback-Matcher isoliert mit positiven und negativen Faellen geprueft.
- Keine Aenderung an Runtime, dateierzeugenden Funktionen, Ollama-Parametern, Installer, Python-Sandbox oder config/Modelfile.template. Netcup-Preflight steht nach Deployment aus.

## 0.5.46 - 25.10.2026

- Maras Modellwahl `[COREUI/PLANSAVE]` (auch mit kurzer Einleitung) wird als Planungswerkzeug erkannt. Ein fehlender Abschluss wird nicht zu einem fertigen Plan umgedeutet, sondern als explizit unvollstaendiger privater Markdown-Entwurf versioniert.
- Entwuerfe bleiben als Download verfuegbar und sind niemals fuer den statischen Projekt-Builder freigegeben. Vollstaendige bisherige PLAN_SAVE/PLAN_APPEND/PLAN_AND_BUILD-/PROJECT_BUILD-Protokolle bleiben erhalten.
- Sync und SSE setzen laengere Antworten mit einem kurzen hinteren Kontextfenster fort; grosse Textueberlappungen werden zusammengefuehrt, wiederholte Modell-Neustarts nicht doppelt angehaengt.
- Bei verbleibendem Tokenlimit wird die Ausgabe als unvollstaendig kenntlich gemacht statt still als abgeschlossen im Chat zu erscheinen. Regressionen fuer Screenshot-Planmarker, SQL-Draft-Speicherung, Build-Sperre, Markdown-Fortsetzung und begrenzten Prompt ergaenzt.
- Modelfile, Ollama-Parameter, Installer/One-Liner, Runtime-FIFO, Migrationen, Python-Worker und bestehende Download-Vertraege bleiben unveraendert. Vollstaendige Netcup-E4B-Planungsabnahme noch offen.

## 0.5.45 - 25.10.2026

- Gemma-Preflight prueft die vom Betreiber nach 0.5.44 aktualisierte aktive Modelfile-Vorlage statt der archivierten E2B-SYSTEM-Passage und der damaligen festgelegten Vier-Parameter-Reihenfolge.
- Syntax und numerische Werte der aktiven Parameter, optionales generiertes Modelfile und weiterhin fehlende API-Overrides fuer lokale Gemma-Modelle werden kontrolliert. Das archivierte E2B-Original bleibt unveraendert pruefbar.
- Branding-Selbsttest und Native-/Compose-Diagnose aktualisiert. Konkrete Gemma-Testfehler werden ausgegeben statt verschluckt.
- config/Modelfile.template, Installer, One-Liner, Ollama-Runtime, FIFO, Dateisandbox und Tool-System unveraendert. E4B-/Netcup-Liveabnahme offen.

## 0.5.44 - 25.10.2026

- Drei 0.5.43-Preflight-Regressionen korrigiert: zwei veraltete PROJECT_BUILD-Testformulierungen und ein fehlender Funktionsimport im isolierten Datei-Selbsttest.
- Compose- und Native-Preflight zeigen jetzt bei Datei-Selbsttestfehlern die reale PHP-Ausgabe.
- Original-Mara-Modelfile, Ollama-Optionen, FIFO, Installer und produktive Projektpipeline unveraendert; Netcup/E4B-Livetest weiter ausstehend.
- Uebergabeprotokoll: docs/UEBERGABEPROTOKOLL_0_5_44.txt.

## 0.5.43 - 25.10.2026

- Aktive Mara-Vorlage auf den vollstaendigen vom Betreiber bereitgestellten SYSTEM-Text zurueckgestellt. Nur portable FROM-Basis und Ollama-konforme dreifache SYSTEM-Anfuehrung statt ollama-show-Blobpfaden. Vier Originalparameter, kein num_predict -1, kein num_ctx.
- Modelfile-Regressionstest und Aenderungsrichtlinie angepasst; vorhandene 0.5.42-Leerausgabe-Diagnose, gezieltes think:true bei HTTP-200-Leerantwort und Modell-Live-Audit bleiben erhalten.
- Installer, One-Liner, Modellaufbaureihenfolge und Laufzeit-Queue nicht veraendert. Produktiven Modell-Rebuild und echten E4B-Lauf nach Update verifizieren.

## 0.5.42 - 25.10.2026

- **Leere E4B-Dateiausgabe diagnostizieren:** Das bisherige `model_response_missing` verdeckte Transport-Timeout, Warteschlangenfehler, HTTP-Fehler und erfolgreiche Ollama-Antworten mit leerem `message.content`. CoreUI klassifiziert diese Faelle getrennt und zeigt sicheren HTTP-Status, Laufzeit sowie Tokenzaehler im bestehenden Arbeitsverlauf. Kein Rohprompt oder Modell-Denkinhalt in den Events.
- **Keine identischen 600-s-Fehlversuche:** Nach Transport-Timeout/HTTP-/Warteschlangenfehler erfolgt keine blinde Wiederholung derselben Dateianfrage. Nur bei HTTP 200 mit leerem Inhalt probiert lokales Gemma einmal gezielt `think:true`, um einen bekannten Leerausgabe-Fall zu umgehen. Die normale Thinking-Einstellung wird nicht global veraendert.
- **Kleinere Folgeprompts:** Bei isolierter HTML/CSS/JS-Quelldateierzeugung wird der zuvor im Hauptauftrag geladene Skillkatalog nicht noch einmal als kompletter Anweisungstext angehaengt. Der bereits vorhandene Quelldatei-Vertrag bleibt erhalten. Das native Runtime-Werkzeugprotokoll ist um etwa ein Drittel kuerzer. Normale Skills und die vier Modellwerkzeuge bleiben im Chat nutzbar.
- **Tatsaechlich geladenes Mara-Modell pruefen:** Der neue rein lesende `scripts/model-live-audit.php` vergleicht via Ollama `/api/show` den geladenen SYSTEM-Text mit `config/Modelfile.template` (SHA256 und Zeichenlaenge, ohne den privaten Text auszugeben). Beide bestehenden Preflights pruefen das aktive Modell nach der vorhandenen Modell-Existenzkontrolle sowie die Audit-Funktion offline. Eine Abweichung wird klar angezeigt; kein automatisches `ollama create` durch den Audit.
- **Aktuelle kurze Vorlage respektiert:** Auf `main` wurde `config/Modelfile.template` parallel auf 1717 Zeichen verkuerzt und `num_predict -1` als fuenfter Parameter ergaenzt. Dieser Fix aendert die neue Modelfile **nicht**. Der Gemma-Selbsttest ist an die aktuelle Fassung angepasst; der historische E2B-Export bleibt separat unveraendert. Ollama-API-Tuning, One-Liner, Installer, Installationsreihenfolge, SQL-Migrationen und serielle FIFO-Warteschlange bleiben unangetastet. Ob auf Netcup derselbe SYSTEM-Text aktiv ist, zeigt erst der Live-Audit.
- **Tests und Grenzen:** Ergaenzte Offline-Vertragstests fuer Timeout/HTTP-Fehler/leere Antworten und begrenzten Retry. Der reale Netcup-Fehler konnte nicht per Ollama-Liveaufruf reproduziert werden. Ein defektes Modell oder echter Generationstimeout ist damit nicht automatisch behoben. Keine GitHub Actions ausgefuehrt.

## 0.5.41 - 25.10.2026

- **Echten Parserfehler beim modellgesteuerten Projekt-Writer behoben:** Der vorherige Dateinamen-Abschluss `(?![A-Za-z0-9._-])` hat einen letzten Dateinamen wie `main.js.` wegen des folgenden Satzpunkts verworfen. Der gesicherte `PROJECT_BUILD`-Auftrag `index.html, style.css, main.js. Erstelle projekt.zip.` kam deshalb nur mit zwei statt drei Quelldateien beim Worker an. Genau das erklaert den nach 0.5.40 gemeldeten Preflight-Fehler `Worker did not get exactly the validated static source manifest`.
- **Korrigierte Quelle statt deaktivierter Prüfung:** `api/console_data_link_bridge.php` unterscheidet jetzt Satzzeichen von echten zusätzlichen Endungen. `main.js.` und `homepage.zip.` werden korrekt erkannt; `main.js.backup` und `homepage.zip.tmp` dürfen weiterhin nicht als die kürzeren Dateinamen durchgehen. `api/console_native_tools.php` trennt die serverseitige Pflichtdateiliste zusätzlich per Zeilenumbruch statt eines nachgestellten Satzpunkts.
- **Regressionen:** Die tatsächliche Projektfreigabe-Prüfung `scripts/contextual-project-selftest.php` und der eigenständig laufende `scripts/local-file-tool-selftest.php` prüfen die Dateiliste, ZIP-Namen, ZIP-Worker-Erkennung und unerlaubte Zusatzendungen. Ein isolierter PHP-Test mit dem identischen Parser-/Auftragsformat konnte die alte Fehlstelle reproduzieren und die Korrektur bestätigen.
- **Keine Änderungen** an Mara-Modelfile, Tool-Auswahl, Ollama-Optionen, Installer, One-Liner, Datenbank, Projekt-Sandbox oder serieller Modell-FIFO. Der Netcup-Preflight und der vollständige E4B-Dateiausgabetest stehen weiterhin als Live-Abnahme aus. GitHub Actions wurden nicht gestartet.

## 0.5.40 - 25.10.2026

- **Preflight-Fehlalarm bei der Projektfreigabe beseitigt:** Der bisherige Test `scripts/contextual-project-selftest.php` pruefte immer noch den seit Version 0.5.39 nicht mehr benutzten, wortlistenbasierten Projektadapter aus 0.5.38. Welche der alten Einzelpruefungen scheiterte, war wegen unterdrueckter Testausgabe nicht feststellbar. Der alte Test war jedenfalls kein gueltiger Nachweis fuer den seit 0.5.39 produktiven Modellwerkzeugpfad. Der Ersatz prueft jetzt ausschliesslich den tatsaechlichen modellgesteuerten Werkzeugpfad.
- **Neue wirksame Regression:** Ein vom Modell erzeugtes `[COREUI_PROJECT_BUILD]` wird gelesen, mithilfe eines gespeicherten Markdown-Projektplans in einen vollstaendigen Dateiauftrag umgesetzt und an den bestehenden, sicheren HTML/CSS/JS- und ZIP-Generator uebergeben. Tests umfassen echte SQLite-Planabfragen (wenn verfuegbar), Download-Manifest, auf einen Aufruf begrenzte Ausfuehrung, Rekursionsschutz, Sitzungskontext, Fremdaccount-Isolation, grosse Planungen und nicht unterstuetzte Frameworks.
- **Lesbare Fehlermeldungen:** Compose- und Native-Preflight zeigen bei Projekt-Testfehlern nun die genaue Assertion bzw. PHP-Fehlermeldung. Bisher wurde die Ausgabe durch `>/dev/null 2>&1` geschluckt.
- **Modell-Werkzeughinweis korrigiert:** Das `PROJECT_BUILD`-Beispiel hatte vor dem schliessenden Marker ein woertliches `\\n` statt eines echten Zeilenumbruchs. Der Runtime-Hinweis nutzt nun das richtige Format; der Native-Tools-Selbsttest prueft es.
- **Keine Architektur- oder Installationsaenderung:** Modellselektierte Werkzeuge, dauerhafte MD-Versionen, SQL-Migration 016, der bisherige Installer und One-Liner, Ollama-Parameter, das Betreiber-Modelfile und die serielle FIFO-Warteschlange bleiben unangetastet. Keine GitHub Actions. Live-Netcup-Preflight steht aus.

## 0.5.39 - 25.10.2026

- **Mara waehlt native Werkzeuge selbst:** Die bisherige fest eingebrannte Schluesselwort-Freigabe einer Homepage ist nicht mehr noetig. Das Modell kann im bestehenden privaten Chat selbst einen klar abgegrenzten Werkzeugblock ausgeben: `COREUI_PLAN_SAVE`, `COREUI_PLAN_APPEND`, `COREUI_PLAN_AND_BUILD` oder `COREUI_PROJECT_BUILD`. Der Server validiert und fuehrt genau einen Aufruf aus. Der Nutzer muss nicht jedes Mal "Homepage, ZIP, Download" schreiben. Alte explizite Datei-Auftraege bleiben kompatibel.
- **Dauerhafte Projektplanung:** Neue Migration `016_console_project_plans.sql` speichert Markdown-Versionen als unveraenderliche Records pro Nutzer und Chat. Neue Fassungen und Anhaenge erhalten eigene Versionen, die Originalinhalte bleiben erhalten. Jede vom Modell gesicherte Version wird als echte `.md`-Downloadkarte unter einer authentifizierten, hash-geprueften `api/console_plan.php`-Route sichtbar.
- **Plancontext ohne Modelfile-Ballast:** Die aktuelle Planung wird in den Runtime-Prompt als kleiner gekennzeichneter Kontext geladen; komplette Markdown-Inhalte bleiben serverseitig erhalten. Ein komplexer Plan, der zu gross fuer die derzeitige sichere Quellgenerierung ist, wird ausdruecklich abgewiesen und NICHT heimlich abgeschnitten. Die vollstaendige abschnittsweise Wiedereinlesung sehr grosser Plaene bleibt ein separater Ausbau.
- **Agent / ZIP:** Der Modell-Werkzeugaufruf `PROJECT_BUILD` erzeugt eine servereigene Datei-/ZIP-Aufgabe und startet die bisherige sichere Source-/Sandbox-Pipeline, nur sequenziell. Das Modell bekommt keine freie Ausfuehrung auf dem Host, keine beliebigen Dateipfade oder DB-/Shell-Rechte. Ein abgelehnter oder gescheiterter Build wird nicht als Download ausgegeben.
- **Preflight/Installer entblocken:** Der in 0.5.37 fehlerhaft gewordene Skills-PHP-String war bereits in 0.5.38 repariert; jetzt wird der PHP-Lint beim bestehenden Installationsschritt und beiden Preflights mit **Dateiname und originaler PHP-Fehlermeldung** ausgegeben statt `xargs: php exited 255`. Mehrere veraltete Tests auf den inzwischen ersetzten String/Stream-/Uploadpfad sind korrigiert. Kein neuer Installationsschritt.
- **Tests:** Neuer `scripts/native-tools-selftest.php` prueft Marker, sichere Modelleingaben, Datenbank-Sitzungs-/Kontotrennung, Markdown-Versionen und Auth-Download. In Compose und Native Preflight mit Schema-Check fuer Migration 016 eingebunden. Alle UI- und Javascript-Cache-Fingerprints auf 0.5.39 gesetzt. Keine GitHub Actions; echter Netcup-End-to-End-Test bleibt offen.
- **Unveraendert:** `config/Modelfile.template` und Mara-Persona, Ollama-Modelloptionen einschliesslich `num_ctx`/`num_predict`, One-Liner, Installationsreihenfolge, Modell-FIFO und SQL-Daten alter Versionen. Nur die Ausgabe des vorhandenen PHP-Syntaxchecks in `scripts/install.sh` wurde verbessert.

## 0.5.38 - 25.10.2026

- **Projekt-Agent aus dem Gespräch heraus starten:** Bei einer eindeutigen Umsetzungsfreigabe wie "Dann setz unseren Plan um", "Mach das Projekt fertig" oder "Okay, dann legen wir los" greift CoreUI jetzt auf die letzten, zur selben privaten Sitzung und demselben Nutzer gehörenden Planungsnachrichten zurück. Ein Freigabesatz braucht dadurch nicht erneut alle technischen Dateinamen, "ZIP" und "Download" zu enthalten.
- **Bereits vorhandene Werkzeuge verwenden:** Die serverseitig rekonstruierte Aufgabe wird als begrenzter, expliziter Datei-/ZIP-Auftrag an den bestehenden, isolierten Projekt- und ZIP-Agenten übergeben. HTML/CSS/JS stammen weiter aus vollständigen, einzeln validierten Modell-Quelldateien; der Server schreibt und prüft die Dateien. Der ursprüngliche Chatbeitrag wird nicht umgeschrieben, nur der aktuelle Ausführungsprompt.
- **Beide Ausführungswege:** Der SSE-Stream erkennt die Freigabe vor seinem Dateimodus-Gate und löst genau den bereits gespeicherten Turn über den gemeinsamen Werkzeugpfad aus; der synchrone Antwortweg besitzt dieselbe sitzungsgebundene Erkennung. Kein zusätzlicher LLM-Intent-Call, keine doppelte Inferenz und keine Veränderung der globalen FIFO-Warteschlange.
- **Vorsicht vor Fehlstarts:** Fragen, Planungswünsche, Entwurfsentscheidungen ("Dann machen wir das so"), ausdrückliche Negationen, Termine in der Zukunft sowie fremde oder nicht vorhandene Sitzungskontexte lösen keine automatische Dateierstellung aus. Bereits explizit benannte Dateiaufträge laufen unverändert über den bisherigen Weg.
- **Erster Geltungsbereich:** Statische Webseiten, Homepages, Landingpages und Browsergames; für komplexe Frameworks wie React, WordPress oder Backend-/SQL-Projekte wird nicht fälschlich ein statisches Dreier-ZIP erzeugt. Das ist noch keine universelle Agentenplanung für sämtliche Aufgabentypen.
- **Tests & Wartung:** Neuer `scripts/contextual-project-selftest.php` mit positiven und negativen Anfragen, Quellen- und ZIP-Protokollkontrolle sowie statischen Isolationchecks, in Compose- und Native-Preflight eingebunden. Zusätzlich beschädigtes Nginx-Stringliteral in `scripts/skills-selftest.php` korrigiert, das sonst einen PHP-Syntaxfehler verursacht. Modelfile, Ollama-Parameter, One-Liner, Installationsreihenfolge, Datenbank und Queue bleiben unverändert. Live-Netcup-Test offen, keine GitHub Actions.

## 0.5.37 - 25.10.2026

- **Vollstaendige Mara-Textantworten:** `ember_insert()` in `api/chat.php` schneidet Antworten im privaten CoreUI-Kanal nicht laenger am frueheren 60.000-Zeichen-Deckel ab. Die globale Spielchat-Schranke und der Sicherheitsfilter gegen interne Modellgedanken bleiben unveraendert.
- **Dauerhafte Speicherung:** Die reguläre neue Migration `015_long_chat_messages.sql` erweitert `stu_chat_messages.message` von `MEDIUMTEXT` auf `LONGTEXT`, ohne Daten oder Sitzungen zu verwerfen. Der bestehende Migrationsmechanismus erkennt die neue Datei automatisch; Installer, One-Liner und Reihenfolge bleiben unveraendert.
- **Grosse Texte einfuegen:** `app.html` verwendet ein mehrzeiliges, automatisch wachsendes Eingabefeld ohne hartes HTML-`maxlength`. Beim Einfuegen von mehr als ca. 8.000 Zeichen wird das **unveraenderte Original** als `eingefuegter-text-YYYY-MM-DD_HH-MM-SS.md` ueber die bestehende authentifizierte `console_upload.php`-Pipeline hochgeladen. Mehr als 12.000 Zeichen im Editor werden vor dem Senden ebenfalls als Markdown angehaengt. Die Datei erscheint sichtbar am normalen Nutzerbeitrag, auch nach dem Neuladen.
- Ein waehrend des Uploads angeforderter Versand erfolgt erst nach erfolgreicher Rueckmeldung des Servers. Bei Uploadfehlern kommt der komplette Ausgangstext in das Eingabefeld zurueck; bei voller Zehn-Anhang-Grenze gibt es einen expliziten Hinweis. `Shift+Enter` erzeugt Zeilenumbrueche, `Enter` sendet, IME-Komposition bleibt geschuetzt.
- **Kontextklarheit:** Der ganze hochgeladene Text bleibt als Datei abrufbar. Maras Anhang-Extraktor uebergibt weiterhin nur einen kenntlich gemachten Auszug nach dem bestehenden Kontextbudget. Das aendert weder `num_ctx` noch `num_predict`, sondern verhindert, dass Inhalte ohne Hinweis verloren gehen. Modell-/Ollama-eigene Tokenlimits und Zeitgrenzen gelten weiter.
- Regressionstests fuer private Antwortspeicherung, `LONGTEXT`-Schema und Markdown-Upload; optionale Node-Tests im bestehenden Preflight. Keine GitHub Actions ausgefuehrt, Live-Netcup-/Ollama-Abnahme steht aus.

## 0.5.36 - 25.10.2026

- **Skills wieder erreichbar:** Beide abgesicherten Nginx-Routenlisten enthielten zwar `api/user_settings.php`, aber nicht den seit 0.5.33 existierenden Endpunkt `api/user_skills.php`. Dieser erhielt deshalb HTTP 404. Die bestehende PHP-Freigabeliste wurde in `config/runtime/nginx.conf.template` (Compose) und `config/nginx.conf.template` (native Installation) nur um `user_skills` erweitert. Der Authentifizierungs- und CSRF-Schutz des Endpunkts bleibt unveraendert.
- Der Skills-Bildschirm zeigt jetzt die tatsaechliche Fehlerklasse (z.B. 404, 401, 500 oder fehlende Migration) statt pauschal eine abgelaufene Anmeldung zu behaupten. Ein neuer Regressionstest verhindert das erneute Vergessen des PHP-Endpunkts.
- **Chat nach Seitenwechsel:** Bereits laufende, einem Konto und einer Sitzung zugeordnete Agentenlaeufe werden aus der authentifizierten Nachrichten-History als aktive Arbeit rekonstruiert, einschliesslich der serverseitig freigegebenen Arbeitsschritte. Die UI kehrt zu ihrem Wartezustand zurueck, zeigt wieder den Verlauf und pollt nur die bestehende Antwort. Keine doppelte SSE-Generierung und kein zweiter Ollama-Aufruf.
- Ein kurzer Sende-POST darf mit `fetch keepalive` beim Wechsel in Einstellungen zu Ende gehen; groessere Bodies bleiben ohne keepalive. Ein noch nicht im History-Snapshot enthaltener, bereits bestaetigter Nutzer-Turn bleibt im Cache sichtbar. Fertiggestellte Antworten werden weiterhin aus der DB geladen.
- Backend-Querys sind user_id/session_id/turn_id/run_key-begrenzt; Arbeitsschritte nutzen die bestehende Public-Whitelist. Inaktive/alte Jobs werden nicht wiederhergestellt. Keine DB-Migration.
- PHP-/JavaScript-/Nginx-Quelltests sowie isolierte Rehydrationspruefung dokumentiert. Die produktive Netcup-Abnahme ist noch offen. Keine Aenderung an Modelfile, Ollama, Installer, One-Liner, serieller Warteschlange oder PR #69. GitHub Actions nicht gestartet.

## 0.5.35 - 25.10.2026

- **Aktive Modelfile-Korrektur:** `config/Modelfile.template` nutzt jetzt den SYSTEM-Text und die exakte Parameterreihenfolge der vom Betreiber bereitgestellten `mara.modelfile`-Ausgabe, statt diese nur unter `docs/references` zu archivieren. Der E2B-Export bleibt unberuehrt.
- Aus `ollama show --modelfile` stammende absolute Modell-/DRAFT-Blobpfade werden NICHT als feste Serverpfade eingesetzt. Fuer den bestehenden, unveraenderten Installer bleibt ein einzelnes `FROM gemma4:e4b` erhalten; SYSTEM verwendet die korrekte dreifache Einfassung fuer mehrere Zeilen.
- Modellparameter unveraendert in Nutzerreihenfolge: `draft_num_predict 0`, `temperature 1`, `top_k 64`, `top_p 0.95`; kein `num_ctx` oder `num_predict`-Override. Keine zusaetzlichen Skills oder Coding-Anweisungen im Modelfile.
- Gemma-Selbsttest und Schutzrichtlinie auf die aktive Vorlage angepasst. Installationsreihenfolge, One-Liner, `setup.sh`, `scripts/install.sh`, `scripts/install-native.sh`, `scripts/stack.sh`, Modellqueue und API-Verarbeitung unveraendert.
- 0.5.35 Versionierung, sechs Browseroberflaechen, numerischer JS-Cache-Schluessel, Preflight-Verweise, README, TXT-Changelog und Uebergabeprotokoll konsistent aktualisiert. Keine GitHub Actions. Echter Ollama/Netcup-Live-Test bleibt offen.

## 0.5.34 - 25.10.2026

- Das vom Betreiber gelieferte E2B-`ollama show`-Modelfile mit FROM-/DRAFT-Pfaden und freigegebenen Parametern als unveraenderliche Inhaltsreferenz archiviert; keine Ersetzung der aktiven E4B-Modellbasis.
- Verbindliche Richtlinie fuer knappe, geschuetzte Modelfiles: Mara-Persona und Modellparameter bleiben stabil, nur notwendige Werkzeugprotokollanpassungen sind gezielt moeglich; neue Skills und Coding-Anleitungen verbleiben ausserhalb des Modelfiles.
- Bestehenden Gemma-Selbsttest um Git-Blob-Checksumme, Schutz der Persona ausserhalb der Werkzeugsektion und Abgleich der genehmigten Parameter erweitert.
- Weder `config/Modelfile.template` noch Installer, One-Liner, Ollama-Modellerstellung, Toolrouting oder serielle Modellwarteschlange geaendert.
- Versionsangaben, Preflight-Releasedateien und numerische JS-Cache-Schluessel fuer 0.5.34 angepasst. GitHub Actions nicht gestartet; produktive Netcup-/Ollama-Abnahme bleibt offen.

## 0.5.33 - 25.10.2026

- Neues kontobezogenes Skills-System mit 32 eigenen SKILL.md-Paketen, einzeln schaltbar, durchsuchbar und mit Alle-aktivieren/Alle-deaktivieren sowie Quellen und Prüfdatum.
- Migration 014 speichert die Auswahl pro Konto. Authentifizierte API mit CSRF, strenger Kennungs-/Bool-Prüfung und transaktionalem Speichern. Neue Skills bleiben ausgeschaltet. Kontoexport ergänzt.
- Höchstens vier passende aktivierte Skills je Anfrage; explizite Priorisierung über /skill kennung. Gemeinsame Prompt-Anreicherung für synchrone Ollama-Aufrufe und SSE, einschließlich Fortsetzungen. Arbeitsereignisse melden geladene Kennungen.
- Keine Änderung an Gemma-Modelfile, Modellparametern oder serieller Warteschlange. Skills ergänzen den Nutzerkontext und ersetzen keine SYSTEM-Anweisung, Werkzeuge oder echte Dateiprüfung.
- Quellen am 25.10.2026 geprüft, Anleitungen selbst verfasst. Keine fremden Skripte importiert. Der universelle Projekt-Agent bleibt separat in Draft PR #69.
- Offline-Tests und Live-Abnahme sind im Übergabeprotokoll getrennt aufgeführt. GitHub Actions gemäß Vorgabe übersprungen [skip ci].

## 0.5.32 - 24.10.2026

- **Nur Preflight-Testkorrektur:** Der Frontend-Regressions-Selbsttest suchte noch den alten Aufruf `coreui_console_multifile_source_directive($userMsg)`. Der Code aus 0.5.31 verwendet stattdessen korrekt `$sourceProjectRequest` fuer lokal normalisierte Gemma-Mehrdatei-Auftraege. Dadurch meldete der Test trotz vorhandener Funktion faelschlich einen Fehler.
- Erwartung auf `coreui_console_multifile_source_directive($sourceProjectRequest)` umgestellt; die neue lokale Homepage-Normalisierung und die device-local-Modellbeschraenkung werden ausdruecklich mitgeprueft. Die restlichen 14 Routenbedingungen bleiben erhalten.
- Keine Aenderung an `api/chat.php`, Dateiwerkzeug, Python-Worker, Ollama, Gemma-Modelfile, Cloud-/Qwen-Pfaden, Modellparametern, serialisierter Inferenz, Datenbanken oder Installern. Der universelle Projekt-Agent verbleibt als **Draft PR #69**, unveroeffentlicht und standardmaessig deaktiviert.
- Pflichtgemaesse Versionspflege 0.5.32 mit sichtbaren UI-Metadaten, numerischem inhaltsbasiertem Cache-Key, README, CHANGELOG, TXT-Protokoll und Preflight-Releasepfaden. GitHub Actions nicht gestartet [skip ci]. Auf dem Server bleibt die tatsaechliche Preflight-Nachkontrolle erforderlich.

## 0.5.31 - 24.10.2026

- Reproduzierter Routingfehler der privaten Anime-Videospiel-Homepage: Der Benutzer forderte HTML, CSS und weitere Quelldateien im ZIP als Download, nannte aber keine expliziten Dateinamen. Bisher erkennt der bestehende Quell-ZIP-Pfad nur benannte Dateien oder besondere Browserspielwoerter. Der Auftrag landete deshalb im langen modellgenerierten [PY]-Skript, das bei 3.005 lokalen Ausgabetokens als `ollama_truncated_py_open` abbrach.
- Nur fuer geraetelokale Gemma-Modelle wird bei einer solchen ZIP-Homepage ohne Dateinamen die kleinstmoegliche Projektstruktur inferiert: `index.html`, `style.css`, `main.js`. Kein Eingriff in andere Datei- oder Python-Auftraege. Explizite Dateinamen und Einzeldateien behalten ihre Route.
- Die bereits seit 0.5.16/0.5.21 vorhandene verifizierte Einzel-Quelltext-Erzeugung mit anschliessendem CoreUI-eigenem ZIP-Schreiber wird nun auch fuer diesen Homepage-Fall erreicht. Modellgenerierter Python-Writer ist dafuer nicht mehr noetig; jede Quelldatei wird einzeln, streng seriell und mit den bestehenden Grenzen geprueft.
- Ollama Cloud (`gemma4:31b-cloud` wird weiterhin aus der lokalen Ollama-Liste gewaehlt), Qwen und die allgemeine Python-Sandbox bleiben komplett auf ihrem bisherigen Routing. Keine eigene API-Integration.
- Originalauftrag als Regression, negative Faelle fuer Single-HTML, benannte Dateien, Erklaerungen und fremde ZIP-Formate hinzugefuegt. Ein lokaler isolierter PHP-8.4-Routingtest des Originalauftrags war erfolgreich. Kein produktiver Netcup/Ollama-Datei-End-to-End-Test behauptet.
- Versionsmetadaten auf 0.5.31, sechs Browser-Cache-Fingerprints, Preflights und TXT-Uebergabe synchronisiert. Keine Modelfile- oder Worker-Aenderung, kein `num_ctx`/`num_predict`, keine Migration oder veraenderter Installer. GitHub Actions wegen fehlendem Kontingent nicht ausfuehren. [skip ci]

## 0.5.30 - 24.10.2026

- Eng begrenzter Ollama-Dateiantwort-Diagnosepatch auf Basis 0.5.29. Kein neuer Python-Datei-Writer, kein Aendern des Python-Workers oder der Modell-Routen.
- Modell-Arbeitsereignisse zeigen ausschliesslich sichere Abschlussklassen (z.B. `ollama_stop_py_closed`, `ollama_truncated_py_open`) und Zahlwerte fuer Ausgabezeichen, `eval_count` und `prompt_eval_count`; keine Prompts, Quelltexte, Thinking oder stderr.
- Nur lokal laufende Gemma-4-Modelle weisen nachweislich abgeschnittene Antworten oder nicht geschlossene [PY]-Bloecke vor der Python-Ausfuehrung ab. Bestehender einmaliger Protokoll-Retry sowie spaeterer Korrekturversuch sind abgedeckt. Kein unbegrenzter Retry.
- Ollama Cloud wie `gemma4:31b-cloud` bleibt ueber die lokal konfigurierte Ollama-Modellliste und denselben lokalen Endpunkt erreichbar, ohne separate Cloud-API. Qwen unveraendert.
- Isolierte PHP-8.4-Testlaeufe und aktualisierte lokale Dateiwerkzeugregression bestanden. Produktions-Ollama-End-to-End offen. Kein `num_ctx` / `num_predict` fuer Gemma, keine Modelfile- oder Migrationsaenderung, kein neuer Installer. GitHub Actions nicht gestartet. [skip ci]
- Vollstaendig markierter aber intern ungueltiger Python-Code kann weiterhin einen SyntaxError haben. Die Diagnose soll erst den Ollama-Abschlussgrund nachweisen.

## 0.5.29 - 23.10.2026

- Stabilitaets-Rollback auf den gesamten funktionalen Quellstand von **0.5.25** aus Commit `53dab3f6d78e0cd626824aa3ca883f441a7f193f`, vor den PRs #63 (0.5.26), #64 (0.5.27) und #65 (0.5.28).
- Ruecknahme der gemeinsamen HTML/CSS-Modellausgabe, der HTML-Sonderbehandlung und der generischen Python-Syntaxvorpruefung. Wiederhergestellt sind der alte Python-Worker, das originale Chat-Routing und die Dateiausgabe samt Qwen-Verhalten aus 0.5.25. Keine selektiven Feature-Uebernahmen.
- Ueber 0.5.25 hinaus aendern sich ausschliesslich die numerische Release-Version 0.5.29, sichtbare UI-Versionslabels, der dazu passende inhaltsbasierte Bootstrap-Cache-Schluessel sowie README, Changelog, TXT-Uebergabe, Versionspruefung und Preflight-Dateireferenzen.
- Kein Eingriff in Datenbanken, Nutzerkonten, bestehende Migrationen, gespeicherte Konfigurationen, Ollama-Modelfile oder Installerskripte. Vorheriger 0.5.28-Stand ist auf dem Sicherungsbranch `backup/coreui-0.5.28-pre-rollback` archiviert.
- Kein GitHub Actions Start (Kontingent aufgebraucht). Wiederherstellung auf dem Server erfolgt separat ueber den bewaehrten bestehenden Update-Einzeiler; Repo-Merge ist keine Live-Ausfuehrung. [skip ci]

## 0.5.25 - 22.10.2026

- Offizielle Produktbezeichnung auf **E.M.B.E.R. CoreUI** korrigiert. E.M.B.E.R. ist das Framework, Backend und System; Ember bezeichnet dagegen die eigenstaendige CoreAI der *Starlight Ember*. Mara Thorne bleibt TCI/CoreAI der *Ravager Thorn*. Diese Begriffe werden nicht mehr vertauscht.
- Beide Installer, One-Liner-Launcher, Preflights, Browser-Metadaten, Startbildschirm, Login, Settings, Admin, Runtime-Meldungen, Healthcheck und Dokumentation verwenden die gepunktete E.M.B.E.R.-Schreibweise.
- Lokale Ollama-Modellnamen, technischen IDs, Datenbankschemas, Dienste, Verzeichnisse und Installationspfade bleiben unveraendert. Kein Umbenennen von `ember-coreui:latest` und keine Datenmigration.
- Neue Accounts und frische Installationen erhalten **Mara** als Standard-CoreAI-Namen; alte Profile mit Standardname Ember werden wie bisher nur bei der Anzeige als Mara behandelt. Individuelle andere Namen bleiben erhalten.
- Maras Modelfile stellt E.M.B.E.R.-Framework, CoreUI-Terminal und separate STU-CoreAI Ember ausdruecklich richtig. `draft_num_predict 0` bleibt, kein `num_predict` oder `num_ctx` im Modelfile.
- Lizenz-/Trademark-Texte enthalten weiterhin die alte Schreibweise als historischen Alias fuer Releases bis 0.5.24. Lizenzversion 1.0 und ihre materiellen Nutzungsbedingungen wurden nicht geaendert.
- Brandingtests, Versions- und Cache-Pruefungen angepasst. GitHub Actions nicht ausgefuehrt; produktive Abnahme noch offen. [skip ci]

## 0.5.24 - 22.10.2026

- Rollen sauber getrennt: TSA-Thorn CoreUI ist das Terminal; Mara Thorne die TCI und CoreAI. Bestehende interne Ember-IDs, Tabellen und Pfade bleiben aus Kompatibilitaetsgruenden erhalten.
- Lokales Gemma Modelfile um lockere, spontane Gamer-Chat-Stimme aus dem bisherigen Bildantwort-Stil erweitert; separate Bild-/Video-/PDF-Vision-Anweisungen ebenfalls auf Mara statt alter Menschenidentitaet umgestellt.
- Unbeabsichtigt verbliebenes `PARAMETER num_predict -1` aus dem Modelfile entfernt. `draft_num_predict 0` und die uebrigen freigegebenen Werte bleiben, `num_ctx` bleibt bei Gemma ausnahmslos tabu.
- Sichtbare CoreAI-Bezeichnungen, Standardprofilname, Antwort- und Warteanzeigen auf Mara angepasst. Der Live-Arbeitsweg lautet `E.M.B.E.R. CoreAI arbeitet`. Gespeicherte alte Standardnamen Ember werden beim Anzeigen als Mara dargestellt; andere individuelle Anzeigenamen bleiben erhalten.
- Lokale Qwen-3.6-Coding-Modelle erhalten wieder den historischen `[PY]`-Sandbox-Auftragsweg fuer echte ZIP-Dateien statt des spaeteren strengen Quellen-ZIP-Pfads. Keine Zusage ueber den noch ungetesteten produktiven Qwen-Regressionstest.
- Cloud-Ausgabe, aktuelle lokale Gemma-Recovery, unveraenderter Installer-One-Liner und serielle Queue bleiben erhalten. Keine Migration, keine GitHub Actions. [skip ci]

## 0.5.23 - 22.10.2026

- Livebefund aus 0.5.22: HTML und CSS erfolgreich erkannt; `game.js` in zwei lokalen Gemma-Aufrufen mit `model_output_truncated` beendet. Das ist eine Ollama-Ausgabelimitierung, kein belegter Parser- oder ZIP-Worker-Defekt.
- Lokale JavaScript-Quelltexte werden bei `done_reason=length` nicht mehr verworfen: Maximal zwei serielle Fortsetzungsanfragen vervollstaendigen den vorhandenen Quelltext in derselben privaten Sitzung.
- Ein reiner JavaScript-Fragmentparser entfernt optionale einfache Codefences; wiederholte Textueberlappungen werden abgeglichen. Vollstaendige Daten gehen ausschliesslich durch den vorhandenen sicheren Quellcode- und ZIP-Writer. Unvollstaendige Dateien bleiben ohne Download.
- Der lokale JavaScript-Prompt uebergibt weiter die HTML-Struktur, nicht mehr den vollstaendigen CSS-Inhalt, um Ausgabeplatz einzusparen.
- Arbeitsweg zeigt nur sichere Quelltext- und Modelltoken-Zaehler, ohne geheime Inhalte. Weitere Offline-Regressionstests fuer fortgesetzte JavaScript-Dateien und Safe-Metadata ergaenzt.
- Modelfile (einschliesslich `draft_num_predict 0`, `num_predict -1`), Cloud-Dateipfad, lokale Einzeldateien, Modellqueue und Installer-One-Liner unveraendert. Keine Migration, keine GitHub Actions; produktive Live-Abnahme offen. [skip ci]

## 0.5.22 - 22.10.2026

- Nach Live-Test: GPT Cloud erzeugt erfolgreich vier echte Snake-Downloads, lokales Gemma scheitert weiterhin mit `source_files_incomplete`; dies ist kein belegter Workerdefekt.
- Lokale Gemma-/Ember-CoreUI-Mehrdateien-ZIP-Auftraege fragen jetzt jede Quelldatei in einem kurzen eigenstaendigen Modellaufruf als rohen Quelltext an, statt gleichzeitig Python-Werkzeug- und Markdown-Projektanweisungen zu mischen.
- Der lokale Parser uebernimmt begrenzt vollstaendige Rohdateien oder einzelne Codebloecke, erkennt fehlenden Schluss-Fence bei nachweislich vollstaendigem Dateiinhalt, lehnt Python-Marker/Prosa/ungueltige Inhalte ab und wiederholt hoechstens einmal pro Datei.
- Nach vollstaendiger Erfassung erstellt und prueft ausschliesslich der vorhandene servereigene Worker die Dateien und das ZIP. Der bewiesenermassen funktionierende Cloud-Pfad bleibt unveraendert; Modelfile, API-Parameter, globale serielle Queue und Installer-Befehl bleiben unberuehrt.
- Lokale Parserregressionen fuer HTML/CSS/JS, kurze Quelldateien, fehlende Fences, Python-Marker und ZIP-Writer ergaenzt. Keine Migration. Offline-Parser-Teiltest mit PHP 8.4 bestanden; keine GitHub Actions, Live-Abnahme noch offen. [skip ci]

## 0.5.21 - 22.10.2026

- Mehrdateien-ZIP-Dateiauftraege verwenden vollstaendige, inerte Quelldateien statt fehleranfaelliger vom Modell erzeugter Python-Schreibskripte. Ohne Dateinamen wird dieser Pfad nur fuer ausdruecklich verlangte Snake-/Browser-Spiel-ZIPs erkannt.
- CoreUI fordert fehlende Quellen begrenzt einzeln nach. Erst bei vollstaendigen HTML-/CSS-/JS-Quellen erstellt der bestehende isolierte Worker echte Dateien, prueft das ZIP und registriert Downloadkarten.
- Unvollstaendige Quelltexte fuehren weder zu Python-Ausfuehrung noch zu scheinbaren Downloads. Generische Python-Werkzeuge und Einzeldateien bleiben auf ihrem bisherigen Pfad.
- Offline-Regressionstests fuer Source-Fortschritt, fehlende Dateinamen, abgegrenzte ZIP-Routen und nicht geschlossene Fences ergaenzt; keine Datenbankmigration, kein neuer Installer-One-Liner.
- GitHub Actions wegen aufgebrauchtem Kontingent nicht ausgefuehrt. Live-Abnahme mit lokalem Gemma, Cloud-Modellen, echtem ZIP-Download und Spielbarkeit noch offen. [skip ci]

## 0.5.20 - 22.10.2026

- Vom Nutzer geliefertes Modelfile wortgetreu uebernommen, inklusive Mara Thorne / TSA-Thorn SYSTEM, TEMPLATE, RENDERER und PARSER.
- Parameter wiederhergestellt: temperature 1, top_k 64, top_p 0.95, draft_num_predict 0, num_predict -1.
- Beide Installer verwenden standardmaessig gemma4:e4b. Explizites COREUI_BASE_MODEL ersetzt ausschliesslich die FROM-Zeile. PARAMETER-Verbot im Compose-Installer entfernt.
- Lokale Gemma-API-Aufrufe senden weiterhin keine options-Ueberschreibungen. Preflight und Regression pruefen nun die freigegebenen Modelfile-Parameter statt deren Abwesenheit.
- Keine Migration oder Aenderung am Installer-One-Liner. Ollama-Neuerstellung und Modellverhalten muessen live bestaetigt werden; GitHub Actions bleiben uebersprungen.

## 0.5.19 - 22.10.2026

- Dateiwerkzeug fuer Mehrdateien-ZIP-Auftraege wiederhergestellt: [PY]-Skripte und Python-Fences werden wieder vom bestehenden isolierten Worker verarbeitet.
- Der seit 0.5.16 erzwungene Sourcefile-Modus wird nicht mehr als Prompt-/Parser-Sperre verwendet. Vollstaendige Quelltextbloecke und der begrenzte Merge aus 0.5.18 bleiben optionale Wiederherstellungspfade.
- Reparatur bei fehlenden Worker-Ausgaben richtet sich nach dem tatsaechlichen Kandidatentyp. Modellskripte behalten ihren begrenzten Reparaturversuch; servereigene Quelltext-Wrapper werden nicht sinnlos vom Modell neu geschrieben.
- Live-Screenshots von 0.5.18 zeigen source_files_incomplete vor dem Workerstart. Die tatsaechlichen Modellantworten liegen nicht vor; deren konkreter Formatfehler wird daher nicht behauptet.
- PHP-8.3.6-Dateiwerkzeugtest mit echten Parserfunktionen, Frontend-Regression, PHP-/Shell-Syntax, Branding, Versionsguard und Cache-Hashes lokal bestanden.
- Keine Migration, keine Aenderung am Installer-One-Liner, globale Modellverarbeitung weiterhin seriell. GitHub Actions uebersprungen; erneute Live-Abnahme offen.

## 0.5.18 - 21.10.2026

- Unvollstaendige, aber jeweils sichere Mehrdateien-Antworten koennen jetzt ueber genau einen seriellen Modell-Wiederholungsversuch zusammengefuehrt werden. Die erste und zweite Antwort werden nur als inerte Quelltextfragmente gelesen; der Worker startet erst, wenn alle ausdruecklich verlangten Dateien vorhanden sind.
- Bei demselben Dateinamen gewinnt die zweite Antwort. Gross-/Kleinschreibung wird sicher normalisiert, waehrend die vom Nutzer angeforderte Schreibweise fuer die erzeugte Datei erhalten bleibt.
- Nicht angeforderte Zusatzdateien des Modells gelangen weder in die Ausgabe noch in das ZIP. Unsichere Pfade, Duplikate innerhalb einer Antwort, ungeschlossene Fences, unvollstaendige Pakete sowie Datei-, Gesamt- und Artefaktgrenzen bleiben harte Ablehnungsgruende.
- Markdown-Quellen mit eigenen Drei-Backtick-Bloecken koennen ueber laengere aeussere Fences bytegetreu verarbeitet werden. Der Merge baut den kontrollierten Python-Schreiber direkt aus validierten Bytes und serialisiert Quelltext nicht erneut durch Markdown.
- PHP-8.3-Syntaxpruefung und erweiterter Offline-Selftest fuer Teilantworten, Zweitantwort-Vorrang, Zusatzdateien, Schreibweise, Backticks, ungeschlossene Fences, Duplikate und Grenzwerte erfolgreich. Versionsguard und beide Preflight-Dateilisten auf 0.5.18 synchronisiert.
- Der aus zwei Teilantworten erzeugte servereigene Python-Schreiber wurde isoliert ausgefuehrt: drei Einzeldateien und snake-game.zip, fehlerfreie ZIP-CRC sowie bytegleiche ZIP-Eintraege.
- Keine Datenbankmigration, kein geaenderter Installer-One-Liner, keine GitHub Actions und kein neues archiviertes ZIP/SHA-Paar. Die Produktion wird nach dem Merge mit Gemma, Qwen und Cloud GPT live getestet.

## 0.5.17 - 21.10.2026

- Modellunabhaengiger Mehrdateien-Download: explizite ZIP-Projekte mit mindestens zwei benannten Quelldateien gehen jetzt sowohl bei lokalen Ollama-Modellen als auch bei Cloud/API-Modellen ueber denselben sicheren Quelltext-zu-Artefakt-Werkzeugpfad. Keine stillen Teilergebnisse als angeblich fertiges ZIP.
- Tatsachenbasierter Fehlerfix im CoreUI-Backend: `json_encode()` maskierte `/` in Base64-Payloads als `\\/`. In einem Python-String bleiben diese Backslashes erhalten und `base64.b64decode(...,validate=True)` scheitert mit `binascii.Error`. Der Wrapper verwendet jetzt `JSON_UNESCAPED_SLASHES`.
- Isolierter PHP-/Python-Nachbau: mit dem alten Encoding nachweisbarer Fehler, nach Korrektur drei vollstaendige Quelldateien und gueltige `snake-game.zip` (ZIP-Inhaltsvergleich und CRC-Pruefung).
- Veraltete Frontend-Regression angepasst: der Test prueft den tatsaechlichen Datei-Protokollvertrag, den neuen Cloud/Lokal-Sonderpfad und die sichere Base64-Kodierung, statt eine im vorherigen Release geaenderte Fehlermeldung wortwoertlich zu verlangen.
- Weiterhin streng: Downloads nur bei vorhandenen, geprueften Dateien; bestehende Nutzer-/Sitzungszuordnung, globale Modellwarteschlange, isolierter Worker und unveraenderter Installer-One-Liner. Keine Datenbankmigration, keine GitHub Actions und kein neues archiviertes ZIP/SHA-Paar.
- Produktions-Abnahme fuer Gemma, Qwen und GPT Cloud steht aus; der frühere modellgenerierte Fehlerbericht ist kein Server-Traceback.

## 0.5.16 - 21.10.2026

- Lokale Mehrdateien-ZIP-Auftraege mit zwei bis neun explizit benannten Quelltext-Dateien werden als komplette benannte HTML/CSS/JS- und andere Quelltextbloecke vom Modell angefordert. Ein Modell muss fuer diese Auftraege keinen zusaetzlichen Python-Dateischreibcode mehr erfinden.
- Der bereits vorhandene getestete Quelltext-Bridge schreibt ausschliesslich die bestaetigten Source-Bytes im isolierten Python-Worker und erstellt das ZIP deterministisch, mit `is_file()`-/Groessen- und ZIP-Inhaltstest. Das Modell kann keine lokalen Dateinamen, Download-URLs oder Skript-Ausfuehrungen allein durch Behauptung freigeben.
- Widersprechende allgemeine `[PY]`-Hinweise werden nur im gezielten lokalen Quelltextprojekt-Modus entfernt. Fehlende Source-Bloecke duerfen einmalig gezielt neu angefordert werden; scheitert der kontrollierte Dateischreiber oder Artefaktspeicher, erfolgt kein weiterer teurer modellgenerierter Python-Reparaturlauf.
- Bestehende Single-File-, generische Python-, Cloud- und Downloadpfade bleiben unveraendert. Neuer lokaler Quelltextvertrags-Selbsttest neben den vorhandenen ZIP-Pruefungen.
- Numerischer Versionssprung `0.5.15 -> 0.5.16`; keine Migration, kein veraenderter Installer-Einzeiler, keine GitHub Actions und kein neues offizielles ZIP/SHA-Paket. Eine echte lokale Gemma- und Browser-Abnahme steht aus; Issue #52 zum Ollama-Modellwechsel bleibt separat offen.

## 0.5.15 - 21.10.2026

- `config/Modelfile.template` enthaelt fuer das CoreUI-eigene lokale Gemma-Modell keine `PARAMETER`-Zeilen mehr. `temperature`, `top_p`, `top_k`, `repeat_penalty` und insbesondere `num_ctx 32768` werden nicht mehr automatisch festgeschrieben.
- Der Installer erstellt bei jedem Update das eigene `ember-coreui:latest` neu und blockiert eine generierte Modelfile mit eigenen `PARAMETER`-Direktiven vor `ollama create`. Das gemeinsam verwendete Basismodell, fremde Modelle und bestehende Nutzerkonfigurationen bleiben unveraendert.
- Bei frisch erzeugter `api/config.local.php` wird `STU_EMBER_NUM_CTX` nicht mehr hinterlegt. Selbst wenn alte Installationen diesen Wert behalten, geben der synchrone PHP-Pfad und der SSE-Pfad fuer lokale `ember-coreui:*`/`gemma4:*` keinerlei `options`-Tuning an Ollama weiter. Andere Modelle, etwa Cloud-GPT, behalten ihre eigenen Einstellungen.
- Die kurze synthetische `ember_warmup`-Generierung wird bei lokalen Gemma-Modellen ausgelassen: ohne Tuning konnte sie schon beim Laden ueber ihr achtsekundiges Timeout laufen und eine echte Nutzeranfrage stoeren. Es erfolgt kein automatischer Dienstneustart.
- Neuer PHP-Regressionscheck fuer Template, generierte Datei, Installer-Guard, Sync/SSE-Modellpayload, Modellfamilien und Cloud-Isolation; beide Preflights verlangen diesen Test.
- Wiederholt beobachtete lokale Modellstillstaende nach einiger Laufzeit sind noch nicht ursachlich bewiesen. Die Konfigurationsbereinigung wird nicht als garantierte Behebung eines Ollama-/Worker-Defekts ausgegeben. Keine neue Migration, keine Aenderung des Einzeilers, keine GitHub Actions und kein neues ZIP/SHA-Release.

## 0.5.14 - 21.10.2026

- PHP-/MariaDB-Installationsfix: Der Dockerfile-Build und Installer pruefen `pdo_mysql` direkt mit `extension_loaded()` im frischen PHP-Image. Ein Image ohne den Treiber wird nicht als erfolgreich installiert gemeldet.
- Vor dem Abschluss werden ausschliesslich die eigenen CoreUI-PHP-/Web-Container mit dem gebauten Image neu erstellt und `pdo_mysql` erneut im laufenden PHP geprueft. Datenbank, Nutzer, Uploads, lokale Konfiguration und andere Dienste bleiben erhalten.
- Compose- und Native-Preflight benutzen PHPs Extension-API statt der potenziell fehleranfaelligen Pipeline `php -m | grep -q`; fehlende Module bleiben ein harter Fehler mit zielgerichteter Diagnose.
- Offline-Vertragstest fuer Dockerfile, Installer und Preflights ergaenzt. Keine Migration und keine Veraenderung des unveraenderten Installer-One-Liners; keine GitHub Actions.
- Echte Serverabnahme steht aus. Kein neues offizielles ZIP-/SHA-Release erzeugt.

## 0.5.13 - 21.10.2026

- Lokale Ollama-Dateiauftraege gehen unmittelbar in den bestehenden isolierten Python-Werkzeugpfad. Der zuvor ueberfluessige erste allgemeine SSE-Modellstream entfaellt bei expliziter Dateierstellung mit Downloadwunsch. Alle Modellaufrufe bleiben in derselben globalen seriellen Warteschlange.
- Der Werkzeugaufruf verlangt einen vollstaendigen `[PY]`-Block. Fehlt ein ausfuehrbarer Auftrag, erfolgt maximal ein kurzer, fokussierter Zweitversuch. Bei `ember-coreui:*` und `gemma4:*` laeuft die reine Dateicode-Erzeugung standardmaessig mit `think:false` (optional `STU_EMBER_LOCAL_FILE_THINK=true`). Andere Provider behalten ihre bisherige Einstellung.
- Ein vollstaendiger Python-Codeblock kann bei ausdruecklicher Downloadanforderung sicher im bestehenden Worker ausgefuehrt werden. Benannte oder eindeutig zuordenbare HTML/CSS/JS-Fences werden stattdessen als inerte Dateibytes geschrieben. Ein verlangtes ZIP wird im Sandbox-Worker erstellt und mit `zipfile` geprueft.
- Der Chat meldet keinen vollstaendigen Dateierfolg, wenn im Nutzerauftrag explizit benannte Ausgabedateien oder das ZIP fehlen. Fehlende Werkzeuginstruktionen werden im gespeicherten Arbeitsweg als Fehler ausgewiesen, statt einen Download zu erfinden.
- Neuer PHP-Selbsttest fuer mehrteilige Projekte, ZIP und Dateivollstaendigkeit, in beide Preflights integriert; Frontend-Vertrag geprueft. Ein lokaler isolierter Python-ZIP-Probelauf war erfolgreich. Echte `ember-coreui:latest`-Live-Abnahme bleibt offen.
- Keine Migration, keine Aenderung des Installer-One-Liners, keine GitHub Actions und kein neues geprueftes ZIP/SHA-Release.

## 0.5.12 - 21.10.2026

- Der Info-Schalter unter gespeicherten E.M.B.E.R.-Antworten zeigt wieder die **GESAMTDAUER**, auch nach Chatwechsel und Browser-Reload. Bisher war die Antwortzeit nur fluechtig an den Nachrichtentimestamp gebunden.
- Neue Modellstreams speichern zusaetzlich die **MODELLZEIT** (nur Provider-HTTP-Anfrage, ohne Warteschlange), getrennt von der Gesamtverarbeitung mit Werkzeugen, Dateierstellung und Speicherung.
- Bereits vorhandene 0.5.11-Arbeitsevents liefern weiterhin ihre gespeicherte Gesamtdauer. Bei fehlender Eventdauer steht die gekennzeichnete, aus autorisierten Agentenlauf-Timestamps berechnete **AGENTENLAUFZEIT** zur Verfuegung. Fehlende Modellzeiten werden nicht erfunden.
- JavaScript-UI-Selbsttest, PHP-Agentenlauf-Test, Frontend-Regressionspruefung und beide Preflights erweitert. Keine Migration, keine Installer-One-Liner-Aenderung, keine GitHub Actions.

## 0.5.11 - 21.10.2026

- P06: Live-Arbeitsschritte bleiben nach der fertigen E.M.B.E.R.-Antwort direkt in derselben Nachricht erhalten. Der zuletzt beendete Arbeitsweg ist zunaechst aufgeklappt; ältere Nachrichten besitzen den deutlichen Schalter `Arbeitsweg (N Schritte) anzeigen`.
- Der Chat kombiniert ausschliesslich bereinigte, tatsaechlich aufgezeichnete SSE-Ereignisse mit der authentifizierten Datenbank-History. Antwortwechsel, Polling und Reload verlieren die Chronik nicht; Ereignis-IDs werden ohne Doppelanzeige zusammengefuehrt.
- Serverseitige Antwortzuordnung nutzt bei unterbrochener separater Event-Bindung den bereits kontogebundenen Agentenlauf, ohne Turn-, Sitzungs- oder Variantenvermischung. SSE-Reconnect und bereits abgeschlossene Aktionen liefern die vorhandenen Arbeitsschritte erneut, ohne das Modell zu wiederholen.
- P06-UI- und PHP-Persistenzregressionen sowie Native-/Compose-Preflight erweitert. Keine Migration, kein neuer Hintergrunddienst und keine Aenderung des Installer-One-Liners.
- Sichtbar sind operative Arbeitsschritte, keine rohen Modellgedanken oder vertraulichen Werkzeugdaten. GitHub Actions nicht gestartet; Live-Abnahme auf dem Server noch ausstehend.

## 0.5.10 - 21.10.2026

- Optional anklickbare Folgefragen unter gespeicherten Ember-Antworten, wenn die Antwort mit einer expliziten Auswahlfrage und 2 bis 4 Stichpunkten endet. Schaltflaechen verwenden die normale Chat-Sendefunktion und erlauben keine HTML-/Codeausfuehrung.
- Mobile und Desktop: skalierende, per Tastatur bedienbare Vorschlags-Schaltflaechen; keine gesonderte Modellanfrage bei der Anzeige.
- Roadmap P20: Eigener Plan fuer native CPU-Bildgenerierung mit stable-diffusion.cpp als C/C++-Referenz, FLUX.1-schnell/SDXL-Turbo als Kandidaten, Lizenz-/Formatpruefung, globaler serieller Modellslot, getrennten Ressourcenbudgets und echten Benchmarks.
- Keine Bildengine/Modellgewichte ausgerollt. Bestehende Downloads, Sitzungen, Installationsschema und Modellbetrieb unveraendert. GitHub Actions nicht gestartet.

## 0.5.9 - 21.10.2026

- P05: Migration 013 speichert private Agentenlaeufe und eine globale persistente FIFO-Warteschlange fuer alle Ollama-HTTP-Aufrufe. Ein MariaDB GET_LOCK bleibt die verbindliche Grenze fuer genau einen gleichzeitigen Modellaufruf.
- Kontogebundene Run-IDs, atomare Zustandswechsel, deduplizierte SSE-Wiederverbindungen und sichere Antwortbindung; keine stillen Wiederholungen unklarer Provideraufrufe.
- Die neue Chat-Stop-Schaltflaeche fordert ueber einen CSRF-geschuetzten Endpunkt Abbruch an. Wartende Runs stoppen sofort; laufende Aufrufe werden kooperativ abgebrochen. Ein beendeter HTTP-Transport beweist nicht das Ende einer Cloudprovider-internen Arbeit.
- Browser-Jobs werden an den eigenen Run gebunden und nach Abschluss mit gespeicherten Antworten abgeglichen, ohne das Modell automatisch neu zu starten.
- FIFO-Tickets besitzen Warte-Heartbeat, Besitzerverbindung, begrenzte Wartezeit und sichere Freigabe. Alte abgeschlossene Tickets werden bereinigt. Verschachtelte Aufrufe teilen denselben Modellslot.
- Native und Compose-Preflight pruefen beide P05-Schemata, PHP-Syntax und Offline-Regressionen fuer Agentenstatus, Kontotrennung, FIFO, Timeout und Abbruch.
- **Noch offen:** Echte MariaDB-/Cloud-/Neustart-/Android-Abnahme, providerseitige Reconciliation unklarer Remoteanfragen, unbegrenzte Hintergrundwarteschlange und allgemeine P07/P26-Checkpoint-Fortsetzung. Keine GitHub Actions und kein neues geprueftes ZIP/SHA-Release.

## 0.5.8 - 20.10.2026

- Chatlayout wie bei ChatGPT/Claude: Nur Nutzernachrichten behalten Sprechblasen. E.M.B.E.R. antwortet als vollbreiter, freier Markdown-Text; auch auf Android. Der Live-Arbeitsverlauf ist Teil derselben Nachricht, kein zweiter "DENKSTATUS"-Kasten mehr.
- P06-Verlauf wird in einem einzigen Schritt mit den authentifizierten `console_messages.php`-Antwortdaten geladen. Die fehlschlagende Extraabfrage fuer jede Antwort entfaellt aus dem Chat. SSE liefert die Ereignisse ebenfalls beim Abschluss. Ereignisse bleiben nach Benutzer, Sitzung und Antwort getrennt.
- Python-Worker rettet regulaere Dateien aus dem eigenen isolierten Arbeitsverzeichnis, die Cloud-Modelle abweichend von `EMBER_OUTPUT_DIR` abgelegt haben. Vollstaendige HTML-stdout-Ausgaben koennen ebenfalls zu echten Downloads werden, aber nur ueber den vorhandenen validierten Artefaktpfad.
- Das Ausbleiben einer Ausgabedatei loest bei expliziter Download-Anfrage auch nach Exitcode 0 einen begrenzten Korrekturversuch aus; vorheriger Python-Code wird dabei beruecksichtigt. Keine erfundenen Downloadlinks, keine parallelen Modellaufrufe.
- Sicherer Offline-Workspace-/HTML-Test, Frontend- und Versionspruefer sowie 0.5.8-Release-TXT/Uebergabe. One-Liner unveraendert, GitHub Actions bleiben aus.
- Live-Abnahme mit `gpt-oss:120b` und echten HTML-/ZIP-Downloads auf Android noch offen, Issue #29 bleibt bestehen.

## 0.5.7 - 20.10.2026

- P06-Ausbaustufe: Der bisherige synthetische Denkstatus wird bei neuen Console-Antworten durch gespeicherte, echte Arbeitsschritte abgeloest. Sie werden via SSE live gezeigt und nach Seitenreload aus der Datenbank nachgeladen.
- Migration 012: Kontogebundene und antwortbezogene Modell-, Python-Werkzeug- und Dateiereignisse; eigener authentifizierter Lese-Endpunkt. Antwortvarianten erhalten getrennte Logs.
- Echte Fehlerdiagnose: Python-Job-ID, Exitcode, Laufzeit, bekannte Fehlerklasse wie FileNotFoundError, optional sicherer Dateiname, Reparaturversuch und bestaetigte Dateiausgaben statt pauschaler Fehlermeldung.
- Darstellungs- und Sicherheitsgrenzen: Kein Roh-Thinking, kein Prompt, kein Python-Quellcode, kein stdout/stderr oder Geheimnis im oeffentlichen Ereignisprotokoll. Ausklappbare Details auch auf Android.
- Beide Installer/Preflights, geschuetzte Nginx-Routen, Branding, HTML/JS, README, Changelog-TXT und Uebergabe synchronisiert. Original-One-Liner und GitHub-Actions-Verzicht unveraendert.
- Versionskanon: 0.5.6 -> 0.5.7 bei diesem Merge, ohne Suffix. Vollstaendige P05/P06/P07-Agentenfunktionen sowie Live-Abnahme der echten HTML-/ZIP-Downloads (#29) bleiben offen.

## 0.5.6 - 20.10.2026

- PR #39: gpt-oss:120b Cloud-Dateierstellung ueber den isolierten Python-Worker verbessert. /mnt/data zeigt innerhalb der Sandbox auf denselben begrenzten Ausgabeordner wie /work/output; keine Nutzerdaten oder Hostverzeichnisse werden eingebunden.
- PR #39: Eine echte Downloadkarte wird nur fuer vom Worker registrierte Dateien angeboten. Nach FileNotFoundError ist maximal ein serieller Korrekturversuch erlaubt. Vollstaendiger HTML-Quelltext kann alternativ als echte Datei gespeichert werden; unvollstaendige Ausgaben werden abgewiesen.
- PR #39: Python-Code wird bei Ueberlaenge nicht mehr still gekuerzt. Regressionspruefungen fuer Cloud-Modell-Dateien erweitert.
- Pflichtregel bestaetigt: JEDER Merge nach main erfordert bereits im selben PR einen numerischen Versionssprung in VERSION. PR #39 hatte diesen versaeumt; das wird hier nachvollziehbar berichtigt, ohne alte Releasearchive umzubenennen.
- Aktive Versionsanzeigen, Readme, Versionspruefungen, eigenes TXT-Changelog und Uebergabeprotokoll auf 0.5.6 abgeglichen. Lokaler Pre-Merge-Guard hinzugefuegt. Keine GitHub Actions.
- End-to-End-Livetest unter gpt-oss:120b und reales ZIP/SHA-Release weiterhin ausstehend. Issue #29 bleibt offen.

## 0.5.5 - 20.10.2026

- Numerische CoreUI-Version ohne Suffix wiederhergestellt. Die sechs aktiven HTML-Seiten und der JavaScript-Bootstrap zeigen konsistent `0.5.5`; das Versionsformat wird in Installer und Tests gesichert.
- Cache-Busting von manuell gepflegten Versions- oder Textlabels entkoppelt. Jede CSS-/JS-Datei erhaelt bei der Installation einen eigenen, rein numerischen, aus SHA-256-Dateibytes abgeleiteten Fingerabdruck. Unveraenderter Inhalt bleibt cachebar, Aenderungen invalidieren den jeweiligen Asset-Cache.
- Beide Installer und Preflights verwenden denselben Cache-Buster. Nginx verlangt Revalidierung von HTML, waehrend Fingerprint-Assets weiterhin cachebar sind. Beim atomaren HTML-Update bleiben Leserechte und Eigentum erhalten.
- One-Liner unveraendert; `main` ist die Quelle fuer Live-Updates. Der exakte Git-Commit bleibt separat nachweisbar, alte gepinnte Archive werden nicht umbenannt.
- Gemeinsamer Masterplan, Roadmap und 82 erfasste Funktionen fuer OpenClaw, Open WebUI, CrewAI, LangGraph und AutoGen wurden in GitHub gesichert.
- Gespeicherte Ausgabedateien, Chat-Dateikarten, geschuetzte Endpunkte und Migration 011 fuer Artefakte wurden zusammengefuehrt. Die eigentliche End-to-End-Abnahme auf dem Server und Issue #29 bleiben offen.
- Berechtigungsfehler beim Checkout, Live-Updater, HTML-Data-Link-Ausgaben und ein veralteter SSE-Selbsttest wurden behandelt.
- Quellenstand 0.5.5 war der main-Stand nach PR #38; ein neuer, eigenstaendig verifizierter Release-ZIP/SHA-256-Satz ist damit noch nicht behauptet. `0.5.4` war vorbereitet, aber nicht als eigenstaendiges Paket veroeffentlicht. Die historischen `-alpha`-Archive bleiben unveraendert erhalten.
- Keine GitHub Actions fuer diese Entwicklungs- und Live-Testschritte.


## v0.5.3-alpha - 05.09.2026

- Produktionspfad fuer Gemma 4 + Ollama auf das waehrend der mehrstuendigen CoreUI-Validierung ermittelte Minimalprofil ausgerichtet.
- Normale Ollama-Aufrufe senden standardmaessig nur `temperature=1.0`, `top_p=0.95` und `top_k=64` innerhalb von `options`.
- `num_ctx`, `num_predict`, Thread-, Repeat-, Seed- und Stop-Parameter werden im normalen Generierungspfad nicht mehr automatisch injiziert.
- Synchroner Antwortpfad und privater SSE-Pfad verwenden dieselbe gemeinsame Known-Good-Options-Policy und koennen dadurch nicht mehr still auseinanderlaufen.
- Vision-Aufrufe und Fortsetzungen abgeschnittener Antworten erzwingen keine alten Kontext- oder Predict-Budgets mehr.
- Historische beziehungsweise backend-spezifische Tuningparameter bleiben fuer gezielte A/B-Tests hinter `STU_EMBER_UNVERIFIED_TUNING_ENABLED` und expliziter Konfiguration verfuegbar.
- Die Aenderung behandelt die beobachtete Performanceverbesserung bewusst als Ergebnis des gesamten Minimalprofils und schreibt sie nicht allein `num_ctx` zu.
- Keine neue Datenbankmigration. Migration 009 bleibt der aktuelle Schema-Stand; Konten, Sitzungen, Nachrichten, Reaktionen, Revisionen, Anhaenge, Uploads, private RAG-Daten und lokale Konfiguration bleiben erhalten.
- Version, Cache-Buster, Setup, README, Changelog-Archiv, Preflight-relevante Versionsreferenzen, Uebergabeprotokoll, Release-ZIP und SHA-256 auf `0.5.3-alpha` aktualisiert.

## v0.5.2-alpha - 02.09.2026

- Produktiv gemeldeten Stillstand bei exakten Rechenauftraegen wie `123456789 * 987654321` behoben. Der bisherige Pfad konnte erst eine Streaming-Generierung, danach den synchronen Modellfallback, den Python-Worker und einen weiteren Modellaufruf starten.
- Deterministischen lokalen Schnellpfad fuer genau einen binaeren Ganzzahlausdruck eingefuehrt. Addition, Subtraktion und Multiplikation mit `*`, `x` oder `×` werden ohne Ollama und ohne Python abgeschlossen.
- Eigene dezimale String-Arithmetik fuer vorzeichenbehaftete Operanden bis 512 Ziffern implementiert. Das Ergebnis bleibt unabhaengig von der PHP-Integerbreite exakt.
- Schnellpfad bewusst auf eindeutige Aufgaben begrenzt. Anhaenge, Bilder, Dezimalzahlen, Divisionen, Potenzen, Kettenrechnungen, mehrere numerische Vorgaben und verlangte Rechenwege bleiben im normalen Modell- und Werkzeugpfad.
- Privaten SSE-Pfad vor dem Promptbau um die lokale Berechnung erweitert. Das Ergebnis wird weiterhin als regulaere Ember-Nachricht mit derselben `reply_to_id` gespeichert und ueber das normale `done`-Ereignis abgeschlossen.
- Fuer eine lokal abgeschlossene Rechnung wird kein Console-AFK gesetzt. Modell- und Werkzeuglaeufe behalten ihr bisheriges AFK-Verhalten.
- Nachgelagerte Memory-, Reflexions- und Reputationsauswertung fuer den lokalen Rechenschritt unterbunden. Das Ergebnis bleibt als Chatnachricht gespeichert, startet aber keinen verborgenen weiteren Modellaufruf und wird nicht als Langzeitgedaechtnis behandelt.
- Gemeinsamen synchronen Antwortgenerator ebenfalls abgesichert, damit globale oder nicht streamende Aufrufer denselben exakten Abschluss erhalten.
- Metadaten des lokalen Abschlusses explizit gesetzt, damit kein alter Guardrail-, Thinking- oder Timeoutzustand in den neuen Turn hineinragt.
- Reply-Pipeline-Selftest um den gemeldeten Multiplikationsfall, grosse Zahlen, Vorzeichen, Uebertraege, negative Ergebnisse und strikte Ablehnungsfaelle erweitert.
- Nach dem ersten `0.5.2-alpha`-Paket gemeldeten Preflight-Fehler korrigiert: Ein Punkt oder Komma direkt nach dem zweiten Operanden gilt nun als Satzzeichen und nicht mehr pauschal als Dezimaltrennzeichen.
- Schnellpfad auf ASCII-Ganzzahlen begrenzt und ungueltige Operanden werden sicher abgelehnt. Unicode-Ziffern koennen dadurch nicht mehr als falsches Ergebnis `0` enden.
- Routing gegen Bereiche, Kapitel- und Episodenangaben, Hexadezimalwerte sowie deutsche und englische Erklaerungswuensche gehaertet.
- Beschriftete Bereiche besitzen Vorrang vor Rechenwoertern, waehrend eindeutige Ergebnisformulierungen wie `Was ergibt 12*12?` und `Nenne das Ergebnis von 12*12.` lokal bleiben.
- Lokale Rechenschritte loeschen keinen fremden Console-AFK-Status mehr. Der synchrone Pfad prueft die Rechnung vor dem globalen Ollama-Lock.
- Regressionstest um Satzzeichen, Unicode-Ziffern, `0x10`, Bereichsangaben, englische Erklaerungswuensche, AFK-Eigentum und lockfreien Synchronabschluss erweitert.
- Keine neue Datenbankmigration. Migration 009, Konten, Sitzungen, Nachrichten, Reaktionen, Revisionen, Anhaenge und lokale Konfiguration bleiben unveraendert erhalten.
- Version, Cache-Buster, Setup, README, Changelog-Archiv, Branding-Test, Preflight und Uebergabeprotokoll auf `0.5.2-alpha` aktualisiert.

## v0.5.1-alpha - 01.09.2026

- Praktischen Produktivtest von `0.5.0-alpha` ausgewertet: Markdown, Codebloecke, Kopieren, Neugenerierung, Antwortdetails und alle bestehenden Werkzeuge funktionierten; persistentes Feedback und der gewuenschte Bearbeitungsfluss benoetigten Korrekturen.
- Feedbackspeicherung fuer bereits bestehende STU-Reaktionstabellen gehaertet. Migration `009_message_editing` erweitert den privaten Kanalwert auf `console`, normalisiert die Emoji-Spalte auf `utf8mb4` und CoreUI speichert neue Bewertungen als altkompatible ASCII-Tokens.
- Fehlerhafte Feedbackaufrufe bleiben nicht mehr als stilles rotes Aufblitzen stehen, sondern zeigen zusaetzlich einen konkreten Aktionsfehler an.
- Alternative Ember-Antworten werden nach `reply_to_id` gruppiert. Eine Vorher-/Naechster-Navigation mit Zaehler zeigt alle dauerhaft gespeicherten Varianten auch nach einem Seitenreload.
- Fortsetzungen bleiben an ihre konkrete Quellvariante gebunden und werden nur zusammen mit dieser Variante angezeigt.
- Bearbeiten einer Benutzernachricht arbeitet nun wirklich auf derselben Nachrichten-ID und derselben Blase. Der bisherige "als neue Nachricht"-Entwurfspfad wurde entfernt.
- Migration 009 fuehrt eine kontogebundene Revisionshistorie und den Generierungsmodus `edit` ein. Der Verlauf vor der bearbeiteten Nachricht bleibt Modellkontext; spaetere, auf dem alten Text beruhende Nachrichten werden aus dem aktiven Zweig ausgeblendet und bleiben im Kontoexport nachvollziehbar.
- Modellkontext und SSE-Idempotenz ignorieren ausgeblendete Nachrichten konsequent.
- Der Nachrichteneditor bleibt waehrend einer laufenden Ember-Antwort benutzbar. Abgesendete Folgetexte erscheinen als wartende Benutzer-Turns und werden nach Abschluss der aktuellen Antwort automatisch gesendet.
- Vorgemerkte Texte koennen vor dem Senden wieder entfernt werden. Der vorhandene lokale Sende-Cooldown wird beim automatischen Weiterreichen eingehalten.
- Fortsetzungsaktion verstaendlicher als Aktion fuer unvollstaendige Antworten beschriftet.
- Kontoexport um Nachrichtenrevisionen und ausgeblendete Zweige erweitert, ohne Thinking-Inhalte oder temporaere Anforderungstoken offenzulegen.
- Healthcheck, Compose- und Native-Preflight, Installer und Nachrichtenaktionen-Selftest auf Migration 009, Revisionsspeicherung, ASCII-Feedback, echte Bearbeitung und Variantenanzeige erweitert.
- Version, Cache-Buster, Setup, README, Changelog-Archiv, Branding-Test und Uebergabeprotokoll auf `0.5.1-alpha` aktualisiert.

## v0.5.0-alpha - 01.09.2026

- Sicheren lokalen Markdown-Renderer fuer Ueberschriften, Hervorhebungen, Listen, Zitate, Links, Tabellen, Inline-Code und eingezaeunte Codebloecke eingefuehrt.
- Rohes HTML bleibt immer Text. Nur HTTP-, HTTPS- und Mail-Links werden klickbar. Der Renderer verwendet weder `innerHTML` noch `eval`, Remote-CDNs oder ausfuehrbare Modellausgaben.
- Codebloecke um Sprachkennung, lokale Syntaxfarben, horizontales Scrollen und eine eigene Kopieraktion erweitert.
- Gemeinsame Aktionsleiste unter Benutzer- und Ember-Nachrichten eingefuehrt. Benutzernachrichten koennen kopiert oder als neuer Entwurf in den Editor uebernommen werden, ohne den gespeicherten Verlauf zu veraendern.
- Ember-Antworten koennen kopiert, positiv oder negativ bewertet, als Alternative neu erzeugt, fortgesetzt und mit technischen Antwortdetails angezeigt werden.
- Feedback serverseitig an authentifiziertes Konto, private Sitzung und konkrete Ember-Nachricht gebunden. Positive und negative Bewertung schliessen sich je Benutzer gegenseitig aus.
- Alternative Antworten behalten die bisherige Antwort und dieselbe `reply_to_id`. Antworten desselben Turns werden beim Neuaufbau gezielt aus dem Modellkontext ausgeschlossen, damit die Alternative nicht nur die alte Fassung kopiert.
- Fortsetzungen als getrennte Ember-Nachrichten gespeichert und weiterhin mit dem urspruenglichen Benutzer-Turn verknuepft.
- Migration `008_message_actions` fuer kurzlebige, kontogebundene Neugenerierungsanforderungen eingefuehrt. Eine feste Nachrichten-ID-Grenze ordnet nach SSE-Unterbrechungen nur wirklich spaeter entstandene Antworten zu, ohne temporaere Anforderungstoken im Kontoexport offenzulegen.
- Gleichzeitige Nachrichtenaktionen derselben Sitzung werden durch eine Datenbanksperre serialisiert. Eine Sitzung kann nicht endgueltig geloescht werden, solange eine Alternative oder Fortsetzung noch laeuft.
- Neue API `console_actions.php` mit CSRF-Schutz, Benutzer- und Sitzungspruefung sowie getrenntem Store-Modul fuer Feedback und Generierungsanforderungen eingefuehrt.
- Live-SSE-Antworten und geladener Verlauf verwenden nun denselben Markdown-, Codeblock- und Aktionsleistenpfad.
- Browser-Recherche innerhalb einer Nachrichtenaktion wird ueber ihre exakte Job-ID mit der Anforderung verbunden. Wiederaufnahme, Workerfehler und fehlendes Ergebnis werden dadurch eindeutig abgeschlossen.
- Kontoexport um eigene Bewertungen und Generierungshistorie erweitert. Interne Thinking-Inhalte und temporaere Anforderungstoken bleiben ausgeschlossen.
- Healthcheck, Compose- und Native-Preflight, Installer und Selbsttests auf Migration 008 und die neuen Endpunkte erweitert.
- Neuer Markdown-Selftest prueft gefaehrliche Linkprotokolle, HTML-Text, Tabellen und Codebloecke. Neuer Nachrichtenaktionen-Selftest prueft Feedback, Turnbindung, Isolation und sichere Renderer-Verdrahtung.
- Version, Cache-Buster, Setup, README, Changelog-Archiv, Branding-Test und Uebergabeprotokoll auf `0.5.0-alpha` aktualisiert.
- Audioeingabe, nativer Modell-Audiotransport und gesprochene TTS-Ausgabe bleiben bewusst dem getrennten Audioausbau vorbehalten.

## v0.4.5-alpha - 31.08.2026

- Navigationsschleife zwischen Einstellungen und Admin Core behoben. `CORE CHANNEL` verwendet kein `history.back()` mehr, sondern oeffnet die App deterministisch.
- Rueckweg aus Admin Core ersetzt den Admin-Verlaufseintrag. Die Abfolge Core Channel, Einstellungen, Admin Core, Einstellungen und Core Channel bleibt dadurch bedienbar.
- TXT-Decodierung vor die Unicode-Bereinigung verschoben. Ungueltig decodierte Bytes koennen den Inhalt nicht mehr vorzeitig in einen leeren String verwandeln.
- UTF-8 mit BOM, UTF-16 LE/BE mit und ohne BOM, UTF-32 mit BOM sowie Windows-1252 als reale TXT-Varianten ergaenzt.
- Binaerpruefung fuer falsch benannte Textdateien eingebaut. Auffaellige C0-Steuerzeichen werden nicht als vermeintlicher Text an das Modell weitergereicht.
- Anhang-Pipeline-Selftest um deutsche Umlaute, Windows-1252 und mehrere UTF-Codierungen erweitert.
- Chat-Profilbilder von einem nicht ueberpruefbaren CSS-Hintergrund auf echte `<img>`-Elemente mit Lade- und Fehlerbehandlung umgestellt.
- Initialen bleiben sichtbar, bis das Benutzer- oder CoreAI-Bild erfolgreich geladen wurde. Fehlende oder unlesbare Dateien erzeugen wieder einen eindeutigen Fallback.
- Profil-API und Medienendpunkt verwenden nun dieselbe serverseitige Dateiaufloesung. Nicht vorhandene Datenbankdateien werden nicht mehr als gueltige Avatar-URL ausgegeben.
- Profil/RAG-Selftest erzeugt ein echtes PNG, prueft dessen kontogebundene URL und die lesbare Datei fuer den Medienendpunkt.
- Reply-Pipeline-Selftest definiert vor dem Laden der Installation keine Produktionskonstanten mehr. Die PHP-Warnung zu bereits definiertem `STU_EMBER_NUM_PREDICT` und verwandten Werten entfaellt.
- Reine Budgetpruefung als eigene Funktion aus dem Laufzeitpfad getrennt, damit historische 7200-Zeichen-Konfigurationen ohne Eingriff in `config.local.php` getestet werden koennen.
- Neuer Frontend-Regressions-Selftest fuer Navigation, Bildladezustand, Avatar-Fallback und gemeinsame Medienaufloesung in Compose und Native ergaenzt.
- Freigegebenes Original-Logo unter neuem Assetnamen eingebunden. Start, Login, Einstellungen und Admin Core verwenden dieselbe Datei ohne die fehlerhaften schwarzen Konturen.
- Logo-Selftest an den exakten SHA-256-Fingerabdruck des freigegebenen Originals gebunden. Die alte fehlerhafte Assetdatei wurde entfernt.
- Version, Cache-Buster, Setup, Kontoexport, README, Changelog-Archiv und Branding-Test auf `0.4.5-alpha` aktualisiert.
- Neues Uebergabeprotokoll dokumentiert Quellstand, Tests, Installationspfade, bekannte Grenzen und die geplanten Funktionsstufen ab `0.5.x`.
- Keine neue Datenbankmigration. Konten, Sitzungen, Nachrichten, Uploads, private RAG-Quellen, Profilbilder und lokale Konfiguration bleiben beim Update erhalten.

## v0.4.4-alpha - 31.08.2026

- Offizielles Repository auf die Starlight-Unit-Studio-Organisation umgestellt. Installer, README, Metadaten und Releasepfade verwenden nun `Starlight-Unit-Studio/coreui`.
- TTY-Abbruch der Blitzinstallation nach dem erfolgreichen Image-Build behoben.
- Die beiden temporaeren `docker compose run`-Aufrufe fuer PHP-Lint und Account-Bootstrap verwenden nun explizit `-T`.
- Bestehende und nicht-interaktive Installationen koennen dadurch ohne Pseudo-TTY weiterlaufen.
- Schnellinstallation in der README in einen getrennten Download- und Ausfuehrungsschritt aufgeteilt. Die eigentliche Installation laeuft damit direkt am echten Terminal.
- Irrefuehrende Root-Fehlermeldung in `setup.sh` korrigiert. Sie verweist nicht mehr auf den alten Pipe-Aufruf.
- Releasepaar, Paketwurzel und Pflichtdateien werden weiterhin vor jeder Aenderung an `/opt/ember-coreui` geprueft.
- Alle Upload-, RAG-Lite-, Python-, Datenschutz- und Installerkorrekturen aus `0.4.3-alpha` bleiben unveraendert enthalten.
- Game, Homepage, Repack, KeyHelp, Apache, Host-PHP und Game-Datenbank bleiben unangetastet.

## v0.4.3-alpha - 30.08.2026

- Blitzinstallationsbefehl wieder direkt am Anfang der README aufgenommen.
- `setup.sh` vollstaendig neu aufgebaut. ZIP und SHA-256-Datei werden in ein eindeutiges temporaeres Verzeichnis geladen, gemeinsam geprueft und erst danach nach `/opt/ember-coreui` uebertragen.
- Veraltete Festverdrahtung auf `0.3.2-alpha` entfernt. Der Installer prueft Paketordner, Versionsdatei und alle zwingenden Skripte, bevor eine bestehende Installation veraendert wird.
- Updatepfad des Blitzinstallers erhaelt `api/config.local.php`, `var`, Logs, Uploads, Chatmedien und Profilbilder. Erstinstallationen koennen weiter interaktiv oder ueber sichere Umgebungsvariablen laufen.
- Release- und Setup-Pruefung lehnt Pakete mit den historischen privaten Manuskriptdateien ab.
- Die zwei versehentlich mitgefuehrten privaten Studio-Dokumente aus dem Releasebaum entfernt. Sie werden nicht mehr installiert oder automatisch in RAG-Lite importiert.
- Migration `007_remove_private_studio_lore` ergaenzt. Sie entfernt ausschliesslich die historischen Quellen `bibel_v10_4` und `kompendium_v6` aus bereits vorhandenen globalen Ember-CoreUI-Chunks.
- Voreingestellte lokale Pfade zu privaten Studio-Manuskripten aus `api/config.php` entfernt. Der generische CLI-Importer bleibt fuer rechtmaessig bereitgestellte Betreiberquellen verfuegbar.
- Private Console-Nachrichten adressieren Ember nun serverseitig. Das Frontend haengt kein kuenstliches `@Ember` mehr an, wodurch reine Datei-Turns nicht mehr als einzelnes `@` im Modellprompt erscheinen.
- Gespeicherte 1:n-Anhangzuordnungen werden im SSE-Turn in stabiler Reihenfolge rekonstruiert und in interne Dateimarker umgewandelt, bevor die gemeinsame Anhangsauswertung laeuft.
- Neuer End-to-End-Anhangtest legt echte TXT-, Python-, DOCX- und Text-PDF-Dateien an, bindet sie transaktional an eine Nachricht, rekonstruiert sie wie der SSE-Pfad und prueft ihren Inhalt im Modellprompt.
- Maximal zehn Dateien pro Nachricht bleiben unveraendert. Rohe `[file:...]`-Marker und das historische Adresspraefix duerfen den Modellprompt nach dem Test nicht erreichen.
- Gemeinsamen `rag_lite.php`-Kern fuer Extraktion, UTF-8-Normalisierung, ueberschneidendes Chunking, Suchbegriffe und Ranking eingefuehrt.
- Privates RAG-Lite nutzt diesen gemeinsamen Kern, behaelt aber strikt benutzergebundene Quellen- und Chunk-Tabellen. Eine globale Tabelle ohne `user_id` wird nicht fuer private Daten wiederverwendet.
- Beide Modell-Promptpfade begrenzen privates Benutzerwissen hart auf `channel === 'console'`. Globale Chatantworten koennen keine privaten RAG-Chunks mehr erhalten.
- DOCX-Ueberschriften bleiben bei der Extraktion als Strukturhinweise erhalten. Volltextsuche verwendet fehlertolerantes OR-Ranking statt einer zu strikten Pflichtwort-Abfrage.
- Generische Fragen wie "Fass meine hochgeladene Datei zusammen" koennen kontrolliert auf die zuletzt aktualisierte eigene Wissensquelle zurueckfallen.
- Private RAG-Uploads zusaetzlich fuer Python-, CSV-, JSON-, XML-, YAML-, INI-, PHP-, JavaScript-, HTML-, CSS- und SQL-Textdateien freigegeben.
- Fehlenden Python-Queue-Worker in den Compose-Stack aufgenommen. Der vertrauenswuerdige Worker besitzt den Docker-Socket, der generierte Modellcode laeuft dagegen ausschliesslich in einem wegwerfbaren Container ohne Projekt-, Konfigurations- oder Datenbank-Mount.
- Eigenes `docker/pyworker`-Image und Native-systemd-Dienst ergaenzt. Das eigentliche Sandbox-Image `ember-py:1` wird beim ersten Start gebaut.
- Echter Python-Preflight reiht einen Job ein, wartet auf den Worker und prueft die Ausgabe aus dem isolierten Sandbox-Container.
- Compose-, Native-, Health-, Installer- und Preflight-Pfade auf Version `0.4.3-alpha`, Migration 007, Python-Worker und neue Pipeline-Selftests aktualisiert.
- Veraltete Zukunftsaussage zur STU Console aus der README entfernt. Die interne STU Console wurde bereits mit Game Alpha `v1.1.1.98` am 20.08.2026 entfernt; Ember CoreUI ist ihre eigenstaendige Nachfolge- und Referenzoberflaeche und ersetzt nicht den Global-Chat.
- Produktive Dokumentationsadresse bleibt `https://coreui.starlight-unit.de`.
- Game, Homepage, KeyHelp, Apache, STU-Repack, Game-Datenbank und andere Projektpfade bleiben unangetastet.

## v0.4.2-alpha - 29.08.2026

- Neue `Starlight Unit Studios Ember CoreUI Community Source Lizenz 1.0` eingefuehrt. Die deutsche Fassung in `LICENSE.de.md` ist rechtlich massgeblich; `LICENSE.md` enthaelt die englische Uebersetzung.
- Lizenzmodell als Source Available und nicht als OSI-zertifiziertes Open Source gekennzeichnet.
- Projekt-eigener Code bleibt fuer private, gemeinschaftliche und interne Nutzung kostenlos. Auch interne Unternehmensnutzung ist ohne Lizenzgebuehr erlaubt, solange alle Bedingungen und das Branding eingehalten werden.
- Nutzergrenze vollstaendig verworfen. Es gibt weder eine 50-Nutzer-Ausnahme noch irgendeine andere Schwelle fuer Branding-Aenderungen.
- Entfernung, Ersetzung, Verschleierung oder irrefuehrende Abschwaechung des Ember-CoreUI- und Starlight-Unit-Studios-Brandings fuer jede Bereitstellung untersagt.
- Verbindliche Namensregel aufgenommen: Der Produktname lautet immer `Ember CoreUI`; die alleinstehende Produktbezeichnung `CoreUI` ist fuer dieses Projekt unzulaessig.
- Technische Kennungen wie `coreui`, `ember-coreui`, `COREUI_*`, `/opt/ember-coreui`, `X-CoreUI-CSRF`, Repository-Slugs und Domainbestandteile als reine Kompatibilitaetsbezeichner dokumentiert.
- Kostenpflichtiges White-Label-, Enterprise-, Abonnement-, Spenden-, Werbe- und Supportmodell fuer das offizielle Ember-CoreUI-Projekt ausgeschlossen.
- Monetarisierten Weiterverkauf als SaaS oder Managed Service durch Dritte untersagt. Kostenlose Selbstbereitstellung und interne Unternehmensnutzung bleiben erlaubt.
- Schriftliche Branding-Ausnahmen nur als individuelle Ermessensentscheidung vorgesehen. Die aktuelle Community-Richtlinie verlangt dafuer keine Ember-CoreUI-Lizenzgebuehr und begruendet keinen Anspruch auf Genehmigung.
- Bei veraenderter Weitergabe muessen der vollstaendige entsprechende Quellcode, dieselbe Lizenz, Herkunftshinweise und das geschuetzte Branding erhalten bleiben. Rein interne Aenderungen muessen nicht veroeffentlicht werden.
- Ausdruecklich festgehalten, dass die Lizenz keine Nutzerzaehlung, Registrierung, Lizenztelemetrie oder Phone-home-Funktion verlangt.
- `LICENSE_HISTORY.md` ergaenzt. Fruehere Kopien behalten exakt die mit ihnen verbreiteten Bedingungen; Kopien mit ausdruecklichem CC-BY-NC-SA-4.0-Hinweis behalten diese Gewaehrung. Die neue Lizenz beginnt ohne rueckwirkende Neulizenzierung mit `0.4.2-alpha`.
- `TRADEMARKS.md`, `COMMUNITY_POLICY.md` und `NOTICE.md` fuer Markenfuehrung, kostenlose Projektpolitik, Herkunft und Drittkomponenten ergaenzt.
- Unabhaengigkeitserklaerung aufgenommen: Ember CoreUI ist kein Fork des getrennten Admin-Template- und UI-Komponentenprojekts unter `coreui.io`, enthaelt keine Abhaengigkeit davon und ist damit nicht verbunden.
- Sichtbare Produkttexte, Fehlermeldungen, Installer-Ausgaben, Quellkommentare und historische Dokumentation auf die vollstaendige Bezeichnung `Ember CoreUI` bereinigt. Protokollrelevante technische Header bleiben aus Kompatibilitaetsgruenden unveraendert.
- Oeffentliche Startseite um eindeutige Autoren-, Beschreibungs-, Open-Graph-, Canonical- und strukturierte `SoftwareApplication`-Metadaten ergaenzt. Darin werden Ember CoreUI, Starlight Unit Studios und der kostenlose Zugang maschinenlesbar zugeordnet. Authentifizierte Seiten tragen `noindex,nofollow`.
- Keine neue Datenbankmigration, keine Bezahlschranke, keine Lizenzschluessel und keine Aenderung an Benutzer-, Chat-, RAG-, Profil- oder Sitzungsdaten.
- Alle Funktionen und Sicherheitskorrekturen aus `0.4.1-alpha` unveraendert uebernommen.

## v0.4.1-alpha - 29.08.2026

- Kontosicherheitsbereich in den Benutzereinstellungen ergaenzt. Er trennt Geraete-Anmeldungen klar von den bereits vorhandenen Chat-Sitzungen.
- Sicheren Passwortwechsel mit aktuellem Passwort, Mindestlaenge 12, Bestaetigung, Rate-Limit, Passwort-Hashing und Audit eingefuehrt.
- Nach einem Passwortwechsel werden alle vorhandenen Login-Sitzungen widerrufen und ausschliesslich fuer das aktuelle Geraet ein frisches Token ausgegeben.
- Neue SQL-Tabelle `stu_auth_sessions` fuer widerrufbare Anmeldungen ergaenzt. In der Datenbank liegt nur SHA-256 des zufaelligen Tokens, niemals das Roh-Token.
- Bestehende authentifizierte PHP-Sitzungen werden beim ersten Aufruf transparent in die SQL-Schicht uebernommen.
- Aktive Anmeldungen zeigen Geraetetyp, Browser, letzte Aktivitaet und Ablaufzeit. Token und Token-Hash werden nie an den Browser gesendet.
- Einzelwiderruf einer fremden eigenen Anmeldung sowie Sammelwiderruf aller anderen Geraete umgesetzt. Die aktuelle Sitzung kann nicht versehentlich ueber den Einzelwiderruf entfernt werden.
- SQL-Anmeldungen laufen nach 30 Tagen Inaktivitaet ab und werden bei Aktivitaet hoechstens einmal pro Minute aktualisiert.
- Passwort-Reset widerruft nun ebenfalls alle aktiven Login-Sitzungen.
- Privaten JSON-Kontoexport ergaenzt. Enthalten sind Konto-Metadaten, Profil, Avatar-Daten, KI-Einstellungen, eigene Charaktere, eigene Memories, private RAG-Quellen und Chunks, Chat-Sitzungen, Nachrichten sowie Anhangmetadaten.
- Passwort-Hashes, Reset-Codes, Login-Token, Token-Hashes, interne Thinking-Inhalte, private Serverpfade und hochgeladene Dokumentbinaerdaten sind vom Export ausgeschlossen.
- Jede Exportabfrage ist serverseitig an die authentifizierte `user_id` gebunden. Globaler Studio-Kanon wird nicht als persoenlicher Besitz exportiert.
- Freie Texteingabe fuer Ollama-Modellnamen durch eine echte Auswahlliste der lokal installierten Modelle ersetzt.
- Der Modellkatalog wird nur von der betreiberkonfigurierten `STU_EMBER_OLLAMA_URL` abgeleitet. Benutzer koennen weder Host noch Protokoll beeinflussen; HTTP-Redirects sind deaktiviert.
- Eine Modellwahl wird unmittelbar vor dem Speichern erneut gegen `/api/tags` geprueft. Nicht installierte oder ungueltige Modellnamen werden abgelehnt.
- Serverstandard bleibt als explizite Option erhalten. Bereits gespeicherte, inzwischen entfernte Modelle werden sichtbar als nicht mehr installiert markiert.
- Nginx-Allowlists fuer Compose und Native um `account_security.php`, `account_export.php` und `models.php` erweitert.
- Migration `006_account_security` ergaenzt `password_changed_at`, `last_login_at` und die neue Auth-Sitzungstabelle mit Benutzer-Fremdschluessel und Aktivindex.
- Healthcheck, Compose-Preflight, Native-Preflight und beide Installer auf Migration 006 und die neuen Endpunkte erweitert.
- Neuer Account-Security-Selftest prueft Tokenabschirmung, CSRF- und Passwortgrenzen, Exportausschluesse, Modellvalidierung sowie SQL-Listen- und Widerrufslogik in einer zurueckgerollten Testtransaktion.
- PHP-Grenze `max_file_uploads` fuer Compose und Native auf zehn angeglichen. Die bestehende produktive Anhanglogik bleibt weiterhin bei maximal zehn Dateien je Nachricht.
- Versionsparameter, Healthcheck, README, TXT-Changelog-Archiv und Uebergabeprotokoll auf `0.4.1-alpha` aktualisiert.
- Produktive Adresse bleibt `https://coreui.starlight-unit.de`. Die fruehere Adresse `webui.starlight-unit.de` ist nur noch historischer Kontext.
- Game, Homepage, KeyHelp-VHosts, Apache, STU-Repack, Game-Datenbank, bestehende Ember CoreUI-Konfiguration und persistente Nutzerdaten bleiben unveraendert.

## v0.4.0-alpha - 29.08.2026

- Bisher teilweise lokale Einstellungsseite zu einem echten kontobezogenen Konfigurationsbereich ausgebaut. Profil, KI-Laufzeitwerte, Memory und privates Wissen werden serverseitig dem authentifizierten Benutzer zugeordnet.
- Eigenes Ember CoreUI-Profil je Benutzer mit sichtbarem Anzeigenamen eingefuehrt. Die Login-E-Mail, numerische Benutzer-ID und stabile interne Operator-ID bleiben bei einer Namensaenderung unveraendert.
- Frei waehlbaren CoreAI-Anzeigenamen je Konto ergaenzt. Die sichtbare Bezeichnung wird in Chatblasen, Denkstatus, Tippanzeige und Eingabeplatzhalter verwendet, ohne Embers technische Identitaet oder Sicherheitsregeln umzuschreiben.
- Zwei getrennte private Avatar-Slots aufgenommen: Benutzer und CoreAI. Beide koennen in den Einstellungen hochgeladen, ersetzt und geloescht werden.
- Avatarannahme auf PNG und JPEG bis 4 MiB begrenzt. Abmessungen, Pixelmenge, MIME-Typ und echte Dekodierbarkeit werden serverseitig geprueft.
- Hochgeladene Bilder werden zentral quadratisch zugeschnitten, auf maximal 512 mal 512 Pixel skaliert, neu als PNG kodiert und ohne fremde Bildmetadaten gespeichert.
- Avatar-Dateien aus dem statischen Webroot herausgehalten. `profile_media.php` liefert nur den Avatar des angemeldeten Kontos mit privatem Cache-Verhalten aus.
- Zufallsbasierte Medien-ID als exakten Cache-Buster verwendet. Auch zwei unmittelbar aufeinanderfolgende Avatar-Uploads zeigen sicher den neuesten Stand.
- Neue Profilendpunkte `profile.php` und `profile_media.php` samt gemeinsamem `profile_store.php` hinzugefuegt. Schreiboperationen verlangen Authentifizierung und das technische `X-CoreUI-CSRF`-Token.
- Automatische Altaccount-Provisionierung eingebaut. Bereits vorhandene Benutzer erhalten beim naechsten Login ein Profil und, falls bisher keiner existiert, einen stabilen privaten Operator.
- Gemeinsames transaktionales Account-Provisioning fuer Registrierung und Admin Core eingefuehrt. Neue Benutzer starten nicht mehr ohne Charakter- und Profildaten.
- Admin Core um eine echte Benutzeranlage mit Anzeigename, Login-E-Mail, Startpasswort und Rolle erweitert. System-Admin kann Level 1 bis 4, Admin kann nur niedrigere Rollen Level 2 bis 4 vergeben.
- Startpasswoerter aus dem Admin Core auf mindestens 12 Zeichen begrenzt. Passwortwerte werden weder im Audit noch in API-Antworten gespeichert oder ausgegeben.
- Benutzerliste um Profilname und internen Operator erweitert. Suche findet jetzt Login-E-Mail, sichtbaren Namen und Operatornamen.
- Einstellungsseite um einen optionalen lokalen Ollama-Modelltag erweitert. Der gespeicherte `model_override` wird nun im gemeinsamen Chatpfad tatsaechlich ausgewertet; leer verwendet weiterhin den Serverstandard.
- System-Prompt, Memory-Schalter, Memory-Limit, Antwortbudget und Temperatur bleiben pro Benutzer gespeichert und werden gemeinsam mit Profil und Modellwahl geladen.
- Kontobezogenen Modell-Thinking-Schalter ergaenzt. Ember CoreUI sendet den offiziellen Ollama-Parameter `think` bei Hauptantworten als `true` oder `false`, statt nur die Anzeige zu verstecken.
- Bei deaktiviertem Thinking werden keine Denkstatus-Ereignisse und kein Denkstatus in neuen Verlaufszeilen gespeichert. Die bestehende Schutzschranke bleibt auch bei aktiviertem Thinking bestehen: Rohe Modellgedanken verlassen den Server nicht.
- Composer auf bis zu zehn Dateien pro Nachricht erweitert. Mehrfachauswahl, sequentieller Upload mit Fortschritt, einzelne Entfernung vor dem Senden und Wiederherstellung der Auswahl bei einem Sendefehler sind enthalten.
- Vor dem Senden entfernte Uploads werden ueber einen CSRF-geschuetzten Eigentuemercall geloescht, sofern keine Nachricht sie inzwischen referenziert. Zeilensperren schliessen das Rennen zwischen Entfernen und gleichzeitigem Nachrichten-INSERT.
- Neue Zuordnungstabelle `stu_console_message_attachments` speichert Anhaenge geordnet und benutzergebunden. `file_uuid` bleibt nur fuer Altclients und bereits vorhandene Einzeleintraege erhalten.
- Nachrichtenverlauf und optimistische Clientzeilen liefern jetzt ein `attachments`-Array. Alte Clients koennen weiterhin das erste Element ueber das kompatible Feld `attachment` lesen.
- Serverseitige Eigentumspruefung fuer jede Anhang-UUID eingebaut. Fremde, fehlende oder mehr als zehn UUIDs werden vor dem Nachrichten-INSERT abgelehnt; Nachricht und Zuordnungen werden gemeinsam transaktional gespeichert.
- Gemeinsame Anhangsauswertung auf bis zu zehn Text-, Dokument- oder Mediendateien erweitert. Das Textbudget wird kontrolliert aufgeteilt und Vision-Eingaben werden auf hoechstens 16 Bilder, Frames oder PDF-Seiten begrenzt.
- Sitzungsloeschung um Mehrfachanhaenge erweitert. Zuordnungen werden per Fremdschluessel entfernt und Mediendateien nur geloescht, wenn weder alte `file_uuid`- noch neue 1:n-Referenzen verbleiben.
- Externe OpenAI-kompatible Provider bleiben als deaktivierter Adapter vorbereitet. Der lokale Gemma-4- und Ollama-Pfad bleibt Referenzbetrieb; API-Schluessel gelangen weiterhin nie in Browser oder Datenbankeinstellungen.
- Privates RAG-Lite direkt in den Benutzereinstellungen eingefuehrt. TXT-, Markdown-, Text-PDF- und DOCX-Dateien koennen hochgeladen, gelesen, gechunkt, gelistet und vollstaendig geloescht werden.
- Textnormalisierung, kontrollierte Unicode-Konvertierung und Chunking mit standardmaessig 1400 Zeichen sowie 180 Zeichen Ueberlappung umgesetzt.
- PDF-Import verwendet lokal `pdftotext` mit begrenzter Laufzeit. Scan-PDFs ohne Textebene werden eindeutig abgelehnt, statt einen erfundenen Dokumentinhalt zu erzeugen.
- DOCX-Import liest ausschliesslich `word/document.xml`, deaktiviert externe XML-Netzwerkzugriffe und begrenzt XML-Groesse sowie Absatzanzahl.
- Private Wissensquellen standardmaessig auf 20 MiB je Datei, 40 Quellen, 5.000.000 Zeichen und 1200 Chunks je Einzeldokument begrenzt. Betreiber koennen die Hauptquoten ueber isolierte App-Settings steuern.
- Kontospezifischen MariaDB-Lock um Quotenpruefung und Persistenz gelegt. Gleichzeitige Uploads desselben Benutzers koennen die Quelle- oder Zeichenquote nicht gemeinsam umgehen.
- Originaldateien unter `var/knowledge_uploads` gespeichert und nie direkt durch Nginx ausgeliefert. Quellenmetadaten und Chunks liegen in eigenen Ember CoreUI-Tabellen.
- RAG-Suche filtert in Volltext- und LIKE-Fallback immer nach `user_id` und Quelle. Ein Benutzer kann keine Chunks eines anderen Kontos finden oder loeschen.
- Privates Benutzerwissen klar vom globalen Studio-Kanon in `ember_knowledge_chunks` getrennt. Uploads veraendern weder Bibel- noch Kompendium-Importe.
- Relevante private Chunks in den Modellprompt aufgenommen und ausdruecklich als nicht vertrauenswuerdige Daten markiert. Dokumentanweisungen erhalten keine Systemprioritaet.
- Quellenloeschung entfernt Metadaten und Chunks in einer SQL-Transaktion und danach die gespeicherte Originaldatei. Die Oberflaeche aktualisiert Zaehler und Liste aus der Serverantwort.
- Migration `004_profiles_knowledge` hinzugefuegt. Sie erstellt Profile, Profilmedien, private Wissensquellen und private Chunks mit Benutzer- und Quellindizes, Fremdschluesseln und Volltextindex.
- Migration `005_thinking_attachments` hinzugefuegt. Sie ergaenzt den Thinking-Schalter, erstellt die 1:n-Anhangzuordnung und uebernimmt bestehende `file_uuid`-Eintraege verlustfrei.
- App-Defaults fuer RAG-Quellenzahl, Dateigroesse und Gesamtzeichen in Migration 004 aufgenommen, ohne vorhandene Betreiberwerte zu ueberschreiben.
- Neue private Speicherpfade `var/profile_media` und `var/knowledge_uploads` als eigene beschreibbare PHP-Volumes eingebunden. Der Webcontainer besitzt keinen direkten Mount fuer diese Dateien.
- `stack.sh` legt die neuen privaten Verzeichnisse bei `up`, `start` und `restart` mit passenden Containerrechten an. Das funktioniert auch beim normalen Update, obwohl `var/` absichtlich vom `rsync` ausgeschlossen bleibt.
- Compose- und Native-Nginx-Allowlists um Profil-, Medien- und Knowledge-Endpunkte erweitert. Unauthentifizierte Routenpruefungen erwarten bewusst HTTP 401.
- Healthcheck um Migrationen 004 und 005, alle neuen Tabellen, die Thinking-Spalte und beide privaten Schreibpfade erweitert.
- Eigenen transaktionalen Profil- und Knowledge-Selftest hinzugefuegt. Er prueft Account-Provisioning, Namen, Chunker, Volltextabruf und besonders die Trennung zweier Benutzer und rollt seine Testdaten vollstaendig zurueck.
- Reply-Pipeline- und Sitzungs-Selftests um Thinking-Wahl, Zehn-Dateien-Grenze, persistente Zuordnung sowie deren transaktionale Loeschung erweitert. Der Preflight prueft zusaetzlich PHP-Erweiterungen, Routen, Storage-Rechte und die vollstaendige Verdrahtung der 0.4.0-Funktionen.
- Nativen Fallback-Installer auf Migration 004 und die neuen privaten Speicherpfade angeglichen. Standard-Compose- und Native-Neuinstallation besitzen damit denselben Schema- und Funktionsstand.
- README, TXT-Changelog-Archiv und Uebergabeprotokoll auf `0.4.0-alpha` sowie die produktive Adresse `https://coreui.starlight-unit.de` aktualisiert.
- Echte Sitzungen, archivgeschuetzte endgueltige Loeschung, Thinking-Schranke, lange Ollama-Antworten, Browse-Frames, Game, Homepage, KeyHelp, Apache, Host-PHP, Repack-Pfade und bestehende STU-Datenbank bleiben unveraendert erhalten.

## v0.3.2-alpha - 27.08.2026

- Endgueltige Sitzungsloeschung als eigenstaendige Serverfunktion ergaenzt. Die bisherige Aktion `delete` archivierte lediglich; `delete_permanently` fuehrt nun eine echte SQL-Loeschung aus.
- Schutzfolge bewusst zweistufig gestaltet: Aktive Sitzungen lassen sich nur archivieren. Der rote Befehl `ENDGÜLTIG LÖSCHEN` erscheint ausschliesslich bei archivierten Sitzungen und verlangt zusaetzlich die Texteingabe `LÖSCHEN` oder `LOESCHEN`.
- Serverseitige Bestaetigung mit dem konkreten Sitzungsbezug `DELETE:<session_id>` eingefuehrt. Eine manipulierte Oberflaeche kann die Archivpflicht oder die Bestaetigung nicht umgehen.
- Eigentuemerpruefung und Zeilensperre mit `SELECT ... FOR UPDATE` direkt vor der Loeschung aufgenommen. Fremde, bereits entfernte oder zwischenzeitlich wiederhergestellte Sitzungen werden abgelehnt.
- Laufende und wartende Browser-Recherchen schuetzen die Sitzung vor Loeschung. Jobs im Zustand `queued` oder `running` liefern `session_busy`, statt dem Worker seine Daten waehrend der Verarbeitung zu entziehen.
- Vollstaendige SQL-Transaktion fuer alle eindeutig sitzungsgebundenen Datensaetze umgesetzt. Sie entfernt Reaktionen, Browserframes, Browserschritte, abgeschlossene Browserjobs, Chatnachrichten, verwaiste Console-Medienzeilen und zuletzt die Sitzung selbst.
- Fehlerbehandlung auf vollstaendiges Rollback ausgelegt. Scheitert eine einzelne SQL-Operation, bleiben Sitzung und alle abhaengigen Zeilen unveraendert erhalten.
- Upload-Bereinigung referenzsicher gemacht. Ein `stu_console_media`-Datensatz wird nur entfernt, wenn seine UUID nach dem Nachrichten-DELETE nirgends mehr referenziert wird.
- Physische Mediendateien und der Abschluss-Screenshot entfernter Browserjobs werden erst nach erfolgreichem Datenbank-Commit entfernt. Der Pfadfilter erlaubt ausschliesslich einzelne Dateien unter `var/console_media`, `assets/chat_media` und `uploads/ember_browse`; Traversal, fremde Pfade und Symlink-Ziele ausserhalb werden abgewiesen.
- Loeschergebnis liefert getrennte Zaehler fuer Nachrichten, Reaktionen, Jobs, Schritte, Frames, Medienzeilen sowie geloeschte, fehlende oder nicht entfernbare Dateien. Die Oberflaeche bestaetigt damit die tatsaechliche SQL-Wirkung.
- Archivierung waehrend einer noch offenen lokalen Antwort blockiert. Dadurch kann auch ein direkter, noch nicht als Browse-Job sichtbarer Modellturn nicht versehentlich aus der aktiven Ansicht entfernt werden.
- Browser-Runtime-Caches, Poll-Timer, Pending-Zustand, Verlaufsseiten und Lesecursor der geloeschten Sitzung werden gezielt verworfen; andere Sitzungen bleiben unberuehrt.
- Sitzungs-Selftest um eine produktionsgleiche Loeschtransaktion erweitert. Er legt zwei isolierte Testsitzungen sowie Nachricht, Antwort, Reaktion, Upload, Browse-Job, Schritt und Frame an, prueft Archivpflicht und Busy-Sperre, loescht nur Sitzung A und rollt anschliessend den gesamten Test zurueck.
- Fuer diese Funktion ist keine neue DDL-Migration erforderlich. `0.3.2-alpha` nutzt die in `003_console_sessions` vorhandenen Indizes und fuehrt die eigentliche Loeschung als transaktionales SQL-DML aus.
- Oeffentliche Basisadresse bleibt `https://coreui.starlight-unit.de`. Die erhaltene lokale `config.local.php`, Benutzerkonten, KI-Profile, Memories, Lore, Game, Homepage und STU-Datenbank werden nicht veraendert.

## v0.3.1-alpha - 27.08.2026

- Unfertige Demo-Sitzungen durch echte serverseitige Chat-Sitzungen ersetzt. `stu_chat_messages.session_id` ist jetzt die verbindliche Zugehoerigkeit jeder privaten Nachricht.
- Exakte Turn-Zuordnung mit `reply_to_id` eingefuehrt. Eine Ember-Antwort kann nicht mehr nur deshalb einer falschen Anfrage zugeordnet werden, weil ihre Nachrichten-ID spaeter liegt.
- Eigenen History-Endpunkt `api/console_messages.php` hinzugefuegt. Er prueft Authentifizierung, Sitzungsbesitz und Charakter und filtert jede Abfrage nach Benutzer plus Sitzung.
- Fehlerhafte History-Heuristik `since_id - 80` entfernt. Die neueste Seite wird korrekt rueckwaerts geladen; aeltere Seiten werden ueber einen echten `before_id`-Cursor nachgeladen.
- Instabilen `activeIdx` im Browser durch eine feste `activeSessionId` ersetzt. Sortiert sich die Liste neu, bleibt die geoeffnete Unterhaltung unveraendert.
- Asynchrone History-, Poll-, SSE- und Browser-Callbacks gegen Sitzungswechsel abgesichert. Spaete Antworten duerfen nur ihre Ursprungssitzung aktualisieren und niemals den gerade sichtbaren fremden Verlauf.
- Console-SSE verlangt jetzt `session_id`, laedt den User-Turn aus genau dieser Sitzung und dedupliziert nur ueber die Kombination aus Sitzung plus `reply_to_id`.
- Modellkontext fuer private Unterhaltungen nach `session_id` isoliert. Ohne gueltige Sitzungs-ID liefert der Kontextpfad absichtlich keinen Verlauf.
- Browser-Recherchejobs um `session_id` und `trigger_message_id` erweitert. Systemstatus, finales Rechercheergebnis und Live-Browser-SSE bleiben bis zum Workerabschluss am urspruenglichen Turn gebunden.
- Sitzungsmetadaten um `last_message_id`, `last_read_message_id` und `archived_at` erweitert. Lesemarkierungen veraendern die Aktivitaetsreihenfolge nicht mehr.
- Automatische MariaDB-Aktualisierung von `updated_at` entfernt. Nur echte neue Nachrichten oder eine bewusste Wiederherstellung sortieren Sitzungen neu.
- Automatisches Loeschen der jeweils aeltesten Sitzung entfernt. Es gilt ein klares Limit von 100 aktiven Sitzungen; Archivierung bleibt reversibel und Nachrichten werden nicht geloescht.
- Kanalweite Game-Chat-Kommandos im privaten Console-Kanal deaktiviert, einschliesslich des seltenen modellgenerierten Fallbackpfads ohne SSE. Insbesondere kann ein Console-Text keinen Verlauf anderer Sitzungen ueber einen globalen Prune-Pfad veraendern.
- Sitzungsnamen koennen direkt im Drawer umbenannt, verlustfrei archiviert und ueber die neue Archivansicht wiederhergestellt werden. Neue Unterhaltungen erhalten nach der ersten Nachricht weiterhin automatisch einen sinnvollen Titel.
- Unread-Zaehler, Nachrichtenanzahl, stabile Auswahl nach Reload und Cache pro Sitzung in die Oberflaeche aufgenommen.
- Bereits bestaetigte Nachrichten bleiben bei einem kurzzeitigen History- oder Sitzungslistenfehler sichtbar. Fehlerantworten leeren weder den Sitzungscache noch die lokale Liste.
- Der Hintergrund-Poll beendet den Wartestatus nur noch bei einer Ember-Antwort, deren `reply_to_id` exakt dem offenen Turn dieser Sitzung entspricht.
- Migration `003_console_sessions` hinzugefuegt. Alte, wegen des Demo-Modells nicht verlaesslich trennbare Console-Nachrichten werden pro Benutzer verlustfrei in `WIEDERHERGESTELLTER VERLAUF` gesammelt; leere Demo-Zeiger werden lediglich archiviert.
- `stack.sh up`, `start` und `restart` wenden neue idempotente Migrationen automatisch vor dem Dienststart an. Der explizite Befehl `stack.sh migrate` bleibt verfuegbar.
- Nginx-Allowlists fuer den neuen authentifizierten Endpunkt `console_messages.php` in Compose und Native aktualisiert.
- Eigenen `session-selftest.php` und Preflight-Pruefungen fuer Schema, Scope, Turn-Zuordnung, Legacy-Erhalt, Client-Rennen und Worker-Weitergabe aufgenommen.
- Produktive Dokumentationsadresse von `webui.starlight-unit.de` auf `coreui.starlight-unit.de` aktualisiert. Die lokale `config.local.php` bleibt bei Updates absichtlich erhalten.
- Thinking-Schranke, lange Ollama-Antworten, Benutzer-KI-Einstellungen, Admin Core, Game, Homepage, KeyHelp, Apache, Host-PHP und Repack-Pfade bleiben unveraendert.

## v0.3.0-alpha - 27.08.2026

- Console-SSE auf gepruefte Endausgabe umgestellt. Der Browser erhaelt keine Roh-Tokens aus `message.content` oder `message.thinking`, sondern erst die vollstaendige serverseitig bereinigte Antwort.
- Thinking-Schranke fuer Live-SSE, Datenbankpersistenz, History, Reconnect und Client-DOM geschlossen. Deutsche und englische Prompt-, Entwurfs-, Analyse- und Selbstkorrekturmuster werden fail-closed behandelt.
- Ollama-Abschlussmetadaten `done`, `done_reason` und `eval_count` werden ausgewertet. Antworten am Tokenlimit werden mit bis zu zwei gezielten Segmenten fortgesetzt, ohne die komplette Anfrage erneut zu generieren.
- Frueheren 1000-Token-Deckel entfernt. Das per Benutzer gesetzte `num_predict` wird bis 16384 an Ollama weitergegeben; der gemeinsame Modellpfad erlaubt technisch bis 32768.
- Console-Modelltimeout auf bis zu 900 Sekunden angeglichen. SSE-Heartbeats halten Reverse Proxy und Browser waehrend lokaler langer Generierungen aktiv.
- Erhaltene 0.2.x-Konfigurationen mit `STU_EMBER_MAX_REPLY_CHARS=7200` koennen neue Antworten nicht mehr still kuerzen. Die sichere Ausgabegrenze skaliert mit dem Tokenbudget bis 60000 Zeichen.
- Private Console-Eingaben auf 12000 Zeichen ohne und 20000 Zeichen mit Anhang erweitert. Zeilenumbrueche, Leerzeilen und Code-Einrueckungen bleiben erhalten.
- EventSource uebergibt nur noch die authentifizierte Turn-ID. Lange oder vertrauliche Nachrichten werden aus der Ember CoreUI-Datenbank geladen und landen weder in der URL noch in Proxy-Zugriffslogs.
- Privaten History-Kontext auf bis zu 1200 Zeichen je Nachricht erweitert. Die engen Global-Chat-Grenzen bleiben fuer den Game-Pfad unveraendert.
- Migration `002_coreui_management` erweitert `stu_chat_messages.message` auf `MEDIUMTEXT` und fuegt Benutzer-KI-Profile sowie Admin-Audit hinzu.
- Servergespeichertes KI-Profil je Benutzer hinzugefuegt: System-Prompt, Memory-Schalter, Memory-Limit, Antwortbudget und Temperatur.
- Memory-Verwaltung in den Ember CoreUI-Einstellungen ergaenzt. Benutzer koennen eigene sichtbare Fakten anlegen und loeschen; globale Fakten bleiben geschuetzt.
- Externen Provider als deaktivierte, serverseitig vorbereitete Schnittstelle aufgenommen. API-Schluessel werden nie im Browser gespeichert; lokales Gemma 4 ueber Ollama bleibt der Referenzbetrieb.
- Eigenstaendiges Admin Core mit Uebersicht, Benutzerrechten, Sperren, Memory CRUD, Lore-Suche, Runtime-Schaltern, Registrierung, Wartungsmodus, Logs und Audit hinzugefuegt.
- Werkzeugpfade fuer schnelle Websuche, tiefe Browser-Recherche und isoliertes Python koennen zentral im Admin Core aktiviert oder deaktiviert werden.
- Berechtigungsstufen und aktive Sperren werden bei jedem authentifizierten Request aus der Ember CoreUI-Datenbank aktualisiert und wirken auf bestehende Sitzungen.
- Gehaertete Nginx-Allowlists fuer `settings.html`, `admin/index.html`, `user_settings.php` und `admin.php` in Compose und Native aktualisiert.
- Transparentes Studio-Logo unter `starlight_unit_studios_logo_transparent_v030.png` neu referenziert. Der eindeutige Dateiname umgeht den bis zu sieben Tage alten Browsercache der frueheren schwarzen Datei.
- Preflight um Migration-002-Pruefung, Admin-Route, Reply-Pipeline-Selftest, 15 Thinking-Regressionen und Logo-Cache-Buster-Test erweitert.
- Game, Homepage, KeyHelp, Apache, Host-PHP, Repack-Pfade und bestehende STU-Datenbank bleiben unveraendert.

## v0.2.9-alpha - 19.08.2026

- Rohe `message.thinking`-Tokens aus dem Console-SSE entfernt. Der Server akkumuliert sie nur noch fluechtig fuer die abschliessende Antwortbereinigung und sendet stattdessen feste, inhaltsfreie Fortschrittsstufen.
- Denkpanel zum sicheren `DENKSTATUS` umgebaut. Promptteile, Identitaetsdaten, Systemanweisungen, Entwuerfe und Selbstkorrekturen werden weder live noch aus der Historie in den DOM geschrieben.
- Persistenzschranke in `ember_insert()` ergaenzt: Neue Console-Antworten speichern ausschliesslich einen festen Prozessstatus, niemals den rohen Thinking-Block.
- Console-Fetch fail-closed gehaertet. Historische `thinking_content`-Werte werden serverseitig durch einen sicheren Abschlussstatus ersetzt, bevor die JSON-Antwort erzeugt wird.
- Einmalige Datenbankbereinigung mit `sudo ./scripts/stack.sh scrub-thinking` aufgenommen. Sie ersetzt alte Raw-Thinking-Inhalte nur in der isolierten Ember CoreUI-Datenbank.
- Antwort-Sanitizer um die gemeldeten Muster `Actually, the prompt says`, `The user is asking` und `Let's try` erweitert. Ein fuehrendes, geschlossenes Antwortzitat endet jetzt vor nachfolgender interner Analyse.
- Thinking-Selftest auf zwoelf Faelle erweitert und um Quellcode-Grenzen fuer SSE und Persistenz ergaenzt.
- Studio-Original als echte RGBA-PNG freigestellt. Der schwarze Rechteckhintergrund wurde entfernt; die vorhandenen feinen dunklen Konturen an Wortmarke und Symbolen bleiben erhalten.
- Splash, Login und Einstellungen auf das transparente PNG-Asset umgestellt. Schwarzer Panelhintergrund, Polygonbeschnitt und Rahmen des Logo-Wrappers wurden entfernt.
- Eigene Ember CoreUI-Versionierung auf `0.2.9-alpha` angehoben. Game, Homepage, Repack-Versionierung und auslaufende STU Console bleiben unberuehrt.

## v0.2.8-alpha - 19.08.2026

- 404-Ursache der neuen Einstellungsseite behoben: `settings.html` in die gehaerteten HTML-Allowlists des Compose-Nginx-Templates und des Native-Nginx-Templates aufgenommen.
- Update-Luecke geschlossen, bei der der absichtlich erhaltene `var/`-Ordner eine alte generierte Nginx-Konfiguration behalten konnte.
- `scripts/stack.sh` rendert Nginx- und PHP-FPM-Runtime-Dateien vor `up`, `start` und `restart` automatisch aus den aktuellen Templates und den lokal gespeicherten Portwerten neu.
- Explizite, idempotente Wartungsaktion `scripts/stack.sh refresh-runtime` fuer reine Runtime-Aktualisierungen eingefuehrt.
- Runtime-Refresh validiert Bind-Adresse und Ports, schreibt keine Zugangsdaten in Webserver-Templates und gibt keine Werte aus `compose.env` aus.
- Compose-Preflight liefert bei einer nicht erreichbaren Einstellungsroute nun die konkrete Refresh- und Restart-Anweisung.
- Compose- und Native-Installer lehnen unvollstaendige Pakete ohne Einstellungsseite oder passendes Nginx-Template fruehzeitig ab.
- Keine Schema-, Account-, Session-, Modell-, Game-, Homepage- oder Repack-Aenderung.

## v0.2.7-alpha - 19.08.2026

- Das bereitgestellte originale Starlight Unit Studios-Logo unveraendert als lokales Ember CoreUI-Asset aufgenommen und das fruehere Game-Logo auf Splash und Login ersetzt.
- Die animierte Ren-Sternenmatrix als eigenstaendiges Ember CoreUI-Kernsymbol in der Sidebar erhalten und klar von der Studio-Herausgebermarke getrennt.
- Sichtbare Copyright-Zuordnung fuer Splash, Login, Sidebar, Protokolle und den neuen Info-Bereich ergaenzt.
- Sidebar um den eigenstaendigen Bereich `Einstellungen` erweitert; Einsatz-Protokolle und Abmeldung bleiben direkt erreichbar.
- Funktionale Einstellungsseite fuer reduzierte Bewegung, kompakten Datenstrom, Thinking-Panel-Standard, Desktop-Telemetrie und Live-Browser-Bildfolge eingefuehrt.
- Anzeigeoptionen robust und ohne Schemaaenderung im lokalen Browser gespeichert. Konten, Sessions, Erinnerungen und Modellkonfiguration bleiben unberuehrt.
- Reale Systemstatusmatrix auf Basis von `api/health.php` mit Datenbank-, Schema-, Ollama- und Runtime-Pruefung aufgenommen.
- Angemeldetes Konto und Berechtigungslevel aus der bestehenden isolierten Ember CoreUI-Authentifizierung in den Einstellungen sichtbar gemacht.
- Protokollansicht um Studio-Zuordnung, Copyright und direkten Wechsel zu den Einstellungen erweitert.
- Compose- und Native-Preflight pruefen nun Studio-Logo, Einstellungsseite, gemeinsame Preferences-Logik und die Auslieferung der Einstellungsroute.
- Mobile Viewport-Regel aus dem v1.1.1.96-Patch unveraendert beibehalten; Game, Homepage, Repack-Versionierung und auslaufende STU Console bleiben unberuehrt.

## v0.2.6-alpha - 19.08.2026

- Live-Browser nach echten Aktionen auf kurze Frame-Bursts umgestellt. SearXNG und Abschluss erhalten bis zu zwei Frames; Navigation, Klick, Eingabe und Scrollen standardmaessig drei Frames im Abstand von 240 Millisekunden.
- Frame-Anzahl und Abstand ueber `STU_EMBER_BROWSE_FRAME_BURST` sowie `STU_EMBER_BROWSE_FRAME_INTERVAL_MS` konfigurierbar gemacht und auf sichere Bereiche von 1 bis 5 Frames beziehungsweise 120 bis 800 Millisekunden begrenzt.
- Ghost-Cursor in jedem Browserframe sichtbar gehalten. Bis zum ersten echten Klick startet er an einer festen neutralen Position, danach behaelt er die letzte reale Playwright-Position bei.
- Klickposition und Klickimpuls voneinander getrennt. Die neue Datenbankspalte `cursor_click` kennzeichnet nur den Frame eines bestaetigten Playwright-Klicks; normale Folgeframes loesen keinen falschen Klickring mehr aus.
- Ghost-Cursor kleiner, kontrastreicher und auf hellen wie dunklen Webseiten lesbar gestaltet. Den grossen dekorativen Eckwinkel des Browserpanels reduziert, damit er nicht mehr wie ein uebergrosser Cursor wirkt.
- Client-Puffer auf 16 Browserframes erweitert und die Wiedergabezeit fuer normale Frames sowie echte Klickframes getrennt abgestimmt.
- Bestehende Installationen werden durch den Browse-Worker automatisch migriert. Eine vorhandene `api/config.local.php` muss fuer die neuen Standardwerte nicht ersetzt werden.
- Eigene Ember CoreUI-Versionierung auf `0.2.6-alpha` angehoben. Repack, Game, Homepage und die auslaufende STU Console bleiben unberuehrt.

## v0.2.5-alpha - 19.08.2026

- Das fruehere aufklappbare `IM NETZ`-Schrittprotokoll vollstaendig durch eine eigenstaendige Live-Browser-Agentenansicht ersetzt. Das Browserbild ist nun selbst die Rechercheflaeche und nicht mehr Inhalt einer Textbox.
- Lokale SearXNG-Treffer als sichere, escaped Browserseite gerendert. Dadurch existiert bereits ein sichtbarer Browser-Frame, wenn Ember die Recherche direkt anhand der Treffer abschliesst.
- Playwright-Viewport nach Start, Navigation, Klick, Eingabe, Scrollen und Abschluss als komprimierte JPEG-Frames gespeichert und ueber den authentifizierten Browse-SSE-Endpunkt ausgeliefert.
- Private Tabelle `stu_ember_browse_frames` mit Jobbindung, URL, Statuslabel, Viewport und Cursorposition hinzugefuegt. Der Worker migriert bestehende Installationen selbststaendig und entfernt alte Frames standardmaessig nach 24 Stunden.
- Ghost-Cursor mit echten Bounding-Box-Koordinaten des angeklickten Playwright-Elements sowie sichtbarem Klickimpuls umgesetzt. Ohne echten Klick wird keine Bewegung erfunden.
- Schrittstream auf eine kurze Statuszeile reduziert. Technische Protokolle verdecken das Browserbild nicht mehr.
- Thinking-Bleed im direkten Ember CoreUI-SSE-Pfad geschlossen. Der Streaming-Abschluss und der synchrone Werkzeugpfad verwenden jetzt dieselbe Schranke vor Datenbank und Client.
- Interne Gemma-Labels wie `Response Draft`, `Alternative`, `Final decision`, `Selected response` und `Checking constraints` werden erkannt. Eine explizite Nutzerantwort kann aus dem getrennten Denkblock gerettet werden; reines Meta bleibt leer und loest den sauberen Fallback aus.
- Client puffert fuehrende Werkzeug- und Meta-Fragmente, damit interne Labels auch waehrend des Tokenstreams nicht kurz in der Antwortblase aufblitzen.
- Eigenen Thinking-Sanitizer-Selftest mit dem gemeldeten Leak-Muster aufgenommen. Compose- und Native-Preflight pruefen zusaetzlich die private Frame-Tabelle.
- Eigene Ember CoreUI-Versionierung auf `0.2.5-alpha` angehoben. Repack, Game, Homepage und die auslaufende STU Console bleiben unberuehrt.

## v0.2.4-alpha - 19.08.2026

- Ursache des vermeintlichen Playwright-Fehlers isoliert: SearXNG und Browsernavigation liefen korrekt, der nachfolgende Ollama-Aktionsaufruf besass jedoch eine fest verdrahtete Lesefrist von nur 90 Sekunden.
- Browse-Aktionsfrist auf einen konfigurierbaren Standard von 420 Sekunden angehoben. Die getrennte Report-Frist betraegt ebenfalls 420 Sekunden.
- Verbindungsaufbau und Antwortlesen fuer Ollama getrennt behandelt. Ein nicht erreichbarer Dienst faellt schnell auf, waehrend eine laufende lokale Inferenz genuegend Zeit behaelt.
- Optionalen, begrenzten Retry fuer unmittelbare Ollama-Verbindungsfehler vorbereitet. Read-Timeouts werden bewusst nicht automatisch wiederholt, damit ein serverseitig noch rechnender Request nicht dupliziert wird.
- Browse-Protokoll unterscheidet nun eindeutig zwischen Ollama-Read-Timeout, Ollama-Verbindungsfehler und Playwright-Fehler. Der bisher irrefuehrende Text `agent-call fehlgeschlagen` wurde ersetzt.
- SearXNG-Treffer bleiben bei einem Modellfehler als belastbarer Fallback erhalten; der Browse-Job und die Ember-Antwort gehen dadurch nicht verloren.
- Idle-Frist des Live-Browse-Fensters auf 480 Sekunden und Sicherheits-Cap des Browse-SSE-Endpunkts auf 900 Sekunden angehoben.
- Neue Laufzeitwerte in Standardkonfiguration, Beispielkonfiguration sowie Compose- und Native-Installer aufgenommen. Bestehende `config.local.php`-Dateien muessen fuer den neuen Standard nicht ersetzt werden.
- Eigene Ember CoreUI-Versionierung auf `0.2.4-alpha` angehoben. Die Repack-Version und die auslaufende STU Console bleiben unberuehrt.

## v0.2.3-alpha - 19.08.2026

- `poppler-utils` in das isolierte PHP-Image aufgenommen. `pdftotext`, `pdfinfo` und `pdftoppm` stehen damit auch im Docker-Compose-Betrieb wirklich zur Verfuegung.
- Zweistufige PDF-Erkennung umgesetzt: Dokumente mit Textebene werden direkt extrahiert, Scan-PDFs ohne Textebene werden als repraesentative Seitenbilder an Gemmas Vision-Pfad uebergeben.
- Eigene beschreibbare Laufzeitablage `var/pdf_pages` als PHP-Volume hinzugefuegt. Der schreibgeschuetzte Projekt-Mount bleibt unveraendert.
- PDF-Stichprobe auf standardmaessig vier gleichmaessig verteilte Seiten und maximal 1024 Pixel je Seite begrenzt. Seitenverhaeltnis und Seitenreihenfolge bleiben erhalten.
- SSE-Routing um PDF-Anhaenge erweitert, damit ein moeglicher Scan-Fallback nicht im reinen Text-Streaming-Pfad ohne Bild-Payload landet.
- Vision-Dateiaufloesung auf zwei kanonische Ember CoreUI-Runtime-Wurzeln begrenzt: `var/ember_frames` und `var/pdf_pages`.
- Prompt-Injection-Schutz fuer Scan-PDFs eingebaut. Sichtbare Dokumentanweisungen werden als Inhalt, nicht als Systemanweisung behandelt.
- Halluzinationsschutz fuer PDFs eingebaut: Wenn weder Textebene noch Seitenbilder lesbar sind, wird keine modellgenerierte Inhaltsbeschreibung angefordert.
- Healthcheck, Compose-Preflight und Native-Preflight um den PDF-Seitenordner erweitert.
- Preflight um einen vollstaendigen PHP-Syntaxcheck fuer API-, Skript- und Tool-Dateien erweitert, damit auch ein reines Update ohne erneuten Installer fehlerhafte PHP-Dateien sofort stoppt.
- Eigenen PDF-Selftest hinzugefuegt. Er validiert eine bekannte Textebene und ein bildbasiertes Scan-PDF samt Rasterung, Skalierung, Metadaten und Cleanup.
- Anwendungssperren fuer den Parallelbetrieb dokumentiert: Game und Ember CoreUI verwenden getrennte Datenbanken und getrennte Lock-Namen. Sie blockieren sich auf Anwendungsebene nicht.
- Rein lesenden `ollama-parallel-report.sh` fuer RAM-, VRAM-, Modell- und Dienstdiagnose hinzugefuegt. Der Ember CoreUI-Installer veraendert den gemeinsam genutzten Ollama-Dienst weiterhin nicht.
- Eigene Ember CoreUI-Versionierung auf `0.2.3-alpha` angehoben. Die Repack-Version bleibt davon unberuehrt.

## v0.2.2-alpha - 19.08.2026

- Kritischen Compose-Fehler im Video-Vision-Pfad behoben: `var/ember_frames` wird jetzt als eigenes beschreibbares PHP-Volume eingebunden.
- Frame-Ausgabe von der allgemeinen Python-Arbeitsablage getrennt und ueber `STU_EMBER_VIDEO_FRAME_DIR` eindeutig konfigurierbar gemacht.
- Video-Skalierung auf eine echte Begrenzung von Breite und Hoehe umgestellt. Das Seitenverhaeltnis bleibt unveraendert und kleine Frames werden nicht unnoetig hochskaliert.
- FFmpeg waehlt den ersten Videostream explizit aus, ignoriert Audio im Vision-Pfad und schreibt JPEG-Frames mit kontrollierter Qualitaet.
- Diagnoseprotokoll um reale Frame-Abmessungen, Zeitstempel und klare Fehlercodes fuer fehlende oder nicht beschreibbare Laufzeitpfade erweitert.
- Halluzinationsschutz eingebaut: Wenn kein Frame erzeugt oder eingebettet werden konnte, wird keine modellgenerierte Videobeschreibung mehr angefordert.
- Vision-Prompt gegen kontextgetriebene Sci-Fi-, Androiden-, HUD- und Hologramm-Erfindungen gehaertet.
- Verdeckten 480-Sekunden-cURL-Deckel auf die bereits fuer PHP-FPM und Nginx vorgesehenen 900 Sekunden angehoben. Die konfigurierte Modellfrist von standardmaessig 600 Sekunden greift damit auch bei mehreren Video-Frames wirklich.
- Healthcheck und Preflight pruefen nun den Frame-Ordner. Ein eigener Video-Selftest erzeugt im PHP-Container einen synthetischen Clip und validiert `ffmpeg`, `ffprobe`, Frame-Extraktion, Skalierung und Cleanup gemeinsam.
- Veraltetes Top-Level-Feld `version` aus `compose.yaml` entfernt, damit aktuelle Docker-Compose-Versionen keine kosmetische Warnung mehr ausgeben.
- Eigene Ember CoreUI-Versionierung auf `0.2.2-alpha` angehoben. Die Repack-Version bleibt davon unberuehrt.

## v0.2.1-alpha - 19.08.2026

- Standardinstallation auf einen eigenen Docker-Compose-Stack umgestellt.
- Eigenen Nginx-Container auf Loopback-Port `9080` eingefuehrt. Der Host-Webserver und vorhandene VHosts bleiben unveraendert.
- Eigenen PHP-FPM-Container auf Loopback-Port `19073` eingefuehrt. Es werden keine globalen PHP-Werte mehr geschrieben und kein Host-PHP-FPM neu gestartet.
- Eigene MariaDB-Instanz auf Loopback-Port `13306` eingefuehrt. Bestehende STU-Datenbanken und Datenbanknutzer werden nicht verwendet oder veraendert.
- Eigene SearXNG-Instanz auf Loopback-Port `18889` eingefuehrt, damit eine vorhandene STU-Suche auf `8888` parallel weiterlaufen kann.
- Den Granian-Server im offiziellen SearXNG-Container explizit an `127.0.0.1:18889` gebunden, statt dessen internen Standardport `8080` vorauszusetzen.
- Browse-Worker in einen eigenen Playwright-Container verschoben. Es wird kein Host-systemd-Dienst mehr benoetigt.
- Ember CoreUI-Modellname von `ember-core:latest` auf `ember-coreui:latest` getrennt und durch eine lokale Eigentumsmarkierung gegen versehentliche Uebernahme fremder Modelle abgesichert.
- MariaDB-Advisory-Locks auf einen konfigurierbaren Ember CoreUI-Namespace umgestellt. Die bisherigen globalen Namen `ember_global_ollama` und `ember_self_xp` werden im Standardbetrieb nicht mehr verwendet.
- Vor jeder Erstinstallation Kollisionstests fuer Ports und Compose-Projektidentitaet eingefuehrt.
- Webzugriff standardmaessig auf `127.0.0.1` begrenzt und einen SSH-Tunnel als sicheren Testweg dokumentiert.
- Eigenen Compose-Preflight sowie `scripts/stack.sh` fuer Status, Logs, Neustart und Stop hinzugefuegt.
- Fast-Poll-Fallback an die ausloesende Ember CoreUI-Sitzung gebunden, damit ein SSE-Rueckfall den Sitzungszeiger korrekt aktualisiert und nicht in einer Poll-Schleife haengen bleibt.
- Den frueheren Host-Installer als expliziten `install-native.sh` fuer dedizierte Einzelserver erhalten und mit einer Pflichtbestaetigung gesichert.
- Entfernen der Nginx-Default-Site im Native-Installer standardmaessig deaktiviert.
- Getrennte Ember CoreUI-Versionierung fortgefuehrt. Repack-Changelogs werden von diesem eigenstaendigen Alpha-Release nicht veraendert.

Bewusste gemeinsame Ressource:

- Der lokale Ollama-Dienst wird weiterhin gemeinsam genutzt, damit vorhandene Gemma-4-Modelldaten nicht dupliziert werden. Ember CoreUI verwendet einen eigenen Modellnamen und eigene Daten, gleichzeitige Generierungen koennen aber dieselbe CPU, GPU und denselben RAM beanspruchen.

## v0.2.0-alpha - 19.08.2026

- Eigenstaendiges Distributionspaket ohne Includes, Assets, Proxies oder Laufzeitpfade aus dem Repack aufgebaut.
- Alle Frontend-API-Aufrufe auf die lokale, deployment-relative Schnittstelle `./api` umgestellt.
- Lokale Rajdhani- und Share-Tech-Mono-Fonts eingebunden.
- Eigenes MariaDB-Basisschema fuer Accounts, Charaktere, Sessions, Chat, Medien, RAG-Lite, LZG, Browse-Jobs und Reputation hinzugefuegt.
- CLI-Bootstrap fuer Ember, Admin-Account, Charakter und `stu_kv` hinzugefuegt.
- Standalone-Konfiguration ueber `api/config.local.php` oder `COREUI_*`-Umgebungsvariablen eingefuehrt.
- Eigenen Health-Endpunkt und authentifiziertes CRUD-API fuer `ember_memories` hinzugefuegt.
- Gemma-4-Modelfile mit Ember CoreUI-Werkzeugprotokoll und empfohlenen Sampling-Werten hinzugefuegt.
- Lokales SearXNG-Template mit aktivierter JSON-Search-API hinzugefuegt.
- Asynchronen Playwright-Browse-Worker als eigenen systemd-Dienst paketiert.
- SSH-Installer fuer Debian und Ubuntu sowie einen wiederholbaren Preflight-Test hinzugefuegt.
- Nginx-Allowlist fuer ausschliesslich oeffentliche API-Endpunkte und Schutz interner Projektordner hinzugefuegt.
- Vision-Dateiaufloesung auf das lokale Projektverzeichnis `assets/chat_media` begrenzt.
- Getrennte Ember CoreUI-Versionierung gegenueber der Repack-Versionierung verbindlich dokumentiert.

Bekannte Alpha-Grenze:

- Die visuelle CRUD-LZG-Oberflaeche und weitere spezialisierte Werkzeug-Panels folgen in einem spaeteren Frontend-Schritt. Das lokale CRUD-API ist bereits enthalten.

## v0.1.1-alpha - 19.08.2026

- Kritischer Mobile-Viewport-Fix fuer Ansichten bis 899 px integriert.
- `html`, `body`, `.app-body` und `.app-shell` hart auf die Viewportbreite begrenzt.
- Horizontalen Seiten-Scroll im mobilen Layout gesperrt.
- Drawer auf 290 px festgelegt und im Ruhezustand vollstaendig links ausserhalb des Viewports positioniert.
- Drawer-Einflug auf 380 ms mit eigener Holo-Schattenkante abgestimmt.
- Overlay-Ebene direkt unterhalb des Drawers abgesichert.
- `.drawer.open` ist mobil die einzige Quelle fuer den sichtbaren Drawer-Zustand. Der Checkbox-State steuert dort nicht die Sichtbarkeit, da `#sidebarControl` im aktuellen HTML standardmaessig aktiviert ist.

## v0.1.0-alpha - 19.08.2026

- Eigenstaendiges HTML-Grundgeruest fuer Ember CoreUI erstellt.
- Helles Ayal'ren-HUD, SVG-Runenmatrix, Sidebar, Ticker, Chat-Feed und Composer gestaltet.
- Bestehende DOM-Kopplung fuer die aktuelle Console-JavaScript-Laufzeit erhalten.
- Grundlayout in feste Navigations-, Kopf-, Verlaufs- und Eingabebereiche gegliedert, damit die spaetere funktionale Erweiterung ohne Austausch des visuellen Kerns moeglich bleibt.
- Eigene Ayal'ren-Runenmatrix als Ember CoreUI-Kernsymbol eingefuehrt und vom spaeter getrennt gefuehrten Studio-Branding abgegrenzt.
- Chatblasen, Statusanzeige, Nachrichtenzeiten, Eingabefeld und primaere Aktionen als konsistentes HUD-System angelegt.
- Erste Desktop-Proportionen, Typografie, Farbvariablen, Raster, Schatten und Bewegungsmuster in einer gemeinsamen Ember CoreUI-Styleschicht gebuendelt.
- Game, Homepage und bestehende Repack-Oberflaechen nicht ersetzt; der Stand war ein eigenstaendiger Alpha-Frontendkern.
