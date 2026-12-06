# DMS Freeze - Architecture

Status: foundation iteration. `INTEGRATION_CONTRACT.md` is authoritative; where this file and the contract differ, the
contract wins and the difference is listed in `IMPLEMENTATION_STATUS.md` ("Open contract issues").

## 1. Scope and design rules

DMS Freeze adds reboot-to-restore workstation protection to the Device Management System (DMS). It is two products that can
be deployed together or apart:

- **DMS Enterprise** (existing): Laravel 11 server, .NET Windows agent, signed command envelopes, RBAC, MFA, audit log,
  approvals and AI-assisted remediation.
- **DMS Freeze engine** (new): a Windows service with a local API that owns the protection state of one machine. It works
  with no DMS server.

Rules that shape every decision below:

1. Original implementation. No vendor code, names or branding.
2. Two protection providers: Microsoft Unified Write Filter (UWF) and a native block-level copy-on-write filter driver.
3. The engine works without the DMS server, and protection stays in force when the server, the network or the DMS agent is unavailable.
4. Never report `protected` until the active provider has read the state back and confirmed it for the current session.
5. Overlay exhaustion never writes to the baseline.
6. Recovery and removal are always possible for authorised administrators.
7. Not a rootkit: the service, console and driver are visible, documented and removable. No hidden processes, no evasion.
8. Reboot-to-restore does not replace antivirus, EDR or backups.
9. No validation claim without evidence. What ran and what is blocked is recorded in `IMPLEMENTATION_STATUS.md`.

## 2. Components

| Component | Location | Runtime | Responsibility |
|---|---|---|---|
| Engine core | `freeze/src/Dms.Freeze.Core` | .NET 8 (`net8.0-windows`) | State machine, providers, persistence, recovery codes, exclusion policy, report builder |
| Engine service `DmsFreeze` | `freeze/src/Dms.Freeze.Service` | Windows service, LocalSystem | Hosts the engine and the local API, reconciles at boot, enforces deadlines |
| Client SDK | `freeze/src/Dms.Freeze.Client` | .NET 8 | Named-pipe client used by the DMS agent and the console |
| Local console `dmsfreeze.exe` | `freeze/src/Dms.Freeze.Console` | .NET 8 | Local command line and tray administration |
| Native storage engine (reference) | `freeze/storage-engine` | Portable C17, kernel-compatible subset | Block-level copy-on-write core, overlay format, persistent control block |
| Kernel driver | `freeze/driver` | WDK (WDM) | **Phase 4 pass-through prototype**: protects nothing, never loaded (see `DRIVER_DESIGN.md`) |
| DMS agent integration | `agent/` | Existing .NET 8 agent | Job handlers, protection report, maintenance orchestrator |
| DMS server module | `backend/` | Laravel 11 | Data model, API, scheduling, UI, RBAC, audit |

### Component diagram and trust boundaries

```
  Administrator (browser)                       Local administrator
          |  HTTPS, session, MFA                  (dmsfreeze.exe / tray)
          |  [TB-1]                                       |
          v                                               |  named pipe  [TB-5]
+------------------------------------+                    |
| DMS server (Laravel)               |                    |
|  Workstation Protection module     |                    |
|  RBAC protection.*  AuditLogger    |                    |
|  approvals / AI actions            |                    |
|  Ed25519 command signer            |                    |
+------------------+-----------------+                    |
                   | HTTPS check-in, signed jobs [TB-2]   |
                   v                                      v
+------------------------------------+  named pipe  +--------------------------------+
| DMS agent (service, LocalSystem)   |<------------>| Freeze engine service          |
|  job handlers                      |   [TB-4]     | DmsFreeze (LocalSystem)        |
|  maintenance orchestrator          |  Dms.Freeze  |  state machine, recovery codes |
|  protection report builder         |  .Client     |  events, boot reconciliation   |
+------------------------------------+              +----------------+---------------+
                                                                      | in-process [TB-6]
                                         +----------------------------+---------------+
                                         v                                            v
                              +---------------------+                    +------------------------+
                              | UWF provider        |                    | Native provider        |
                              | WMI first,          |                    | IOCTL client           |
                              | uwfmgr fallback     |                    |                        |
                              +----------+----------+                    +-----------+------------+
                                         | Windows feature                           | IOCTL [TB-7]
                                         v                                           v
                              +---------------------+                    +------------------------+
                              | uwfvol, uwfs, uwfreg|                    | dmsfz.sys              |
                              | (Microsoft)         |                    | BLOCKED, not written   |
                              +---------------------+                    +------------------------+

  Engine data  C:\ProgramData\DMS\Freeze\{state,events,logs,secrets}  excluded from protection [TB-8]
  Recovery secret: DPAPI LocalMachine on the device; encrypted copy on the server               [TB-9]
```

