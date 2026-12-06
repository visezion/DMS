# DMS Authentication Service

Status: experimental, lab use only until verified (see `docs/strategy/IDENTITY_LOGON_CONTRACT.md` and `IDENTITY_WINDOWS_LOGON_FEASIBILITY.md`).

## What it does

Staff and students type their existing OpenLDAP user name and password on the normal Windows sign-in screen of a DMS-managed PC. The DMS credential provider hands the request to the PC's `DmsLogonService`, which calls this service. This service:

1. checks the device (the PC must present its DMS device certificate, issued by the DMS internal CA and not revoked);
2. rate-limits (per user name and per device);
3. verifies the password against OpenLDAP by binding as the user over LDAPS (OpenLDAP password policy stays the source of truth);
4. makes sure the matching Samba AD account exists (creating it inside the managed OU if auto-provisioning is on);
5. checks whether the Samba AD password is already the same, **without storing any password**, by comparing the OpenLDAP `pwdChangedTime` with a marker on the AD account (`dms-pwd:<pwdChangedTime>` in `adminDescription` by default), and sets the AD password (`unicodePwd`, over LDAPS, on one write DC) only when they differ;
6. answers with a short status (`in_sync`, `aligned`, `changed`, `denied`, `locked`, `disabled`, `expired`, `must_change`, `not_provisioned`, `unavailable`) and reports an event (never a password) to the DMS backend.

Windows itself then performs the real Kerberos sign-in. This service never grants access on its own.

It is **part of DMS**: it runs on the DMS server host as its own process next to the Laravel app, is installed, updated and supervised with DMS, and is configured only from the DMS dashboard. The only outside systems are OpenLDAP and Samba AD.

```
 PC: DmsLogonService --mTLS (device certificate)--> https://<dms-server>:9443  (this service)
                                                         |  loopback only (127.0.0.1, local token)
                                                         v
                                              DMS backend (Laravel): settings + secrets, events, health
                                                         
 this service --LDAPS--> OpenLDAP (bind as user)      this service --LDAPS--> Samba write DC (unicodePwd + marker)
```

## Folder layout

| Path | Purpose |
|---|---|
| `src/Dms.Identity.AuthService` | Web host (ASP.NET Core minimal API, Kestrel with mutual TLS, workers) |
| `src/Dms.Identity.AuthService.Core` | All logic, no ASP.NET dependency (verifier, directories, backend client, security) |
| `src/Dms.Identity.AuthService.Tests` | xUnit tests with in-memory directories (no LDAP server needed) |
| `src/Dms.Identity.AuthService.LoadTest` | Console load-test tool |
| `deploy/` | systemd unit, Supervisor program, Windows service installer script |
| `appsettings.example.json` | Example local configuration |

## How it is configured (all from the dashboard)

The local `appsettings.json` / environment only says where to listen and how to reach the backend **on this same host**:

