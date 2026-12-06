# DmsLogonService (.NET 8 Windows service)

The local broker between the DMS credential provider (the sign-in tile) and the DMS bridge. Experimental, lab only.
Contract: `docs/strategy/IDENTITY_LOGON_CONTRACT.md` sections 2, 3 (client side), 7, 8.

## What it does

- Listens on the named pipe `\\.\pipe\DmsLogon.v1`. Access: SYSTEM with full control and nothing else (the DACL is protected, so Administrators, Users, Everyone and network clients are not on it). The first pipe instance is created with `FirstPipeInstance`, so another process cannot squat the name. One request per connection, 16 KiB maximum, 4-byte little-endian length plus UTF-8 JSON, up to 16 connections at once, slow clients time out after 3 seconds.
- For each request it calls the configured bridges in order over HTTPS (TLS 1.2+), with the DMS CA from config pinned (the Windows trust store is never used for the bridge), host name checked, and the device certificate as the client certificate. Per bridge timeout `bridge_timeout_ms` (default 4000); the whole attempt is capped at 7 seconds so the tile's 8 second wait is never exceeded. Connect/TLS/timeout/5xx failures, or a bridge that answers `unavailable`, move on to the next bridge; a definite answer (denied, locked, ...) is never retried elsewhere.
- Maps bridge status to tile result: `in_sync`/`aligned`/`changed` to `ok` (with domain, user name and UPN), `denied`, `locked`, `disabled`, `expired`, `must_change` as is, `not_provisioned` to `denied` with its own sentence, anything unreadable to a transport failure.
- Sign-in availability when no bridge answers (`sign_in_availability`, legacy key `on_bridge_unavailable`): `deny` (**default**) answers `unavailable` ("The DMS sign-in service is unavailable ..."); `offline_grace` answers `ok` without alignment, using `netbios_domain` and `realm`, only for a user DMS verified on this device within `offline_grace_hours` (1 to 720, default 24); `native` (legacy, insecure) answers `ok` for everybody. Unknown, empty or missing values mean `deny`; the new key wins over the legacy one. Password change never degrades. Without `netbios_domain` the answer is `unavailable`.
- Offline grace store: `%ProgramData%\DMS\Identity\grace.dat`, written after every successful verification (`ok`). DPAPI (service account scope, fixed entropy), file ACL SYSTEM only, atomic replace. Content: a random 32-byte per-device key and, per user, `HMAC-SHA256(key, lower-cased typed name)` plus a UTC time. No password, no hash of a password, no readable user name. At most 256 users and 720 hours of history (oldest dropped first), 128 KiB read limit. An unreadable or foreign file is an empty store, so nobody is in grace (fails closed). Records dated in the future (clock moved back) are ignored. The typed name must match what was verified (case-insensitive, no domain or realm stripping).
- Local accounts (`.\name` or `COMPUTERNAME\name`) are answered `ok` locally (computer name as domain) in every mode without calling any bridge, mirroring the tile's own rule, so emergency and LAPS administrator access never depends on DMS. A local password change is refused with a pointer to Windows settings.
- Cached logons are outside this service: `deny` does not stop Windows from accepting cached domain credentials through the standard sign-in option. Use `university_only` to hide that option and the Group Policy `CachedLogonsCount` (Interactive logon: Number of previous logons to cache) to limit or disable cached logons.
- Never contacts the DMS backend.
- Secrets: the password is parsed into a char array, written straight into a fixed byte buffer for the bridge request, and both are zeroed after use (the TLS/HTTP stack keeps its own short-lived copies, which managed code cannot wipe: documented limit). Logs contain request id, user name, operation, result, bridge status, timings and a short failure reason code, never a password and never an exception message from the network layer. Tests assert this.
- Writes `%ProgramData%\DMS\Identity\status.json` after each request for the agent's health report: `{ schema, updated_at, last_request_at, last_result, last_latency_ms, bridge_reachable }` (no user names, no secrets; atomic replace).

## Configuration

`%ProgramData%\DMS\Identity\config.json`, written by the agent (job `identity_logon_configure`); all values non-secret:

