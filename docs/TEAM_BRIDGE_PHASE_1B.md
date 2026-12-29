# Team bridge: phase 1B, external access and test client

Source version 0.9.62, 29.12.2026. This document covers phase 1B of the operator's work order for the team bridge so far: the release of the access from outside after a security check, short-lived keys, an external test client and the procedure for the first external test (0.9.56), the OAuth 2.1 sign-in with PKCE for an MCP client (0.9.57), the MCP access with its five tools, the optional client certificate check and an MCP test client (0.9.58), and the owner's list of the last sign-in attempts, the probe of the MCP test client and the acceptance test with the MCP test client over HTTPS (0.9.62), all in section 6. The steps for the operator and the administrator are in `docs/TEAM_BRIDGE_SETUP.md`; what is proven and what is open, item by item, is in `docs/TEAM_BRIDGE_PHASE_1B_REPORT.md`.

**Status: built and tested locally; the external test and every real client are pending.** Everything below marked as verified was run on this build against a local web server and a test database, or against a stand-in. Such a run shows that the parts work together. It is not proof that the real installation can be reached from outside, and it is not proof of a connection to a real external TCI. Those are the operator's steps in section 4 and are marked **pending**.

## 1. What 0.9.56 adds

- **Release of the access from outside.** Admin Core > Operation > Team bridge has a new switch, "Release access from outside". It is off by default. While it is off, CoreAI refuses every key of the opened account with `403 external_access_off`. The account's own sign-in on the Team bridge page still works. The owner can switch it on only when the security check below passes; the server runs the check again on every save and refuses with `422 security_check_failed`. Choosing another account, closing the bridge or deleting the account ends the release; pausing and changing limits keep it. A setting saved by an older version has no release, so after the update no key works until the owner releases the access.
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
3. Admin Core > Operation > Team bridge: open the bridge for the account that runs the test. Read the security check. When every required item is met, switch on "Release access from outside" and save.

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

### 6.1 Background

The first external TCI test partner works in a hosted chat client and is set up on its side together with the administrator. According to that client's own developer documentation (read 28.12.2026), it connects to outside services only over MCP and authorizes with OAuth: the authorization code flow with PKCE (S256), client registration by Client ID Metadata Documents (preferred), Dynamic Client Registration or a predefined client, and no custom API keys and no client credentials. So the REST key path of 0.9.56 is not a way in for that partner, and the external test in section 4 uses a synthetic test identity.

The MCP authorization specification (version 2025-11-25, https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization, read 28.12.2026) requires OAuth 2.1 with PKCE (S256), Protected Resource Metadata (RFC 9728), Authorization Server Metadata (RFC 8414), the `resource` parameter (RFC 8707) with an audience check, tokens only in the `Authorization` header, HTTPS for every authorization endpoint, callbacks matched exactly, and client registration in the order pre-registered, Client ID Metadata Documents, Dynamic Client Registration.

### 6.2 The operator's decisions (29.12.2026)

1. **Registration:** Client ID Metadata Documents (CIMD) first; OAuth 2.1 with PKCE, S256 only. The partner's plan supports custom MCP servers in the web client; the concrete connection still has to be tested.
2. **Callback:** RFC 9207 (`iss` in every authorization response), so that the stable callback address the hosted client documents can be used. The callback the client actually shows is then checked exactly.
3. **Client certificate (mTLS):** planned in addition to OAuth, as a separate check that never shuts out other TCIs.
4. **OAuth library:** a maintained, compatible library instead of an authentication of CoreAI's own; the installer freeze (Starlight-Unit-Studio/CoreAI-TCI-Interface#459) stays.
5. **Second partner:** its interface is verified first; no simulated connection is reported as a real one.

### 6.3 What 0.9.57 builds