| Setting (env var form `AuthService__Section__Name`) | Meaning | Default |
|---|---|---|
| `Server:Listen` | HTTPS address for the PCs | `https://0.0.0.0:9443` |
| `Server:TlsCertificatePath`, `Server:TlsKeyPath` | PEM server certificate chain and key: the DMS internal-CA server certificate that DMS writes to `storage/app/pki/deploy/fullchain.pem` and `privkey.pem` | none (required) |
| `Server:TlsKeyPassword` | Only for an encrypted key | none |
| `Server:MaxRequestBodyBytes` | Request size limit | 16384 |
| `Server:RequestTimeoutMs` | Upper bound for one whole verification | 15000 |
| `Backend:BaseUrl` | Backend address. **Must be loopback** (`127.0.0.1`, `::1`, `localhost`); anything else stops the service at start-up | `http://127.0.0.1:8000` |
| `Backend:TokenFile` | File with the local service token, created by the backend (for example `storage/app/identity/service.token`). Read, never written | none (required) |
| `Backend:KeyFile` | The service's own key pair for sealed secret delivery (created at first start, restricted permissions, never copy it) | `%ProgramData%\DMS\AuthService\service-key.dat` / `/var/lib/dms-auth-service/service-key.dat` |
| `Backend:RequireSealed` | Refuse a configuration whose secrets are not sealed (turn on once backend and service are both updated) | `false` |
| `Backend:CaPemPath` | CA for an `https` backend URL (certificate and host-name validation always on) | OS trust store |
| `Backend:ConfigPollSeconds` | How often to ask for changed settings (ETag / If-None-Match) | 60 |
| `Backend:HealthIntervalSeconds` | Health probe and report interval | 60 |
| `Backend:EventBatchSize`, `EventQueueCapacity`, `EventFlushSeconds` | Event batching; the in-memory queue drops the **oldest** events when full | 100 / 5000 / 5 |
| `Backend:RequestTimeoutSeconds` | Timeout for backend calls | 10 |
| `OpenLdap:ConnectTimeoutMs`, `OperationTimeoutMs`, `PoolSize` | LDAP timeouts and the number of reusable service-account connections | 3000 / 5000 / 8 |
| `Samba:ConnectTimeoutMs`, `OperationTimeoutMs`, `PoolSize` | Same for Samba | 3000 / 5000 / 8 |

Everything else comes from the backend (`GET http://127.0.0.1:<port>/api/v1/identity/service/config`, `Authorization: Bearer <token from the token file>`), is held **in memory only**, and is re-checked on every change (a bad value never replaces working settings):

- OpenLDAP: hosts, port, base DN, username attribute, user filter, optional "disabled" attribute and values, attribute map, **search account DN and password**, CA PEM.
- Samba AD: DC hosts (health only), write DC, realm, NetBIOS domain, base DN, managed OU, marker attribute, auto-provisioning, **reset account DN and password**, CA PEM.
- Rate limits, revoked device-certificate serials, and the DMS issuing CA PEM used to validate device certificates.

Until the first valid settings arrive the service answers every sign-in with `unavailable` (`service_not_configured`), and `GET /v1/health` reports `unconfigured`. Passwords and secrets are never written to disk, logs, events or responses.

Config response shape the service expects (snake_case; every field optional; a wrapper `{ "data": { ... } }` is also accepted):

```json
{ "bridge_id": "...",
  "openldap": { "hosts": ["ldap1.lab"], "port": 636, "base_dn": "dc=lab,dc=test", "username_attribute": "uid",
                "user_filter": "(objectClass=inetOrgPerson)", "disabled_attribute": null, "disabled_values": [],
                "attribute_map": { "given_name": "givenName", "surname": "sn", "display_name": "displayName", "mail": "mail", "employee_id": "employeeNumber" },
                "search_dn": "...", "search_password": "...", "ca_pem": "-----BEGIN CERTIFICATE-----..." },
  "samba": { "hosts": ["dc1.lab", "dc2.lab"], "write_dc": "dc1.lab", "port": 636, "realm": "LAB.TEST", "netbios_domain": "LAB",
             "base_dn": "DC=lab,DC=test", "managed_ou": "OU=DMS Users,DC=lab,DC=test", "marker_attribute": "adminDescription", "align_other_dcs": true, "align_dcs": [], "align_dc_timeout_ms": 1500, "password_policy_group_dn": "",
             "auto_provision": true, "reset_dn": "...", "reset_password": "...", "ca_pem": "..." },
  "rate_limits": { "per_username_per_minute": 5, "per_device_per_minute": 30 },
  "revoked_serials": ["0a1b2c"], "ca_pem": "<DMS issuing CA (and root) PEM for device certificates>" }
```

Events and health go to `POST /api/v1/identity/logon-events` (body `{ "events": [ {at, request_id, username, computer, device_id, op, result, reason, latency_ms, timings_ms, bridge_id} ] }`) and `POST /api/v1/identity/service/health` (body `{ at, version, ldap:[{host, ok, ms}], dcs:[{host, ok, ms, replication_ok}] }`) with the same token. The service waits and retries if the token file does not exist yet.

