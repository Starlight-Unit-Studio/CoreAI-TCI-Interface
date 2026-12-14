# Account erasure operations

## Source behaviour and scope

Account administration, self-service deletion and expired-guest cleanup share the existing account transaction. Migration 070 adds `stu_account_file_erasures` without an account foreign key. The transaction records a random request ID, the account number and versioned internal storage references. A failed intent write or missing migration rolls back account deletion. No filesystem mutation happens inside this transaction.

The Python worker processes committed requests between jobs, independently of whether lasting environments are enabled. Each round handles at most eight requests and 128 entries per request; this bounds one round, not how much an account may store. Remaining entries are checkpointed for the next round. Errors retain the intent with a categorical reason and retry after 1, 2, 4 and subsequent minutes up to one hour. Worker restart or a database error after an unlink leaves the request retryable. Missing files are already erased; successful unlink/rmdir results are checked before completion.

Captured stores: generated artifact keys, console uploads and image-description sidecars, legacy shared uploads, browser screenshots, knowledge uploads, profile media and source/crop sidecars, pending/approved profile photographs, the account's Markdown archives and read-aloud cache. Known bare-file references are interpreted only within their fixed storage roots. The artifact root honours the worker's existing work-directory configuration. Storage roots and ancestor directories are opened with descriptor-relative, no-follow operations. Unexpected links, hardlinks, file types and directory entries retain a failed request rather than authorizing wider deletion. Only the exact account's archive/cache directory is eligible. No broad host scan occurs.

The queue is necessary processing metadata, not anonymous data or a permanent account record. It contains no account name, original upload names, passwords or content. Successful requests are removed. A restored/re-created account with the same ID blocks erasure and requires operator review; this protects live data, not automatic compliance with an earlier erasure request. Exports reveal only the requesting account's queue status, never manifests. Administration reports queued file erasure explicitly. The worker logs counts and error categories, never file paths or account identifiers. Both preflights verify migration 070 and report failed attempts.

Environment/container cleanup remains the separate migration-067 mechanism. Backups, snapshots, proxy logs, external providers and already downloaded copies are outside both queues. Metadata lost before migration 070 is not reconstructed by this change. Leftovers of earlier deletions that still name a missing account are reported and removed through the owner's cleanup below. In-flight file producers need their own lifecycle acceptance; a queue test alone does not establish that every historical or concurrently written copy has been reached.

## Leftovers of earlier deletions

Account deletions before 0.9.0 did not remove rows without a foreign key to the account, and before 0.9.3 they did not queue the account's archive and read-aloud cache folders. **Admin Core > Audit > Leftovers of deleted accounts** finds such data for the owner: rows whose account column (from `api/account_data_map.php`) names an account number that no longer exists, administration audit entries about a missing account that still contain a name, e-mail address or device, and `var/console_media/archives/<id>` and `var/voice_cache/<id>` folders of missing accounts without a queued file erasure. Columns protected by a foreign key cannot hold such rows while the database checks them and are not scanned; character ids, kept and expiring records and Mara's account are left out. **Check** shows counts only, never account numbers, names or content. Both preflights report the same counts as a warning.

**Remove leftovers** asks for confirmation and then works in batches of ten account numbers, each batch in one transaction with one audit entry holding only counts. For every number the account row is read under a lock to confirm it is still absent, work still recorded as queued or running skips it, and the same removal as an account deletion runs. Files and folders are handed to the file-erasure queue above; PHP deletes no file. A historical file reference of an unknown form fails only that account (the error log records the category, never the number or path) and the account stays in the report. A database error rolls back the whole batch. Without migration 070 nothing is removed. Backups, snapshots and copies outside CoreAI are not reached; check them separately before a restore.

## Rights requests when self-service is unavailable

1. Publish an actual operator contact and maintain a restricted request register. Record only information needed to identify the request, verify authority, identify its scope and track handling.
2. Verify account ownership proportionately through existing authenticated or established contact channels. Do not request passwords, recovery codes or an unnecessary identity-document copy.
3. Use the existing owner/admin deletion path for an eligible account after verifying authority. Owner/system protection is retained. An operator must resolve ownership/protection changes deliberately rather than bypassing those checks.
4. Verify account removal separately from file-erasure completion. Review retained queue errors and the separate environment queue. Never report failed physical cleanup as completed erasure.
5. Address records requiring separate retention/review, processors, backups and previously exported or transmitted copies according to the actual applicable purpose and obligations. Keep private operational records out of Git.

This process does not prescribe a statutory response period or grant a blanket exception. The operator must assess the applicable request, deadline and legal grounds.

## Backup and restore checklist

The built-in updater currently retains the five most recent database backups. This is a count-based technical policy, not a verified age limit or the full backup inventory. Record actual host snapshots, external backups, access and retention before publishing a notice.

Before a restore, restrict access and stop consumers/producers. Preserve a restricted record of erasure requests made after the snapshot, including completed requests; restoring an old database alone can lose those decisions. Restore matching database and file state into an isolated environment first. Reconcile later rights requests and the pending file/environment queues before reopening access. An account reintroduced by a restore intentionally blocks pending file erasure; review that case rather than silently deleting live data or dropping the request. Re-run the matching preflight and exercise a disposable-account restore/erasure case.

There is no automatic replay of completed historical erasure requests across arbitrary external restores. Operators must establish and test that process for their actual backup system. Decide audit retention separately from backups; do not assume that deleting audit entries removes copies from old snapshots.

## Administration audit retention

**Admin Core > Audit** lets the owner explicitly choose 30, 90, 180 or 365 days, or no automatic pruning. The interface suggests 90 days as a technical starting point, not a legal deadline. New and upgraded installations retain existing audit records until the owner confirms a choice with the separate **Save retention** button. Confirming a finite period also prunes already-existing older entries. Cleanup processes at most 500 entries per five minutes of authenticated site use after the response; no traffic or a backlog can delay it. Policy changes and their audit entry are atomic, and failed rounds roll back for a later retry. This applies only to the administration audit, independently of backups, error logs, guest expiry and file-erasure intents.

Publish the period actually selected and its purpose in the installation notice. A longer period or no automatic pruning requires its own justification. Account deletion still strips names and e-mail from related audit entries; the selected age limit is a separate lifecycle rule. Retention uses each entry's creation time. Migration 071 adds only a creation-time index and selects no policy. Corrupt or absent policy metadata does not authorize pruning. Reconcile this setting after restoring backups, whose copies are not touched by this cleanup.

## Acceptance evidence

`scripts/account-file-erasure-selftest.php` exercises the real transaction/compiler and rollback, failure to persist intent, missing migration, owner-only references and response semantics. The optional native database portion always rolls back.

`scripts/account-orphans-selftest.php` checks the scanned columns, the owner, CSRF and confirmation wiring, folder and audit detection, batches with a cursor, skipped running work, a failing file reference and the batch rollback on SQLite. `scripts/account-data-map-selftest.php` deletes a full test account the way older versions did and checks that the cleanup leaves exactly what an account deletion leaves (on the database, rolled back).

`scripts/account-file-erasure-worker-selftest.py` uses disposable directories and transactional SQLite for permission errors, restart, failure after unlink, restored subjects, unrelated files, symlinks, hardlinks, FIFOs, unconfirmed unlink and bounded continuation. Its committed MariaDB/concurrent-consumer test is guarded to the disposable GitHub Actions fixture database; it must never commit fixtures to a deployment database. The native tests and actual Chromium administration flow run in CI. Full deployment preflight and an actual disposable lifecycle test remain separate acceptance evidence.