| Boundary | Crosses | Control |
|---|---|---|
| TB-1 | Browser to server | HTTPS, session, TOTP MFA on web login, RBAC slugs, audit entry per mutation |
| TB-2 | Server to agent | HTTPS; device requests signed with a per-device Ed25519 key; commands in `dms.command.v1` envelopes (Ed25519, TTL, nonce, sequence) |
| TB-3 | Server to artifact download | Time-limited signed URL plus SHA-256 and size in the signed payload |
| TB-4 | Agent to engine | Named pipe `\\.\pipe\dms-freeze-v1`, ACL SYSTEM and Administrators only, caller token verified by impersonation on every request, remote clients rejected |
| TB-5 | Interactive administrator to engine | Same pipe. Local console password or a valid recovery code is also required. |
| TB-6 | Engine to provider | In-process; the provider is the only code that touches UWF or the driver |
| TB-7 | Engine to driver (future) | IOCTL on a control device object with a restrictive security descriptor |
| TB-8 | Engine data to the rest of the disk | Directory ACL SYSTEM and Administrators; excluded from write redirection so it survives restores |
| TB-9 | Recovery secret | 32 bytes per installation, DPAPI `LocalMachine` on the device; encrypted with Laravel `Crypt` on the server |

## 3. Data flows

### 3.1 Check-in protection report

The agent adds an optional `protection` object (schema `dms.protection-report.v1`) to `POST /api/v1/device/checkin` and
`POST /api/v1/device/heartbeat`. Older agents omit it and the server accepts that; unknown keys inside it are accepted.

```mermaid
sequenceDiagram
    participant A as DMS agent
    participant E as Freeze engine
    participant S as DMS server
    A->>E: status (pipe, SYSTEM identity)
    E->>E: provider read-back, current and next session
    E-->>A: protection report (state_revision, events, recovery_key until acknowledged)
    A->>S: POST /device/checkin with inventory and protection
    S->>S: derive display status, insert events by id, store recovery key (encrypted)
    S-->>A: commands and protection_ack (recovery_key_id, event_ids)
    A->>E: acknowledge key id and event ids
    E->>E: stop sending the acknowledged key and events
```

- If the engine is not installed or not reachable, the agent uses `Dms.Freeze.Core` providers **read-only** and sends
  `source: "agent_probe"`. `engine.installed` and `engine.reachable` say which case applies and `requested_mode` is `null`.
- The server derives the display status in a fixed order (contract 1.5): offline, unknown, unsupported, error, maintenance,
  pending restart, protected, unprotected, partial (shown as error), unknown. "Offline" uses
  `protection.offline_after_minutes` (default 15).
- `state_revision` lets the server ignore stale reports. Events carry a UUID, so redelivery is idempotent.
- The recovery key travels only until the server acknowledges its `key_id`. Neither side logs it.

### 3.2 Signed jobs

All protection jobs use the existing pipeline (`jobs`, `job_runs`, Ed25519, TTL, replay checks).

