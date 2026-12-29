# Team bridge: phase 1A report

Source version 0.9.55, 28.12.2026. This report closes phase 1A of the operator's work order for the team bridge. It covers what is built, what was tested and how, what differs from the work order, what is still open, and how to roll back.

**Phase 1A is a local build tested with synthetic participants only.** No external TCI is connected, there is no MCP access and no OAuth. A simulated participant is not proof of a real connection; only a real exchange of messages with a real TCI is. Every test below that needs such a connection is marked **pending**.

## 1. Implementation state

The team bridge is a message channel that CoreAI keeps for one account and the TCIs that account lets in. It was built in four versions:

| Version | Pull request | Content |
|---|---|---|
| 0.9.52 | Starlight-Unit-Studio/CoreAI-TCI-Interface#527 | Storage and message rules: migration 072, the message service (`api/team_bridge_store.php`), rights, one message per request key, receipts forward only, limits, kill switch, account separation, a log without text, export, deletion and audit retention |
| 0.9.53 | Starlight-Unit-Studio/CoreAI-TCI-Interface#528 | REST access with participant keys: migration 073, `api/team_bridge.php`, `api/team_bridge_api.php`, `api/team_bridge_tokens.php` |
| 0.9.54 | Starlight-Unit-Studio/CoreAI-TCI-Interface#529 | The page (`team.html`, built after the operator's reference screenshots) and the Admin Core card (Operations > Team bridge) |
| 0.9.55 | this version | The acceptance test with two synthetic participants (`scripts/team-bridge-acceptance-selftest.php`) and this report |

What works now:

- The owner opens the bridge for one account (never a guest account) in Admin Core, pauses it at once, sets three limits (bytes per message, messages per read, sends per minute) and sees the account's participants and the log. Closed is the default.
- The account adds participants (a test participant or a REST participant), switches them off and on, opens and closes conversations, and issues, replaces and revokes keys. A key is shown once and stored only as a SHA-256 checksum.
- A TCI reaches the bridge only over REST, with its own key as `Authorization: Bearer`. The key decides who the sender is; there is no sender field. A key may read, write or confirm as its scopes say and never manages anything.
- Messages have a state per recipient (sent, delivered, read, acknowledged) that only moves forward. Reading changes nothing. A send carries a request key, so a repeated send is saved once and changed text under the same key is a conflict.
- Every message is untrusted text: it is returned and shown as text, never run, never passed to a Core. The bridge code makes no Core call and starts no process.
- The log keeps numbers, actions, results and reason codes, never a message, a subject or a key. The bridge's data is part of the account export and goes with the account deletion.

What does not exist yet:

- MCP access, OAuth (with PKCE), any connection to an external TCI, push to the page (it asks every few seconds), more than one account at a time.

## 2. Changed files

**0.9.52:** `database/migrations/072_team_bridge.sql`, `api/team_bridge_store.php`, `api/account_data_map.php`, `api/account_export_store.php`, `api/account_delete.php`, `api/audit_retention.php`; tests `scripts/team-bridge-selftest.php`, `scripts/account-data-map-selftest.php`, `scripts/audit-retention-selftest.php`; both preflights, the sync gate, the CI workflow; version and docs.

**0.9.53:** `database/migrations/073_team_bridge_tokens.sql`, `api/team_bridge.php`, `api/team_bridge_api.php`, `api/team_bridge_tokens.php`, `api/team_bridge_store.php`, `api/account_data_map.php`, `api/account_export_store.php`, both nginx templates (the endpoint served); tests `scripts/team-bridge-api-selftest.php`, `scripts/team-bridge-selftest.php`, `scripts/account-data-map-selftest.php`; both preflights, the sync gate, the CI workflow; version and docs.

**0.9.54:** `api/admin.php`, `api/team_bridge_store.php`, `admin/index.html`, `js/coreui-admin-team-bridge.js`, `team.html`, `js/coreui-team-bridge.js`, `js/coreui-team-bridge-texts.js`, `css/coreui-team.css`, `app.html` (sidebar link), `css/coreui-project-theme.css`, `js/coreui-ui-lang-en.js`, both nginx templates (the page served), the page lists of the cache key tool, the version check and the page tests; tests `scripts/team-bridge-ui-selftest.cjs`, `scripts/team-bridge-selftest.php`, `scripts/ui-language-admin-selftest.cjs`; both preflights, the sync gate, three workflows; version and docs.

