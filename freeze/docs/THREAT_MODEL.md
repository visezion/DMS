# DMS Freeze - Threat Model (STRIDE)

Status: foundation iteration. This is an analysis, not a test report. **No control below has been exercised against an
adversary.** "Status" says whether a control is in the contract, in existing code, or still a requirement. Controls and
requirement IDs (SR-nn) are in `SECURITY_MODEL.md`; architecture and trust boundaries (TB-1 to TB-9) are in `ARCHITECTURE.md`.

## 1. Method

STRIDE per component: **S**poofing, **T**ampering, **R**epudiation, **I**nformation disclosure, **D**enial of service,
**E**levation of privilege. Each row has an ID, the threat, the STRIDE letters, the control, and a status:

| Status | Meaning |
|---|---|
| Contract | Required by `INTEGRATION_CONTRACT.md`; implementation not verified here |
| Exists | Present in code today (baseline or engine), not necessarily tested |
| Requirement | Not yet specified or built; tracked as SR-nn or a test |
| Open | A risk without an agreed control |
| Accepted | Residual risk the design does not try to remove |

## 2. Attacker profiles

| ID | Profile | Capability |
|---|---|---|
| A1 | Standard user at the keyboard | Interactive session, no administrative rights, can reboot, can power-cycle |
| A2 | Malware as a standard user | Runs code in a user session; can write to user-writable locations, including some ProgramData subfolders |
| A3 | Local administrator (insider or compromised) | Can run as Administrator and, with tools, as SYSTEM |
| A4 | Network attacker | Can observe or inject LAN traffic, can send HTTP requests to the server |
| A5 | Compromised DMS server or database | Reads the database and `.env`, can sign commands |
| A6 | Compromised server administrator account | Valid session or API token with some or all `protection.*` permissions |
| A7 | Supply-chain attacker | Can alter a build, a dependency or a hosted installer |
| A8 | Physical attacker | Boots other media, reads the disk offline |
| A9 | Operator error | Not an attacker, but the most likely cause of data loss |
| A10 | Prompt-injection through telemetry | Controls text the AI assistant reads (host names, process names, event text) |

Out of scope: attackers who control firmware, the boot sector or the hypervisor.

## 3. DMS server and API (TB-1, TB-2)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| SRV-1 | A stolen admin session or API token thaws or uninstalls devices at scale | S, E | RBAC slugs, MFA on web login, approvals for uninstall, recovery, formatting and driver install, audit entry per mutation | Contract. **API login ignores MFA (F-14); step-up requirement SR-12** |
| SRV-2 | Someone with database write access inserts a job; the server signs whatever is in the table at check-in | T, E | Database access control, audit, small set of people with `protection.*` | Accepted: compromise of the database is compromise of the fleet |
| SRV-3 | An administrator denies having thawed a device | R | Audit entry with actor, IP, request id, before and after | Exists. The hash chain is unverified and forks under concurrency (F-13): **Requirement** a verification command |
| SRV-4 | Recovery secrets disclosed from the database and `.env` | I | Laravel `Crypt`; show-once; never in list APIs or logs; `protection.recovery` only | Contract. Application key and database are usually on one host. Accepted with a recommendation to separate them. |
| SRV-5 | Oversized or malformed `protection` payloads, event floods, unbounded event growth | D | Events capped at 100 per report; unknown keys tolerated but bounded; throttles; retention job | Contract for the cap. **Requirement:** payload size limit and event retention |
| SRV-6 | A forged check-in for a device id replaces its recovery key or reports `protected` | S, T | Signed device requests mandatory for devices with the engine (SR-02); a different recovery key is accepted only from a request signed with the device's key, and is otherwise refused and recorded as `recovery_key_refused` (SR-03) | Replacing a key: **Exists**, a signed request is needed. Reporting `protected`: **Requirement.** Devices without a registered signing key may still send unsigned requests (F-03), so a forged check-in can still report state, and deliver a first key, for such a device |
| SRV-7 | A malicious `workstation_protection` policy sets dangerous exclusions or disables protection fleet-wide | T, E | Engine rejects dangerous exclusions; policy carries configuration only and cannot force a mode on an initialised engine; `protection.manage` separate from `protection.operate` | Contract |
| SRV-8 | The legacy server rewrite of failed UWF results hides non-protection | T | Not applied to `workstation_protection`; protection state comes from the report only | Exists for `uwf` rules (F-01); Requirement not to reuse |
| SRV-9 | Default administrator `admin@example.com` / `admin123` | S | Installation guide requires changing it | Open (F-15) |