1. A user with the matching permission requests an action. The server records a `protection_commands` row and writes an
   audit entry. Engine uninstall, emergency recovery, storage formatting and driver installation also need a human approval.
2. At the next check-in the server signs an envelope containing the job type and payload and returns it.
3. The agent verifies signature, TTL and replay, then acknowledges. A repeated `command_id` is treated as already applied and
   returns the original outcome, so a retry after an agent restart cannot apply a mode change twice.
4. The handler calls the engine through `Dms.Freeze.Client`.
5. The result carries the `protection` report taken **after** the operation, plus `error_code` on failure.

`status = success` for `protection_set_mode` means the request was accepted and the next-session configuration was read back
and verified. It does not mean "protected now". Protected-now is visible only in `effective_state`.

### 3.3 Local named-pipe API

- Pipe `\\.\pipe\dms-freeze-v1`; ACL SYSTEM and `BUILTIN\Administrators`; remote clients rejected.
- Frames: 4-byte little-endian length, then UTF-8 JSON. Request `{api_version, id, op, args}`; response
  `{api_version, id, ok, result | error{code,message}}`. An unknown `api_version` gives `unsupported_api_version`.
  Additive changes keep version 1.
- The server side impersonates the caller and checks the token on every request. Callers running as SYSTEM (the DMS agent)
  are trusted by identity. An interactive administrator must also present the local console password when one is set, or a
  valid recovery code.
- The operation list is in `freeze/docs/api/LOCAL_ENGINE_API.md` (not part of this file set).

### 3.4 Recovery codes

```mermaid
sequenceDiagram
    participant U as User at the device
    participant C as Local console
    participant H as Help-desk administrator
    participant S as DMS server
    Note over C,S: Install: engine creates a 32-byte secret, sends it once in the report, server stores it encrypted and acknowledges
    U->>C: request challenge for a purpose
    C-->>U: 9 digits, for example 123-456-789
    U->>H: reads the challenge and the purpose
    H->>S: enters challenge and purpose (needs protection.recovery)
    S->>S: HMAC-SHA256 over challenge digits and purpose, first 8 bytes, mod 10^10
    S-->>H: 10-digit response, audited
    H-->>U: reads the response
    U->>C: types the response
    C->>C: verify, mark challenge used, audit
```

- Purposes: `thaw_next_restart`, `unlock_console_60m`, `emergency_recovery`.
- Single use; a challenge expires after 24 hours; 5 failed attempts lock for 15 minutes. Both sides audit.
- The test vector in contract section 7 must pass in both the .NET and PHP implementations.
- Consequence to remember: the server holds the secret, so a leak of the server database plus application key is a leak of
  recovery capability for every device (see `THREAT_MODEL.md`).

### 3.5 Maintenance across restarts, with an engine-owned deadline

```mermaid
sequenceDiagram
    participant S as Server
    participant A as Agent orchestrator
    participant E as Engine
    S->>A: protection_maintenance (signed): duration, tasks, on_failure
    A->>A: preflight: engine reachable, provider available, disk space, no conflicting session
    A->>E: begin_maintenance (deadline_at = started_at + duration)
    E-->>A: next session thawed, restart_required
    A->>E: restart (delay, message)
    Note over A,E: restart 1. Orchestrator state is held in an excluded location.
    E->>E: boot: provider confirms thawed, phase thawed_verified
    A->>A: executing: tasks in order, stop at first failure unless continue_on_error
    A->>E: end_maintenance, prior mode re-requested
    A->>E: restart
    Note over A,E: restart 2
    E->>E: boot: provider confirms protected, phase verifying, then completed
    A->>S: job result, posted once, with a per-phase and per-task log
    opt agent or server never returns
        E->>E: deadline passes: re-request prior mode for the next boot, event maintenance_deadline_enforced
    end
```

Facts the diagram does not show:

