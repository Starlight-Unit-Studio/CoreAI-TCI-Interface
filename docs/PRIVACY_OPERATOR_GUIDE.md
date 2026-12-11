# Deployment-specific privacy notice

This is an operator implementation guide, not a legal notice for any live deployment or a claim of GDPR compliance.

## Who is responsible?

CoreAI is self-hostable software. The operator must identify the controller and any processors based on the actual deployment and roles. Starlight Unit Studios is not automatically the controller of an independently operated instance. Do not copy the studio's address into third-party installations.

## Publishing the actual notice

Before admitting external users or guests, complete the inventory below and publish the reviewed notice. Define the two public **plain-text** constants STU_PRIVACY_NOTICE_DE and STU_PRIVACY_NOTICE_EN in the existing local api/config.local.php. They are intentionally public text, not a place for API keys, internal paths, user records or contracts. The privacy endpoint renders only these values; no separate database or session is required. The login and settings pages link to it. A missing notice is explicitly marked as missing, not as a valid notice. Existing account and guest controls remain unchanged; an operator must not interpret a missing notice as permission to collect data.

Both languages need real deployment information. The local configuration is not committed to Git. Check the actual notice before registration and guest chat after every update and test mobile access and both Nginx installation modes.

## Article 13/14 inventory (complete before publication)

Record the controller name and postal and electronic contact details, representative and DPO where applicable, the applicable supervisory authority, purposes, legal bases, legitimate interests, recipients or recipient categories, retention periods or meaningful criteria, transfer destination and safeguards, data sources where collected indirectly, required versus optional provision and consequences of not providing it, and applicable automated decision-making information. Evaluate each purpose separately. A free service can still process data under Art. 6(1)(b), (c), (f), or (a), where the corresponding conditions actually hold. Do not use blanket consent or assume that a checkbox makes every processing operation lawful. Assess Art. 9 and Art. 10 separately where relevant.

| Processing path | Source / matters to verify on the installation |
| --- | --- |
| Hosting and security | Actual hosting, web and application logs, IP address, login failures, rate limits, email verification, 2FA, security and audit records; role access, recipients, retention. |
| Accounts and guests | Display name, account address, password hashes, sessions, guest marker and network quotas; actual guest cleanup, self-deletion/request path, account-export completeness. api/guest_access.php includes a 30-day guest-device marker; its duration is not the lifetime of the guest's server data. |
| Chats and memory | Messages, revisions, responses, feedback, memory summary, RAG knowledge and project files/sources/history; purpose, optional settings, retrieval scope, deletion and storage. |
| Media and tools | Uploads, generated files, photos, references, audio/voice, research and sandbox outputs; verify temporary and persistent files, who can access them and any external transmission. |
| Code workspaces | Lasting work environments under `var/ember_py/envs` and their `ember-env-*` containers: project files, installed packages, build output, home folder and shell history. The Python worker removes them after a project, chat or account deletion and after the configured idle days, and keeps a failed removal for a later attempt; check the worker log and `--env-orphans` for leftovers. Backups and host snapshots are outside this removal. |
| Inference | Local model endpoint versus enabled cloud/external model APIs, exact operator-selected service, data actually transmitted, processor/controller roles, retention, training policy and transfer mechanisms. api/model_provider.php and actual model/worker configuration. |
| Search and browser | Configured SearXNG engines, optional Tavily/Ollama web search, Wikipedia, weather and target websites, search words, browser images/frames, inputs, cookies/local storage, saved sessions, files a person attached to a **Do it in the browser** task and confirmed for upload to a website (they then leave the host for that website), and retention. A locally hosted metasearch engine may still forward queries to outside engines. |
| Password managers | Bitwarden/Vaultwarden and 1Password connections where configured; distinguish external services, credentials in transit, sealed session/connection material, revocation and deletion. No assumption that the remote provider is operated by the studio. |
| Notifications | Mail and web push providers where enabled, device endpoint, delivery preferences, security and task messages, retention. Separate voluntary notifications from necessary security communication. |
| Storage and recovery | Databases, local files, generated artifact retention, cache, backups, audit records, deletion/restore and export. Distinguish file data from metadata; do not call a pseudonymous hash anonymous without evidence. |

The default values in source are not verified retention periods for a live installation. A local configuration override, external provider, reverse proxy, backup or worker may change the result. Inspect all enabled components and processors. Do not promise that data is never transferred, stored or used for training by another provider unless supported by evidence and applicable contracts.

## Access and erasure in the source

What the source does is listed here so the notice can describe it; verify it on the live installation, including every backup and processor.