## Sealed secret delivery (protocol `DMS-SEALED-V1`)

The configuration the service pulls contains the OpenLDAP search password and the Samba `dms-signin` password. They never travel in clear text. Plain HTTP on loopback is acceptable **only because the secret fields are sealed**; the non-secret settings stay plain.

**Key pair.** At its first start the service creates a long-lived ECDH/ECDSA P-256 key pair and saves it in `Backend:KeyFile` (default `%ProgramData%\DMS\AuthService\service-key.dat` on Windows, `/var/lib/dms-auth-service/service-key.dat` elsewhere).
- Windows: the file is encrypted with DPAPI (`CRYPTPROTECT_LOCAL_MACHINE`) and created with an ACL that grants only SYSTEM and the account the service runs as (inheritance removed, applied at creation).
- Linux: directory mode 0700, file mode 0600, set at creation. A wider mode found later is tightened with a warning.
- The private key never leaves the machine. The service logs its fingerprint at start (`Sealed delivery key <sha256 hex>`).

**Enrolment (trust on first use, confirmed by the administrator).** The service posts its public key (base64 SubjectPublicKeyInfo DER) to `POST /api/v1/identity/service/register-key` with the bootstrap bearer token; the request is signed with the new key (proof of possession). The backend accepts the first registration, an identical repeat, and a different key only while an administrator has opened a key rotation window. Anything else gets HTTP 409 `key_already_registered`, so a leaked token alone cannot replace the key. The dashboard (Windows sign-in service, Sealed secret delivery) shows the fingerprint; the administrator compares it with the service log and presses Confirm fingerprint (recorded, not required for delivery).

**Request signature.** Once a key is registered, every call to `/api/v1/identity/...` needs:
- `Authorization: Bearer <token>`;
- `X-Dms-Key-Id`: SHA-256 hex of the public key DER; `X-Dms-Timestamp`: unix seconds; `X-Dms-Nonce`: 16 to 64 characters of `A-Za-z0-9_-` (the client uses 24 random base64url characters);
- `X-Dms-Signature`: base64 of the DER ECDSA P-256 / SHA-256 signature over `DMS-SVC-REQ-V1 \n METHOD \n request-URI-with-query \n timestamp \n nonce \n sha256hex(body) \n key-id` (newline separated, no spaces).

Replay protection: a timestamp more than 5 minutes from the backend's clock is refused (`stale_timestamp`); a nonce already seen for this service within 700 seconds is refused (`replayed_nonce`; the cache is only written after a valid signature); a missing signature is `signature_required`, a wrong one `bad_signature`, an unknown key id `unknown_key`. A service without a registered key may still post health and events with its token, but gets no configuration unless legacy delivery is on (below).

**Sealed answer.** `GET /api/v1/identity/service/config` returns the plain settings plus `service_id`, `key_rotation` and a `sealed` object: `{ v:1, alg:"ECDH-P256+HKDF-SHA256+A256GCM", kid, epk, salt, version, fields:{ "openldap.search_password": b64, "samba.reset_password": b64 } }`.
- The backend creates a fresh ephemeral P-256 key per answer; `epk` is its public key (base64 SPKI DER).
- Shared secret: raw ECDH x coordinate (32 bytes). Key: HKDF-SHA256, salt = 32 random bytes (`salt`), info = `DMS-SEALED-V1 aes-256-gcm kid:<key id>`, 32 bytes.
- Each field: AES-256-GCM, random 12 byte nonce, 16 byte tag; wire value = base64(nonce || ciphertext || tag).
- AAD per field (UTF-8, newline separated): `DMS-SEALED-V1`, `service:<service id>`, `version:<settings version>`, `field:<field name>`, `kid:<key id>`, `nonce:<X-Dms-Nonce of the request being answered>`. A ciphertext therefore cannot be moved to another field, version, service or key, nor replayed to answer a later request.
- `version` is a keyed (HMAC-SHA256 with the application key) digest of the whole plaintext configuration; it is also the `ETag`. An unchanged configuration answers `304` with no secrets. The service pins its own `service_id` from the registration answer and uses that, not the one in the response, for the AAD.
- Any failure to open (wrong key, tampered data, AAD mismatch) is one generic error; the service logs a warning with no detail and keeps its previous settings.
- Built-in crypto only: PHP `openssl_pkey_derive` / `hash_hkdf` / `openssl_encrypt`, .NET `ECDiffieHellman` / `HKDF` / `AesGcm`. A shared test vector (`identity/auth-service/src/Dms.Identity.AuthService.Tests/TestVectors/sealed-v1.json`) holds a fixed key pair, a PHP-produced and a .NET-produced envelope and signature; both test suites open the other's envelope and reproduce it byte for byte.