- If the device was already thawed when maintenance began, no restarts are performed and the prior mode is restored at the end.
- Phases: `preflight`, `thaw_requested`, `thawed_verified`, `executing`, `refreeze_requested`, `verifying`, then one of
  `completed`, `failed`, `cancelled`, `timed_out`. Progress is visible between check-ins through `protection.maintenance`.
- The deadline guarantees that the **next boot** is protected. When it passes, the engine also restarts the machine
  according to the window's `on_deadline` policy. The deadline is checked every 30 seconds. The default is `if_no_users`:
  if somebody is signed in the engine keeps asking every 15 seconds for up to 24 hours; when nobody is signed in it starts a
  restart with a 120-second countdown. The reboot-loop guard can drop that restart. Until the restart the
  session stays thawed and the engine reports `restart_required`. (Update at integration; an earlier version of this
  document said the engine does not restart the machine at the deadline.)
- The orchestrator state must live where a restore cannot erase it, otherwise the restart it depends on would delete the
  workflow. The engine data directory is always excluded, so it is the natural home.
- Allowed task types are the existing software handlers (`install_package`, `uninstall_package`, `install_msi`,
  `uninstall_msi`, `install_exe`, `uninstall_exe`, `install_archive`, `uninstall_archive`, `install_custom`,
  `reconcile_software_inventory`) and `run_command`. They run in-process through the existing handlers and are covered by
  the outer envelope signature.
- UWF side effect to plan for: after `filter enable` Windows Update, Microsoft Store updates and the maintenance hour are
  disabled by UWF until servicing mode or a thawed session (Microsoft, `uwf-turnonuwf`). A Windows Update task therefore
  needs to run in a thawed session or through UWF servicing mode.

## 4. Provider model

A provider is the only component that changes or reads protection. The engine never reports from its own configuration.

| | UWF provider | Native provider |
|---|---|---|
| Mechanism | Microsoft Unified Write Filter, optional Windows feature `Client-UnifiedWriteFilter` | Block-level copy-on-write volume filter driver `dmsfz.sys` with the storage engine in `freeze/storage-engine` |
| Availability | Edition allowlist by `EditionID` (Enterprise, Education, IoT Enterprise and their LTSC and N variants), feature present, elevated, probe readable | Driver installed and its version matches the engine |
| Reads | WMI namespace `root\standardcimv2\embedded`: `UWF_Filter` (`CurrentEnabled`, `NextEnabled`), `UWF_Volume` (one instance per volume for the current session and one for the next), `UWF_Overlay` (`OverlayConsumption`, `AvailableSpace`, thresholds). `uwfmgr.exe get-config` is the fallback. | Driver handshake returns per-volume state and overlay status |
| Writes | `UWF_Filter.Enable/Disable`, `UWF_Volume.Protect/Unprotect`, overlay and exclusion methods. All take effect at the next restart. | Persistent control block (two 4096-byte slots, CRC32C, fail-safe default FROZEN) plus driver configuration |
| Overlay | RAM (default) or disk; default size 1024 MB, warning 512 MB, critical 1024 MB; disk type needs UWF disabled in the current session to set | RAM or disk backend in the storage engine; block map in RAM only; never reused across sessions |
| Exclusions | Files and registry keys, effective after restart, folder must exist first | Not planned at file granularity (see section 6) |
| Status | Planned (this iteration) | **Blocked**: no WDK, no signing certificate, no test VMs |

`ProviderSelector` implements `provider: auto | uwf | native`. `auto` picks UWF when available, then native, then none.
`providers[].reason` explains each result: `ok`, `not_windows`, `edition_unsupported`, `feature_not_installed`,
`feature_pending_restart`, `tool_missing`, `not_elevated`, `probe_failed`, `driver_not_installed`,
`driver_version_mismatch`, `disabled_by_policy`.

### How modes map to provider operations

