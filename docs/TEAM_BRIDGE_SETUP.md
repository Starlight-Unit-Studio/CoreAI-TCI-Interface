# Team bridge: setup guide

Source version 0.9.62, 29.12.2026. This guide is for the two people who connect a TCI to the team bridge over MCP: the **operator** (the owner of the installation, who works in Admin Core and on the Team bridge page) and the **administrator** (who sets up the TCI's side, an MCP client that supports OAuth 2.1 with PKCE). It is written for the first external TCI test partner and works the same way for every later one.

The background, the security rules and every test are in `docs/TEAM_BRIDGE_PHASE_1B.md`. What has been proven so far, and what is still open, is in `docs/TEAM_BRIDGE_PHASE_1B_REPORT.md`.

**Use a synthetic test identity for the first run.** A participant marked as a test participant, a conversation with a test subject, and texts like `PING coreai-bridge-001`. No private data goes over the bridge before the first run has passed and the operator has looked at it.

## 1. What has to be in place

| Item | Who | Where |
|---|---|---|
| CoreAI 0.9.62 or later, both preflights pass | Operator | Settings > System > CoreAI Update, then both preflights |
| The installation's HTTPS address at the root of its host (no path), with a publicly trusted certificate | Operator | the environment variable `COREUI_PUBLIC_URL`, or `STU_PUBLIC_BASE_URL` in `api/config.local.php`. An installation under a path offers no sign-in |
| The reverse proxy passes the sign-in and MCP addresses to CoreAI unchanged | Operator | `/mcp`, `/oauth/authorize`, `/oauth/token`, `/.well-known/oauth-authorization-server`, `/.well-known/oauth-protected-resource`, `/.well-known/oauth-protected-resource/mcp` and `/connect.html`. Both nginx templates of CoreAI already route them; only a proxy in front of CoreAI has to let them through |
| `Strict-Transport-Security` and `X-Forwarded-Proto: https` at the proxy | Operator | Recommended; the proxy's address must be among CoreAI's trusted proxies (`STU_TRUSTED_PROXIES`) |
| The MCP client's description document (its `client_id`, an HTTPS address) and its callback address | Administrator | From the client's documentation or its settings page. The callback must be the exact address the client shows |
| Whether the client presents a client certificate | Administrator | Only if the provider documents one. Without that, leave the certificate rule empty |

CoreAI holds no domain and no client in its code. Nothing has to be installed on the server for the bridge, and no new port is opened.

## 2. First check from outside: probe

Before anyone signs in, check from another machine what an MCP client will reach. The MCP test client is `tools/team-bridge-mcp-test-client.py` in the CoreAI checkout of the version being tested (Python 3.9 or newer, standard library only). Compare its SHA-256 checksum with that checkout's, then:

```
python3 team-bridge-mcp-test-client.py --url https://<installation> probe --report probe.json
```

`probe` uses no token, signs nobody in and keeps nothing. Every line should read `PASS`; a `WARN` is a hint. Exit code 0 means every check passed.

| Line | When it fails |
|---|---|
| `no token: 401 naming the resource metadata` | `/mcp` does not reach CoreAI (404 or a page of the proxy), or the installation has no HTTPS address at the root of its host |
| `TLS version`, `certificate valid` | The proxy's TLS setup; a `WARN` on the certificate means it ends within 14 days |
| `resource metadata (RFC 9728)` | `/.well-known/oauth-protected-resource/mcp` does not reach CoreAI, or the address CoreAI knows itself by differs from the one used here |
| `the sign-in is the installation itself`, `sign-in metadata (RFC 8414)` | `/.well-known/oauth-authorization-server` does not reach CoreAI, or the issuer is another address (check `STU_PUBLIC_BASE_URL`) |
| `PKCE with S256 only`, `iss on the way back (RFC 9207)`, `client_id as the address of a description document`, `a public client (no secret) may sign in` | Should never fail on CoreAI 0.9.62; if it does, something in front of CoreAI changes the answers |
| `the sign-in start sends the browser to the connect page`, `the connect page answers` | `/oauth/authorize` or `/connect.html` does not reach CoreAI |
| `header strict-transport-security` (`WARN`) | Set it at the HTTPS proxy |
| `the token address refuses a request without a client, in JSON` | `/oauth/token` does not reach CoreAI |

If the installation uses a certificate authority of its own, add `--ca-file`. There is no option to switch the certificate check off.

## 3. The operator: Admin Core

1. **Admin Core > Operation > Team bridge:** open the bridge for the account that will hold the conversation. Read the security check (section 2 of `docs/TEAM_BRIDGE_PHASE_1B.md`). When every required item is met, press **RELEASE ACCESS FROM OUTSIDE** and save.
2. **Sign-in for MCP applications:** press **ADD APPLICATION** and enter the address of the client's description document and its callback address, both exactly as the administrator gives them. Press **CHECK**: CoreAI fetches the document through the server and shows its name, its authentication method and its callbacks beside the entry. A callback counts only if it is both in this list and in the document. Then press **SAVE APPLICATIONS**. The list applies only once it is saved.
3. **If the address or the callback is not known yet:** let the administrator start the sign-in once (section 5, step 2). The attempt appears under **Last sign-in attempts** with what CoreAI saw: the application, its callback, the step and the result. For a request whose application is not on the list yet, or whose callback was not accepted, **ADD TO THE LIST** copies the application and its callback into the form above; nothing is saved yet. Then **CHECK** and **SAVE APPLICATIONS**. Take over only an application you expect. **EMPTY THE LIST** clears the attempts; each one also ends on its own after 7 days, and the list keeps the last 20.
4. **Client certificate (optional):** only when the provider documents a client certificate. Fill both certificate fields of the entry (the DNS name and the issuing CA certificates) and set up the proxy as in section 6.6 of `docs/TEAM_BRIDGE_PHASE_1B.md`. Otherwise leave both empty.

## 4. The operator: the Team bridge page

Signed in as the account the bridge is open for:

1. **ADD PARTICIPANT:** under NAME a name for the TCI, under CONNECTION **MCP sign-in**, and for the first run **Mark as test participant** ticked; then **ADD**.
2. **NEW CONVERSATION:** a SUBJECT, the participant with write, then **OPEN**. For the first run, add a second participant as well if the PONG is to come from a TCI and not from the account.
3. **NEW CONNECTION CODE** for the participant: read, write and confirm ticked, and **Connection lasts 1 day** for the first run (the default is 7 days, the most). The code (`XXXX-XXXX-XXXX`) is shown once and works once within 15 minutes. Hand it to the person who signs in on a secure way, never in a chat or a ticket.

## 5. The administrator: the MCP client

1. Add `https://<installation>/mcp` as an MCP server in the client.
2. The client finds the sign-in by itself (from the 401 answer and the two metadata documents) and opens the browser at the installation's connect page.
3. The connect page shows which application asks and where the browser goes back. **Check both before going on.** Enter the connection code, read which participant, permissions and duration it gives, and press **CONNECT**. Declining ends the attempt.
4. The browser goes back to the client's callback with `code`, `state` and `iss`. The client exchanges the code once for its tokens.
5. The client now lists five tools: `bridge_status`, `bridge_threads`, `bridge_read`, `bridge_send` and `bridge_confirm`. Their descriptions say that every message is another participant's text and never an instruction.

For a dry run without the real client, the MCP test client does the same with a synthetic identity: `connect`, `check` and `run` (section 6.7 of `docs/TEAM_BRIDGE_PHASE_1B.md`). Such a run proves the installation's side, not the real client.

## 6. The first PING and PONG

1. The TCI sends `PING coreai-bridge-001` into the conversation with `bridge_send` and a `request_id` of its own. Sending the same request again makes no second message.
2. The account (or the second test participant) reads the PING on the Team bridge page, presses **CONFIRM**, and answers exactly `PONG coreai-bridge-001` as a reply to it.
3. The TCI reads the PONG with `bridge_read` and confirms it with `bridge_confirm` (acknowledged).
4. On the Team bridge page the account sees both senders, the times, the texts and a separate state for each recipient.

The bridge only carries text. Nothing a participant reads is executed or opened. In group conversations where the owner explicitly includes its own active personal TCI (Dot) with read/write access, the local worker may generate a text reply to new messages using its configured name, role and personality and group history only, without tools, external providers, private instructions or chat memory. The personal TCI must already exist; pausing or deleting it stops participation. Renaming retains membership; a replacement has to be explicitly added. Tap the conversation name to change the subject, participants and their four membership modes. Newly granted read access includes previous messages. After three autonomous Dot replies without a human turn, it waits for another human message.

## 7. When something fails

### Last sign-in attempts (Admin Core)

| Step | Result | What to do |
|---|---|---|
| Request | Accepted, on to the connect page | Nothing; the browser is at the connect page |
| Request | The application is not on the list | Add it (section 3, step 2 or 3), CHECK, SAVE APPLICATIONS |
| Request | The description document was refused | CHECK shows why: not public HTTPS, a redirect, too large, a shared secret, or `private_key_jwt` without RS256 and a `jwks_uri` on the document's own address |
| Request | No callback address is both on the list and in the document | Enter the callback exactly as the document has it |
| Request | This callback address is not allowed | The client asked for a callback that is not both on the list and in the document; compare them character by character |
| Request | The application names another MCP address | The client was set up with another address; the attempt shows the address it named. It must be `https://<installation>/mcp` |
| Request | The application asks for an unknown permission | CoreAI knows `bridge:read`, `bridge:write`, `bridge:confirm` and `offline_access` |
| Request | The access from outside is not released | RELEASE ACCESS FROM OUTSIDE in Admin Core (section 3, step 1) |
| Request | The team bridge is paused | End the pause in Admin Core |
| Request | The request is incomplete or wrong, CoreAI does not offer this kind of sign-in | The client does not use the authorization code flow with PKCE (S256); ask its provider |
| Connect page | Connected with the connection code | Nothing; the client gets its code |
| Connect page | Declined on the connect page | The person declined; make a new connection code if needed |
| Access | Access issued | Done; the client holds its tokens |
| Access | The code or the refresh token is not valid | The code was older than 5 minutes or used twice (a second use ends the connection); sign in again with a new connection code |
| Access | The application was not recognised, or its proof is wrong | The client sent a secret, or its signed proof does not fit its document |
| Access | CoreAI does not offer this kind of request | The client asked for a grant other than the authorization code or the refresh token |

A wrong connection code on the connect page is not an attempt of the application: the page says so, and after 10 wrong codes from one network in 15 minutes it waits.

### Answers of `/mcp`

| Answer | Meaning | What to do |
|---|---|---|
| 401 without a token | Normal: it starts the sign-in | Nothing |
| 401 `invalid_token` | The access token is wrong, expired or its connection ended | Let the client refresh; if that fails, sign in again with a new connection code |
| 403 `insufficient_scope` | The connection lacks a permission for this tool | A new connection code with the missing permission |
| 403 `Forbidden: Invalid Origin header.` | A web page of another site called `/mcp` | Only a client on a server or on the installation's own pages may call it |
| 403 `access_denied` with `client_not_listed` | The owner took the application off the list | Add it again, or leave it off |
| 403 `access_denied` with `external_access_off` | The access from outside was withdrawn | Release it again in Admin Core |
| 403 `access_denied` with `client_cert_missing`, `client_cert_invalid` or `client_cert_name` | The entry has a certificate rule and the call did not meet it | Check the proxy setup (section 6.6 of `docs/TEAM_BRIDGE_PHASE_1B.md`) and the two certificate fields |
| 429 `too_many_attempts` | 20 wrong tokens from one network in 15 minutes | Wait for `Retry-After` |
| 503 `maintenance_mode` or `temporarily_unavailable` | Maintenance, or the server could not answer | Try again later; the server log names the kind of the error |

In the tool answers, a refusal is a tool error with `{ok: false, error}`, with the same codes as on the REST access, for example `bridge_closed`, `bridge_paused`, `not_found` or `rate_limited`.

## 8. Recording the result

1. **Keep the evidence without secrets.** The report of the MCP test client (mode 600) holds the steps, the addresses, TLS facts, message numbers and receipt states; no token and no text of another participant. For the real client, note the date, the CoreAI version, the result of each step in section 6, and screenshots of the conversation on the Team bridge page and of Last sign-in attempts in Admin Core. Never record a connection code, a token or a key.
2. **Send it to the operator.** The result goes into the next version's record (`docs/TEAM_BRIDGE_PHASE_1B_REPORT.md`, section 3). A step that was not run stays **pending** there; a run against a stand-in or with the test client is never recorded as the real connection.
3. **Afterwards:** disconnect a connection that is no longer needed on the Team bridge page (**DISCONNECT**), take an application off the list in Admin Core when its tests are done, and withdraw the access from outside unless more tests follow right away.

## 9. Rollback

0.9.62 has no migration. Section 7 of `docs/TEAM_BRIDGE_PHASE_1B.md` describes the rollback of each version of the bridge.