**Token and key rotation, revocation.**
- Create a new token: the new token is written to the token file; the previous one keeps working for the grace window (`dms.identity_rotation_grace_seconds`, default 600, minimum 60). The service re-reads the file on every call, so it never sees a gap.
- Rotate the key: the dashboard opens a window; the next config answer carries `key_rotation: true`; the service saves a new key, registers it (signed with the new key) and switches. The old key keeps working (and answers are sealed to whichever key signed the request) for the grace window.
- Revoke delivery: the token (current and previous), the registered keys and the token file are wiped at once and the service is disabled; turning it on again is a fresh enrolment.
- All of these are audited (`identity.logon.service.token_rotated`, `key_rotation_opened`, `key_registered`, `key_rotated`, `key_confirmed`, `revoked`, `legacy_delivery`) with key fingerprints only, never a secret or a token.

**Compatibility.**
- New backend, old service (no key): the configuration is served in the old unsealed form only while **Allow legacy unsealed delivery** is on (per service; default ON for services that existed when this was installed, OFF for new installs). The dashboard shows a warning while it is on and when the unsealed form was last served; the backend logs a warning at most once an hour. Once a key is registered the unsealed form is never served again, even with the switch on.
- New service, old backend: registration returns 404/405, the service logs a warning and falls back to the old bearer-only exchange (re-checked every 10 minutes). `Backend:RequireSealed: true` turns that fallback, and an unsealed answer from a new backend, into a refusal.

**Transport.** `Backend:BaseUrl` must stay a loopback address (`Security/LoopbackGuard.cs` in the service, the loopback and no-proxy-header check in `VerifyIdentityService` in the backend). If the URL is `https`, the connection uses normal certificate and host-name validation against the operating system trust store, or against `Backend:CaPemPath` when set; validation is never disabled.

**Hygiene.** No secret reaches a log, an audit record, an exception text or an API error body on either side: error bodies carry only a reason code, the service never logs response bodies, key material and plaintext buffers are zeroed after use (`CryptographicOperations.ZeroMemory`) where the platform allows.

## Endpoints

- `POST /v1/logon/verify`: body as in contract section 3. The TLS client certificate is required: it must chain to the DMS issuing CA, be within its validity, allow client authentication and not be on the revoked list. The device id is taken from the certificate (SAN `urn:dms:device:<id>`, else subject `CN=<id>`, exactly as `PkiService::issueDeviceCertificate` issues it); a body naming a different device gets HTTP 403. Bad certificate: HTTP 401. Verification results (including `denied`) are HTTP 200 with a `status`; `rate_limited` also sets `Retry-After`.
- `GET /v1/health`: `{ status: ok|degraded|unconfigured, ldap:[...], dcs:[...], version }`; no client certificate needed.

## Running on the DMS server

The service is shipped and supervised by DMS itself; there is no separate server to build.

