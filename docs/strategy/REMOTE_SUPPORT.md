# Remote support (decision D7)

DMS orchestrates remote support; it does not ship a remote-control tool. Customers install the tool themselves and add it as a connector in **Settings > Integrations** (category "remote"). Costs nothing: no paid subscription anywhere.

| Tool | Licence | What DMS does | Method keys |
|---|---|---|---|
| MeshCentral | Apache-2.0 | lists devices, creates a time-limited share link to one device and one protocol, optional agent install link | `desktop`, `terminal`, `files` |
| Apache Guacamole | Apache-2.0 | creates/updates a connection for the device, a temporary one-connection user, returns a client link | `rdp`, `ssh`, `vnc` |
| RustDesk (bring your own server) | AGPL-3.0 | stores the customer's server/key and the device's RustDesk ID, shows instructions. No RustDesk code or binary, no network call | `rustdesk` |

Licence rules kept: nothing of RustDesk is bundled (AGPL); no guacd binary is redistributed (guacd's VNC plugin links GPL libvncclient, research 08); the customer installs MeshCentral and Guacamole.

Native WebRTC remote control stays a later phase; it would be a new `RemoteProvider` connector with no change to the flow below.

## Principles

- **A person decides, every time.** Only a signed-in person in the console can request, approve or open a session. `RemoteActor` has a `source`; anything but `console` (AI, automation, API token) is refused with `person_required` and an audit row `remote.session.refused_automation`. There is no API route for remote sessions, `remote_consent_request` is refused by the generic job endpoint (`JobAdminController`) and by `ProtectionJobGuard` (remediation / autonomy). This is the reserved AI guardrail.
- **Reason is required** (5 to 500 characters) and is shown to the person at the PC and kept in the audit log.
- **Consent by policy, silence is never consent.**
- **Links are credentials.** They are created at the moment the technician clicks "Open session", are never stored in the database, audit log or outbox, are sent with `Referrer-Policy: no-referrer` and `Cache-Control: no-store`, and expire (rule's "minutes allowed", default 60).
- **Honest limits.** DMS can only report start and end of a session as far as it opened and ended it; it cannot see inside MeshCentral or Guacamole. RustDesk access cannot be time-limited by DMS.

## Flow

1. Device page > "Remote support": choose method (only methods of tools that are enabled and where the device has a confirmed link), write a reason.
2. `RemoteSessionService::request`: checks `remote.start`, reason, link (must be `confirmed`), one open session per device, and the effective rule.
3. If the rule requires approval: status `awaiting_approval`; the requesting technician, when they hold `remote.unattended`, confirms with their own password on the request form and the session is approved at once; otherwise someone with `remote.unattended` approves or declines it (asking for their password; the requester may approve). Audit: `remote.session.request.confirmed|denied`, `remote.session.approve.confirmed|denied`, `remote.session.approved`. An `approval.requested` event is published to the outbox.
4. Consent by rule:
   - `consent_required` (default, also when no rule exists): agent job `remote_consent_request` (mode `consent`), status `awaiting_consent`. Answer yes opens the gate; no, no answer in time, nobody signed in, or failure decline the session with a plain note.
   - `notify_only`: the same job with mode `notify` (information box, no wait); the session is ready at once.
   - `unattended_allowed`: no job; only technicians holding `remote.unattended` get this, everybody else is still asked (`consent_required`).
5. "Open session" (`connect`): only the requester, `ready` or `active` sessions. The connector issues the link. Audit `remote.session.started`; first time only, outbox event `remote.session_started` (route it in Settings > Integrations > Notification routing).
6. End: technician ("End session"), the expiry sweep (`dms:remote:sweep`, every 2 minutes) or cancel. The connector removes what it created (Guacamole temporary user and open connections; failures are retried by the sweep). Audit `remote.session.ended`.

Rules (`remote_policies`): per device group plus one default. With several groups the strictest mode, any approval requirement and the shortest time win. Edited on **Remote support > Rules per group** (needs `settings.manage`).

## Permissions

| Permission | Allows |
|---|---|
| `remote.view` | history, links, rules page, the card on the device page |
| `remote.start` | request/open/end/cancel attended sessions, set and confirm links |
| `remote.unattended` | open sessions the rule allows without asking; approve or decline requests |
| `settings.manage` (existing) | connectors and group rules |

All three are granted to the `super-admin` role by the migration; give others through roles.

## Device to remote-tool mapping

Table `remote_device_links` (one row per device and provider; `suggested` or `confirmed`). The old `devices.meshcentral_device_id` column is kept: it is written when a MeshCentral link is confirmed and still searched by the device list. Nothing is migrated destructively.

Automatic matching (MeshCentral): by MAC address (adapters from DMS inventory), serial number, then host name (short name, case-insensitive). Matches are only **suggestions**. A person confirms them on **Remote support > Computer links**. A remote entry that matches more than one DMS device is skipped (set it by hand). Guacamole links hold the address (and optional port) the Guacamole server uses to reach the PC; RustDesk links hold the RustDesk ID.

## Agent: `remote_consent_request`

`agent/src/Dms.Agent.Core/Remote/RemoteConsentHandler.cs`; one line in `JobProcessor` registers the handler.

- A SYSTEM service cannot show UI on a user's desktop directly. The safe, simple way is `WTSSendMessage` into the user's session (no extra process, no token duplication): `MB_YESNO | MB_ICONQUESTION | MB_TOPMOST`, `wait = true`, with a timeout (default 60 s, 10 to 300). The same Win32 call the agent already uses for `notify_users`.
- Target: the Active session with a signed-in user (then a Connected one). Disconnected or services sessions cannot show a box. No such session: result `no_user`.
- Result (job succeeds when the question was handled): `{"consent": "granted|denied|timeout|no_user|notified|failed", "session_user": "DOMAIN\\name", "answered_at": ...}`.
- Spoofing: technician and reason are quoted, control, format (bidirectional override) and quote characters are removed, length is capped, so they cannot imitate the question text.
- Limits: a message box is plain. It cannot show a logo or a "who is asking" proof beyond the text, and a user with the box in a different Windows session (fast user switching) is asked in the Active one only.

## Connectors: calls DMS makes

MeshCentral (control WebSocket `wss://server/control.ashx`, the channel `meshctrl` uses; `app/Integrations/Connectors/MeshCentralConnector.php`):
`nodes`, `meshes`, `createDeviceShareLink` (`nodeid`, `p` 1 terminal / 2 desktop / 3 files, `start`, `end`, `viewOnly`), `createInviteLink` (`flags` 2 = agent). Sign-in: login key (`node meshcentral --logintokenkey`; DMS builds the AES-256-GCM `auth` cookie the way MeshCentral's `encodeCookie` does) or user and password (`x-meshauth` header; not for MFA accounts). A returned link is only accepted when it is `https` on the configured host and port.

Guacamole (REST, `GuacamoleConnector.php`): `POST /api/tokens`, `POST|PUT /api/session/data/{source}/connections`, `POST /users`, `PATCH /users/{u}/permissions` (READ on that connection only), `GET|PATCH /activeConnections`, `DELETE /users/{u}`, `DELETE /api/tokens/{t}`. The technician gets the temporary user's token, never the service account's.

RustDesk: no network calls. Health only checks that an ID server is set.

All HTTP goes through `SafeUrl` (https only, SSRF guard, resolved address pinned, no redirects). Secrets (login key, passwords, RustDesk key) are `x-secret`: encrypted at rest, write-only, scrubbed from errors.

## Setup guide (customer side)

MeshCentral
1. Install MeshCentral (Node.js; see meshcentral.com docs) on a server with a trusted HTTPS certificate. Create a device group per lab, install the MeshCentral agent on the PCs (MeshCentral's own installer or its agent invite link). DMS does not distribute the agent.
2. Create a dedicated MeshCentral user with rights on those device groups (not a full administrator if you can avoid it).
3. On the MeshCentral server run `node meshcentral --logintokenkey` and keep the hex output.
4. In DMS: Settings > Integrations > MeshCentral: address, account name, sign-in "login key", paste the key, enable, press Test.
5. Remote support > Computer links > "Match MeshCentral devices", confirm the suggestions (or paste the `node//...` id on the device page).
6. Optionally set a rule per group; with no rule DMS asks the person at the PC.

Guacamole
1. Install Guacamole (guacd + web app, distro packages or containers) yourself, enable HTTPS, enable an authentication back end (database) and create a service account that may administer connections and users.
2. In DMS: Settings > Integrations > Guacamole: address (with `/guacamole`), account, password, data source if the account has several, RDP security mode. Enable and Test.
3. On each device page set the address Guacamole should use (name or IP) and save the link.
4. The computer's own user name and password are typed in the Guacamole session; DMS does not store them.

RustDesk (optional)
1. Run your own hbbs/hbbr. Add the connector (ID server, optional relay, public key). Enter each PC's RustDesk ID on its device page. DMS shows technicians what to enter; the person at the PC accepts inside RustDesk.

## What must be verified against real servers (not possible here)

The unit tests use fakes; nothing here has talked to a real MeshCentral or Guacamole.

1. MeshCentral: the exact `auth` cookie layout (`iv | tag | ciphertext`, `+`/`/` replaced by `@`/`$`, AES key = first 32 bytes of the login key, fields `userid`, `domainid`, `time`) and that the account name format `user/<domain>/<name>` is accepted on your version; the WebSocket handshake and framing of `WebSocketMeshControl` (TLS verification, self-signed CA); `nodes` fields (`conn`, `name`, `host`, and whether `mac`/`serial` appear at all: if not, only host name matching works); `createDeviceShareLink` parameter names (`p`, `start`, `end`, `viewOnly`, `consent`) and the response field `url`; `createInviteLink` response; that the share link ends at `end` and that a guest needs no account.
2. MeshCentral consent: DMS sets `consent = 0` on the link because DMS asks first; if you also want MeshCentral's own banner, set it in the MeshCentral device group policy.
3. Guacamole: client link form `#/client/<base64>?token=...` (some versions may need `?token=` before the `#`); permission and user JSON shapes on your version; that the service account needs `CREATE_CONNECTION` and `CREATE_USER`/`ADMINISTER` rights; the token lifetime (`api-session-timeout`); that `activeConnections` PATCH ends running sessions; RDP certificate handling.
4. Agent: the real `WTSSendMessage` Yes/No box on Windows 10 and 11 in an interactive session, on a locked workstation, with fast user switching, with a frozen (Workstation Protection) PC, and that the timeout closes the box. Unit tests use fakes only (`IConsentApi`, `IWtsApi`).
5. Job delivery: a consent job is picked up at the next check-in, so the question can take up to one check-in interval to appear; the 60-second answer window starts when the box is shown. The job expires after the answer window plus 15 minutes, after which the session counts as "no answer".
6. Behaviour with MeshCentral's own agent in session 0 vs user session (MeshCentral handles that itself; DMS has no part in it).

## Not included yet

- Session recording, live view-only for classrooms (the native phase), an end-of-session callback from MeshCentral or Guacamole (end time is when the technician ends it or the sweep does), per-tenant connector UI, an AI assistant that may recommend (never start) remote support.