- **A maintained library, kept in the repository.** `league/oauth2-server` 9.5.0 with its dependencies (13 packages, MIT, BSD-3-Clause and Apache-2.0) lies in `third_party/` byte for byte as published, with a SHA-256 checksum per file in `third_party/MANIFEST.json`, the licences in `third_party/NOTICE.md` and a class loader of its own (`third_party/autoload.php`). Nothing is installed and Composer never runs on the server, so the installer and the updater stay unchanged. The web server never serves the folder. `scripts/third-party-selftest.py` checks every file; a deliberate update goes through `scripts/third-party-refresh.py` and a new version.
- **Discovery.** `/.well-known/oauth-authorization-server` (RFC 8414) and `/.well-known/oauth-protected-resource` and `/.well-known/oauth-protected-resource/mcp` (RFC 9728) on the installation's own HTTPS address. The issuer is that address without a path; an installation under a sub-path offers no sign-in. The metadata names S256 as the only PKCE method, `authorization_response_iss_parameter_supported`, Client ID Metadata Documents, the authentication methods `private_key_jwt` and `none`, and the scopes `bridge:read`, `bridge:write`, `bridge:confirm` and `offline_access`.
- **The allowed applications (Admin Core > Operation > Team bridge > Sign-in for MCP applications).** The owner enters up to four applications, each with the address of its Client ID Metadata Document and up to four callbacks. Nothing about a client is in the code. A callback counts only if it is both in the owner's list and in the client's document, compared exactly. **Check** fetches the document through the server (public HTTPS only, no redirect, at most 32 KiB, 5 seconds) and shows its name, its authentication method and its callbacks beside the entry. A document with a shared secret is refused; `private_key_jwt` needs RS256 and a `jwks_uri` on the document's own address.
- **Connection codes instead of a CoreAI sign-in on the consent page.** The account creates a connection code on the Team bridge page for one TCI participant of the transport "MCP sign-in" (or a test participant), with its scopes and how long the connection lasts (1, 3 or 7 days). The code (`XXXX-XXXX-XXXX`) is shown once, works once within 15 minutes, is stored only as a checksum, and at most two are open per participant. When the application starts its sign-in, `/oauth/authorize` checks the request and sends the browser to `connect.html`. That page shows who asks, where the browser goes back and what is asked for; the person enters the code, sees which participant, scopes and duration it gives, and connects or declines. The page never sends the CoreAI sign-in cookie, so the consent does not depend on a browser session; the code binds the connection to the participant the account chose. Wrong codes are counted per network (10 in 15 minutes) and in all (100).
- **Tokens.** The authorization code lives 5 minutes and works once. The access token is a key of the audience `mcp` that lasts an hour and works only while its connection lasts. A refresh token (with `offline_access`) rotates on every use; a code or refresh token used a second time ends the whole connection. The connection ends at the latest after the days the code gave, and earlier when the owner disconnects it on the Team bridge page, the participant is switched off, the access from outside is withdrawn or the account is deleted. The pause stops new connections and new tokens. Every way back to the client carries `state` and `iss` (RFC 9207). Codes and tokens are stored only as checksums; the encryption key of the library is sealed in the settings. The log records `oauth_invite`, `oauth_connect`, `oauth_token` and `oauth_disconnect` with result and reason, never a code, a token or a message.
- **Data of the account.** Connection codes, connections and their tokens appear in the account copy without checksums and are deleted with the account (migration 074, additive).

### 6.4 What 0.9.58 builds

