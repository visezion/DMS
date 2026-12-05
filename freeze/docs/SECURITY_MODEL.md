# DMS Freeze - Security Model

Status: design and requirements for the foundation iteration. Nothing here has been tested against an adversary. Where a
control exists in code today it is cited; where it is a requirement for the integration it is marked "Requirement". The threats
behind these controls are analysed in `THREAT_MODEL.md`.

## 1. Security objectives

1. **Integrity of protection state.** The state a device reports is the state its provider confirmed. A mode change only
   happens through an authenticated, authorised path.
2. **Controlled recoverability.** An authorised administrator can always thaw, recover or remove the product, online or offline.
   An unauthorised person cannot.
3. **Confidentiality of recovery material.** The recovery secret, the local console password hash and the signing keys are
   never logged, never returned by list APIs and never sent in the clear.
4. **Accountability.** Every protection mutation, on the server and on the device, produces an audit record with an actor.
5. **No new attack surface for malware.** No hidden components, no raw-disk access channel, no way for a standard user to
   persist code through exclusions.
6. **Honest scope.** Reboot-to-restore removes software and settings changes that live on protected volumes. It does not
   replace antivirus, EDR or backups (`KNOWN_LIMITATIONS.md`).

### Assumptions

- Attackers of interest are standard interactive users, malware running with standard-user rights, a network attacker on the
  LAN, and a compromised or careless server administrator.
- Local administrators and SYSTEM are **trusted but fallible**. Anything running as Administrator or SYSTEM can disable the
  filter, stop the engine or edit its state. The design raises the cost, detects and records that, and reconciles the provider
  to the requested mode at every boot. It does not claim to stop a malicious administrator.
- The DMS server operator is trusted with the command-signing key. A compromised server can sign any command, including a
  fleet-wide thaw. Controls therefore concentrate on approvals, audit and rate of change, not on making the signer untrusted.

## 2. Assets

| Asset | Where | Protection |
|---|---|---|
| Requested mode, restart counter, maintenance session | `C:\ProgramData\DMS\Freeze\state` | Directory ACL SYSTEM and Administrators; excluded from write redirection; atomic two-slot files |
| Recovery secret (32 bytes) | `...\Freeze\secrets` (DPAPI `LocalMachine`); encrypted copy on the server (Laravel `Crypt`) | File ACL; shown to the server once; never logged |
| Local console password hash | `...\Freeze\secrets` | PBKDF2-HMAC-SHA256, 16-byte salt, 32-byte key, at least 100,000 iterations enforced by the engine, constant-time compare |
| Recovery challenge and lockout state | `...\Freeze\secrets` | Same; must survive restores (open issue C-5) |
| Engine events and logs | `...\Freeze\events`, `...\logs` | Same directory protections |
| Server command-signing key | `storage/app/keys/<kid>.sk` on the server | Plaintext base64 file today (finding F-16) |
| Device request-signing key | `C:\ProgramData\DMS\device-request-signing.sk.b64` | Plaintext base64; not in the ACL hardening list (finding F-17) |
| Overlay contents | RAM, or a disk medium that is not a protected volume | Gone at restart. Plaintext while it lives. |
| Audit records | `audit_logs` on the server | Append-only triggers; hash chain (unverified, finding F-13) |
| Engine installers | Server storage, signed download URL | SHA-256 and size in the signed payload; no code signature yet (finding F-07) |

## 3. Roles and permissions

Server permissions (contract section 8):

| Slug | Grants |
|---|---|
| `protection.view` | All Workstation Protection pages, read-only |
| `protection.operate` | Freeze, thaw, restart, power, notify, status and diagnostics commands |
| `protection.manage` | Protection policies, volumes, overlay, exclusions, schedules, blackout periods, settings |
| `protection.recovery` | Recovery codes, emergency recovery, engine uninstall |
| `protection.releases` | Engine releases, engine deploy and update |

`super-admin` receives all. Separation of duties is a deployment choice: give `protection.recovery` to a small group that does
not also hold `protection.releases`.

Human approval is **always** required for engine uninstall, emergency recovery, storage formatting and driver installation.
The approver needs the permission of the action (`protection.recovery` for the first two). The requester may approve their own
request unless the Protection Settings option `protection.approvals.require_distinct_approver` is on; it is off by default, and the
pages say which applies. Protection actions originated by the AI assistant or the autonomous engine use the existing approval
workflow; they are never auto-executed (contract section 8).

