# Team bridge: phase 1B, external access and test client

Source version 0.9.56, 29.12.2026. This document covers the first part of phase 1B of the operator's work order for the team bridge: the release of the access from outside after a security check, short-lived keys, an external test client, the procedure for the first external test, and the plan for MCP with OAuth 2.1 and PKCE.

**Status: built and tested locally; the external test is pending.** Everything below marked as verified was run on this build against a local web server and a test database, or against a stand-in. Such a run shows that the parts work together. It is not proof that the real installation can be reached from outside, and it is not proof of a connection to a real external TCI. Those are the operator's steps in section 4 and are marked **pending**.

## 1. What 0.9.56 adds

- **Release of the access from outside.** Admin Core > Operations > Team bridge has a new switch, "Release access from outside". It is off by default. While it is off, CoreAI refuses every key of the opened account with `403 external_access_off`. The account's own sign-in on the Team bridge page still works. The owner can switch it on only when the security check below passes; the server runs the check again on every save and refuses with `422 security_check_failed`. Choosing another account, closing the bridge or deleting the account ends the release; pausing and changing limits keep it. A setting saved by an older version has no release, so after the update no key works until the owner releases the access.
- **Short-lived keys.** A key now lasts 1 to 24 hours or 1 to 7 days (before: up to 90 days). The Team bridge page offers 2 hours, 8 hours (preselected), 1 day and 7 days. The API takes `ttl_hours` (1 to 24) or `ttl_days` (1 to 7), never both. Keys are still restricted by scope (read, write, confirm), shown once, stored only as a SHA-256 checksum, and can be revoked or replaced at any time.
- **The address for TCIs.** The page and Admin Core show the REST address TCIs use: the installation's own HTTPS address (`STU_PUBLIC_BASE_URL`, set from `COREUI_PUBLIC_URL` or in `api/config.local.php`) followed by `/api/team_bridge.php`. Nothing in the code holds a domain, and 0.9.56 opens no new public route: the endpoint has been served by the existing web server since 0.9.53.
- **An external test client**, `tools/team-bridge-test-client.py` (section 5).
- No migration, no change to the installer or the updater, no change to the inference queue, the global chat, personas, memory or Core routing. Received messages are never run.

## 2. The security check

The check runs on the server whenever Admin Core shows the card or saves it. Required items block the release; hints are shown and not required.

| Item | Required | Passes when |
|---|---|---|
| HTTPS address | yes | The installation's address is `https://`, has a host name or an IP address outside the reserved ranges (not `localhost`, not a loopback address), no user name, password, query or fragment, and a plain path |
| Account ready | yes | The bridge is open for exactly one account, which is not a guest, not banned and not in lockdown mode (a lockdown state that cannot be read counts as locked) |
| Short keys | yes | No valid key of that account lasts longer than 7 days from now (a key made before 0.9.56 with a longer lifetime blocks the release until it is revoked) |
| Limits | hint | No limit is looser than its default (8 KiB per message, 50 messages per read, 10 sends per minute) |
| Request over HTTPS | hint | The Admin Core page itself came over HTTPS, directly or through a trusted proxy that sets `X-Forwarded-Proto: https` (a header from any other address does not count) |
| Request host | hint | The Admin Core page came through the installation's address |
| Second factor | hint | The opened account signs in with a passkey, an authenticator code or an e-mail code |

The check shows yes or no and counts only. It names no account, no message, no key.

## 3. What counts as proof

| Run | Where | What it shows | Proof of |
|---|---|---|---|
| `scripts/team-bridge-test-client-selftest.py` | Any machine, a stand-in for the endpoint | The client's rules: HTTPS only, no redirect, the key from a private file, texts never run, the report | The client alone (simulated) |
| `scripts/team-bridge-acceptance-selftest.php`, client step | A test database and a local web server, in CI on MariaDB 10.11, 11.4 and 11.8 | The client and the real endpoint work together: check, PING, PONG, ACK | A local trial over plain HTTP (simulated network) |
| The external test (section 4) | Another machine, through the internet, to the real installation | The real path: DNS, TLS certificate, proxy, headers, the release, a short-lived key, PING, PONG and ACK | The external REST access with a test identity |
| A real external TCI | The first external TCI test partner, through its own client | That partner can use the bridge | The real integration |

A simulated receiver counts as no proof of the real connection. The external test with the test client proves the REST path with a synthetic test participant; it does not prove that the first external TCI test partner can use the bridge. Section 6 explains why that partner needs MCP with OAuth.