## 4. DMS agent (TB-2, TB-4)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| AGT-1 | A forged or replayed command executes on the device | S, T | Ed25519 envelope, TTL, nonce, sequence; `command_id` idempotency | Exists; replay set is memory-only (F-11), covered for protection jobs by idempotency |
| AGT-2 | `DMS_SIGNATURE_BYPASS` set on the endpoint disables verification | T, E | Protection jobs verified regardless (SR-01) | **Requirement** (F-02) |
| AGT-3 | The device request-signing private key is read by a standard user and used to impersonate the device | S, I | ACL hardening and DPAPI for the key file (SR section 4.2) | **Requirement** (F-17): the key is plaintext and not in the hardened list |
| AGT-4 | Agent binaries replaced | T | Integrity manifest and self-heal (manifest created on first run, unsigned) | Exists, weak; code signing missing (`IMPLEMENTATION_STATUS.md` section 11) |
| AGT-5 | A standard user plants `pending-restore.json`, which the agent runs as SYSTEM at start | E | Hardening of `Restore\`; manifest signature | Open (section 6 of `IMPLEMENTATION_STATUS.md`). Not verified whether inherited ProgramData permissions allow the write. |
| AGT-6 | `run_command`, enabled by default, and policy `reboot_command` run arbitrary text as SYSTEM | E | Signed envelope; optional allowlist (off by default) | Exists (F-12). Engine does not use such patterns (SR section 4.2) |
| AGT-7 | A long job or hung child process blocks the check-in loop, delaying maintenance and reports | D | Orchestrator must not block check-ins; the engine uses its own timeouts | Requirement (F-08) |
| AGT-8 | The agent logs the recovery key or challenge | I | Never log secrets (SR-06) | Requirement |
| AGT-9 | `uninstall_agent` deletes `C:\ProgramData\DMS`, including the engine's data, while protection is on | T, D | Skip the Freeze directory; refuse while protected (SR-04) | **Requirement** (F-06) |
| AGT-10 | Agent state on the protected volume reverts, so the device loses its identity | D | `dms_agent_state` preset (F-05) | Contract |

## 5. Engine service, local API and console (TB-4, TB-5, TB-8)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| ENG-1 | Engine state edited to change the mode | T | Directory ACL; reconciliation at every boot; drift event. Slot checksums detect corruption, **not** deliberate edits. | Exists/Contract. Administrator editing is accepted (assumptions) |
| ENG-2 | A restore reverts engine state: counters, challenge records, lockouts, deadline | T, D | Directories excluded **and verified effective in the session** (C-2); test X-01 | Contract with caveat; Requirement |
| ENG-3 | The engine service is stopped | D | Provider keeps protecting; the report shows `engine.reachable = false` and `source: agent_probe`; server shows the device status; service failure actions restart it | Requirement for failure actions |
| ENG-4 | Events deleted before delivery | R | UUID events cannot reveal a gap. Add per-install sequence numbers. | Open (recommendation) |
| ENG-5 | Local password brute force | S, E | PBKDF2 with at least 100,000 iterations; lockout like recovery codes | Contract for hashing; **Requirement** for lockout (SR-14) |
| ENG-6 | A fake probe makes the engine report `protected` | T | Report only from provider read-back; failed probe is `unknown` or `error`; allowlisted edition plus positive evidence of the filter | Contract; engine code implements it |
| ENG-7 | Maintenance leaves a device thawed after the agent or server vanishes | D, T | Engine-owned deadline re-requests the prior mode for the next boot; event `maintenance_deadline_enforced` | Contract. The current session stays thawed until a restart (OQ-5) |
| ENG-8 | Any SYSTEM process can call the engine, including an attacker's SYSTEM task | E | None beyond identity. Candidate: check the caller image. | Accepted for the stated model (C-6, OQ-4) |
| ENG-9 | Engine crash loop or unbounded log and event growth fills the disk | D | Rolling logs, bounded stores, service recovery policy | Requirement |

### Named pipe (TB-4, TB-5)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| PIPE-1 | **Pipe squatting:** an attacker creates `dms-freeze-v1` before the service and receives a password or recovery code | S, I | Service creates the first instance; clients verify the server process is the `DmsFreeze` service (SR-07) | Requirement |
| PIPE-2 | A standard user or remote client connects | E | ACL SYSTEM and Administrators; remote clients rejected; impersonation check on each request | Contract |
| PIPE-3 | Oversized frame, slow-loris, instance exhaustion | D | Maximum frame size, read timeout, instance limit | Requirement |
| PIPE-4 | A privileged client's identity is not recorded | R | Engine events record the caller SID or name for every mutating request | Requirement |
| PIPE-5 | Recovery key transits the pipe to the agent | I | Pipe local, ACL SYSTEM and Administrators | Contract |

### Console

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| CON-1 | Password typed on the command line is stored in history or visible in the process list | I | Prompt without echo; refuse a password argument | Requirement |
| CON-2 | A standard user wants status and cannot get it | D | No read-only interface for standard users in the contract | Accepted (limitation) |
| CON-3 | The console is launched through a SYSTEM shell by an attacker | E | See ENG-8 | Accepted |

## 6. Recovery codes and local password (TB-9)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| REC-1 | Online guessing of the 10-digit response | S, E | 5 failures then 15-minute lockout, single use, 24-hour expiry; about 4.8e-8 chance per day at the limit | Contract |
| REC-2 | A restore resets lockouts or used-challenge flags, enabling replay and unlimited guessing | T | State directory excluded and effective (C-5, X-01) | Contract with caveat |
| REC-3 | Secret substitution: a forged check-in replaces the server's copy so the attacker's responses validate | S, T | A different key replaces the stored one only from a request signed with the device's key. An unsigned one is refused, not acknowledged, and recorded as a critical event (SR-03). The forget action needs `protection.recovery`, a reason and an audit entry, and `protection.recovery` can already compute codes for every device | Exists for replacement. Open for a first key: a forged unsigned check-in can still deliver the first key of a device that has none (also after an administrator forgot the key), and signed requests stay optional for devices without a registered key (F-03, SR-02) |
| REC-4 | Secret theft from the server (database plus application key) gives recovery for every device | I | Encryption, limited `protection.recovery`, audit of every computed response, key separation | Accepted with controls |
| REC-5 | Social engineering of the help desk | S | Verify the requester's identity and device before reading a response; the audit shows who computed it | Procedure (`ADMINISTRATOR_GUIDE.md`) |
| REC-6 | A local administrator reads the DPAPI `LocalMachine` secret on the device and computes responses | I, E | None possible: any administrator can decrypt `LocalMachine` data | Accepted; the same administrator can already stop the filter |
| REC-7 | Device clock moved back to keep a challenge alive | T | None | Accepted |
| REC-8 | The local password hash is cracked offline | I | PBKDF2 600,000 iterations server default, 100,000 minimum on the device; needs administrator to read | Accepted. The plaintext passes through the server request once. |
| REC-9 | Recovery secret not rotated after an emergency recovery | I | Rotate and re-deliver | Requirement (recommendation) |

## 7. Releases and artifacts (TB-3)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| REL-1 | A tampered engine installer is deployed | T, E | SHA-256 and size in the signed payload; signed, expiring download URL; code signing once a certificate exists | Requirement (F-07). The existing agent updater treats the hash as optional. |
| REL-2 | Downgrade to a vulnerable engine version | T | Reject lower versions without an explicit flag, `protection.releases` and approval | Requirement |
| REL-3 | A compromised `protection.releases` account publishes a malicious release | E | Approval for engine install on the fleet; audit; staged rollout | Open (no rings today, section 15 of `IMPLEMENTATION_STATUS.md`) |
| REL-4 | Build on the web server or an unpinned dependency is subverted | T | Build in CI; pinned versions; locked restore; published hashes | Requirement (`SECURITY_MODEL.md` section 8) |
| REL-5 | Man-in-the-middle of the download | T, I | TLS plus hash in the signed envelope | Exists/Contract |
| REL-6 | The installer leaves the machine half-configured when interrupted | D | Installer records previous state; idempotent; verify after install | Requirement |

## 8. Native driver (future, TB-7)

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| DRV-1 | The IOCTL channel gives raw block access or arbitrary kernel memory access | E, I | No such IOCTL; SDDL SYSTEM and Administrators; `METHOD_BUFFERED`; explicit required access | Design (`DRIVER_DESIGN.md` sections 6 and 12) |
| DRV-2 | A driver bug causes boot failure or silent corruption | D, T | Fail open and report; `ERROR_NORMAL`; Driver Verifier; HLK; staged pilot; recovery procedure first | Design |
| DRV-3 | The driver is classed as a vulnerable or abusable driver and blocked | D | No raw-storage access; follow the Driver Security Checklist | Design |
| DRV-4 | Baseline modified through BypassIO, TRIM, offload, dump or hibernation paths | T | Veto BypassIO; intercept data-set management; pagefile and dump off protected volumes; Fast Startup off | Design |
| DRV-5 | Safe Mode boots unprotected and a user persists changes | T | Documented limitation; administrator rights needed to enter Safe Mode | Accepted (decision OQ-D2) |
| DRV-6 | Unsigned or test-signed build ships | E | Signing prerequisites; no test signing in production | Blocked until certificate exists |
| DRV-7 | The driver is used to hide something | E | Forbidden techniques list | Design |

## 9. AI-originated actions

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| AI-1 | Prompt injection through telemetry (a host or process name carrying instructions) leads the assistant to recommend "thaw" or "uninstall" | T, E | Actions come from a catalog and pass guardrails; protection actions need human approval; the four always-human actions cannot be auto-executed | Contract. The guardrail deny-list is substring based and bypassable (`IMPLEMENTATION_STATUS.md` section 14) |
| AI-2 | An autonomous policy set to auto-execute applies a protection action | E | Contract: AI-originated protection actions use the existing approval workflow | Contract; backend tests should assert it |
| AI-3 | Protection reports, host names or secrets leave the deployment to the model provider | I | Redaction setting exists (`assistant_redact_behavior_details`, default true); recovery keys, challenges and hashes excluded from assistant context | Requirement (SR-06) |
| AI-4 | Hallucinated or stale advice acted on | T | Evidence links, approval, rollback hints | Exists |

## 10. Exclusions abuse

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| EXC-1 | An exclusion lets malware persist (run keys, services, startup folders, drivers, scheduled tasks) | T, E | Deny-list; engine rejects with `exclusion_denied`; report lists active exclusions so the server can flag drift from policy | Contract. **Recommendation:** server-side drift alert on `exclusions` |
| EXC-2 | Path tricks: short 8.3 names, `\\?\` prefixes, forward slashes, trailing dots or spaces, alternate data streams, volume GUID paths, environment variables, case | T | Path normalisation before matching (`PathNormalizer`). The server mirror removes trailing dots and spaces and refuses alternate data streams and names that look like 8.3 short names (S-3) | Exists; adversarial tests X-04 |
| EXC-3 | A junction or symbolic link inside an excluded folder points into a denied location | T | Unknown how UWF resolves the target. Candidate: refuse exclusions that contain reparse points. | Open: lab test |
| EXC-4 | An excluded user-writable folder holds something that SYSTEM later executes (for example the restore manifest) | E | The `dms_agent_state` preset must not cover directories whose contents run as SYSTEM (SR-13); owner-only ACL on excluded directories | Requirement |
| EXC-5 | An exclusion is added but not yet effective, so the engine trusts state that will not persist | T, D | Verify effectiveness in the session (C-2) | Requirement |
| EXC-6 | Excluding `bootstat.dat` or hive files breaks the machine (documented stop error 0x7E) | D | Microsoft's never-exclude set in the deny-list | Contract superset; add explicitly (C-3) |
| EXC-7 | `domain_trust` implemented as a raw `$MACHINE.ACC` exclusion, which Microsoft says not to do | T | Use `PersistDomainSecretKey` (C-1) | Requirement |

## 11. Uninstall prevention and removal

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| UNI-1 | A standard user removes or disables the engine | E | Service and files owned by SYSTEM and Administrators; standard users cannot stop services by default | Requirement for the installer ACLs |
| UNI-2 | An administrator disables UWF with `uwfmgr` behind the engine's back | T | Engine reconciles at every start and reports drift; `unprotected` or `error` shows in the server | Design. Not prevented. |
| UNI-3 | Engine removed while volumes are protected leaves UWF configured with nothing managing it | D | `protection_engine_uninstall` refused while protected (current or next); `uninstall_agent` the same (SR-04) | Contract / Requirement |
| UNI-4 | A legitimate removal is impossible, so the product traps the administrator | D | Recovery guide; offline removal from WinRE; no self-defence code; the driver never blocks its own removal | Requirement (rule 6) |
| UNI-5 | The tamper protection watchdog and self-heal restore a removed component | D | The legacy agent watchdog restarts its own service every 2 minutes. Document it and give the removal order in `RECOVERY_GUIDE.md` | Exists |

## 12. Tenant isolation

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| TEN-1 | One tenant reads another tenant's protection state, events or recovery key | I | `tenant_id` and `BelongsToTenant` on every new table; RBAC; recovery key access needs `protection.recovery` in the tenant | Contract. **Open:** isolation tests skip in standalone mode, so there is no evidence |
| TEN-2 | A scope bypass (`withoutGlobalScope`) or a query outside the scoped models leaks rows | I | Code review checklist; tests with two tenants | Requirement |
| TEN-3 | A forged unsigned device request is attributed to a tenant through the `device_id` in the body | S, I | Signed requests (SR-02) | Requirement (F-03) |
| TEN-4 | A platform administrator's context switch exposes another tenant's secrets | I | Audit tenant switches; restrict who can switch | Exists (switch is audited? not verified) |

## 13. Audit integrity

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| AUD-1 | Rows updated or deleted | T, R | Database triggers refuse update and delete (SQLite, PostgreSQL, MySQL) | Exists, untested. A database administrator can drop the triggers. |
| AUD-2 | The chain forks when two requests write at once | T | Serialise the previous-hash read | Open (F-13) |
| AUD-3 | A row cannot be re-hashed from its columns (a timestamp is hashed but not stored) | R | Store the timestamp or hash only stored columns | Open |
| AUD-4 | Nothing verifies the chain, so tampering is not detected | R | Verification command and scheduled check | Open |
| AUD-5 | Device events can be deleted before delivery | R | Sequence numbers (ENG-4) | Open |
| AUD-6 | Audit rows contain secrets | I | Never write the recovery key or password hashes into `before` or `after` | Requirement (SR-06) |

## 14. Other data-exposure paths

| ID | Threat | STRIDE | Control | Status |
|---|---|---|---|---|
| DAT-1 | Remnants of a discarded session remain in the pagefile, the hibernation file or a crash dump, which the UWF provider does not filter | I | Disable hibernation and Fast Startup; place the pagefile on an unprotected volume, clear it at shutdown by policy, or encrypt with BitLocker | Accepted limitation; documented in `KNOWN_LIMITATIONS.md` |
| DAT-2 | A RAM overlay holds plaintext, and a disk overlay holds plaintext unless the medium is protected | I | RAM overlay or a protected medium; ephemeral-key encryption is future work | Design |
| DAT-3 | BitLocker recovery keys or protection report details exposed in diagnostics | I | Do not collect recovery passwords; report only per-volume state | Requirement |

## 15. Top risks for the foundation iteration

1. Signed-request enforcement (SRV-6, REC-3, SR-02). A forged unsigned check-in can no longer replace a stored recovery key: a different key needs a signed request. It can still deliver a first key, and report state, for a device without a registered signing key, because signed requests stay optional for those devices (F-03). A device whose key expired after a year without a verified request is in the same position until its key is renewed (F-18; before its fix on 2026-11-28 every key expired one year after enrollment). Until `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` is set, a forged check-in can still undermine recovery for those devices.
2. State durability of the engine directories whenever an exclusion is not yet effective in the current session (ENG-2, REC-2, EXC-5).
3. Signature bypass and artifact verification for protection job types (AGT-2, REL-1).
4. Pipe squatting and frame limits (PIPE-1, PIPE-3).
5. API login without MFA (SRV-1).
6. No evidence of tenant isolation (TEN-1).
7. Audit chain that cannot be verified (AUD-2 to AUD-4).