Device side: the engine accepts the SYSTEM identity (the DMS agent) as trusted; interactive administrators also need the local
console password, when one is configured, or a valid recovery code.

## 4. Controls by interface

### 4.1 Server and API

| Control | State |
|---|---|
| RBAC middleware on every protection route; every mutation writes an `AuditLogger` entry | Planned by the backend module; the middleware and logger exist (`RequirePermission`, `AuditLogger`) |
| Web login: captcha, lockout, TOTP, global `auth.require_mfa` policy | Exists; login-time paths untested (`IMPLEMENTATION_STATUS.md` section 12) |
| **API token login does not check MFA** | Gap (F-14). **Requirement:** protection mutations through the API need step-up or an MFA-bound token, or the API login must enforce MFA when it is enabled. |
| Requests from devices must be signed with the device Ed25519 key | Exists but optional for devices without a registered key (F-03). Each verified request renews the registered key, which expires only after a year without one (F-18, fixed 2026-11-28; `dms:device-keys:renew` renews an expired key). **Requirement:** devices that run the engine are set to `required_for_all`, or the protection endpoints reject unsigned requests. |
| Recovery key acceptance | Implemented, with a deviation from SR-03. The first key a device delivers is stored. A different `key_id` replaces the stored key only when the request was verified with the device's registered Ed25519 request-signing key (event `recovery_key_rotated`, audit `protection.recovery_key.rotated`). In an unsigned request it is refused: not stored, not acknowledged (so the engine keeps offering it), the stored key kept, a critical event `recovery_key_refused` and an audit entry `protection.recovery_key.refused` recorded once per key id. An administrator with `protection.recovery` can forget the stored key (reason required, audited) so that the next key is stored as a first key. First-write-wins per `install_id` was not used: the engine makes a new secret under the same install id when it cannot unprotect the stored one (`recovery_secret_regenerated`), and an install id can be forged as easily as a key. A device without a registered signing key (F-03) can still deliver a first key without proof. |
| Input validation: events capped at 100 per report, UUID ids, unknown keys tolerated, malformed reports leave no state | Planned by the backend module (tests named in the module's feature tests) |
| Idempotency through `command_id`; commands expire (default TTL, `expires_at`) | Planned |
| Tenant scoping on every new table (`tenant_id`, `BelongsToTenant`) | Planned. Tenant tests skip in standalone mode, so there is no evidence yet (`THREAT_MODEL.md` TEN-1). |

### 4.2 Signed jobs and the agent

| Control | State |
|---|---|
| Ed25519 signed envelope, TTL, nonce, sequence, `command_id` | Exists (`dms.command.v1`); end-to-end verification untested at baseline |
| `DMS_SIGNATURE_BYPASS=true` skips verification on the agent | Exists (F-02). **Requirement:** `protection_*`, `power_action`, `notify_users` and `wake_on_lan` jobs are verified or refused even when the bypass flag is set. |
| Replay set is in memory only | Exists (F-11). Idempotency by `command_id` covers protection jobs after an agent restart. |
| Handlers call the engine only through `Dms.Freeze.Client`; the agent never touches UWF directly for protection | Requirement |
| `protection_engine_install`: `sha256` and `size_bytes` are **mandatory**; the downloaded file is hashed before it runs; once artifacts are code-signed the signature is verified too; downgrade needs an explicit flag | Requirement (the existing `update_agent` treats the hash as optional, F-07) |
| `protection_engine_uninstall` refused while any volume is protected in the current or next session | In the contract (`state_conflict`). **Requirement:** `uninstall_agent` follows the same rule and never deletes `C:\ProgramData\DMS\Freeze` (F-06). |
| Maintenance tasks limited to the listed handler types plus `run_command`; covered by the outer signature | In the contract. `run_command` is on by default on agents and its allowlist is off (finding in section 10 of `IMPLEMENTATION_STATUS.md`). **Recommendation:** enable the agent allowlist on devices that run maintenance and review the hashes. |
| The engine never runs a command taken from policy (the old `reboot_command` pattern) | Requirement. Restarts use a documented API with an optional delay and message. |
| Agent state at `C:\ProgramData\DMS` | **Requirement:** ACL hardening extended to the request-signing key (and DPAPI protection for it), `Restore`, `Uwf` and `Telemetry`. |

### 4.3 Engine service and local API

| Control | State |
|---|---|
| Named pipe `\\.\pipe\dms-freeze-v1`, ACL SYSTEM and `BUILTIN\Administrators`, remote clients rejected | In the contract |
| Caller token verified by impersonation on every request, never cached per connection | In the contract |
| Frames: 4-byte length prefix. **Requirement:** a maximum frame size (for example 1 MiB), a read timeout, a maximum number of concurrent instances | Requirement |
| **Pipe squatting:** the service creates the first pipe instance (`FILE_FLAG_FIRST_PIPE_INSTANCE`) at start; clients verify that the pipe server process is the `DmsFreeze` service before sending a recovery code or a password | Requirement |
| Engine data directories owner-only and excluded from write redirection before protection is enabled, and verified effective in the session | In the contract (C-2 caveat) |
| Provider is the only code that touches UWF or the driver; reads are tri-state; a failed probe is never `unprotected` | In the contract; engine code follows it |
| Exclusion deny-list and presets (`exclusion_denied`) | In the contract; engine code implements it (`ExclusionPolicy`) |
| The engine reconciles the provider to the requested mode at every start and reports drift | Design (`ARCHITECTURE.md` section 5) |
| Service runs as LocalSystem with failure actions set to restart; no hidden service or process | Requirement for the installer |

### 4.4 Local console and local password

- The password is set through `protection_set_local_password`, which carries only a PBKDF2 hash
  (`pbkdf2-sha256$iterations$salt$hash`, server default 600,000 iterations). The plaintext reaches the server request once and is
  hashed there; it is not stored or logged.
- **Requirement:** the console prompts without echo, never accepts the password as a command-line argument, and applies the same
  five-failure, 15-minute lockout to password attempts as to recovery codes (the contract specifies the lockout only for codes).
- A standard user cannot reach the engine at all (pipe ACL). A status display for standard users would need a second, read-only
  interface that is not in the contract.

### 4.5 Recovery codes

Algorithm (contract section 7): response = first 8 bytes of `HMAC-SHA256(secret, "dmsfz-recovery-v1|" + challenge_digits + "|" + purpose)`
read as an unsigned big-endian 64-bit integer, modulo 10^10, zero-padded to 10 digits.

| Property | Value |
|---|---|
| Secret | 32 random bytes per installation, DPAPI `LocalMachine` on the device, encrypted with Laravel `Crypt` on the server |
| Purposes (domain separation) | `thaw_next_restart`, `unlock_console_60m`, `emergency_recovery` |
| Challenge | 9 random digits, expires after 24 hours, single use |
| Lockout | 5 failed attempts, then 15 minutes; both sides audit |
| Online guessing | A 10-digit response is about 33 bits. At most 5 guesses per 15 minutes is at most 480 per day, a success chance of about 4.8e-8 per day for a given challenge, before any other control. This is arithmetic on the contract's parameters, not a measurement. |
| Offline guessing | Impossible without the secret |
| Test vector | Contract section 7; both implementations must assert `2687275063` |

Requirements and cautions:

- Challenge, used-challenge and lockout state must survive restores, or a restore resets the lockout and re-enables replay
  (C-5, test X-01).
- The server holds the secret. Whoever holds the database and the application key can compute responses for every device. Limit
  `protection.recovery`, audit every response computed, and keep `.env` off the database host where possible.
- Recommendation: rotate the recovery secret after an `emergency_recovery` redemption and send the new key through the same
  one-time channel. This build has no rotate command; the server accepts a new key as described in section 4.1.
- Expiry uses the device clock. Moving the clock back extends a challenge; a local administrator can do that. Accepted.

### 4.6 Provider-specific controls

UWF provider: edition allowlist (exact `EditionID`); administrator required; all reads through WMI first; exclusions follow Microsoft's
never-exclude list; side effects of the first enable are reported; `PersistDomainSecretKey` for domain trust.

Native provider (future): the controls in `DRIVER_DESIGN.md` sections 6 and 12, in particular: no raw-access IOCTL, security
descriptor SYSTEM and Administrators on the control device, `METHOD_BUFFERED`, HVCI-clean build, Driver Verifier clean, HLK security
tests, no hooking, no hiding.

## 5. Cryptography summary

| Use | Mechanism |
|---|---|
| Command envelopes | Ed25519 (server key, `kid` in the keyset); canonical JSON; SHA-256 payload hash |
| Device requests | Ed25519 per-device key; message of method, path, timestamp, nonce, device id, body SHA-256 |
| Recovery responses | HMAC-SHA256 |
| Local password | PBKDF2-HMAC-SHA256, 16-byte salt, 32-byte key |
| Secrets at rest on the device | DPAPI `LocalMachine` |
| Secrets at rest on the server | Laravel `Crypt` (application key) |
| Transport | HTTPS with default validation. No pinning, no mTLS (`IMPLEMENTATION_STATUS.md` section 7). |
| Artifacts | SHA-256 and size in the signed payload; code signing planned when a certificate exists |

## 6. Audit and logging

- Server: every protection mutation writes an `AuditLogger` entry (action, entity, before and after, actor, request id, IP). The chain
  is not verified and can fork under concurrency (F-13). **Requirement:** a verification command and a documented export before the
  audit log is used as evidence in any dispute.
- Device: the engine keeps an append-only event store with UUID ids. Events are delivered with the report and acknowledged by id;
  the server inserts idempotently. **Recommendation:** add a monotonically increasing per-install sequence number to events so the server
  can detect deleted events (UUIDs alone cannot show a gap).
- Never log: the recovery secret, the `recovery_key` block, challenge responses, the local password or its hash, bearer tokens.
- The AI assistant must not receive recovery keys, challenges or password hashes in its context.

## 7. Tenant isolation

New models carry `tenant_id` and the `BelongsToTenant` trait. A platform administrator without a tenant sees all tenants. The
device endpoints derive the tenant from the device identified in the request, which is only trustworthy when the request is signed
(F-03). Isolation tests are skipped in standalone mode; run them with `DMS_STANDALONE_MODE=false` before claiming isolation.

## 8. Supply chain

- Server-built agent bundles run `scripts/build-agent.ps1` as a subprocess of the web application; the script downloads
  `dotnet-install.ps1` without a hash check and nothing signs the output (`IMPLEMENTATION_STATUS.md` section 11).
- Requirement for the `DMS-Freeze` repository: build engine artifacts in CI, not on the web server; pin SDK and package versions; restore
  in locked mode; publish SHA-256 sums; sign with a code-signing certificate once one exists; keep a release record with hash, size,
  version and source commit.
- Do not accept an engine version lower than the installed one unless the job carries an explicit downgrade flag, which needs
  `protection.releases` and an approval.

## 9. Residual risks and non-goals

- A malicious Administrator or SYSTEM process can defeat protection.
- A compromised server can sign fleet-wide commands.
- Offline attackers (boot from other media) can modify an unencrypted baseline; use BitLocker and firmware passwords.
- The pagefile, hibernation file and crash dumps live outside the filter on the UWF provider and can contain remnants of a discarded
  session (`KNOWN_LIMITATIONS.md`).
- No claim is made about malware that infects the firmware, the boot sector, an unprotected volume or removable media.

## 10. Requirement checklist for integration

| ID | Requirement | Checked by |
|---|---|---|
| SR-01 | Signature verification cannot be bypassed for protection job types | Agent test with the bypass flag set |
| SR-02 | Devices with the engine must send signed requests | Server test: unsigned check-in with `protection` rejected |
| SR-03 | The first recovery key is kept and audited. A different key is accepted only from a request signed with the device's key, and otherwise refused and audited (a deviation from first-write-wins per `install_id`, see section 4.1) | Server tests: a signed and an unsigned check-in (`ProtectionIngestionTest`), the forget action (`ProtectionAdminApiTest`, `ProtectionWebRecoveryTest`) |
| SR-04 | `uninstall_agent` leaves the Freeze directory and refuses while protected | Agent and server tests |
| SR-05 | Engine install requires `sha256` and `size_bytes` and verifies them | Agent test |
| SR-06 | Secrets never appear in logs, audit rows, API lists or assistant context | Test with seeded secret and log scan. The console password hash is redacted on Job Detail and in the jobs API (`ProtectionWebHooksTest`); it is still stored in the job and sent to the device |
| SR-07 | Pipe ACL, frame limit, first-instance creation, server verification by clients | Engine tests and manual check |
| SR-08 | Exclusion deny-list includes Microsoft's never-exclude set and rejects reparse-point tricks | Engine tests (X-04 in `TEST_PLAN.md`) |
| SR-09 | Engine directories owner-only and exclusion verified effective before state is trusted | Engine test X-01; VM test |
| SR-10 | Every protection mutation is audited with an actor | Backend tests |
| SR-11 | AI-originated protection actions are never auto-executed; the four always-human actions need approval | Backend tests |
| SR-12 | API login enforces MFA, or protection mutations need step-up | Backend test |
| SR-13 | `dms_agent_state` preset does not cover `Restore` or any directory whose contents the agent executes | Preset review |
| SR-14 | Local password attempts are rate limited | Engine test |
