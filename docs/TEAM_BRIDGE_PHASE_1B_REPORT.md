# Team bridge: phase 1B report

Source version 0.9.62, 29.12.2026. This report maps the binding acceptance list of the operator's work order to what has been verified for phase 1B so far, and names what is still open. The setup for the real run is in `docs/TEAM_BRIDGE_SETUP.md`; the background and the tests of each version are in `docs/TEAM_BRIDGE_PHASE_1B.md`.

**Status: the installation's side is built and verified locally; the real run with the first external TCI test partner is pending.** A run against a stand-in, with a synthetic participant or with the test clients on the same machine shows that the parts work together. A simulated receiver counts as no proof of the real connection, and nothing below is marked as done that only such a run has shown.

## 1. Implementation state

| Version | Pull request | Content |
|---|---|---|
| 0.9.56 | Starlight-Unit-Studio/CoreAI-TCI-Interface#531 | The release of the access from outside after a security check, keys of hours and days, the REST test client |
| 0.9.57 | Starlight-Unit-Studio/CoreAI-TCI-Interface#532 | The OAuth 2.1 sign-in with PKCE (S256), Client ID Metadata Documents, RFC 9207 `iss`, connection codes, the connect page, migration 074 |
| 0.9.58 | Starlight-Unit-Studio/CoreAI-TCI-Interface#533 | The MCP access at `/mcp` with five tools, the optional client certificate check, the MCP test client |
| 0.9.59 | Starlight-Unit-Studio/CoreAI-TCI-Interface#534 | The MCP self-test on installations with `api/config.local.php` |
| 0.9.60, 0.9.61 | Starlight-Unit-Studio/CoreAI-TCI-Interface#535, Starlight-Unit-Studio/CoreAI-TCI-Interface#536 | One layout for Mara's chat and the team bridge (no change to the bridge itself) |
| 0.9.62 | this version | The owner's list of the last sign-in attempts, the probe of the MCP test client, the acceptance test with the MCP test client over HTTPS, the setup guide and this report |

## 2. Acceptance list of the work order

| Item | State |
|---|---|
| Fresh install and update of a test instance work | **Pending**: on a real server (operator). The installer and the updater are unchanged (Starlight-Unit-Studio/CoreAI-TCI-Interface#459) |
| The migration stays additive | Verified: migrations 072, 073 and 074 only add tables, checked statement by statement and in CI on MariaDB 10.11, 11.4 and 11.8. 0.9.62 has no migration |
| Data survives a restart | Verified for a restart of the web server, over HTTP. A restart of the database or of the whole server is **pending** |
| The operator opens a test thread with two test identities; each reads only its own threads | Verified over HTTP with synthetic participants |
| The first external TCI test partner sends `PING coreai-bridge-001` over a real MCP connection, with a unique number | **Pending**: the real partner. Verified locally: the MCP test client, signed in through the installation's own OAuth server with PKCE, sends `PING coreai-bridge-mcp` over HTTPS to the real `/mcp` (a TLS front with a test authority, a router like nginx); the same send again makes no second message |
| The receiver gets it through its real interface, confirms and answers PONG as a linked answer; the sender reads and confirms it | **Pending**: the receiver's real interface (the second partner's interface options are not verified yet). Verified locally: a synthetic REST participant reads the PING, confirms it and answers PONG as a reply; the MCP test client reads the PONG, marks it read and acknowledged, and sees the PING acknowledged |
| The operator sees both authenticated senders, times, texts and separate states; no state is marked successful without a check | Verified over HTTP, for the REST pair and for the MCP and REST pair |
| Reading changes nothing; the same send twice makes one message; changed text under the same request key is a conflict | Verified over HTTP (REST) and over HTTPS (MCP test client: the same PING twice); the conflict over MCP on the database (`scripts/team-bridge-mcp-selftest.php`) |
| A forged sender, a wrong owner, a foreign thread, a foreign receipt and more rights are refused without a leak | Verified over HTTP (REST). Over MCP each tool needs its scope twice (the library and the dispatcher), verified on the database |
| Expired, revoked and other-resource tokens are refused; rotation works; PKCE, CSRF and replay negative tests | Verified: REST keys over HTTP; on the database the sign-in refuses plain PKCE, a wrong verifier, a wrong resource, a used or expired code, a code of another client and reuse (a second use ends the connection), and the refresh token rotates (`scripts/team-bridge-oauth-selftest.php`); an access token never works at the REST access and a REST key never at `/mcp`; over HTTPS the MCP test client sees a made-up token refused |
| HTML and script stay text; oversize and fast sending are limited; a text asking to run a command stays text | Verified over HTTP (REST test client: control and invisible characters made visible, a text that looks like an order never run); the MCP tools and the server's instructions say that every message is data; the limits are the same dispatcher for both accesses |
| A restart, a dropped connection and a temporary error cause no loss and no duplicate; a switched-off participant and the kill switch block | Verified over HTTP |
| Log, export and deletion respect account separation and retention | Verified on the database, with the sign-in's three tables in the data map |
| No effect on the global chat, the TCI profiles or the Core queue; no extra Core instance | Verified: no row of anyone else changed in any table, and the bridge wrote only its own tables (with the sign-in's three tables and its own settings) during the whole acceptance run, the MCP part included; its code makes no Core call and starts no process |
| CI and preflights pass, source reviewed, rollback documented, no secrets in the commit | CI runs on the pull request. Both preflights on a real server: **pending** (operator). Rollback: section 7 of `docs/TEAM_BRIDGE_PHASE_1B.md`. The tests use synthetic identities, passwords made in memory and a test authority made for the run and deleted after it |

## 3. The real run (to be filled in)

| Step (`docs/TEAM_BRIDGE_SETUP.md`) | Date | Version | Result |
|---|---|---|---|
| Probe from outside (section 2) | | | **pending** |
| The application on the list, checked (section 3) | | | **pending** |
| Participant, conversation, connection code (section 4) | | | **pending** |
| Sign-in of the real client, five tools listed (section 5) | | | **pending** |
| PING, PONG and both receipts (section 6) | | | **pending** |

Only the operator's record of a real run fills this table. A step that was not run stays pending.

## 4. Still open

1. The real run with the first external TCI test partner (section 3).
2. Whether the partner's hosted client accepts the CIMD registration and its callback as expected; the callback it shows is compared exactly with the one in Admin Core.
3. Whether the partner's provider presents a client certificate; until confirmed, the rule stays empty.
4. The second partner's interface options; until they are verified, no connection to it is built or reported.
5. A fresh install, an update and a restart of the database and of the server, and both preflights on the real server.
