# DMS Identity Agent — component contract (v1)

Status: design contract for implementation. Experimental, not production-ready. Background and limits: `IDENTITY_WINDOWS_LOGON_FEASIBILITY.md`.

Goal: staff and students sign in on the normal Windows sign-in screen of a DMS-managed PC with their existing OpenLDAP username and password, and get a native Samba AD domain session (Kerberos, Group Policy, file shares), with no password reset, no activation portal and no extra step.

## 0. Deployment decision (owner, 2026-12-03): built into DMS

The DMS Authentication Service is **part of the DMS server**, not a separate server: it ships with DMS, runs on the DMS server host as its own process next to the Laravel app (installed, updated and supervised with DMS), and is configured only from the DMS dashboard. The only external systems are the ones being integrated: **OpenLDAP and Samba AD**. Their connection settings, including the service-account credentials (OpenLDAP search account, Samba reset account), live in DMS **Integrations** (encrypted with APP_KEY like every connector secret) — reuse the existing `ldap` connector for OpenLDAP and add a `samba_ad` connector (write account, managed OU, write DC). The service receives its configuration, secrets included, from the backend over a **loopback-only** channel (`127.0.0.1`/Unix socket, local service token), never over the network. PCs reach the service on its own HTTPS port of the DMS server (mTLS with the device certificate). Sections below that say "bridge host" mean "the DMS server"; "enrolment" becomes automatic registration of the built-in service.

## 1. Components and where they run

```
 Windows PC (DMS-managed, domain joined)                         Lab/servers                      DMS server
 ┌──────────────────────────────────────────┐   mTLS (device cert) ┌──────────────────────────┐     ┌──────────────────┐
 │ LogonUI ─ DMS Credential Provider (C++)  │                      │ DMS Authentication       │     │ Laravel backend  │
 │      │ named pipe (SYSTEM only)          │ ───────────────────▶ │ Service ("bridge")       │ ──▶ │ settings, events,│
 │ DmsLogonService (Windows service, C#)    │                      │  ├ OpenLDAP (LDAPS bind) │     │ activity page    │
 │ DMS Agent (existing, C#): lifecycle      │                      │  └ Samba AD (LDAPS write)│     └──────────────────┘
 └──────────────────────────────────────────┘                      └──────────────────────────┘
```

| Component | Folder | Tech | Responsibility |
|---|---|---|---|
| DMS Credential Provider | `identity/credential-provider/` | C++17, Win32/COM, MSVC | Tile on the sign-in screen (logon, unlock, change password). Packs KERB_INTERACTIVE_UNLOCK_LOGON for Negotiate. Never touches other providers' fields. Never stores, logs or forwards the password anywhere except the local pipe. |
| DmsLogonService | `identity/logon-service/` | .NET 8 Windows service | Receives the request from the tile over a SYSTEM-only named pipe, calls the bridge with bounded timeouts, returns a verdict. Never contacts the DMS backend in the sign-in path. No password at rest. |
| DMS Authentication Service ("bridge") | `identity/auth-service/` | .NET 8 (ASP.NET Core minimal API), runs on Linux or Windows | Verifies the password against OpenLDAP (LDAPS bind as the user, honours ppolicy), checks/aligns the Samba AD password (`unicodePwd` over LDAPS with a delegated account limited to the managed OU), writes the sync marker, rate-limits, reports events (no secrets) to the backend. Holds its own service-account secrets locally (never in the DMS backend). |
| DMS Agent lifecycle | `agent/src/Dms.Agent.Core/Identity/Logon/` | existing .NET 8 agent | Installs, configures, updates, removes the provider + service from a signed package; reports health; recovery (auto-unregister after crash loop). |
| Backend module | `backend/` (Identity area) | Laravel 11 | Settings (non-secret), bridge registration + token, event ingestion, Authentication Activity page, health, agent job types, page help. |

## 2. Tile ↔ DmsLogonService (local named pipe)