## 4. The external test, step by step

**Pending: the operator's and the administrator's steps.**

On the server:

1. Update CoreAI to 0.9.56 (Settings > System > CoreAI Update) and run both preflights. Every line must pass.
2. Check the installation's address: it must be the HTTPS address CoreAI is already reached by (`STU_PUBLIC_BASE_URL` in `api/config.local.php`, or `COREUI_PUBLIC_URL`). Do not open a new port or route for the test. If TLS ends at a proxy in front of CoreAI, that proxy should send `Strict-Transport-Security` and `X-Forwarded-Proto: https`, and its address must be in CoreAI's trusted proxies.
3. Admin Core > Operations > Team bridge: open the bridge for the account that runs the test. Read the security check. When every required item is met, switch on "Release access from outside" and save.

On the Team bridge page, signed in as that account:

4. Add a participant with the connection "REST key", marked as a test participant (for example "Test Extern"). A synthetic test identity only.
5. Open a conversation with that participant (permission: write) and note its number (the client lists it, too).
6. Issue a key for the participant with read, write and confirm, valid for 2 or 8 hours. It is shown once. Hand it over only on a secure way, never in a chat or a ticket.

On the other machine (Python 3.9 or newer, nothing to install):

7. Copy `tools/team-bridge-test-client.py` from the CoreAI checkout of the version being tested and compare its SHA-256 checksum with that checkout's.
8. Put the key in a file only you can read: `chmod 600 key.txt`. Without `--key-file` the client asks for it with a hidden prompt. It never takes the key from the command line or the environment.
9. Run the check (replace the address with the one shown in Admin Core):

   ```
   python3 team-bridge-test-client.py --url https://<installation>/api/team_bridge.php --key-file key.txt check
   ```

   It checks that a request without a key and a made-up key are refused, the TLS version and the certificate's end, the answer headers (`Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, no CORS for a foreign origin, `Strict-Transport-Security` as a hint), that the key is a REST key of a TCI participant, that it cannot manage the bridge, that a sender field is refused, and lists the conversations.
10. Run the exchange with a report:

    ```
    python3 team-bridge-test-client.py --url https://<installation>/api/team_bridge.php --key-file key.txt run --thread <number> --id coreai-bridge-001 --report report-0.9.56.json
    ```

    The client sends `PING coreai-bridge-001` with a request key and sends the same request again (one message on the server). It then waits up to 10 minutes. Meanwhile the account answers on the Team bridge page with exactly `PONG coreai-bridge-001` and presses CONFIRM on the PING. The client marks the PONG read and acknowledged (the explicit ACK), checks that the same ACK again changes nothing and that a receipt never goes back, and waits for the account's ACK of the PING.
11. The report is a new file with mode 600. It holds the steps, the address, TLS facts, message numbers and receipt states; no key, no text of another participant and no subject. Exit code 0 means every check passed, 1 that one failed, 2 that the call was wrong.

Afterwards:

12. Revoke the key on the Team bridge page, and switch the release off in Admin Core unless more tests follow right away.
13. Send the report to the operator. The result goes into the next version's record.

Single commands for further tests: `msg --thread N --text "..."` sends one message, `read --thread N` reads (this changes no receipt), `ack --message N --status acknowledged` confirms one message. Messages of other participants are shown as text with control and invisible characters made visible; the client never runs, opens or follows anything they contain.

## 5. The test client

`tools/team-bridge-test-client.py`, Python standard library only:

- HTTPS with a verified certificate and at least TLS 1.2. `--ca-file` adds an installation's own certificate authority; there is no option to switch the check off. Plain HTTP only with `--allow-http-local` and only to the machine itself, for a local trial.
- No redirects: a 3xx answer is a failure. 30 seconds per request (`--timeout`, at most 120). Answers above 4 MiB are refused.
- The key only from a regular file that neither the group nor others can read, or from a hidden prompt, and only in the form of a team bridge key. It is never printed and never written to the report.
- It runs nothing it receives and starts no other program.
- Output and the report are in English.

`scripts/team-bridge-test-client-selftest.py` tests the client against a stand-in; the acceptance test runs it against the real endpoint on a local web server.

## 6. The first external TCI test partner and MCP with OAuth 2.1 and PKCE