1. DMS's deployment publishes it: `dotnet publish src/Dms.Identity.AuthService -c Release -o <release>/identity/auth-service/publish` (needs the .NET 8 runtime on the host).
2. The backend creates the local service token file (for example `storage/app/identity/service.token`, readable only by the service account) and keeps the TLS files under `storage/app/pki/deploy` up to date.
3. DMS's deployment installs one supervisor definition (use one of them):
   - Linux with systemd: `deploy/dms-auth-service.service` (installed to `/etc/systemd/system/`, then `systemctl enable --now dms-auth-service`). It restarts the service on failure, runs it as `www-data`, applies systemd hardening and does not restart-loop on a configuration error (exit code 78).
   - Linux with Supervisor (the style DMS already uses for the queue worker): `deploy/dms-auth-service.supervisor.conf`.
   - Windows host: `deploy/install-windows-service.ps1 -InstallDir <publish folder> -DmsStorageDir <storage folder>` (registers the `DmsAuthService` Windows service under a virtual service account, automatic restart on crash, read-only access to the two storage folders, firewall rule for port 9443).
4. Open the chosen PC-facing port (default TCP 9443) in the firewall for the lab network. The backend channel needs no firewall rule.

Supervision: the process exits with a clear message and code 78 on a configuration error; otherwise the supervisor restarts it after a crash. It reports its health to the backend every minute (shown on the Bridges & directory health page), and `GET /v1/health` can be used by a monitor. A directory call the LDAP library never returns from (for example a TLS handshake a server never finishes) cannot freeze the service: calls run on their own threads, the connection is never closed under a blocked call, new calls are refused while 8 or more are stuck, and if one stays stuck for 5 minutes the process exits with code 75 so the supervisor restarts it (the Windows installer sets `sc failureflag` for this).

### Foreground run for the lab

```
export AuthService__Server__TlsCertificatePath=/path/fullchain.pem
export AuthService__Server__TlsKeyPath=/path/privkey.pem
export AuthService__Backend__BaseUrl=http://127.0.0.1:8000
export AuthService__Backend__TokenFile=/path/service.token
dotnet run --project src/Dms.Identity.AuthService
```

(On Windows PowerShell use `$env:AuthService__Server__TlsCertificatePath = '...'`.) Stop it with Ctrl+C.

## Delegated Samba permission (what the reset account may do)

Create a dedicated account (for example `svc-dms-reset`) and a managed OU (for example `OU=DMS Users,DC=lab,DC=test`). Do **not** make the account a Domain Admin. Grant it only, on the managed OU and below:

- list and read users: `LC`, `RP`;
- **Reset password** (extended right `00299570-246d-11d0-a768-00aa006e0529`): this is what allows setting `unicodePwd` without the old password;
- write the marker attribute (default `adminDescription`) and `userAccountControl` (to enable a freshly provisioned account): `WP` on those two attributes;
- create user objects (only if auto-provisioning is on): `CC` for the `user` class (`bf967aba-0de6-11d0-a285-00aa003049e2`).

With Samba this is done on a DC with `samba-tool dsacl set`, for example:

```
SID=$(samba-tool user show svc-dms-reset | sed -n 's/^objectSid: *//p')   # or: wbinfo -n svc-dms-reset
OU="OU=DMS Users,DC=lab,DC=test"

# list + read properties
samba-tool dsacl set --objectdn="$OU" --sddl="(A;CI;LCRP;;;$SID)"
# reset password
samba-tool dsacl set --objectdn="$OU" --sddl="(OA;CI;CR;00299570-246d-11d0-a768-00aa006e0529;bf967aba-0de6-11d0-a285-00aa003049e2;$SID)"
# create user objects (auto-provisioning)
samba-tool dsacl set --objectdn="$OU" --sddl="(OA;CI;CC;bf967aba-0de6-11d0-a285-00aa003049e2;;$SID)"
# write the marker attribute and userAccountControl: look up each schemaIDGUID first
ldbsearch -H /var/lib/samba/private/sam.ldb -b "CN=Schema,CN=Configuration,DC=lab,DC=test" "(lDAPDisplayName=adminDescription)" schemaIDGUID
samba-tool dsacl set --objectdn="$OU" --sddl="(OA;CI;WP;<schemaIDGUID of adminDescription>;bf967aba-0de6-11d0-a285-00aa003049e2;$SID)"
samba-tool dsacl set --objectdn="$OU" --sddl="(OA;CI;WP;<schemaIDGUID of userAccountControl>;bf967aba-0de6-11d0-a285-00aa003049e2;$SID)"
```