| `requested_mode` | UWF provider (next session) | Native provider (next session) |
|---|---|---|
| `frozen` | Enable the filter; protect each configured volume; apply overlay and exclusions | Control block `FROZEN` |
| `thawed` | Disable the filter | Control block `THAWED` |
| `thawed_locked` | As `thawed`; the engine applies the interactive restriction | As `thawed` |
| `thawed_restarts` | As `thawed`; engine counter R decremented on each new boot (section 5) | Control block mode with the remaining count |
| `maintenance` | As `thawed` plus a session record and a deadline | Same |
| `audit_only` | Filter disabled; protection-relevant changes recorded as events | No redirection; event recording (design open) |
| `emergency_recovery` | Filter disabled for the next boot; console unlocked | Control block `THAWED` with the emergency flag |

### The confirmation rule

`effective_state` describes the **current boot session** only:

| Value | Meaning | UWF evidence |
|---|---|---|
| `protected` | Provider confirmed every configured volume is protected now | `CurrentEnabled` true and, for every configured volume, the current-session `UWF_Volume.Protected` true |
| `unprotected` | Provider confirmed protection is not active now | Reads succeeded and show the filter off or no configured volume protected |
| `partial` | Some configured volumes protected, others not | Mixed volume results |
| `maintenance` | A session is active and the provider confirms the current session is thawed | Session record plus thawed read-back |
| `error` | Engine or provider failure with the engine installed, overlay exhausted, corrupt state | Probe failure, overlay `exhausted`, state file corrupt |
| `unsupported` | No provider can protect this device | Edition not allowlisted and no native driver |
| `unknown` | Cannot be determined | Reads unavailable |

A failed probe is `unknown` or `error`, never `unprotected` by default. `restart_required` is true when the current session
differs from the configured next session; `pending` says what the next boot will apply.

## 5. State machine

```mermaid
stateDiagram-v2
    [*] --> Configurable: first configuration (initial_mode, default frozen)
    state Configurable {
        Frozen
        Thawed
        ThawedLocked
        ThawedRestarts
        AuditOnly
    }
    note right of Configurable: set_mode switches between any of the five modes
    Configurable --> Maintenance: begin_maintenance
    Maintenance --> Configurable: end_maintenance or deadline enforced (prior mode)
    ThawedRestarts --> Frozen: new boot with R = 0
    Configurable --> EmergencyRecovery: recovery code or signed recovery command
    Maintenance --> EmergencyRecovery: recovery code (cancels the session)
    EmergencyRecovery --> Configurable: set_mode
```

Transition rules as implemented in the engine's `StateMachine` at the time of writing (the contract names the error codes
but does not tabulate which transition produces which):

| Trigger | Allowed from | Otherwise |
|---|---|---|
| `set_mode` to frozen, thawed, thawed_locked, thawed_restarts or audit_only | any mode except maintenance, including emergency recovery (the way out) | `maintenance_active` |
| `begin_maintenance` | frozen, thawed, thawed_locked, thawed_restarts, audit_only | `maintenance_active` from maintenance; `state_conflict` from emergency recovery or an engine with no mode |
| `end_maintenance` | maintenance | `maintenance_not_found` |
| deadline enforced | maintenance | `state_conflict` |
| thaw-restarts exhausted | thawed_restarts | `state_conflict` |
| emergency recovery | any mode | none; a redeemed code is the authority and it cancels a maintenance session |

### Thawed for N restarts (exact semantics)

At command time `R = N` and the next session is configured thawed. On every **new boot** detected by the engine service,
`R = R - 1`. When `R` reaches 0 the engine sets `requested_mode = frozen` and configures the next session as protected.
Boots 1 to N after the command are thawed; boot N+1 is frozen.

### Boot reconciliation (service start)

1. Load persistent state. A corrupt state is `error`; the engine does not silently thaw.
2. Detect whether this is a new boot (stored boot identity versus the current one). On a new boot apply the N-restarts decrement.
3. Read the provider for the current and next session.
4. Compute `effective_state`, `restart_required` and `pending`.
5. If a maintenance deadline has passed, re-request the prior mode and record `maintenance_deadline_enforced`.
6. If the provider's next-session configuration differs from the requested mode, write it and read it back. Boot reconciliation does not restart the machine (only a restart request, or the deadline policy of a maintenance window, does).
7. Persist, emit events, then serve the pipe.