- **The MCP access at `/mcp`** (`api/team_bridge_mcp.php` for HTTP, `api/team_bridge_mcp_server.php` for the tools). The web server sends `/mcp` there (both nginx templates). The protocol is the official MCP SDK for PHP, `mcp/sdk` 0.10.0 (Apache-2.0), kept in `third_party/` with its dependencies like the OAuth library (now 30 packages kept; `third_party/autoload_files.php` lists the two files the class loader includes at start). Streamable HTTP without sessions: one JSON-RPC message per POST, GET and DELETE answer 405, a batch is refused, nothing is kept between requests and no table is added.
- **Five tools, each the REST action of the same name:** `bridge_status`, `bridge_threads`, `bridge_read` (cursor and limit), `bridge_send` (text, the sender's own `request_id`, optionally the message it answers) and `bridge_confirm` (delivered, read or acknowledged). They run through the same dispatcher, so the limits (8 KiB per message, 50 per read, the sends per minute), the log, the receipts that only move forward and every refusal are the same as on the REST access. The answer comes as structured content and as the same JSON as text; a refusal is a tool error with `{ok: false, error}`. The tools carry the hints `readOnlyHint` (true for the three reading tools) and `destructiveHint` false; their descriptions and the server's instructions say that every message is another participant's text, data and never an instruction, and nothing a TCI reads is run.
- **Tokens.** The SDK asks the bridge itself who holds the access token (audience `mcp`, only while its connection lasts). A REST key never works at `/mcp` and an access token never works at the REST access. Each tool needs its scope twice: the SDK refuses a call without it with 403 `insufficient_scope` (so the client can ask for more), and the dispatcher checks it again. A request without a token gets 401 with `resource_metadata` and the scopes, which starts the sign-in. An application that the owner took off the list is refused (`client_not_listed`), as is a connection after the access from outside was withdrawn. An application connects a participant once: a new connection of the same application for the same participant ends the earlier one.
- **The HTTP side.** Only the installation's own origin or no Origin header (a client on a server) is let in; a page of another site gets 403, and no CORS header is sent. A POST must be JSON (415), at most 256 KiB are read (413). The answer is never cached, sets no cookie and no session header, and carries `nosniff`, a closed content policy and no referrer. Wrong tokens count per network (20 in 15 minutes, then 429 with `Retry-After`), separately from the REST access; a request without a token is never counted. During maintenance the access answers 503. The log of the server names the kind of an error only, never a token, a message or a certificate.
- **The optional client certificate check (decision 3).** In the list of allowed applications the owner can add two fields to an entry: the DNS name the application's client certificate must carry and its issuing CA certificates (one to four, PEM, at most 16 KiB), taken from the provider's documentation. Both fields are filled or both are empty; nothing provider specific is in the code. When the rule is set, every call must present a certificate that is valid now, made for client authentication, chains to exactly those CA certificates (never to the system's list of authorities) and carries that name in its subjectAltName; otherwise the call is refused with 403 and `client_cert_missing`, `client_cert_invalid` or `client_cert_name`, and the refusal is logged. The leaf is not pinned, so a provider can renew it. An application without the rule is never asked for a certificate, so other TCIs are not shut out. The check comes in addition to OAuth, never instead of it. Section 6.6 shows the reverse proxy setup.
- **The MCP test client** `tools/team-bridge-mcp-test-client.py` (Python 3.9 or newer, standard library only): a public client with PKCE that registers by its Client ID Metadata Document. Section 6.7 shows its use.

### 6.5 What 0.9.59 to 0.9.62 add, and what comes next

- **0.9.59** fixed the MCP self-test on real installations (its test web server now answers as the test installation also where `api/config.local.php` names the installation's own address). **0.9.60** gives Mara's chat and the team bridge one layout (the sidebar on the PC, tabs on the phone). **0.9.61** takes the Admin Core row out of the sidebar (it stays in Settings and in the areas tiles) and lowers the tab bar on the phone.
- **0.9.62: the last sign-in attempts.** Each step of a sign-in (the request, the connect page, the access) notes what CoreAI saw for the owner: the application's address, the callback it asked for, the MCP address it named, CoreAI's hint, the step and the result, with how often and when; the same attempt again only counts up. Whether the application is on the list is looked up when the list is shown. The list keeps the last 20 attempts, each for 7 days, at most 30 new notes per network in 15 minutes, and holds no code, no token, no state, no network address and no participant. A request is noted only while the bridge is open for an account; a wrong connection code on the connect page is not an attempt of the application. **Admin Core > Operation > Team bridge > Last sign-in attempts** shows the list as text; **ADD TO THE LIST** copies an application that is not listed yet, or a callback that was not accepted, into the form of the allowed applications (the owner still checks and saves it), and **EMPTY THE LIST** clears it.
- **0.9.62: probe.** `team-bridge-mcp-test-client.py probe` reads, without a token and without signing anybody in, what an MCP client reaches first: the 401 naming the resource metadata, TLS and the certificate, both metadata documents with S256, `iss`, CIMD and public clients, the sign-in start that sends the browser to the connect page, the connect page, the token address and `Strict-Transport-Security`. `--connect-to` opens the connections to another address while TLS still checks the installation's name. The client now also reads a refusal in plain text (the MCP library refuses a page of another site so) instead of failing on it.
- **0.9.62: the acceptance test with the MCP test client over HTTPS.** `scripts/team-bridge-acceptance-selftest.php` runs the real MCP test client against the real `/mcp`, through a TLS front with a test authority made for the run (`scripts/lib/team-bridge-tls-front.py`) and a router that answers the addresses as both nginx templates do (`scripts/lib/team-bridge-test-router.php`; the test compares the two). The client signs in through the installation's own OAuth server (the browser step in the test process, with a stand-in for the description document), runs probe and check, sends PING, reads the PONG of a synthetic REST participant and acknowledges it. Section 2 of `docs/TEAM_BRIDGE_PHASE_1B_REPORT.md` lists what this proves and what it does not.
- **0.9.62: the setup guide** `docs/TEAM_BRIDGE_SETUP.md` for the operator and the administrator, and the report `docs/TEAM_BRIDGE_PHASE_1B_REPORT.md` with the acceptance list of the work order.
- **Next:** the first real PING and PONG with the first external TCI test partner, following the setup guide; its result goes into section 3 of the report.
- **Second partner:** blocked until its interface options are verified.

### 6.6 The client certificate at the reverse proxy

TLS ends at the operator's reverse proxy, not in CoreAI. For an application with a certificate rule, that proxy must:

1. ask for a client certificate without requiring one, and without checking it itself (CoreAI checks it against the entry in Admin Core), so other applications still connect;
2. always set the header `X-CoreAI-Client-Cert` to the certificate of the TLS connection, or to nothing, overwriting whatever the client sent.

With nginx, in the `server` block that proxies to CoreAI:

```nginx
ssl_verify_client optional_no_ca;
location / {
    proxy_set_header X-CoreAI-Client-Cert $ssl_client_escaped_cert;
    # ... the existing proxy settings
}
```

CoreAI reads the header (URL-encoded PEM as nginx writes it, PEM on one line, or base64 DER) only when the request comes from a trusted proxy: `STU_TRUSTED_PROXIES` in `api/config.local.php`, a comma-separated list of networks; without it, the local networks count. Set it to the proxy's address, and keep CoreAI's own port reachable only through that proxy (by default it listens on `127.0.0.1` only). A client that reaches CoreAI past the proxy is never believed. The installer and the updater are not changed for this (Starlight-Unit-Studio/CoreAI-TCI-Interface#459).

### 6.7 The MCP test, step by step

The MCP test client runs on another machine and needs a public HTTPS address of its own for its Client ID Metadata Document and its callback; the callback page itself need not exist, since the person pastes the address the browser lands on.

0. (0.9.62) First `python3 team-bridge-mcp-test-client.py --url https://<installation> probe --report probe.json`: every line should pass before anyone signs in. Section 2 of `docs/TEAM_BRIDGE_SETUP.md` says what each failing line means.
1. Print the document: `python3 team-bridge-mcp-test-client.py document --client-id https://<host>/client.json --redirect-uri https://<host>/callback`, and publish it at exactly that `client_id` address.
2. In **Admin Core > Operation > Team bridge > Sign-in for MCP applications**, enter the document's address and the callback, and press **CHECK**, then **SAVE APPLICATIONS**. Release the access from outside if it is not released yet. (0.9.62) If the sign-in is refused, **Last sign-in attempts** below shows what CoreAI saw; section 7 of `docs/TEAM_BRIDGE_SETUP.md` explains each result.
3. On the Team bridge page, add a participant of the transport **MCP sign-in** and create a connection code for it.
4. `python3 team-bridge-mcp-test-client.py --url https://<installation> --token-file mcp.json connect --client-id https://<host>/client.json --redirect-uri https://<host>/callback`: open the printed address, enter the connection code on the connect page, connect, and paste the address the browser lands on. The client checks `state` and `iss`, exchanges the code once and writes `mcp.json` (mode 600).
5. `... --token-file mcp.json check`, then `... --token-file mcp.json run --thread <n> --report report.json` while the account answers PING with PONG on the Team bridge page and confirms it. The report holds no token and no message text.
6. For an application with a certificate rule, add `--client-cert` and `--client-key` (mode 600) to each call.

A run against a stand-in on the same machine (`--allow-http-local`) proves nothing about the real installation; the client says so in its report.

### 6.8 Still open

1. Whether the partner's hosted client accepts the CIMD registration and the authentication method of its document as expected, and calls the five tools as expected (to be seen in the first real sign-in).
2. The callback address the hosted client shows, to be compared exactly with the one entered in Admin Core.
3. Whether the partner's provider presents a client certificate, and which name and issuers it has; until that is confirmed from the provider's documentation, the rule stays empty.
4. The second partner's interface options.

## 7. Rollback

**0.9.62.** 0.9.62 has no migration and adds no table. The last sign-in attempts are one entry in the settings (`team_bridge_oauth_attempts`); rolling back to 0.9.61 leaves it unused, and its attempts end on their own after 7 days. Before a rollback, **EMPTY THE LIST** in Admin Core if nothing of it is to stay. The two files in `scripts/lib/` serve only the acceptance test and are never served by the web server. 0.9.61 and 0.9.60 change only the layout, not the bridge.

**0.9.58.** 0.9.58 has no migration and adds no table. Rolling back to 0.9.57 removes `/mcp`: it answers 404 once the web server configuration of 0.9.57 is in place again (the installer renders it from the template, `scripts/stack.sh restart` does too). Connections stay and keep their tokens, which then work nowhere. 0.9.57 cannot read a list of allowed applications in which an entry has a certificate rule: it treats the whole list as empty, so no application can sign in until the owner enters the list again. Before a rollback, empty both certificate fields of every entry in Admin Core and save, and disconnect the connections on the Team bridge page.

**0.9.57.** Migration 074 only adds three tables (connection codes, connections, their tokens). Rolling back to 0.9.56 leaves them unused: `connect.html` and `api/team_bridge_oauth.php` are gone, the discovery and `/oauth/` addresses answer 404 once the web server configuration of 0.9.56 is in place again (the installer renders it from the template, `scripts/stack.sh restart` does too), and an access token of a connection never worked on the REST endpoint. Before a rollback, disconnect the connections on the Team bridge page. The tables are deleted with their accounts in 0.9.56 too (their foreign keys cascade).

**0.9.56.** 0.9.56 has no migration. Rolling back to 0.9.55 restores the 90-day keys and **ignores the release**: every valid key of the opened account works again while the bridge is open. Before a rollback, revoke the keys on the Team bridge page or close the bridge in Admin Core. Rolling forward again needs a new release by the owner. Removing the test participant is optional; its keys can be revoked and the participant switched off.

## 8. Tests of this version

| Test | What it checks | Run here |
|---|---|---|
| `scripts/team-bridge-external-selftest.php` | The installation's address, HTTPS of a request, the setting, and on the database (rolled back): the release only after the check, kept and ended, keys refused until the release, keys of hours, the hints without names | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-test-client-selftest.py` | The client against a stand-in | Pass |
| `scripts/team-bridge-acceptance-selftest.php` | The acceptance flow with the release in Admin Core, and the test client against the real endpoint on a local web server | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-api-selftest.php`, `scripts/team-bridge-selftest.php` | Keys of hours and days, the admin save with the request passed in | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-ui-selftest.cjs` | The page and the Admin Core card in a browser: key lifetimes, the address, the release switch and the check; 0.9.57: connection codes and connections, the allowed applications, the connect page (who asks as text, the code checked first, back only to the HTTPS callback with `state` and `iss`, no sign-in cookie sent, English, phone) | Pass |
| `scripts/team-bridge-oauth-selftest.php` (0.9.57) | Offline: the addresses, both metadata documents, strict parameters, the client list, the client document, connection codes, the sealed request, the source. On the database (rolled back) with a synthetic client and a stand-in for the network: the whole sign-in to the access token and its refresh, and every refusal (plain PKCE, wrong resource, unknown client or callback, a callback only the owner's list names, used or expired codes, a code of another client, reuse, wrong verifier, bad client assertion, release off, pause, switched-off participant, disconnect, end of the connection, fewer scopes, wrong codes), the log without secrets, the deletion | Offline and on MariaDB 10.11: pass |
| `scripts/third-party-selftest.py` (0.9.57) | Every vendored file against its checksum, licences, the namespace map, no executable file, never served; 0.9.58: the MCP SDK and its dependencies, the files included at start | Pass |
| `scripts/team-bridge-mcp-selftest.php` (0.9.58) | Offline: the five tools as the REST actions, their schemas, the scopes twice, the protocol through the SDK (initialize, list, no session, 401 with the resource metadata, 403 `insufficient_scope`, a foreign origin, a batch, GET and DELETE, schema and tool errors), the client certificate check (chain, name, client authentication, expiry, no system CA, the header forms, only from a trusted proxy), the HTTP side and the routes. On the database, with the real OAuth sign-in of a synthetic client: PING, read, confirm, PONG, the same send again, a conflict, the limits, keys of the two accesses kept apart, fewer scopes, one connection per application, the certificate rule, the owner's switches, the log without message text; then the same over real HTTP through the entry with its headers, the size limit, the forwarded certificate and the 429 after wrong tokens. The test's own rows are removed afterwards | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-mcp-test-client-selftest.py` (0.9.58) | The MCP test client against a stand-in: addresses, the document, the sign-in with PKCE, `state`, `iss` and the callback, metadata that does not fit, the token file, the five tools and their hints, JSON and event streams, PING, PONG and ACK, refresh, the report, a redirect, a too large answer, and over real TLS a client certificate presented and an unknown authority refused | Pass |
| `scripts/team-bridge-acceptance-selftest.php` (0.9.58) | The new files load no other part of CoreAI | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-ui-selftest.cjs` (0.9.58) | The two certificate fields of an allowed application: both or none, the name checked as the server checks it, kept on saving again, removed when emptied | Pass |
| `scripts/team-bridge-oauth-selftest.php` (0.9.62) | The last sign-in attempts: each step and result noted with the application, its callback and the named address; nothing noted while the bridge is open for nobody; no code, token, state, network address or participant in the list; at most 20, each for 7 days, at most 30 new per network in 15 minutes; emptied only by the owner, with an entry in the admin log | Offline and on MariaDB 10.11: pass |
| `scripts/team-bridge-ui-selftest.cjs` (0.9.62) | The last sign-in attempts in Admin Core: newest first, as text, the times in UTC, ADD TO THE LIST only for an application not listed or a callback not accepted, copied into the form without saving, EMPTY THE LIST, English | Pass |
| `scripts/team-bridge-mcp-test-client-selftest.py` (0.9.62) | probe against a stand-in (each line, no token sent, exactly the expected addresses in order, nothing signed in, each deviation noticed, the report with mode 600 and never overwritten); over real TLS the warning without `Strict-Transport-Security` and `--connect-to` with the installation's name still checked; a refusal in plain text read as a refusal | Pass |
| `scripts/team-bridge-acceptance-selftest.php` (0.9.62) | Offline: the router answers the addresses as both nginx templates, and both templates send the same addresses to PHP. On the database: the MCP test client over HTTPS through the TLS front and the router: the owner's application list, a connection code, the sign-in through the installation's own OAuth server, probe, check, PING, the PONG of a REST participant as a reply, both receipts, the report without a token, the owner's attempts, no other table and no other setting changed | Offline and on MariaDB 10.11: pass |

Still pending: the external test (section 4), a sign-in and the five tools by a real MCP client, the first real external TCI, a client certificate of a real provider, a fresh install on a real server. The acceptance test with the MCP test client over HTTPS runs on one machine with a test authority; it shows that the parts work together, not that the real installation can be reached from outside.
