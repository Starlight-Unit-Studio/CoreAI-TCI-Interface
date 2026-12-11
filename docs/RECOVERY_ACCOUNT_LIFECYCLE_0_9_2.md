# Account lifecycle recovery checkpoint

This is an incomplete recovery branch, not a release or a merge candidate.

The complete candidate was locally committed as 619360f on branch feat/account-self-delete-guest-retention-20261210, based on main 397f6759666ec25f06e7d7821cb580adc5c8cad1 (0.9.1), in /workspace/scratch/a41c70fdba78/CoreAI-Privacy. The environment disconnected while the full GitHub tree was being created. No complete implementation branch or PR was published. Main remains 0.9.1.

The full candidate has 37 changed files, 659 additions and 47 deletions. Its publish payload is /workspace/scratch/a41c70fdba78/lifecycle-publish.json (2,782,102 Unicode characters before an English PR-description correction). Prefer recovering that committed tree. This branch preserves the new core modules and migration from the recorded edits, not all wiring. Do not merge this checkpoint.

## Wiring already present in the full local candidate

- api/account_delete.php: extract its existing post-commit file-removal phase into coreui_account_delete_files(int $uid, array $result). The existing wrapper commits and then calls it.
- api/console_sessions.php: require account_self_delete.php; account_delete POST action in the CSRF list; target is authenticated $uid only. Count attempts with coreui_abuse_count/coreui_abuse_key (10 per 900 seconds), verify password and word, call stu_logout(false), return deleted/files count only. data_summary includes self_delete allowed/reason for that UID. Busy -> 409; protected/passwordless/wrong password -> 403.
- api/helpers.php stu_get_user_id(): for non-CLI requests, once per UID/request, after authentication load guest_retention.php. If migration ready, touch guest activity; missing account logs out, otherwise schedule post-response cleanup excluding that UID. Log only generic lifecycle failures.
- api/auth_session_store.php coreui_auth_session_issue(): inside the sign-in transaction, before rotating/inserting the session, require guest_retention.php and touch guest activity if the schema exists. Missing account throws user_not_found. This ensures a returning guest cannot be erased between sign-in and its first page request.
- api/account_export_store.php: conditionally include own guest_last_active_ts in account metadata.
- Admin Core: setting guest_retention_days, default 30; allowed 0/7/14/30/90. Existing guarded settings_save, normalization, fill/save controls; 0 means never automatically.
- Settings data controls: Delete account row and password + displayed German/English word dialog. Owner/passwordless reasons, fresh password required, cancellation/Escape and failed requests clear the password. POST actual typed word and password with existing CSRF. Success navigates to login.html. Add a scoped scroll/max-height rule for the new dialog on short phones.
- js/coreui-ui-lang-en.js: 20 new exact translations; English and German scans passed locally.
- scripts/account-lifecycle-selftest.php: real deletion functions on SQLite; protected/system/passwordless refusals, password/word, own-account isolation, sign-in/context FK deletion, role-only audit, rollback; guest activity/stale candidate, busy job, registered/owner protection, retention enum and atomic five-minute claim. Optional MariaDB cases use synthetic accounts inside a rolled-back transaction. Test source also checks the endpoint's CSRF and authenticated UID binding.
- scripts/data-controls-ui-selftest.cjs: preserve all earlier cases, add account row, password/word/cancel, successful sign-out, owner protection, wrong-password clearing on 360x640, English DELETE confirmation. Real Chromium run is pending.
- Both preflights: require modules, migration 069 and lifecycle test; check installed activity column and execute lifecycle test. Sync required list and unconditional CI lint/offline/native MariaDB registration. Actual migration 069 is repeated for idempotence; operations-browser now invokes data-controls-ui-selftest.cjs.
- Version 0.9.2 synchronized across VERSION, six HTML pages, bootstrap, README, branding, both preflight headers; cache-bust updated. CHANGELOG/TXT/INDEX/new+current handover, capabilities, privacy guide and docs/ISSUE_EXECUTION_PLAN.md updated.

## Checks completed before disconnect

PHP syntax for all changed PHP files; account-lifecycle, account-delete, account-data-map, data-controls, account-security, account-page, roles-guest, guest-access, guest-image-quota, profile-knowledge, personalization, AI-context, core-context-memory, thinking-switch, operations and privacy-notice regressions; English Settings/Admin scans; shell syntax, sync gate, packaged preflight, terminal English, branding, terminology, cache hashes and version guard against freshly fetched main 0.9.1.

No native MariaDB or new browser result was obtained for this candidate yet. Full deployment-host preflight remains pending. #453 must remain open for filesystem failure reconciliation, audit/backup retention, restore handling, operator-assisted rights paths and real deployment acceptance. No legal-compliance claim.

## Approved subsequent work

The operator approved #459's split: offline release verification remains in CoreAI; public-source licence monitoring belongs in a separate private Starlight-Unit-Studio/Quantum-License-Monitor repository. That repository has not been created. The current GitHub connector can mutate existing repositories but exposes no repository-creation operation; an authorized UI route or the operator will be needed. No client telemetry, remote lock or installation scanning.

Other open scope: #452 actual operator notice/providers; #25 and #457 implementation/acceptance reconciliation; #425 explicitly has no identified source work left and awaits host acceptance; #374 cross-adapter durable orchestration; #389 jurisdiction-aware legal workflow. Do not duplicate the already merged browser uploads or context capability work.
