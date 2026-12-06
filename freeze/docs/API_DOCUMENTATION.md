# DMS Freeze - API Documentation Index

DMS Freeze has three interfaces. This page says which document is authoritative for each one, and where to find common answers.

| Interface | Between | Transport | Version | Authoritative document |
|---|---|---|---|---|
| Integration contract | All components | n/a (shared definitions) | foundation iteration | [`INTEGRATION_CONTRACT.md`](INTEGRATION_CONTRACT.md) |
| Local engine API | DMS agent, `dmsfreeze.exe` console, client SDK → `DmsFreeze` service | Named pipe `\\.\pipe\dms-freeze-v1`, 4-byte little-endian length + JSON | `api_version` 1 | [`api/LOCAL_ENGINE_API.md`](api/LOCAL_ENGINE_API.md) |
| DMS protection API | Admin clients and dashboard → DMS server; agent → server (check-in ingestion, job results) | HTTPS REST under `/api/v1/protection`, device endpoints under `/api/v1/device` | v1 | [`api/DMS_PROTECTION_API.md`](api/DMS_PROTECTION_API.md) |

The contract defines the shared vocabulary: modes, effective states, display statuses, the protection report, job types, error codes, recovery codes and permissions. If any API document disagrees with the contract, the contract wins. Recorded deviations are listed in section 12 of `DMS_PROTECTION_API.md` and section 13 of `LOCAL_ENGINE_API.md`.

## Data flow

```
Admin browser / API client
        │  HTTPS (Sanctum or session auth, RBAC protection.*)
        ▼
DMS server (Laravel) ── stores device_protection_states, protection_commands, schedules, events
        │  signed command envelopes (Ed25519) in the check-in response
        ▼
DMS agent (Windows service, SYSTEM)
        │  named pipe, SYSTEM trusted by identity
        ▼
DmsFreeze engine service ── UWF provider (CIM / uwfmgr) │ native provider (detection only)
```

- **Server → agent:** commands travel as jobs (`protection_set_mode`, `protection_maintenance`, …) through the existing signed job pipeline. See contract §4 and `DMS_PROTECTION_API.md` §4.
- **Agent → server:** the optional `protection` object in check-in, heartbeat and job results. See contract §2 and `DMS_PROTECTION_API.md` §3. The server answers with `protection_ack` (§2.1).
- **Agent → engine:** `Dms.Freeze.Client.FreezeEngineClient` calls engine operations. See `LOCAL_ENGINE_API.md` §5 and §10.
- **Standalone use** (no server, no agent): administrators use `dmsfreeze.exe` on the pipe. See `LOCAL_ENGINE_API.md` §11 and [`STANDALONE_DEPLOYMENT.md`](STANDALONE_DEPLOYMENT.md).

## Where to find answers

| Question | Document and section |
|---|---|
| Which modes exist, and what "frozen" vs "protected" means | Contract §1.1–§1.2; `LOCAL_ENGINE_API.md` §4 |
| How "thawed for N restarts" counts | Contract §1.4 |
| How the dashboard status (Protected, Pending restart, Offline…) is derived | Contract §1.5; `DMS_PROTECTION_API.md` §7 |
| Fields of the protection report | Contract §2; `DMS_PROTECTION_API.md` §3.2 |
| Job payloads and what `success` means | Contract §4; `DMS_PROTECTION_API.md` §4 |
| Maintenance workflow (thaw → tasks → refreeze) | Contract §4.1; `DMS_PROTECTION_API.md` §4.2 and §8; `LOCAL_ENGINE_API.md` §5.5–§5.7 |
| Every REST endpoint: method, path, permission, request, response, errors | `DMS_PROTECTION_API.md` §5 |
| Approvals, and the option that forbids a requester to approve their own request | `DMS_PROTECTION_API.md` §6; contract §8 |
| Pipe framing, size limits, timeouts, caller verification | `LOCAL_ENGINE_API.md` §2–§3 |
| Each engine operation's arguments, results, errors and authorisation | `LOCAL_ENGINE_API.md` §5 |
| Idempotency (`command_id`) | Contract §4; `LOCAL_ENGINE_API.md` §5.17; `DMS_PROTECTION_API.md` §1.4 |
| Where the engine keeps state, and why it survives restores | `LOCAL_ENGINE_API.md` §6 |
| Exclusion presets and the deny-list | Contract §3; `LOCAL_ENGINE_API.md` §8 |
| Recovery codes (algorithm, test vector, lockout) | Contract §7; `LOCAL_ENGINE_API.md` §6.4; `DMS_PROTECTION_API.md` §9 |
| When the server accepts, refuses or forgets a recovery key | Contract §2.1; `DMS_PROTECTION_API.md` §3.1 and §5.8 |
| Local console password hash format | Contract §7.1 |
| Error codes | Contract §6; `LOCAL_ENGINE_API.md` §12; `DMS_PROTECTION_API.md` §1.3 |
| Client SDK types and exceptions | `LOCAL_ENGINE_API.md` §10 |
| Console commands and exit codes | `LOCAL_ENGINE_API.md` §11 |
| What has not been verified on real hardware | `LOCAL_ENGINE_API.md` §13; `DMS_PROTECTION_API.md` §13; [`TEST_RESULTS.md`](TEST_RESULTS.md); [`KNOWN_LIMITATIONS.md`](KNOWN_LIMITATIONS.md) |

## Compatibility rules

- The pipe protocol is versioned by `api_version`. An engine that receives an unknown version answers `unsupported_api_version`. Additive fields do not change the version; clients must ignore unknown fields.
- The REST API is additive to the existing DMS API. No existing endpoint changed its contract. Protection job types cannot be created through the generic job endpoint (`403 protection_job_type_reserved`); use the protection command endpoints, so permissions, approvals and audit apply.
- The `protection` report is optional in check-in and heartbeat. Agents without the integration keep working, and the server shows those devices as "Unknown".