```json
{ "bridges": ["https://dms-server.example:8443/"], "bridge_ca_pem": "-----BEGIN CERTIFICATE-----...",
  "bridge_timeout_ms": 4000, "on_bridge_unavailable": "deny", "sign_in_availability": "deny", "offline_grace_hours": 24,
  "netbios_domain": "DMSLAB", "realm": "DMSLAB.EXAMPLE",
  "tile_label": "University sign-in", "tile_help": "...",
  "device_id": "(optional override)", "total_timeout_ms": 7000 }
```

Only absolute `https://` bridge URLs without credentials are accepted. The file is checked for changes at most every 2 seconds whenever a request arrives (timestamp and size); a changed valid file is used by the next request, an invalid or half-written file keeps the last good configuration. No reload signal is needed.

## Device certificate

Read only, never created here. The agent's `WindowsDeviceCertificateStore` (`agent/src/Dms.Agent.Core/Pki`) puts the device certificate in `LocalMachine\My` with subject exactly `CN=<deviceId>` and a machine-scope CNG key named `DMS-mTLS-<deviceId>-<timestamp>`. The service picks the newest currently valid certificate that matches both (and the optional `device_id` from config) and caches it for 5 minutes, so renewed certificates are picked up. Without such a certificate there is no bridge call and degraded mode applies. The `device_id` sent to the bridge is the certificate's CN. The service must run as LocalSystem to read the machine key.

## Build and test

```
dotnet test Dms.Identity.LogonService.sln
```

61 tests: framing and size limit, bad JSON and field validation, status mapping, failover, degraded mode both ways (and for password change), timeouts and total budget, password never logged (coordinator and pipe paths), SYSTEM-only pipe descriptor (inspects the `PipeSecurity` object and its SDDL), live in-process pipe tests under a test pipe name with a current-user ACL (concurrency, oversize, bad JSON, idle client), HTTP client behaviour with a stub handler, certificate pinning (accepts pinned chain, rejects other CA, rejects name mismatch and empty pin), config parsing and hot reload, status file.

Package: `..\package.ps1` publishes `DmsLogonService.exe` as a self-contained single file for win-x64 and zips it with the provider DLL and `identity-manifest.json`. (Self-contained is about 70 MB.)

## Installing on a LAB PC

The DMS agent does this (`identity_logon_install`): copies files to `%ProgramFiles%\DMS\Identity`, creates and starts the Windows service `DmsLogonService` (LocalSystem), then registers the credential provider once the pipe exists. This repository's code never creates the service itself, and nothing in it was run as a service on the build machine. To try it by hand on a lab VM: `sc.exe create DmsLogonService binPath= "...\DmsLogonService.exe" start= auto obj= LocalSystem` then `sc.exe start DmsLogonService`.

## If something misbehaves

- The service not running: the tile says so and the standard Windows tile still works. Start it, or unregister the provider (see `credential-provider/README.md`).
- Bridge unreachable: see degraded mode above; check `status.json` and the Application event log (source `DmsLogonService`).
- Remove everything: agent job `identity_logon_uninstall`; the agent also unregisters the provider automatically after a LogonUI crash loop.

## Deviations and notes

- Total attempt cap of 7 s (`total_timeout_ms`, clamped 1 to 7.5 s) added so several bridges cannot exceed the tile's 8 s wait.
- Bridge `unavailable` is treated like an unreachable bridge (next bridge, then degraded mode), because it means the directory behind the bridge is down.
- `not_provisioned` has no tile result in the contract; it is returned as `denied` with a specific message.
- The pipe peer is not checked by process id/image (the SYSTEM-only DACL is the control); that extra check from the feasibility study is not implemented.
- Pipe DACL grants `PipeAccessRights.FullControl` (0x1F019F) to SYSTEM; that is the .NET definition of full control for pipes.

## Only verifiable in the Windows 11 lab VM

- Running as a real Windows service under LocalSystem, installed by the agent; event log source creation.
- The SYSTEM-only DACL with the real LogonUI process connecting, and `FirstPipeInstance` at boot ordering.
- Reading the device certificate and CNG machine key from `LocalMachine\My` as SYSTEM, and mutual TLS against the real bridge with the DMS CA.
- End to end timing (pipe to bridge to Samba) against the targets, behaviour when the bridge or DNS is slow.