(`ldbsearch` prints the GUID base64-encoded; convert it to the dashed GUID form, or read it from the AD schema documentation. The exact SDDL strings must be verified in the lab with `samba-tool dsacl get --objectdn="$OU"` and a test password reset: see "Needs lab verification".) Enable LDAPS on every DC (a `tls enabled = yes` server certificate from the DMS internal CA) because `unicodePwd` can only be written over an encrypted connection. Active Directory password complexity and length rules still apply to the typed password; a password AD refuses is reported as `unavailable` with reason `ad_rejected_password` (align the AD policy with the OpenLDAP policy).

OpenLDAP side: the search account needs read access to the user entries and to the operational attributes `pwdChangedTime`, `pwdAccountLockedTime`, `pwdReset` and `pwdEndTime` (ppolicy). Users must be allowed to change their own password through the Password Modify operation for the change-password flow.

## Design notes and limits

- **Checks are independent of the stored AD password.** Nothing but the marker is stored in AD; if an administrator changes an AD password by hand, the marker still matches and AD is not re-aligned until the OpenLDAP password changes. Clear the marker to force an alignment.
- **sAMAccountName** is the OpenLDAP username attribute value, unchanged. If it is longer than 20 characters or contains `" / \ [ ] : ; | = , + * ? < > @` (or ends with a space or dot) the user gets `not_provisioned` with reason `invalid_sam_account_name: ...`; it is never silently renamed.
- **Everything AD-side runs on the configured write DC** (lookup, create, password write, bind test), so a read right after a write never hits replication lag. The other DCs are only probed for the health report.
- **ppolicy:** `System.DirectoryServices.Protocols` does not return response controls on a simple bind, so the ppolicy response control cannot be read directly. The decoder for it is implemented and tested (`PpolicyResponse`), but the bridge maps lock, expiry and must-change from the policy attributes read together with the user (`pwdAccountLockedTime`, `pwdEndTime`, `pwdReset`): a refused bind on an account with `pwdAccountLockedTime` is `locked`; a successful bind with `pwdEndTime` in the past is `expired`; a successful bind with `pwdReset=TRUE` is `must_change`. A stale `pwdAccountLockedTime` (lock time passed but no successful bind yet) can show `locked` instead of `denied` for one wrong attempt. `ppolicy_hide_lockout` on the server hides lockout from the bind answer but not from these attributes.
- **Passwords in memory:** the LDAP library needs the password as a .NET string for a bind, which cannot be wiped. Byte buffers the service controls (UTF-16LE `unicodePwd` value, Password Modify request) are zeroed right after use with `CryptographicOperations.ZeroMemory`. Passwords are never logged, returned, or put in exceptions or `ToString()` output (covered by tests).
- **Empty passwords are rejected** before any bind (an empty password would be an anonymous bind that "succeeds").
- **Unknown user and wrong password give the same answer** (`denied`, `invalid_credentials`).
- **Several domain controllers.** After the write DC accepted `unicodePwd` + marker, the same change is written in parallel to the other writable DCs (`Samba:AlignDcs`, default every `Samba:Hosts` entry except `WriteDc`; switch off with `Samba:AlignOtherDcs=false`), each within `Samba:AlignDcTimeoutMs` (default 1500 ms), best effort. The response `timings_ms` gains `ad_replica_write`, `ad_replicas_ok`, `ad_replicas_failed`; failures are logged as counts only. The write DC's own write stays authoritative and replication remains the fallback. A different design (target the PDC emulator only) was not chosen: it needs FSMO discovery and still leaves the user waiting on replication to the DC Kerberos picks.
- **Half-provisioned accounts.** Creation makes the account disabled and tags it `description=dms-provisioned`. A disabled account with that tag and an empty marker is finished at the next sign-in (password + marker + enable, reason `half_provisioned_completed`). Any marker (`dms-off:<unix time>`, `dms-pwd:...`, other text) or a missing tag keeps `disabled` / `ad_account_disabled`. Accounts created by older versions have no tag and, if stuck, need one manual enable (or set the `description` attribute to `dms-provisioned`).
- **Password policy group** (`Samba:PasswordPolicyGroupDn`, optional DN inside `Samba:BaseDn`). A created or completed account is added to this group (`member`) before its first password is written, so the fine-grained password policy (PSO) applies to that password; "already a member" is success and a failure is only logged. The reset account needs `WriteProperty` on `member` of that group object only.
- **Change password** (`op: change_password`): old password is verified, OpenLDAP is changed with the Password Modify extended operation (`1.3.6.1.4.1.4203.1.11.1`, authenticated as the user, so ppolicy applies), then AD is aligned with the new password and the new `pwdChangedTime`. If the AD step fails after OpenLDAP changed, the answer is `unavailable` (`ad_align_failed_after_change`) and the next sign-in repairs AD because the marker no longer matches. A new password refused by policy is `denied` (`new_password_rejected`).
- **mTLS:** Kestrel requests the client certificate but does not use the machine trust store; `DeviceCertificateValidator` checks the chain against the issuing CA delivered by the backend (an intermediate may be the only anchor), validity, client-authentication usage and the revoked-serial list. There is no CRL/OCSP in v1.
- **Back-pressure:** logons never wait for the backend. Events go to a bounded in-memory queue (drop oldest), shipped in batches with exponential back-off.