## 6. Persistence and exclusions

### Engine data

| Directory under `C:\ProgramData\DMS\Freeze` | Content |
|---|---|
| `state` | Requested mode, restart counter, maintenance session, revision (two-slot atomic files) |
| `events` | Append-only event store with UUID ids and delivery flags |
| `logs` | Rolling logs |
| `secrets` | DPAPI-protected recovery secret, local password hash, recovery challenge and lockout state |

The contract names `state`, `events` and `logs`. The engine implementation also excludes `secrets`, and it must: see open
issue C-5. Root and `secrets` are restricted to SYSTEM and Administrators.

### Why the engine data must be excluded

With protection on, every change on the volume is discarded at restart. If the engine's own files were discarded too:

- The requested mode and the restart counter would revert to the baseline: a thaw-for-N-restarts could repeat forever, and
  a maintenance session could be forgotten.
- A maintenance deadline would be lost, so a failed maintenance could leave a device thawed or frozen contrary to intent.
- The recovery secret and lockout counters would revert, losing recovery ability or resetting brute-force protection.
- Undelivered events would vanish, and the next boot would replay old ones.

The engine therefore excludes these directories **before** it enables protection. UWF applies exclusions, `filter enable` and
`volume protect` only at the next restart, and an excluded folder must already exist. So for a first enable the order is:
create the directories, add the exclusions, enable the filter and protect the volumes, restart. All three then take effect
together. After that restart the engine **verifies the exclusions are effective in the current session** before it trusts
state written there. The same check matters whenever protection is already active and an exclusion is added later (an
engine installed on a protected machine, a new policy, a recreated directory): until the next restart that path is still
discarded, so state is not durable (open issue C-2).

### Other persistence rules

- The engine **rejects** exclusions that would let unauthorised system changes persist: volume roots, `\Windows`,
  `\Windows\System32`, driver stores, `\Program Files` roots, user profile roots, `HKLM\SYSTEM\CurrentControlSet\Services`,
  autorun keys and Winlogon, hive files, boot status files (`bootstat.dat`) and paging files. Error code `exclusion_denied`.
- Presets: `dms_agent_state` (DMS data directories only, never binaries, never `C:\ProgramData\DMS\Security`),
  `domain_trust`, `defender_definitions`.
- DMS agent data under `C:\ProgramData\DMS` (device id, enrollment token, request-signing key, check-in interval, telemetry
  bookmark and spool, restore manifests, UWF reboot guard) is reverted at every restart unless covered by `dms_agent_state`.
  Without it a frozen device would lose its identity and re-enroll or fail after each restart.
- `domain_trust`: for the UWF provider the machine-account secret is persisted by UWF's own `PersistDomainSecretKey`
  setting, whose default is true. Microsoft says not to add `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC` as a manual
  exclusion (open issue C-1). Disabling machine-account password changes (`DisablePasswordChange=1` under
  `HKLM\SYSTEM\CurrentControlSet\Services\Netlogon\Parameters`, or `RefusePasswordChange` on domain controllers) is the other
  documented approach; it carries a security trade-off that Microsoft states.
- Exclusions are provider-specific. A block-level provider sees blocks, not files or registry keys, so path exclusions
  would need a file-extent mapping that changes whenever the file system moves data. The native provider therefore plans
  **persistent spaces** (a separate, unprotected backing store) instead of path exclusions, and keeps its engine state
  outside every protected block range. How `events`, `logs` and `secrets` are stored for the native provider is open
  (OQ-1 in `DRIVER_DESIGN.md`).
