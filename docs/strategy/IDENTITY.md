# Identity and access (roadmap P2, decision D4)

DMS **owns the directory model, RBAC and privileged access (PAM)**. It does not implement Kerberos, LDAP or AD servers. External directories and identity providers are **optional connectors** built on the integrations framework (`INTEGRATIONS_FRAMEWORK.md`); the core works without any of them. Research: `research/04-identity-access.md`, licences `research/08-licence-verification.md`.

Admin pages live under **Directory** (one nav link, `routes/directory.php`). Plain language throughout; every change is audited through `AuditLogger`.

| Area | Where |
|---|---|
| Directory model | `app/Models/Identity/*`, `app/Services/Identity/DirectoryService.php`, tables in `2026_12_03_100000_create_identity_tables.php` |
| LDAP / AD connector | `app/Integrations/Connectors/LdapConnector.php`, `Ldap/{LdapAdapter,PhpLdapAdapter}.php`, sync `app/Services/Identity/Sync/LdapSyncService.php` |
| OIDC SSO | `app/Integrations/Connectors/OidcConnector.php`, `app/Services/Identity/Sso/{OidcLoginService,JwtVerifier}.php`, `Web/Directory/SsoController.php` |
| WebAuthn | `app/Services/Identity/Webauthn/{WebauthnService,Cbor}.php`, `SecurityKeysController`, `WebauthnLoginController` |
| Local admin passwords | `LapsService`, `LapsCrypto`, agent `Identity/` |
| Temporary admin rights | `TempAdminService`, agent `Identity/` |
| Permissions | `directory.view`, `directory.manage`, `directory.laps.reveal`, `directory.access.manage`, `directory.access.approve` (migration `2026_12_03_100100_...`; `platform.admin` is unchanged) |

## 1. Directory model

- **Organisational units** form a tree (path such as `/Campus/Lab 1`, depth 10). **People** (end users, separate from console administrators; optional link `console_user_id`), **groups**, **computers** (optionally linked to `devices` by device id; "link by host name" helper).
- **People** carry department, title, location, employee id, email and free "name = value" attributes. **Lifecycle:** active, suspended, disabled, deleted, each with a timestamp (`state_changed_at`, `suspended_at`, `disabled_at`, `deleted_at`); deleted people stay as records and their user name can be reused.
- **Groups** are static (members: people, computers, other groups) or dynamic (rule: all/any of attribute equals / not equals / contains / starts with / in; attributes department, title, location, employee_id, email, state, ou, source, `attr.<name>`). Nesting is cycle-safe (add is refused, reads guard against cycles that an external directory might contain). Dynamic membership is stored (source `dynamic`) and recomputed whenever a person changes, and after each sync.
- **Source tracking:** `source` is `local` or `ldap:<connector instance id>`, plus `external_id`. Objects with a source are **read-only in the console** (service layer enforced, the UI shows why); only the link to a console account may change. Sync never overwrites a local object with the same name: it is reported as a conflict.
- **CSV import** (preview then apply; max 2 MB / 5000 rows; matched by user name; sourced people are skipped; unit paths are created) and **export** (cells starting with `= + - @` TAB CR are prefixed with `'` against spreadsheet formula injection).
- Multi-tenancy: models use `BelongsToTenant` like the rest (standalone mode default).

## 2. LDAP / Active Directory connector (`ldap`)