| Topic | Behaviour in the source |
|---|---|
| Data map | `api/account_data_map.php` lists every database table with the columns that name an account, the place in the export and the deletion rule: removed with the account, removed by a foreign key, removed with the chats, removed explicitly, kept without the link to the account, kept as a record, expiring by itself, or holding nothing about a person. `scripts/account-data-map-selftest.php` fails when a table or an account column is missing, and on a test database copies and deletes a full account (rolled back). |
| Export (Art. 15, Art. 20 where applicable) | **Settings > Data controls > Export data** builds one JSON file (format version 2) from every table that holds account data. Secrets (password and code hashes, tokens, two-factor and passkey keys, PIN, push keys, cookies, password manager secrets, typed browser values) and the Core's internal thinking are never included; a `not_included` list names each omission and where the files are (Settings > Storage, the project ZIP). The account's administration log appears with "you" or "an administrator", without naming the administrator. |
| Deletion (Art. 17) | An owner or admin deletes another eligible account in Admin Core. A signed-in password account can request its own deletion in Settings > Data controls, with its current password and a typed word. Owner and system accounts stay protected; guests and passwordless accounts need an operator-assisted path. Running work blocks the deletion until it ends. One database transaction removes the account data and records a durable file-erasure intent. The Python worker removes the captured files and the work environments using separate queues after commit. A minimal account number and internal storage references remain until physical cleanup is confirmed; failures retry and a restored account blocks the request for operator review. Missing migration 070 refuses account deletion. Account removal is not a claim of immediate physical erasure. Rows of other accounts that only name it as the one who acted keep their content without that link; global memories it added stay without it. |
| Kept after deletion | Administration log entries about the account: action, time and numbers, without user name, e-mail, display name, device or network address; the deletion entry holds the account number, its role and how much was removed. Shared groups the account founded stay without the link to it. Decide and publish how long the administration log is kept; the source has no automatic retention for it. |
| Pseudonymous counters | Abuse counters store an HMAC-SHA256 (server secret) of a network or account; whoever holds the secret can test a known address against them, so treat them as pseudonymous personal data. They expire with their time window. |
| Not reached | Backups, host snapshots, web server and proxy logs, mail provider copies, external Core or search providers, files a person already downloaded or sent to a website. Your own retention rules apply to them. |
| Guest retention | Admin Core offers 7, 14, 30 (default), 90 days after the last authenticated activity, or no automatic expiry. The device-marker cookie has its separate 30-day lifetime. Migration 069 initializes the new Unix activity timestamp from existing sign-in, chat-counter and account dates; future sign-ins and authenticated requests record activity. Cleanup is opportunistic after a response: one round per five minutes of authenticated site use, up to ten candidates, current account excluded, eligibility rechecked under the account row lock. Busy accounts are skipped and revisited using a rotating cursor. There is no cleanup when the site has no authenticated traffic, and a backlog delays it. Publish and operate a policy suitable for the deployment rather than promising a hard wall-clock deletion deadline. |
| Remaining operational duties | Publish how a person requests erasure when self-service is unavailable. Establish audit-log and backup retention, test restore-and-erasure handling, and monitor filesystem removal failures. File erasure is retried from its committed intent. Both preflights report failed requests and the worker logs aggregate error categories without paths. Existing pre-070 orphan files and copies outside the captured stores require a separate reviewed process. A committed row deletion alone does not prove that every stored copy has been removed. See ACCOUNT_ERASURE_OPERATIONS.md for restore and request handling. |

## Terminal-device access

Inventory cookies, local/session storage, PWA/service-worker storage and browser/session persistence. Explain each purpose and duration, and evaluate whether each operation is strictly necessary to provide the service expressly requested under section 25(2) TDDDG; otherwise obtain any required prior consent under section 25(1). A privacy notice is not itself consent. Do not introduce tracking or a blanket consent banner merely because the software is free.

## Rights and operational duties

Explain access, rectification, erasure, restriction, portability where applicable, withdrawal of consent where applicable, complaints, and the separately highlighted right to object to processing under Art. 6(1)(e) or (f) under Art. 21. Provide an actual contact and process for exercising rights. Verify Art. 22 where applicable, special-category processing, DPIA requirements, security and breach handling, processor contracts, records of processing, and international transfers. Use issue #453 for technical verification. Keep internal records and agreements out of the public repository.

Legal references:
- https://eur-lex.europa.eu/eli/reg/2016/679/oj
- https://www.gesetze-im-internet.de/ttdsg/__25.html
