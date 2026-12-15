# What CoreAI stores on visitors' devices

This is the complete list of cookies and browser storage that the CoreAI interface itself writes on a visitor's device, for the privacy notice and the assessment under section 25 TDDDG. It describes the source, not a particular installation: an operator who adds a reverse proxy, analytics, a content delivery network or other scripts must add what those store. Whether each entry is strictly necessary for a service the person expressly asked for (section 25(2) TDDDG) or needs consent (section 25(1)) is the operator's assessment; the column "Set when" says what has to happen first.

`scripts/device-storage-selftest.cjs` compares this table with the source: a new cookie or storage key without a row, or a row nothing writes any more, fails the test, and both preflights and strict CI run it.

CoreAI sets no third-party cookies, embeds no tracking or analytics and loads no scripts or fonts from other servers. It uses no session storage and no Cache Storage. Nothing below is shared with another website.

One request does leave the visitor's browser for other websites: while Mara researches, the work timeline shows the icon (`/favicon.ico`) of each website she found or opened, and the visitor's browser loads it directly from that website. The website then sees the visitor's network address, browser and the time, and for the icon of the current website also the address of this installation. It stores nothing on the device through CoreAI, but the operator's notice has to cover this transfer.

| Name | Kind | Set when | Content | Kept until | Leaves the device |
|---|---|---|---|---|---|
| `EMBERCOREUISESSID` | Cookie: HttpOnly, SameSite=Lax, Secure over HTTPS. The name can be changed with `COREUI_SESSION_NAME`. | A page of the interface first asks the server for the sign-in state, which the sign-in page also does. | A random session identifier. The sign-in state itself stays on the server. | The browser is closed. Signing out ends it earlier; the server also ends a sign-in when it expires. | Sent with every request to this installation only. |
| `coreui_guest_device` | Cookie: HttpOnly, SameSite=Lax, Secure over HTTPS. | The person starts or resumes a guest session. | A random device marker (64 hexadecimal characters) that leads back to the same guest account, its allowance and a possible ban, without a new sign-up check. | 30 days after the last guest start. | Sent with every request to this installation only. |
| `emberCoreUI.preferences.v1` | Local storage | The person changes an appearance or input setting in Settings. | Display choices: colour scheme, look, interface language, colours, font sizes, motion, send key and similar. | Changed, reset in Settings, or the site data is cleared. | No |
| `emberCoreUI.activeSession.<account number>` | Local storage | A chat is opened. | The number of the chat that account last had open on this device. The account number is part of the name in plain text. | The site data is cleared. Deleting the own account in this browser removes it. | No |
| `coreai.insights.open` | Local storage | The person opens or closes an info box (Core, context, tools, project). | Which info boxes are open. | Changed or the site data is cleared. | No |
| `coreai.push.enabled` | Local storage | The person switches on push notifications in this browser. | The value 1. | Push is switched off in this browser or the site data is cleared. | No |
| `coreai.pet.dock.position.v1` | Local storage | The person moves the pet on the screen. | Its position. | Changed or the site data is cleared. | No |
| `coreai:expert-settings:v1` | Local storage | The person shows or hides the expert settings. | On or off. | Changed or the site data is cleared. | No |
| `coreai.shortcuts.v1` | Local storage | The person changes a keyboard shortcut. | The chosen shortcuts. | Changed or the site data is cleared. | No |
| `coreui:sidebar:folds:v1` | Local storage | The person folds or unfolds a section of the sidebar. | Which sections are folded. | Changed or the site data is cleared. | No |
| `coreai-storage-layout` | Local storage | The person switches between list and grid in Settings > Storage. | List or grid. | Changed or the site data is cleared. | No |
| `coreai-recordings` | IndexedDB | The person records a Stimmsequenz or a dictation with the microphone. | The last 20 recordings per account: audio, length, transcript (up to 4000 characters) and state. They are filed under a short SHA-256 value of the account number without a secret; anyone holding the device can find the number by trying numbers, so this is not anonymous. | The person deletes them in Settings > Voice, a newer recording replaces the oldest, the site data is cleared, or the own account is deleted in this browser. | This local copy is never uploaded. What the person records reaches this installation separately, to be transcribed or sent as a message. |
| `sw.js` | Service worker for the installation's address | The person switches on push notifications and allows them when the browser asks. | A small script that shows notifications. It keeps no pages or data. | The site data is cleared. Switching push off leaves it registered without a subscription. | No |
| `push subscription` | Push subscription of the browser | The same moment as `sw.js`. | An address at the browser maker's push service and the keys to encrypt messages for it. | Push is switched off in this browser or the browser drops it. | The address and keys go to this installation, which keeps them for the account and removes them with it. Messages can contain the start of Mara's answer; they travel encrypted (RFC 8291) through the browser maker's push service, which sees the address, the time and the size, not the text. |

## Not listed above

- **Passkeys** are created by the browser or a security key when the person adds one in Settings > Security. They are kept by the browser or the key, not by CoreAI's storage, and CoreAI receives only their public part.
- **The browser's own cache** of the interface's files, passwords the browser offers to save and the browser's history are managed by the browser and its settings.
- **Mara's browser** (the work browser on the server) keeps its saved sign-ins on the server, not on the visitor's device.

## Deleting an account

Deleting the own account in Settings > Data controls removes, in the browser where it happens, that account's recordings and its last-chat entry before the sign-in page opens. Display settings of the device stay, because they belong to the device and may be shared with other accounts on it. A deletion by an administrator, a guest expiry or a deletion from another device cannot reach this browser: what it keeps stays until the person clears it or the site data is cleared.