- Capability interfaces `IdentityProvider` (marker, `identityKinds()`) and `DirectorySource` (`snapshot()`), next to the existing `Notifier` etc. A connector never touches the database; `LdapSyncService` does all writes.
- **Transport:** `ldaps` (default, port 636) or `starttls` (389). `none` is **refused** unless the instance ticks the explicit lab override (`allow_plaintext`). Certificate verification is on unless the lab override `tls_skip_verify` is ticked (the flag is "skip" so that a missing value means secure: the form framework turns an absent boolean into `false`). Optional `ca_file`. An empty bind password is refused (it would be an anonymous bind that "succeeds").
- **Mapping:** search base, filters for people/groups/computers (each must be one balanced `( ... )` expression), attribute names for user name, display name, email, employee id, department, title, location, disabled flag (AD `userAccountControl` bit 2, or `nsAccountLock`), group member attribute, computer name, stable id (`objectGUID`/`entryUUID`, falling back to the DN). OU path is derived from the DN below the search base.
- **Sync** (`dms:identity:run-due` every minute honours each instance's `sync_every_minutes`; `dms:directory:sync` manually; "Sync now" and "Preview" on Directory > Sources): creates/updates people, groups, nested membership, computers, OUs.
- **Deprovisioning:** an object missing for N consecutive syncs (default 3) is disabled (people/computers; option to mark deleted instead) or removed (groups); seen again it is restored. **Safety brake:** an empty read of a directory DMS already knows, or a sync that would deprovision more than half of at least 10 objects, aborts the whole run unchanged unless forced.
- **Dry run:** the real algorithm runs inside a transaction that is rolled back, so the preview is exact. Reports (counts plus up to 200 change lines) are stored per instance.
- **Health:** bind and read the search base (existing 5-minute health job and circuit breaker). Error text is scrubbed of the bind password.
- `PhpLdapAdapter` uses ext-ldap (no Composer dependency; LdapRecord, MIT, was considered and not needed). It was **not** run against a real directory; the test suite uses a scripted fake adapter.

## 3. Console SSO with OpenID Connect (`oidc`)

- **Flow:** authorization code with PKCE (S256), `state` and `nonce` in the session (10 minutes), discovery (`/.well-known/openid-configuration`, cached 10 minutes; the document's `issuer` must equal the configured issuer; endpoints must pass the SSRF guard `SafeUrl`, https only, vetted IP pinned, no redirects). Token endpoint auth: `client_secret_basic` when advertised, else post; public clients (no secret) are supported.
- **ID token validation** (`JwtVerifier`, built on ext-openssl, no JWT library; `firebase/php-jwt` (BSD-3) would be the alternative): algorithm allow-list RS256 and ES256 fixed by DMS (never from the token alone), `none` and HMAC refused, key chosen by `kid` from the JWKS (refetched once on failure to survive key rotation), RSA keys under 2048 bits refused, `iss`, `aud` (plus `azp` when several audiences), `exp`, `nbf`, sanity of `iat`, `nonce`.
- **Claim to role mapping:** per instance, lines `claim value = DMS role slug` against a configurable claim (default `groups`). **Nobody is created or signed in without a mapped role.** Just-in-time creation (option, default on) gives a random unknown password. Roles in the map are re-synchronised at each sign-in; other roles are never touched; roles that carry `platform.admin` can never be mapped or granted this way.
- **Linking:** by stored `(source, sub)`; by verified email only when the instance allows it, and never to an account that holds `platform.admin`. Optional email-domain allow-list.
- **MFA interplay:** if the token's `amr` contains one of the configured values (default `mfa, otp, hwk, swk, fpt`) and the instance trusts the provider, DMS does not ask again. Otherwise an account with an authenticator app or a security key goes through DMS's own second step, and if the DMS policy requires MFA and there is none the sign-in is refused.
- **Break-glass:** local password sign-in is never removed. A platform administrator may turn it off for everyone else (`auth.local_login_enabled`); then only `platform.admin` accounts **with MFA** can still sign in locally. Platform administrators are never linked to or created by SSO. A provider outage cannot lock administrators out.
- The sign-in page shows a button per enabled OIDC instance; the redirect URI to register at the provider is shown on Directory > Sources.
- Tested with a fake IdP that publishes a JWKS and signs real RS256/ES256 tokens. Not tested against Keycloak, Entra ID or Okta.

## 4. WebAuthn (security keys and passkeys)

- Implemented directly (`WebauthnService`, a small CBOR decoder `Cbor`), no library. `web-auth/webauthn-lib` (MIT) and `lbuchs/WebAuthn` (MIT) were the candidates; the supported scope is small enough that a bounded in-tree implementation avoids a dependency chain.
- **Scope:** registration with attestation `none` (the attestation statement is **not verified**, DMS does not need key provenance), ES256 and RS256 (RSA at least 2048 bit), origin, RP id hash and challenge checks (challenge is single use, 5 minutes), user presence required, signature counter regression refused (clone warning audited). Several keys per account; each has a name, last use. Registering or removing a key and regenerating recovery codes need the account password again. The first registered key creates recovery codes if there are none. Recovery codes work for accounts whose only factor is a key.
- **Sign-in:** password (or SSO) step, then either the authenticator code, a recovery code, or "Use a security key or passkey" on the MFA page. Failed key attempts are rate limited per account.
- RP id and origin come from `APP_URL` when it is a real host, else from the request host.
- Known limit: the API login (`/api/v1/auth`, TOTP `mfa_code`) cannot use a key; an account with only a key and no authenticator app is refused there when MFA is required. Tests use a software authenticator that produces real ES256/RS256 structures and RFC 8949 CBOR vectors, not a physical key or a browser.

## 5. Local administrator password rotation (LAPS-like)

Windows LAPS cannot back up without AD or Entra, so DMS does it for standalone and workgroup PCs. **Disable any Windows LAPS policy for an account DMS manages** (two rotators fight).

1. An administrator picks a computer and a dedicated local account (the account must exist; DMS only changes its password). `LapsService::enroll` queues the agent job `local_admin_rotate`.
2. The job payload (signed by the command envelope, so the key cannot be swapped in transit) carries `account`, `generation`, `key_id` and the server's **public key**.
3. The agent (`Identity/LocalAdminRotateHandler`, C#, Win32 `NetUserSetInfo` level 1003, never PowerShell) generates the password from the OS CSPRNG (24 chars, all character classes), **seals it first** (so a bad key leaves the account untouched), sets it, stores the sealed result by command id (a repeated delivery returns the same blob), and returns it in the job result.
4. The server (`ingestRotationResult`, hooked on `JobRun` updates, no change to the check-in controller) stores the sealed blob, verifies it opens, removes it from the stored job result and schedules the next change (default every 720 hours).

**Crypto scheme `dms-laps-v1`** (primitives that exist in PHP/openssl and .NET 8; no library): server key EC P-256 (private key encrypted at rest with `APP_KEY`, rotatable; blobs carry the key id so old blobs stay readable); the agent makes a fresh ephemeral P-256 key per rotation, `Z = ECDH(ephemeral, server public)`, `key = HKDF-SHA256(Z, salt empty, info = "dms-laps-v1|kid|device id|account lower-case", 32)`, AES-256-GCM with a random 96-bit nonce and AAD = info. Wire format `v1.<kid>.<b64url ephemeral SPKI>.<b64url nonce>.<b64url ciphertext>.<b64url tag>`. The info string binds a blob to one device and account. Both directions are pinned by cross-implementation test vectors (PHP-made blob opened by C#, C#-made blob opened by PHP).

**Reveal** needs `directory.laps.reveal`, the person's **current console password** (re-authentication; accounts that only sign in through SSO have no password and therefore cannot reveal, they use a local account), a written reason, and optionally (policy) approval by a **second** person with `directory.access.approve` (single use, 30 minutes). The password is shown once on a no-store page, never placed in the session, a redirect, flash data or the audit log; the audit entry records who, when, why and the approval. After a reveal the password is changed again automatically (default 15 minutes later, configurable). Route is rate limited.

Honest limits: the escrow is readable with the database **and** `APP_KEY` (the same trust as the rest of DMS secrets); a local administrator on the PC can read the password out of memory while it is set; if the result never reaches the server after the password changed, the next rotation ("Change password now") replaces it.

## 6. Temporary administrator rights (JIT)

Request (`directory.access.manage`: computer, directory person or account, 5 minutes to the configured maximum, reason, optional ticket) → **second-person approval** via `ApprovalRequest` (`request_type = local_admin_grant`; four-eyes is on by default and can only be relaxed by a platform administrator) → agent job `local_admin_grant` → expiry → `local_admin_revoke`.

- The agent persists the grant (`state/identity/grants.json`, restricted to SYSTEM and Administrators) **before** adding the account to the localised Administrators group (resolved from SID S-1-5-32-544), computes the end time itself, and removes the account on time by a sweep that runs at agent start, before every check-in and every 30 seconds, without the server and across restarts. A failed removal is retried.
- The agent only removes rights it added itself: an account that is already an administrator is refused (`E_ALREADY_ADMIN`), an unknown or finished grant answers revoke with success (`not_active`); a standing administrator is never demoted by a mistaken revoke. Built-in accounts (Administrator, SYSTEM, Guest, ...) are refused.
- The server marks the grant `expired` at its end time and queues an idempotent revoke as a safety net; operators can revoke early or cancel before it starts (the queued job is withdrawn).
- Accounts: `name` (local, must exist) or `DOMAIN\name`. UPN form (`a@b`) is accepted by the console form but refused by the agent (`E_ACCOUNT_FORMAT`).
- **DMS Freeze:** on a frozen PC a restart reverts the group change anyway (the SAM is restored), and the sweep treats "not a member" as done. If an installation excludes the account database from the freeze and the agent state is reverted, an orphaned right could remain; do not exclude `C:\Windows\System32\config`.
- Generic job and approval APIs refuse the identity job types and approval types (`JobAdminController`, `ProtectionApprovalGuard`), so every grant went through the pages above.

## 7. Windows sign-in (backend part of the DMS Identity Agent)

Design, wire formats and the agent/service components: `IDENTITY_LOGON_CONTRACT.md` (the authentication service is built into DMS and runs on the DMS server host). The Laravel backend provides:

- **Settings** (Settings, People and access, "Windows sign-in"; tabs Authentication activity / Service / Settings): selections and policies only, stored in `control_plane_settings` under `identity.logon.*` (OpenLDAP connection, Samba AD connection, username attribute, attribute map, auto-provisioning, rate limits, `on_bridge_unavailable`, timeout, service port, tile texts, event retention). Keys or attribute maps that look like passwords or secrets are refused; every change is audited.
- **Connections** live in Integrations: the existing `ldap` connector (OpenLDAP search account) and the new `samba_ad` connector (DCs, LDAPS, reset account, base DN, managed OU, write DC, marker attribute, realm, NetBIOS). Passwords are connector secrets (encrypted with APP_KEY).
- **Built-in service channel**: enabling the service creates a local token (hash in `identity_logon_services`; the plain token is written once to `storage/app/identity/service.token`, or `service-<tenant>.token` when multi-tenant; rotate with `php artisan dms:identity:service-token`). Loopback-only endpoints (peer must be 127.0.0.1/::1, no proxy headers, and the token): `GET /api/v1/identity/service/config` (settings plus the directory account secrets, issuing CA PEM, revoked device-certificate serials, ETag, no-store), `POST /api/v1/identity/service/health`, `POST /api/v1/identity/logon-events` (batch up to 500, idempotent on service + request id, any password-like key refuses the whole batch).
- **Authentication Activity**: KPIs (successful, failed, average and 95th percentile latency), filters, hourly/daily chart, link to the computer; a "Windows sign-in" card on the device page (health from inventory `identity_logon` and the last attempts). Events are pruned daily (`dms:identity:logon-prune`, retention setting, default 90 days).
- **Agent jobs** `identity_logon_install`, `identity_logon_configure`, `identity_logon_uninstall`, `identity_logon_status`: queued as identity jobs through the existing signed pipeline from the Service page (permission `identity.logon.manage`), refused by the generic job endpoint. Install references an uploaded package (signed time-limited download link, server-computed SHA-256); configure points at `https://<public host>:<service port>` with the DMS issuing CA PEM. The `identity_logon` health an agent reports (inventory or job result) is shown.
- Permissions `identity.logon.view` and `identity.logon.manage`, granted to super-admin roles by migration like the other identity permissions.

## Threat notes

- **Tenancy of secrets:** connector secrets (bind password, client secret) use the framework's write-only encrypted storage; none are logged, audited or returned.
- **SSO account takeover:** mitigated by mapping-only creation, verified-email-only linking, never touching `platform.admin`, domain allow-list, issuer/audience/nonce/PKCE checks, algorithm allow-list.
- **Directory poisoning:** read-only sourced fields, conflicts never overwrite, safety brake on mass disappearance, size limits (`max_entries`).
- **Replay:** command envelopes already carry nonce/sequence/device id; rotation additionally idempotent by command id; WebAuthn challenges single use; OIDC state/nonce single use.
- **Insider reveal abuse:** permission + re-auth + reason + audit + optional second person + automatic rotation + throttle.
- **Clock:** grant expiry uses the PC's wall clock; a local administrator could change it, but a local administrator can already do anything. The server-side expiry and revoke job are a second line.
- **Out of scope for v1:** SAML, SCIM, Samba AD automation and domain join, offline authorization codes (HOTP), per-OU scoped RBAC, LDAP bind sign-in for the console, attestation verification, WebAuthn on the API login.

## Dependencies and licences

No new Composer package and no new NuGet package. Used: PHP `openssl` (already required), optional PHP `ldap` extension (PHP licence, bundled with PHP; only the LDAP connector needs it), `paragonie/sodium_compat` (already present; not used here), .NET 8 `System.Security.Cryptography` and `netapi32.dll` P/Invoke. Libraries evaluated and **not** added: `firebase/php-jwt` (BSD-3-Clause), `web-auth/webauthn-lib` (MIT), `lbuchs/WebAuthn` (MIT), LdapRecord (MIT). Licence verification of those names is in `research/08-licence-verification.md`; confirm the current licence text before adopting any of them later.

## What needs a real directory or identity provider to verify

- `PhpLdapAdapter` against Active Directory, Samba AD, OpenLDAP and 389 DS: paging controls, LDAPS/StartTLS certificate handling (`LDAP_OPT_X_TLS_*` are process-wide), binary GUID handling, referrals, `member` ranges over 1500 values (AD range retrieval is not implemented: groups with more than 1500 members are read partially).
- OIDC against Keycloak, Entra ID, Okta and Google: discovery quirks, `groups` claim shape (Entra sends group object ids or overage links), `amr` values, key rotation timing.
- WebAuthn with physical keys and platform passkeys in Chrome, Edge, Firefox and Safari (origin handling behind a proxy, RP id from `APP_URL`).
- The agent on real Windows: `NetUserSetInfo` password policy rejections, localised group names, domain-joined accounts for grants, behaviour on a DMS Freeze PC across restarts. The agent tests use a fake account API.