- Side effects of the first UWF enable that operators must know (Microsoft `uwf-turnonuwf`): paging files, system restore,
  SuperFetch, indexing, fast boot and defragmentation are disabled and `bootstatuspolicy` is set to `ignoreallfailures`.
  After `filter enable`, Windows Update, Store update, registry reorganisation and the maintenance hour are disabled.

## 7. Standalone and managed operation

| | Managed | Standalone |
|---|---|---|
| `engine.operating_mode` | `managed` | `standalone` |
| Who configures | DMS policy (`workstation_protection`) and jobs | Local console, a configuration file, installer parameters |
| Reports | Check-in `protection` object | None; local status and events |
| Recovery codes | Secret held encrypted by the server; help desk computes responses | The recovery secret must be exported at install and kept offline (requirement for the console; see `STANDALONE_DEPLOYMENT.md`) |
| Maintenance | Orchestrated by the agent with server scheduling | Local console begins and ends maintenance; the deadline still applies |
| When the server or network is gone | Protection continues; reports queue; deadlines still enforced by the engine | Not applicable |

Policy re-application carries configuration only. It never forces a mode change on an already initialised engine, so it
cannot undo an operator's thaw or a running maintenance session. `initial_mode` applies only when the engine has never had
a requested mode.

"Standalone" in DMS Enterprise (`DMS_STANDALONE_MODE`) means a single-tenant server and is unrelated to the engine's
standalone operation.

## 8. Repository split plan (`freeze/` to `visezion/DMS-Freeze`)

Goal: the engine, console, storage engine, driver and their documentation live in their own repository so they can be built,
released and used without DMS Enterprise.

| Step | Action |
|---|---|
| 1. Independence check | `freeze/` already carries its own solution, `global.json`, `NuGet.Config` and `Directory.Build.props`. Confirm nothing under `freeze/` references paths outside it, and that no vendor name remains in code or text. **Known blocker:** `freeze/NuGet.Config` lists `..\agent\.nuget\packages` as an offline package source, which does not exist after the split; replace it with nuget.org or a local cache inside the new repository. |
| 2. History-preserving split | `git subtree split --prefix=freeze -b freeze-split` (or `git filter-repo --subdirectory-filter freeze`). Push the result to `visezion/DMS-Freeze`. |
| 3. CI in the new repo | .NET build and test, C storage-engine build and test, documentation checks. Release signing steps are added when a certificate exists. |
| 4. How DMS consumes it | The agent references `Dms.Freeze.Client` and `Dms.Freeze.Core` as pinned NuGet packages (preferred) or a pinned submodule. Never a floating reference. |
| 5. Contract ownership | `INTEGRATION_CONTRACT.md` moves with the engine and is tagged. DMS keeps a link to the tag it was built against. Additive changes keep `api_version` 1; breaking changes raise it. |
| 6. Release flow | The engine repository produces versioned installers. DMS stores them as engine releases and distributes them with the `protection_engine_install` job (URL, SHA-256, size). |
| 7. What stays in DMS | Backend module (models, migrations, services, views, permissions), agent job handlers and orchestrator, integration tests, user-facing admin documentation. |
| 8. Documentation | These documents move with the engine. DMS keeps short pages that link to them. `docs/DOCS_MAINTENANCE_POLICY.md` still applies to the DMS-side pages. |

Do the split only after the integration iteration is merged, so the contract and both sides change together once.

## 9. Open design questions

| ID | Question | Where it matters |
|---|---|---|
| OQ-1 | Where do `events`, `logs` and `secrets` live for the native provider, given block-level protection cannot exclude paths? | `DRIVER_DESIGN.md` |
| OQ-2 | Mechanism of `thawed_locked` (what exactly is restricted and how) | Engine and console |
| OQ-3 | Should `audit_only` exist for the native provider, and what does it record? | Driver |
| OQ-4 | Should the engine verify the calling process image in addition to the SYSTEM identity? | Security model |
| OQ-5 | Does the engine restart the machine at a maintenance deadline, or only the orchestrator? | Section 3.5 |