## Testing

```
dotnet test identity/auth-service          # all unit tests; no LDAP server or network needed
dotnet run --project identity/auth-service/src/Dms.Identity.AuthService.LoadTest -- --help
```

Load test (target: 1,000 concurrent verifications):

```
export DMS_LOADTEST_PASSWORD='<password of the test users>'      # never on the command line
export DMS_LOADTEST_CERT_PASSWORD='<password of the pfx files>'
dotnet run -c Release --project identity/auth-service/src/Dms.Identity.AuthService.LoadTest -- \
  --url https://dms-server:9443 --ca ca.pem --cert dev1.pfx --cert dev2.pfx --users-file users.txt --requests 5000 --concurrency 1000
```

It prints requests per second and p50 / p95 / p99 latency and a count per outcome. The default limits (5 per user, 30 per device per minute) will answer most of a big run with `rate_limited`: for the test raise them in the dashboard and use many user names and several device certificates, in a lab only. Do not point it at production directories with real users.

## Needs lab verification

- LDAPS server-certificate verification through the library on Linux (libldap): the code verifies against the configured CA PEM and the host name in the verify callback; confirm it is honoured on Ubuntu 24.04, and if not, set `LDAPTLS_CACERT` for the process as a fallback.
- StartTLS (`"encryption": "starttls"`, port 389, STARTTLS extended operation before the first bind, same CA and host-name checks as LDAPS): confirm on Windows (wldap32) and Linux (libldap) against the real DCs. The lab antivirus re-signs port 636 but not 389, which is why StartTLS exists. Setting `encryption` to `ldaps`, `starttls` or `none` (OpenLDAP lab only, with `allow_insecure`) replaces the old `UseLdaps` switch (true = ldaps, false = none); the port defaults to 636 for ldaps and 389 otherwise. Samba AD never accepts `none`.
- That Samba accepts `unicodePwd` plus marker plus `userAccountControl` in one modify with the delegated account and the SDDL above, and that user creation with `userAccountControl=514` followed by enable works.
- That OpenLDAP ppolicy attributes (`pwdAccountLockedTime`, `pwdEndTime`, `pwdReset`) are readable with the search account and map to the right statuses on your server configuration.
- The Password Modify extended operation against your OpenLDAP (including ppolicy rejection codes mapping to `new_password_rejected`).
- Throughput for 1,000 concurrent requests (the LDAP library is blocking; calls run on the thread pool, bounded by the pool size of 8 connections per directory by default, so raise `PoolSize` if the lab directories can take it).
- Backend payload names (config, events, health) against the backend module built from the same contract.