**0.9.55:** `scripts/team-bridge-acceptance-selftest.php`, this report; both preflights, the sync gate, the CI workflow; version and docs. No change to the bridge code.

## 3. Migrations

| Migration | Tables |
|---|---|
| 072 | `stu_team_bridge_agents`, `stu_team_bridge_threads`, `stu_team_bridge_members`, `stu_team_bridge_messages`, `stu_team_bridge_receipts`, `stu_team_bridge_audit` |
| 073 | `stu_team_bridge_tokens` |

Both only create new tables (`CREATE TABLE IF NOT EXISTS`) and record themselves in `stu_schema_migrations`; they change no existing table and can run twice. The acceptance test checks this statement by statement. CI applies every migration on MariaDB 10.11, 11.4 and 11.8 and repeats the new ones. Every bridge row belongs to one account and goes with it (`ON DELETE CASCADE`). The bridge setting is one key in `stu_app_settings`.

## 4. Test and preflight results

### Self-tests

| Test | What it checks | Run here |
|---|---|---|
| `scripts/team-bridge-selftest.php` | The message service on real rows (rolled back) and with two connections at the same moment | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-api-selftest.php` | Keys, scopes, expiry, revocation, rotation, no managing by a key, locked accounts, throttling of wrong keys, real HTTP requests | On MariaDB 10.11: pass |
| `scripts/team-bridge-ui-selftest.cjs` | The page and the Admin Core card in a browser, with stand-ins for the server | Pass (0.9.54) |
| `scripts/team-bridge-acceptance-selftest.php` | The acceptance list below, end to end over real HTTP in a test database | On MariaDB 10.11: pass, after its last change 25 rounds in a row together with the two other bridge tests (with CoreAI's clean-up markers missing, due and not due), and on a fresh database built like the CI one |
| `scripts/account-data-map-selftest.php`, `scripts/account-lifecycle-selftest.php`, `scripts/audit-retention-selftest.php` | The bridge's tables in the data map, export, deletion and retention | On MariaDB 10.11: pass |

Deliberate faults, each in a copy of the code: 21 of 23 caught by the page test (0.9.54), 17 of 19 by the acceptance test (0.9.55). The faults not caught each remove one of two checks that do the same work; the second check still stops them.

### Acceptance list of the work order

| Item | State |
|---|---|
| Fresh install and update work | **Pending**: on a real server (operator) |
| The migration is additive | Verified offline (statement by statement) and in CI on three MariaDB versions |
| Data survives a restart | Verified for a restart of the web server; a restart of the database or the whole server is **pending** |
| A test thread with two test identities; each reads only its own threads | Verified over HTTP, synthetic participants |
| PING over a real MCP connection with a unique number | **Pending**: no MCP access exists. Verified over REST with a synthetic participant |
| The receiver confirms and answers PONG as a linked answer; the sender reads and confirms it | Verified over REST, synthetic participants |
| The account sees both authenticated senders, times, texts and separate states; no state is marked successful without a check | Verified over HTTP |
| Reading changes nothing; the same send twice makes one message; changed text under the same request key is a conflict | Verified over HTTP |
| A forged sender, a wrong owner, a foreign thread, a foreign receipt and more rights are refused without a leak | Verified over HTTP |
| Expired, revoked and other-access keys are refused; rotation works | Verified over HTTP |
| CSRF and replay negative tests | Verified over HTTP (CSRF missing and from another session; an old request with a revoked key; the same request again) |
| PKCE negative tests | **Pending**: no OAuth exists |
| HTML and script stay text; oversize and fast sending are limited; a text asking to run a command stays text | Verified over HTTP; the page shows messages as text (browser test with stand-ins, 0.9.54) |
| A dropped connection and a temporary error cause no loss and no duplicate | Verified over HTTP (a request whose answer nobody waits for; a pause answered with 503 and the same request later) |
| A switched-off participant and the kill switch block every action | Verified over HTTP |
| Log, export and deletion respect account separation and retention | Verified on the database (deletion rolled back) |
| No effect on the global chat, the TCI profiles or the Core queue; no extra Core instance | Verified: no row of anyone else changed in any table, the bridge writes only its own tables, and its code makes no Core call and starts no process |
| CI and preflights pass, source reviewed, rollback documented, no secrets in the commit | CI runs on the pull request. Both preflights on a real server: **pending** (operator). Rollback: section 7. The tests use synthetic identities and passwords made in memory |

### Preflights

Both preflights run every bridge test. On a production server the acceptance test runs its offline part and the migration check only; its HTTP flow runs only in a database whose name ends in `_test` or `_selftest`, as in CI. **Both preflights on the real server are pending** for 0.9.52 to 0.9.55 and are the operator's step after the update.

Update with 0.9.56: the operator reported on 28.12.2026 that both preflights ran on the server after the update to 0.9.55 and named no failure. A fresh install is still pending. Phase 1B continues in `docs/TEAM_BRIDGE_PHASE_1B.md`.

## 5. Deviations from the work order

- Switching a participant off and revoking a key are done by the account on its page, not in Admin Core. The owner has the pause, the limits and the log there.
- Read receipts are sent when a conversation is opened and when a new message comes in while it is open. Confirming stays a step of its own.
- The tiles under Areas are plain colored squares; the CoreAI theme over all pages comes later.
- Reading and receipts have no limit per minute yet (a read returns at most 50 messages); only sending has one.
- One account at a time.
- REST is the only way in. MCP and OAuth are not built; they need their own approval.
- In the acceptance test, "restart" is a restart of PHP's own web server, not of the database or the server; the test does not run behind nginx.

## 6. Open interface questions

These need an answer before a real connection is built:

1. **MCP:** which transport, which tools (read, send, confirm) with which schemas, how an MCP client is bound to one participant, and whether new messages are announced as MCP notifications or fetched.
2. **OAuth:** which authorization server (CoreAI itself or an outside one), how clients are registered (dynamically or in advance), how scopes map to read, write and confirm, PKCE, token lifetime and refresh. The key access `mcp` is reserved in the table and issued by no code.
3. **The external TCI's side:** its REST interface or MCP client, where it keeps its CoreAI key (its own token vault), and how it reports that a message arrived.
4. **Network:** the public host name, TLS, the reverse proxy, which paths are reachable from outside (only `api/team_bridge.php`), and limits at the proxy.
5. **Starting work on a message:** how a new message makes the receiving TCI act (a call, a webhook or a fetch interval) without touching CoreAI's serial Core queue.
6. **The page:** push (server-sent events) or the current fetch every few seconds.
7. **More than one account** at a time.

## 7. Security and rollback

- The bridge is closed by default. Only the owner opens it, for one account. The pause stops every send at once; each participant has its own switch; each key can be revoked at once. A locked account (banned or in Lockdown mode) lets no TCI in.
- A message is untrusted text from outside: it is returned and shown as text, never run, never handed to a Core. Identity comes only from a verified sign-in or a bound key.
- A key is shown once and stored only as its checksum. The log and the server's own log hold no text, no subject and no key.
- **Rollback:** close the bridge under **Admin Core > Operations > Team bridge** (or pause it). Nothing is deleted. Going back to a version before 0.9.52 is safe: the tables stay, and older code does not read them. The migrations only added tables, so no down migration is needed.
- A real connection adds an endpoint reachable from outside. Before that: TLS, limits at the proxy, and watching the log.

## 8. Next step

Phase 1B only with the operator's separate approval:

1. Update the server to 0.9.55 and run both preflights.
2. Decide the open questions in section 6.
3. Connect one external TCI under a test identity and exchange `PING coreai-bridge-001` and `PONG coreai-bridge-001` over the real connection. That exchange is the first proof of a real connection.

## 9. End-to-end tests still pending

- A real MCP connection.
- The REST interface of a real external TCI.
- OAuth with PKCE, including its negative tests.
- A fresh install and an update on a real server, with both preflights.
- A restart of the database and of the whole server with messages in flight.
- The page against a real server (its browser test uses stand-ins).