- Pipe name `\\.\pipe\DmsLogon.v1`. ACL: SYSTEM full control only (LogonUI runs as SYSTEM). Byte-mode, one request per connection, max message 16 KiB.
- Encoding: UTF-8 JSON, length-prefixed (4-byte little-endian length + body). Secrets are UTF-8 strings inside the JSON; both sides zero their buffers after use (`SecureZeroMemory` / `CryptographicOperations.ZeroMemory`).
- Request:
```json
{ "v": 1, "op": "logon" | "unlock" | "change_password",
  "username": "jdoe", "password": "…", "new_password": "…(change only)",
  "request_id": "uuid", "client": { "session_id": 1, "usage": "CPUS_LOGON" } }
```
- Response:
```json
{ "v": 1, "request_id": "uuid",
  "result": "ok" | "denied" | "locked" | "disabled" | "expired" | "must_change" | "unavailable" | "error",
  "message": "plain sentence to show on the tile (no internal details)",
  "logon": { "domain": "DMSLAB", "username": "jdoe", "upn": "jdoe@dmslab.example" },
  "timings_ms": { "service": 12, "bridge": 140 } }
```
- On `ok` the tile packs `logon.domain` + `logon.username` + the typed password into KERB_INTERACTIVE_UNLOCK_LOGON and lets Winlogon/LSA do the native Negotiate logon. The tile never decides "access granted" itself: Windows does.
- Timeouts: tile waits at most 8 s for the service; service waits at most `bridge_timeout_ms` (default 4000) per bridge, tries the next bridge on connect failure.
- Degraded mode (bridge unreachable): the **sign-in availability** policy. Key `sign_in_availability` in `config.json` (written from the backend setting `on_bridge_unavailable`):
  - `deny` (**default**, strict online): service answers `unavailable` with the message "The DMS sign-in service is unavailable ...".
  - `offline_grace`: answers `ok` (native fallback) only for a user DMS verified successfully on THIS device within `offline_grace_hours` (1 to 720, default 24) and never for `change_password`; everybody else gets `unavailable`. The service records each successful verification in `%ProgramData%\DMS\Identity\grace.dat`: DPAPI-protected, SYSTEM-only ACL, holding a random per-device key, `HMAC-SHA256(key, lower-cased user name)` and a UTC time per user, at most 256 users and 720 hours of history. Never a password or a password hash.
  - `native` (legacy, **insecure**): answers `ok` without any check; Windows decides with AD's older password copy or cached credentials. The UI requires an explicit confirmation to choose it.
  - Unknown, empty or missing values mean `deny`.
- Local accounts (`.\name` or `COMPUTERNAME\name`, for example the DMS-managed LAPS administrator) never depend on DMS and work in every mode: the tile does not send them to the pipe (`ClassifyLocalAccount`, checked before any pipe call), and the service applies the same rule (answers `ok` with the computer name as domain, no bridge call) if one ever reaches it. Changing a local password is refused with a pointer to Windows settings.
- Cached logons: `deny` only governs the DMS tile. Windows can still sign a domain user in from its cached credentials through the standard Windows sign-in option, unless `university_only` hides it; the Group Policy "Interactive logon: Number of previous logons to cache" (`CachedLogonsCount`; 0 disables cached logons) decides how many users Windows remembers. For a strictly online policy set both `deny` + `university_only` and `CachedLogonsCount = 0`.

## 3. DmsLogonService ↔ bridge (HTTPS, mutual TLS)