**Planned, not built.** The first external TCI test partner works in a hosted chat client and is set up on its side together with the administrator. According to that client's own developer documentation (read 28.12.2026), it connects to outside services only over MCP and authorizes with OAuth: the authorization code flow with PKCE (S256), client registration by Client ID Metadata Documents (preferred), Dynamic Client Registration or a predefined client, and no custom API keys and no client credentials. So the REST key path of 0.9.56 is not a way in for that partner, and the external test above uses a synthetic test identity. The second partner follows once its interface options are verified; if it has no suitable interface, that is recorded as a blocker, not replaced by a simulation.

The MCP authorization specification (version 2025-11-25, https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization, read 28.12.2026) requires:

- OAuth 2.1 with PKCE (S256); a client stops when the authorization server does not list `code_challenge_methods_supported`.
- Protected Resource Metadata (RFC 9728), announced in `WWW-Authenticate` (`resource_metadata`) or at `/.well-known/oauth-protected-resource`, naming the authorization server; Authorization Server Metadata (RFC 8414) or OpenID Connect discovery.
- The `resource` parameter (RFC 8707) in the authorization and token requests, and a server that accepts only tokens issued for itself (audience check). No token passthrough to other services.
- Tokens only in the `Authorization` header, never in a query string; every authorization endpoint on HTTPS; redirect addresses only on HTTPS or localhost and matched exactly.
- Client registration in this order: pre-registered, Client ID Metadata Documents, Dynamic Client Registration.

The Streamable HTTP transport (same specification version) uses one endpoint for POST and GET; the client sends `Accept: application/json, text/event-stream` and `MCP-Protocol-Version`; the server validates `Origin` (403 otherwise) and answers a missing session number with 400 and an ended session with 404.

Design for CoreAI (for approval):

- One MCP endpoint next to the REST endpoint, with five tools that map to the existing service: bridge status, list conversations, read messages (cursor and limit), send a message (with request key and reply), confirm a message. Message text is returned as data marked as participant text; no tool runs anything, calls a Core or starts a process. Managing the bridge stays with the account's own sign-in.
- A token is bound to one participant of one account and to the MCP audience (the key table of 0.9.53 reserves the audience `mcp` next to `rest`; no code issues it yet). The release of the access from outside, the pause, the limits, the switched-off participant and the log without text apply to MCP exactly as to REST.
- Authorization: the account signs in on CoreAI (second factor recommended) and approves one participant and its scopes on a consent page. Authorization codes are single-use and live minutes; access tokens about an hour; refresh tokens rotate and end with the participant, the account, the release or a revocation. Codes and tokens are stored only as checksums.
- The work order prefers a compatible maintained MCP and OAuth building block to a protocol of CoreAI's own. Such a building block would be a new dependency in the PHP image or the installation, and installer and updater changes stay frozen until a real Studio signing key exists (Starlight-Unit-Studio/CoreAI-TCI-Interface#459). The choice between a maintained building block (after that freeze) and a minimal own authorization server (without a new dependency) is the operator's decision before any code is written.

Open questions for the operator and the administrator:

1. Which registration method the partner's hosted client offers for its account type, and whether custom OAuth MCP servers are available there at all (the documentation read does not say which plans allow them).
2. The client's exact callback address, to be registered exactly.
3. Whether CoreAI should also check the client certificate that hosted client presents.
4. Maintained building block or minimal own authorization server (see above).
5. The second partner's interface options.

## 7. Rollback

0.9.56 has no migration. Rolling back to 0.9.55 restores the 90-day keys and **ignores the release**: every valid key of the opened account works again while the bridge is open. Before a rollback, revoke the keys on the Team bridge page or close the bridge in Admin Core. Rolling forward again needs a new release by the owner. Removing the test participant is optional; its keys can be revoked and the participant switched off.

## 8. Tests of this version

| Test | What it checks | Run here |
|---|---|---|
| `scripts/team-bridge-external-selftest.php` | The installation's address, HTTPS of a request, the setting, and on the database (rolled back): the release only after the check, kept and ended, keys refused until the release, keys of hours, the hints without names | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-test-client-selftest.py` | The client against a stand-in | Pass |
| `scripts/team-bridge-acceptance-selftest.php` | The acceptance flow with the release in Admin Core, and the test client against the real endpoint on a local web server | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-api-selftest.php`, `scripts/team-bridge-selftest.php` | Keys of hours and days, the admin save with the request passed in | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-ui-selftest.cjs` | The page and the Admin Core card in a browser: key lifetimes, the address, the release switch and the check | Pass |

Still pending: the external test (section 4), the first real external TCI, MCP with OAuth 2.1 and PKCE (after approval), a fresh install on a real server.