- Transport: HTTPS with TLS 1.2+, server certificate from the DMS internal CA (hostname verified, CA pinned from config), **client certificate = the device's DMS PKI certificate** (`POST /api/v1/device/pki/certificate`, already in DMS). The bridge accepts only client certs chained to the DMS issuing CA and not revoked (CRL/OCSP-less v1: the bridge pulls the revoked-serial list from the backend, see §4).
- `POST /v1/logon/verify` body:
```json
{ "request_id": "uuid", "op": "logon" | "unlock" | "change_password",
  "username": "jdoe", "password": "…", "new_password": "…",
  "device_id": "uuid", "computer": "LAB01-PC01" }
```
- Response:
```json
{ "request_id": "uuid",
  "status": "in_sync" | "aligned" | "changed" | "denied" | "locked" | "disabled" | "expired" | "must_change" | "not_provisioned" | "unavailable",
  "sam_account_name": "jdoe", "netbios_domain": "DMSLAB", "realm": "DMSLAB.EXAMPLE",
  "write_dc": "dc1.dmslab.example", "timings_ms": { "ldap_bind": 35, "ad_check": 20, "ad_write": 0 } }
```
- Bridge algorithm (logon/unlock):
  1. Rate limit per username and per device (defaults 5/min, 30/min) → `denied` with retry-after when exceeded.
  2. Find the OpenLDAP entry (service account search by the configured username attribute, e.g. `uid`), then **bind as the user** with the password. Bind failure → `denied` (or `locked`/`expired`/`must_change` from ppolicy response controls). Disabled per mapping → `disabled`.
  3. Find the Samba AD user (mapped `sAMAccountName`). Missing and auto-provisioning on → create it in the managed OU from the mapped attributes; off → `not_provisioned`.
  4. In-sync check without stored secrets: compare OpenLDAP `pwdChangedTime` with the AD marker attribute (configurable; default `adminDescription` holding `dms-pwd:<pwdChangedTime>`). Equal → `in_sync` (no AD write). Different or missing → set `unicodePwd` on the configured write DC, write the marker → `aligned`. If OpenLDAP has no `pwdChangedTime` (no ppolicy), fall back to a quick Kerberos/LDAP bind test of the typed password against the write DC: success → `in_sync`, failure → align.
  5. Return the DC that was written (`write_dc`). **Multi-DC alignment:** after the write on that DC succeeds, the bridge writes the same `unicodePwd` + marker (+ enable) to every other configured, reachable writable DC (`samba.align_dcs`, empty = `samba.hosts` minus the write DC; `samba.align_other_dcs`, default true), in parallel, best effort, each within `samba.align_dc_timeout_ms` (default 1500, 200 to 10000). A failing DC never fails the sign-in; the counts are reported in `timings_ms` as `ad_replica_write` (ms), `ad_replicas_ok` and `ad_replicas_failed`, and the passwords never appear in logs. A DC that does not have a brand-new account yet counts as failed (replication delivers it; the bridge never creates the account twice).
  6. **Half-provisioned accounts.** Creation makes the account disabled (UAC 514) and tags it `description = dms-provisioned`; the first write sets password + marker + enable. A disabled AD account that carries the tag and has an empty marker is a leftover of a failed second step: the bridge completes it (status `aligned`, reason `half_provisioned_completed`). A disabled account with any marker (`dms-off:<unix time>` from the lifecycle job, `dms-pwd:...`, or an administrator's text) or without the tag stays refused (`disabled`, reason `ad_account_disabled`).
  7. **Password policy group.** When `samba.password_policy_group_dn` is set, a newly created or completed account is added to that group (`member` add; "already a member" is success) BEFORE the first `unicodePwd` write, so the first password is checked against the fine-grained password policy. A failure is logged without any secret and the write continues (it may then be refused: `ad_rejected_password`).
- `change_password`: verify old password (step 2), change in OpenLDAP via Password Modify extended operation (OpenLDAP policy applies), then align AD → `changed`.
- Never logs or stores passwords, never returns them, never includes them in exceptions. Passwords exist only in request memory and are zeroed after use where the runtime allows.
- `GET /v1/health` (mTLS optional) → `{ status, ldap: [...], dcs: [...], version }`.

## 4. Bridge ↔ DMS backend

- Bridge registration: an admin creates a bridge in the dashboard → backend shows a one-time enrolment token; the bridge exchanges it at `POST /api/v1/identity/bridges/enroll` for a long-lived bridge credential (opaque token, stored hashed on the server). All later calls use `Authorization: Bearer <token>`.
- `GET /api/v1/identity/bridges/config` → non-secret settings (directory hosts, base DNs, attribute map, OU, realm, policies, rate limits, revoked device-certificate serials, issuing CA PEM). **Secrets (OpenLDAP search account, Samba reset account) are configured on the bridge host only** (environment/appsettings file readable by the service account), never sent to or stored by the backend.
- `POST /api/v1/identity/logon-events` → batch of `{ at, request_id, username, computer, device_id, op, result, reason, latency_ms, timings_ms, bridge_id }` (no secrets; username is personal data → retention setting).
- `POST /api/v1/identity/bridges/health` → `{ at, version, ldap:[{host, ok, ms}], dcs:[{host, ok, ms, replication_ok?}] }`.

### 4.1 Sealed delivery of the service configuration (hardening, 2026-12-13)

The service's configuration pull (`GET /api/v1/identity/service/config`) no longer returns the directory account passwords in clear text. The backend seals `openldap.search_password` and `samba.reset_password` to the public key the service registered (`POST /api/v1/identity/service/register-key`), and every request is authenticated by the bearer token **and** an ECDSA signature with that key (timestamp within 5 minutes, one-time nonce). Plain HTTP on loopback is acceptable only because the payload is sealed. Full protocol (message formats, key storage, AAD, rotation, revocation, legacy compatibility): `identity/auth-service/README.md`, section "Sealed secret delivery".

- Algorithms (built-in crypto only): ECDH P-256, HKDF-SHA256, AES-256-GCM; AAD binds service id, settings version, field name, key id and the request nonce.
- Dashboard: Windows sign-in service page, Sealed secret delivery: key fingerprint and confirmation, create a new token (old one valid for a 10 minute grace window), rotate the key, revoke delivery, and the switch "Allow legacy unsealed delivery" (ON for pre-existing installs, OFF for new ones; warning while ON).
- Audit actions: `identity.logon.service.token_rotated`, `.key_rotation_opened`, `.key_registered`, `.key_rotated`, `.key_confirmed`, `.revoked`, `.legacy_delivery`. They carry key fingerprints only.

## 5. Agent ↔ backend (signed command envelopes, existing mechanism)

New job types (signed like every command):
| Job type | Payload | Agent does |
|---|---|---|
| `identity_logon_install` | `{ version, package_url, sha256, signature? }` | Download package (existing ArtifactFetcher + hash/signature rules), stop service, install files to `%ProgramFiles%\DMS\Identity`, register service + credential provider (COM CLSID + `Credential Providers` key), start service, verify health; on failure roll back to the previous version. |
| `identity_logon_configure` | `{ bridges:[url], bridge_ca_pem, bridge_timeout_ms, on_bridge_unavailable, sign_in_availability?, offline_grace_hours?, tile_label, tile_help, netbios_domain, realm, university_only? }` | Write `%ProgramData%\DMS\Identity\config.json` (ACL SYSTEM/Administrators), signal the service to reload. `university_only` is an optional JSON bool (absent = false; any other type fails with `E_PAYLOAD`) and is written to `config.json` as the boolean key `university_only`. `on_bridge_unavailable` is the legacy key (`native` or `deny`; missing means `deny`); `sign_in_availability` (`deny`, `offline_grace`, `native`) and `offline_grace_hours` (1 to 720, default 24) are optional and win over it. For `offline_grace` the backend sends `on_bridge_unavailable: "deny"`, so a logon service or agent that predates the new keys stays strict instead of mapping the unknown value to native. |
| `identity_logon_uninstall` | `{ reason }` | Unregister provider, stop/remove service, remove files. |
| `identity_logon_status` | `{}` | Report health now. |
Health in inventory/heartbeat: `identity_logon: { installed, version, provider_registered, service_running, bridge_reachable, last_result, last_latency_ms, crash_unregistered }`.
`config.json` key `university_only` (bool, default false): when true the sign-in tile hides every other Windows sign-in option (password, PIN). Safe Mode, remote sessions and UAC prompts are never filtered, and a local account typed as `.\name` bypasses DMS on the tile. The logon service parses and ignores it (no behaviour change); the credential provider reads it. The agent reports it as `university_only` in the logon status. Dashboard: Windows sign-in settings, "University sign-in only"; computers only learn the change after Configure is sent again.
Safety: the standard Windows password provider is never filtered or hidden by default (`university_only` is off until an administrator turns it on). If LogonUI crash-loops after an install (Windows Error Reporting / LogonUI crash events), the agent unregisters the provider at next start and reports `crash_unregistered=true`.

## 6. Dashboard (Laravel)

- Settings (Settings → Identity → Windows sign-in): bridges (enrol/revoke), OpenLDAP hosts + base DN + username attribute + attribute map, Samba realm/NetBIOS/managed OU/write DC, marker attribute, auto-provisioning, rate limits, `on_bridge_unavailable`, tile label/help, event retention. No secret fields.
- Pages: **Authentication Activity** (successes/failures, user, computer, latency, reason, filters, charts by hour; never passwords), **Bridges & directory health**, per-device identity card on the device page.
- Permissions: `identity.logon.view`, `identity.logon.manage`. Audit every settings change and bridge enrol/revoke. Tenancy: everything tenant-scoped (BelongsToTenant).
- Page header/help/branding conventions of the existing design system (`x-ui.page-header`, page-help catalog).

## 7. Security rules (all components)

- Never persist, log, echo or export plaintext passwords; never put them in exceptions, metrics or crash dumps where avoidable.
- The tile reads only its own fields; no keyboard hooks, no wrapping/filtering of other providers in v1.
- All network calls TLS with hostname verification and pinned internal CA; device mTLS to the bridge.
- Least privilege: OpenLDAP search account read-only; Samba account has only "Reset password" + write of the marker attribute on the managed OU (+ create users there if provisioning is on).
- Rate limiting and lockout respect (OpenLDAP ppolicy is the source of truth).
- No hard-coded hosts, domains, OUs, credentials or certificates anywhere.
- Lab only until verified: nothing is ever registered on the owner's workstation; credential providers are tested in a Windows 11 VM with a checkpoint.

## 8. Open items fixed by default (owner may change)

| Decision | Default |
|---|---|
| Bridge unreachable | `deny` (strict online; `offline_grace` and the insecure legacy `native` are opt-in) |
| Windows-side password change | handled by the tile (`change_password`) → OpenLDAP first, then AD |
| Windows Hello / PIN | not offered (policy to disable convenience PIN shipped as a recommendation) |
| Marker attribute | `adminDescription` = `dms-pwd:<pwdChangedTime>` |
| Auto-provisioning in Samba | on, managed OU only |
