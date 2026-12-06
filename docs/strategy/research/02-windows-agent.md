# 02 - Windows agent audit (DMS Agent + DMS Freeze integration)

Date: 2026-12-01. Scope: `F:\DMS\project\agent` (Core, Service, GuiInstaller, Tests, installer scripts) and, only where the agent touches it, `F:\DMS\project\freeze`.
Method: static code reading plus `dotnet test` (725 passed, 0 failed; `agent/src/Dms.Agent.Tests`). Nothing was installed or executed on the system. Paths are relative to `F:\DMS\project\agent\src\` unless noted. "Assumption" marks anything not proven by code.
Size: about 30.6k lines of C#; 6,172 lines are in one file (`Dms.Agent.Core/Jobs/Handlers/Handlers.cs`). `Dms.Agent.UiController` is an **empty directory** (no remote-control or UI helper exists).

## 1. Summary (10 bullets)

1. The agent is one .NET 8 (`net8.0-windows`) Windows service (`DMSAgent`, LocalSystem, delayed-auto, restart on failure) that **polls** `POST device/checkin` every 60 s (clamp 1-300 s) and executes server commands. There is no push channel. Evidence: `Dms.Agent.Service/Worker.cs`, `Dms.Agent.Core/Runtime/AgentBootstrapConfiguration.cs:7-10`, `agent/installer/windows-service-install.ps1`.
2. Command authentication is well designed: Ed25519-signed envelopes (`dms.command.v1`) with device binding, expiry, sequence+nonce replay checks, and the payload inside the signed canonical text. `Transport/CommandEnvelopeVerifier.cs`, `Security/ReplayProtector.cs`; strongly tested.
3. **The trust root is not pinned.** The signing keyset is downloaded from the same server on every cycle and replaces the key set (`ApiClient.cs:260`, `CommandEnvelopeVerifier.cs:22`). Default URL is plain HTTP (`AgentBootstrapConfiguration.cs:7`) and there is no certificate pinning. Whoever controls or MITMs the server channel can issue "valid" SYSTEM commands. This is the largest gap.
4. Device identity is a bare Ed25519 keypair created on first run. The **private key is stored as plaintext base64** at `%ProgramData%\DMS\device-request-signing.sk.b64` and is **not** in the ACL-hardening list (`Runtime/AgentTamperProtection.cs:62-68`, `ApiClient.cs:86, 664-693`). `csr_pem` is always null (no device certificate / mTLS); `MtlsHttpClientFactory` is an empty stub.
5. Enrolment is a shared bearer token (env var / `enrollment-token.txt` / appsettings). The GUI installer writes it to a Machine env var AND a file and never removes it (`GuiInstaller/InstallerRunner.cs:35-39`).
6. Capabilities: 16 general job types plus 16 protection/power job types, 12 policy rule kinds, a wide inventory + PowerShell telemetry collector. Windows-only, built on PowerShell/cmd/schtasks/netsh/icacls/winget/msiexec. See section 3.
7. `run_command` runs `cmd /c <script>` as SYSTEM and is **on by default**; allowlist/approval are opt-in env vars (`Handlers.cs:4871-4921`). Software and agent downloads accept an **empty sha256** (check skipped), use a bare `HttpClient`, and do no signature check (`Handlers.cs:72-98, 5675-5712`).
8. Installer: 153 MB self-contained WinForms EXE with an appended `DMSCFG:` config blob (URL + token), unsigned, admin-only, downloads a ZIP without hash/signature verification and runs `powershell -ExecutionPolicy Bypass` as admin. No MSI, no silent switches, no GPO-friendly path.
9. Footprint: each check-in rebuilds (60 s cache) and uploads the **entire** inventory (all processes, services, software, plus extended PowerShell telemetry: DNS queries, Wi-Fi SSID, remote IPs, certificates). No deltas. It also calls **third-party `http://ip-api.com`** for geolocation about once a minute (`Transport/DeviceInventoryCollector.cs:397`), which breaks the "no third-party service" and privacy goals.
10. Freeze (protection) is, by its own README, never validated on a real machine. UWF works only on Enterprise/Education; the native kernel driver is a pass-through prototype, and loading it under Secure Boot + Memory Integrity needs a Microsoft attestation signature, which requires an EV certificate (`freeze/driver/SIGNING.md`). That conflicts with the "no purchased certificates" rule. Windows Pro PCs (the dev host is Windows 10 Pro) cannot be protected today.

## 2. Architecture in one paragraph

`Dms.Agent.Service` (`Program.cs`, `Worker.cs`) wires `ApiClient` (HTTP, request signing, enrol), `JobProcessor` (verify, dispatch to `IJobHandler` by job type, report results with idempotency key), `AgentTamperProtection`, `StartupRestoreApplier`, `AutonomousRemediationLoop`, `BehaviorTelemetryCollector` (+ file spool) and a `ProtectionRuntime` (named-pipe client to the separate DMS Freeze engine service, `freeze/src/Dms.Freeze.Client`; the pipe is restricted to SYSTEM+Administrators, `freeze/src/Dms.Freeze.Service/Pipe/SecurePipe.cs`). Loop: resume maintenance, remediation (max every 300 s), check-in (inventory + protection report), fetch keyset, process commands, collect/flush behaviour events; 3 attempts per cycle, then back-off 5 s x n (max 60 s). Diagnostics go to `%ProgramData%\DMS\Diagnostics` (secrets redacted by `ProtectionLogRedactor`).

## 3. Capability table

Maturity: **IT** implemented and unit-tested (xUnit with fakes); **I** implemented, no direct test found; **P** partial; **S** stub. No item was run on real hardware in this audit. File references are in `Dms.Agent.Core` unless noted.

### 3.1 Job types (registered in `Jobs/JobProcessor.cs`, about lines 125-160)

| Job type | What it does | Maturity | Evidence |
|---|---|---|---|
| `install_package` / `uninstall_package` | winget install/uninstall (winget availability under SYSTEM is an assumption to verify) | I | Handlers.cs:215-262 |
| `install_msi` / `uninstall_msi` | download (+optional sha256), msiexec, detection rules (file/registry/product_code/version), rollback hint | IT | Handlers.cs:266-320, 669-800, 4595-4598 |
| `install_exe` / `uninstall_exe` | download + silent args, detection | I | Handlers.cs:322-395, 800-835 |
| `install_custom` | custom command install with detection | I | Handlers.cs:397 |
| `install_archive` / `uninstall_archive` | archive extract install / removal | I | Handlers.cs:408-668 |
| `reconcile_software_inventory` | read-only detection reconcile | I | Handlers.cs:4854 |
| `apply_policy` | applies a policy set (12 rule kinds, enforce/audit); protection rules blocked when signature bypass is on | IT for network/time/UWF/reboot-restore/workstation-protection rules (`NetworkPolicyRuleTests`, `TimePolicyRuleTests`, `UwfPolicyRuleTests`, `RebootRestoreModePolicyRuleTests`, `WorkstationProtectionRuleTests`); others I | Handlers.cs:836-933 |
| `run_command` | arbitrary shell script as SYSTEM; opt-in allowlist/approval | I | Handlers.cs:4869-4921 |
| `create_snapshot` / `restore_snapshot` | config/state snapshot (not disk) | IT (`SnapshotHandlersTests`) | Handlers.cs:5117, 5433 |
| `update_agent` | download zip/msi/exe, optional sha256, launch detached PowerShell re-running the install script | P (no signature, hash optional, no agent rollback, no rings) | Handlers.cs:5669-5790 |
| `uninstall_agent` | authorised self-removal; refused while a volume is protected | IT (`Protection/AgentUninstallTests`) | Handlers.cs:6042-6110 |
| `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics` | control the DMS Freeze engine over named pipe | IT with `FakeEngine`; **never run against a real UWF** | Protection/Handlers/EngineHandlers.cs; ProtectionCore.cs:189-205 |
| `protection_maintenance`, `protection_maintenance_cancel` | thaw-window orchestration running software tasks, resumes after reboot | IT (largest test group) | Protection/Maintenance/MaintenanceOrchestrator.cs |
| `protection_engine_install` / `_uninstall` | install/remove the Freeze engine service | IT (installer scripts never executed) | Protection/Handlers/EngineLifecycleHandlers.cs |
| `protection_native_preflight/install/uninstall/boot_once` | native driver lifecycle | P (driver is a prototype) | Protection/Native/*.cs |
| `protection_set_local_password` | local passwords needed for UWF servicing | IT | EngineHandlers.cs |
| `power_action` | restart/shutdown/logoff/lock through shutdown.exe | IT | Protection/Handlers/SystemActionHandlers.cs:117-250 |
| `notify_users` | message to interactive sessions (WTS) | IT | SystemActionHandlers.cs:78 |
| `wake_on_lan` | magic packets sent from the device (LAN relay) | IT | SystemActionHandlers.cs:366 |

### 3.2 Policy rule kinds (`PolicyApplyHandler`, Handlers.cs:922-933)
`firewall`, `dns`, `network_adapter`, `time`, `registry`, `local_group`, `windows_update` (registry policy), `bitlocker` (check only), `scheduled_task`, `command`, `uwf`, `reboot_restore_mode`. `Policies/PolicyEngine.cs` (9 lines) and `Policies/Rules/Executors.cs` (8 lines) are empty shells; the logic is inside Handlers.cs.

### 3.3 Collectors and background services

| Component | What | Maturity | Evidence |
|---|---|---|---|
| Inventory | identity, CPU, RAM, disks, network, sessions, installed software, processes, services, geolocation, extended telemetry | I (no unit tests found) | Transport/DeviceInventoryCollector.cs:27-60 |
| Extended telemetry (PowerShell script, cache 300 s) | OS/BIOS, disk health, temperature, battery, GPU, event-log slices, crashes, installed/uninstalled apps, startup apps, scheduled tasks, AV/firewall/BitLocker/Secure Boot/TPM, missing patches, local admins, USB insertions, AppLocker/WDAC, connections, DNS queries, Wi-Fi SSID, proxies, certificates, WinRM/RDP | I | Transport/WindowsExtendedTelemetryCollector.cs |
| Behaviour telemetry | Security log 4624/4625/4688/4663, bookmark, disk spool, max 500 events/cycle | I | Telemetry/BehaviorTelemetryCollector.cs, BehaviorEventSpool.cs |
| Compliance | `ComplianceCollector.cs` (6 lines) | S | Compliance/ComplianceCollector.cs |
| Autonomous remediation | local rule loop, default every 300 s | I | Runtime/AutonomousRemediationLoop.cs:18 |
| Startup restore | applies pending restore manifest before first check-in | IT (`StartupRestoreApplierTests`) | Runtime/StartupRestoreApplier.cs |
| Tamper protection | ACL hardening, watchdog scheduled task (2 min), integrity manifest + self-heal | I | Runtime/AgentTamperProtection.cs |
| Self-diagnostics CLI | `Dms.Agent.Service.exe --diagnostics` | I | Runtime/AgentSelfDiagnostics.cs |
| Protection reporting | engine report in each check-in, recovery-key redaction/guard | IT | Protection/ProtectionReportService.cs, RecoveryKeyGuard.cs |
| `EnrollmentClient`, `DeviceIdentityStore`, `NonceStore`, `SignatureValidator`, `MtlsHttpClientFactory` | empty classes | **S** | Enrollment/EnrollmentPlaceholders.cs, Security/Placeholders.cs, Transport/MtlsHttpClientFactory.cs |

### 3.4 Not present
Remote desktop/screen share, remote shell, file transfer, user-session helper (UiController is empty), USB/device control (only insertion reporting), web filtering, classroom features (lock screen, broadcast, screenshot), software metering, real patch orchestration (only a `windows_update` registry policy and missing-patch reporting), Linux/macOS agent (only stubs: a zsh branch in `RunShellCommandAsync`, `skipped_non_windows` in tamper protection; Core targets `net8.0-windows`).

## 4. Enrolment, trust and security findings

### 4.1 How it works
- Enrol: `EnsureEnrolledAsync` (`Transport/ApiClient.cs:383-450`) posts `device/enroll` with `enrollment_token`, the device Ed25519 public key and full device facts. The server returns `device_id` and a `bootstrap` block (check-in interval, behaviour ingest token). Device id is persisted to `%ProgramData%\DMS\device-id.txt` (or `DMS_DEVICE_ID`).
- Device to server: each request carries `X-DMS-Device-Id/Timestamp/Nonce/Signature`, Ed25519 over `METHOD\nPATH\nts\nnonce\ndeviceId\nbodySha256` (`ApiClient.cs:621-690`). Good.
- Server to device: signed envelopes checked in `CommandEnvelopeVerifier.Verify` (lines 50-85): schema, future skew 300 s, expiry + 900 s grace, device-id match, Ed25519 over canonical JSON including payload and `payload_sha256`, replay via `commandId:nonce` and a monotonic sequence.
- Transport: `SocketsHttpHandler`, 10 s connect, 30 s timeout, 3 retries (`ApiClient.cs:742-760`). Server certificate validation is the OS default only. Downloads use a new default `HttpClient` (`Handlers.cs:101-113`).
- Offline: the agent retries with back-off up to 60 s; maintenance runs and protection continue without the server; behaviour events spool to disk. Commands are not queued locally. Assumption: no persisted desired-state policy beyond what `AutonomousRemediationLoop` and `StartupRestoreApplier` do.

### 4.2 Findings

| # | Sev | Finding | Evidence | Fix |
|---|---|---|---|---|
| T1 | **Critical** | Signing keys come from the server each cycle and replace the set; no pinned root or rotation chain; HTTP is the default. A server compromise or on-path attacker gets SYSTEM execution on every endpoint (via `run_command`, installs, `update_agent`). | ApiClient.cs:260-267; CommandEnvelopeVerifier.cs:22-40; AgentBootstrapConfiguration.cs:7 | Bake an offline root public key (or CA fingerprint) into the installer; accept keysets only if signed by it; refuse non-HTTPS outside a dev flag. |
| T2 | High | No TLS pinning or internal-CA binding; no mTLS. | ApiClient.cs:742 | Pin the DMS internal CA delivered at install (`SslOptions.RemoteCertificateValidationCallback`); issue device certs at enrol (fills `csr_pem`/`MtlsHttpClientFactory`). |
| T3 | High | Device private key in plaintext, omitted from the ACL list; other secrets (`behavior-ingest-token.txt`, `device-request-signing.*`) are written with `File.WriteAllText` into a directory with inherited ACL (default: Users can read). ACL hardening runs only at service start via `icacls`. A local standard user can read the key/token. | ApiClient.cs:85-87, 595-612, 664-693; AgentTamperProtection.cs:62-68 | Protect with DPAPI machine scope or a TPM-backed non-exportable CNG key; create `%ProgramData%\DMS` with a SYSTEM+Administrators DACL before writing secrets (`DirectoryAcl.RestrictToSystemAndAdministrators` already exists, Protection/ProtectionRuntime.cs:11). |
| T4 | High | `DMS_SIGNATURE_BYPASS=true` (Machine env var, set by any local admin) disables signature checks for all non-protection jobs, so a rogue server can run `run_command` unsigned. Protection jobs are refused in bypass mode. | CommandEnvelopeVerifier.cs:16, 75-80; JobProcessor.cs:288-298 | Compile out of release builds. Same for `DMS_ENFORCE_PAYLOAD_HASH` and `DMS_RUN_COMMAND_*` (admin-writable security toggles). |
| T5 | High | `run_command` default-on, SYSTEM, `cmd /c`; allowlist/approval default off; hash is self-computed and authenticates nothing beyond the envelope. | Handlers.cs:4871-4921 | Default off or a signed script library with parameters; timeout, output cap, Job object. |
| T6 | High | Empty `sha256` skips verification; no Authenticode/signature check; `download_url` may be any host/HTTP (SSRF-like, rogue payload host). | Handlers.cs:92-95, 5700-5712 (also 273-294, 329-352, 414-451) | Require sha256; restrict URL to the server origin plus an allowlist; verify a detached Ed25519 package signature against the baked root key (free). |
| T7 | High | `update_agent` runs a PowerShell script from the extracted zip with `-ExecutionPolicy Bypass`, no package signature, no agent rollback (only the file-integrity self-heal). | Handlers.cs:5740-5790; windows-service-install.ps1 | Staged swap, keep previous version, health check, auto-rollback; small dedicated updater binary. |
| T8 | Medium | Replay protector is in-memory: after a service restart a captured, still-unexpired command (expiry + 900 s grace) can be replayed; a sequence reset by the server drops valid commands. | Security/ReplayProtector.cs | Persist last sequence and nonces in a SYSTEM-only file; shrink grace. |
| T9 | Medium | Verifier tries several canonicalisations and falls back to all known keys when the kid fails: wider acceptance surface than needed. | CommandEnvelopeVerifier.cs:130-135, 341-385 | One canonical form (RFC 8785) and exact kid. |
| T10 | Medium | Weak tamper resistance: no service DACL (a local admin can stop/delete the service or folder); the watchdog is a SYSTEM scheduled task running PowerShell (admin-deletable) and cannot recreate a deleted service; integrity manifest is TOFU (initialised from disk at first run), covers 5 files only, not the Freeze engine; service-name mismatch (`"DMS Agent"` in `Program.cs` vs `DMSAgent` in installer/tamper code). | Program.cs; AgentTamperProtection.cs:12-30, 112, 120-200 | Restrictive service SDDL, watchdog that recreates the service, server-side alarm on missing heartbeat, unify names. A local admin cannot be fully stopped without a protected process or driver; detection and reporting are the realistic control. |
| T11 | Medium | Enrolment token never consumed or deleted on the client; remains in file and Machine env. Whether the server makes tokens single-use/expiring was not audited. | InstallerRunner.cs:35-39 | Delete after success; short-lived single-use tokens with admin approval. |
| T12 | Medium | HTTP 404 on check-in with a token present clears the device id and re-enrols (duplicate identity risk). | ApiClient.cs:145-150 | Bind to hardware id or require approval. |
| T13 | Medium | PowerShell scripts run with `-ExecutionPolicy Bypass` from files in `%ProgramData%\DMS` (telemetry script, watchdog); only `Security\` has a hardened ACL, so a replaced telemetry script would run as SYSTEM. | WindowsExtendedTelemetryCollector.cs:49-60 (`EnsureScriptFile`) | Embed and pass via `-EncodedCommand`, or hash-check before run, in a SYSTEM-only directory. |
| T14 | Low | `last-error.txt` holds stack traces (redacted for secrets, but world-readable by default ACL). | Worker.cs | Restrict ACL. |
| T15 | Low | String-built command lines (`schtasks /TR`, `icacls`, `sc stop "{name}"` from env) | AgentTamperProtection.cs:84, 112, 143-170 | `ArgumentList`. |
| T16 | Info (good) | Request signing, device-bound signed commands, recovery-key redaction, `SafeFile`/`SafeFolder`, idempotent results, 725 passing tests. Preserve. | various | - |

### 4.3 Can a local admin stop or uninstall it?
Yes (static reading; no PPL, no kernel callbacks, no service SDDL). Administrators can `sc stop/delete`, kill the process, or delete the folder. The watchdog restarts a stopped service every 2 min but not a deleted one. Only the `uninstall_agent` job is gated. Standard users are blocked only if ProgramData ACLs are fixed (T3).

## 5. Performance footprint

| Item | Value | Risk |
|---|---|---|
| Check-in | 60 s default, clamp 1-300 s (server can change via `bootstrap`) | 10,000 devices = about 167 req/s with large bodies; a 1 s minimum is too low (AgentBootstrapConfiguration.cs:8-10). |
| Inventory | collected each check-in with 60 s cache; process list, all services, installed software, network, sessions; full JSON every time | No diff/hash/skip; split into hourly full + deltas (DeviceInventoryCollector.cs:27-60). |
| Extended telemetry | spawns `powershell.exe -ExecutionPolicy Bypass` every 300 s; reads about a dozen event logs, connections, DNS log | CPU spike and AV heuristics (assumption: not measured). |
| Geolocation | HTTP GET `ip-api.com` roughly each 60 s, 4 s timeout | Leaks public IP to a third party; free tier limit 45 req/min per IP and non-commercial only (DeviceInventoryCollector.cs:397). |
| Behaviour telemetry | Security log query each cycle, up to 500 events, spool + flush | Unbounded spool growth offline (assumption). |
| Remediation / watchdog | 300 s loop; scheduled task every 2 min spawning PowerShell | Minor. |
| Memory | whole artifact loaded with `File.ReadAllBytesAsync` for hashing | Large installers (download timeout 120-400 min) spike memory (Handlers.cs:92, 5706). |
| Package size | GUI installer 153 MB self-contained (`agent/dist/installer-gui-template.exe`) | Slow rollout over weak links. |
No per-device telemetry quota or backpressure found (assumption).

## 6. Installer and signing

Flow: the server appends `DMSCFG:<len>\n<json>` (`DownloadUrl`, `ApiBaseUrl`, `Token`, `FileName`, `ReleaseVersion`) to `installer-gui-template.exe` (`GuiInstaller/InstallerConfig.cs:8-110`). The EXE (`requireAdministrator`, `GuiInstaller/app.manifest`) writes `%ProgramData%\DMS\enrollment-token.txt` and `api-base-url.txt`, sets Machine env `DMS_API_BASE_URL`/`DMS_ENROLLMENT_TOKEN`, downloads `DownloadUrl` with a plain `HttpClient` and no hash/signature (`InstallerRunner.cs:90-110`), then `.msi` -> `msiexec /i`, `.exe` -> run, `.zip` -> extract and run `powershell -ExecutionPolicy Bypass installer\windows-service-install.ps1` (`InstallerRunner.cs:113-150`). The script copies to `C:\Program Files\DMS Agent`, runs `--diagnostics`, seeds the integrity manifest, applies icacls, creates the service (LocalSystem, delayed-auto, restart 60/120/300 s) and starts it.

Problems: unsigned binaries (SmartScreen "unknown publisher", Defender heuristics on PowerShell Bypass + service + token blob); no silent parameters; no MSI (no GPO/software-distribution fit, no Add/Remove entry - assumption); config blob and secret token are served to any downloader and are not integrity-protected; `windows-service-uninstall.ps1` is 6 lines.

**Free trust options (no purchased certificate):**
1. **Own root CA** (step-ca, OpenSSL, or Windows ADCS if the org has it) plus a code-signing leaf; sign with `signtool`, `Set-AuthenticodeSignature` or `osslsigncode` (all free); distribute the root through GPO (Trusted Root + Trusted Publishers) or the enrolment step (`certutil -addstore`). SmartScreen reputation does not apply, but internally delivered files without Mark-of-the-Web do not trigger it; for browser downloads add the DMS server to the Intranet zone via GPO or `Unblock-File`.
2. **WDAC / App Control supplemental policy** allowing the DMS signer or file hashes; works with Secure Boot and HVCI. Documented as fully supported on Enterprise/Education; behaviour on Pro should be verified (assumption).
3. Hash-pinned allow rules for unsigned binaries (weak for updates without option 1).
4. winget/Intune/Store/MSIX: not applicable (need cloud accounts or publisher certs).
5. Kernel drivers cannot use any of these with Secure Boot on; only Microsoft attestation signing (EV certificate + Partner Center) applies. Plan the protection module around UWF (Enterprise/Education) and treat the native driver as an optional org-signed component.
Also: .NET 8 reaches end of support in Nov 2026 (assumption: verify); `agent/global.json` already pins SDK 10.0.103 while projects target `net8.0-windows`.

## 7. Hardcoded config

| Value | Where | Note |
|---|---|---|
| `http://localhost/api/v1/` default API URL (plain HTTP) | Runtime/AgentBootstrapConfiguration.cs:7 | Silent fallback (`source=fallback`); should fail closed. |
| `https://dms.example.local/api/v1` | Dms.Agent.Service/appsettings.json:3 | Placeholder; overridden by file/env. |
| `http://ip-api.com/json/...` | Transport/DeviceInventoryCollector.cs:397 | Third-party service, plaintext. Remove or use an offline GeoIP (DB-IP lite CC-BY, not MaxMind licence-gated). |
| Service names `DMSAgent` and `DMS Agent`, task `DMSAgent-Watchdog` | Program.cs; AgentTamperProtection.cs:12, 22; installer script | Inconsistent. |
| `C:\Program Files\DMS Agent`, `%ProgramData%\DMS\...`, list of 5 critical files | installer script; AgentTamperProtection.cs | Reasonable defaults. |
| Env switches `DMS_SIGNATURE_BYPASS`, `DMS_ENFORCE_PAYLOAD_HASH`, `DMS_RUN_COMMAND_*`, `DMS_ALLOWED_SCRIPT_SHA256`, `DMS_ENROLLMENT_TOKEN`, `DMS_DEVICE_ID`, `DMS_API_BASE_URL` | CommandEnvelopeVerifier.cs:16-20; Handlers.cs; ApiClient.cs | Admin-writable; dev switches only. |
No organisation names, university hostnames, real IPs or embedded keys were found in `agent/src` or `agent/installer` (grep for IPv4, https, .local, localhost). `freeze/driver/SIGNING.md` is addressed to "the university" (docs only). `backend/`, `deploy/` and database seeds were **not** audited.

## 8. Gaps versus the vision

| Gap | Why it matters | Suggestion |
|---|---|---|
| Linux/macOS portability | Core is `net8.0-windows`; WMI/PowerShell/registry logic mixed into a 6k-line Handlers.cs | Split a platform-neutral core (envelope, transport, job runtime, signing) from a Windows provider; add Linux/macOS providers; keep the protocol versioned (`dms.command.v1`). |
| Push/event channel | 60 s polling; up to 60 s latency for urgent commands | WebSocket/SSE or MQTT (Mosquitto, EPL/EDL) carrying signed commands, polling as fallback. |
| Remote support | No screen share, shell or file transfer; UiController empty | Reverse relay with per-session consent; user-session helper process (service in session 0 cannot capture the user desktop); audited remote shell; hashed file transfer. Avoid GPL VNC code; license-check any reused component. |
| Classroom management | None (screen lock, broadcast, web filter, student view) | Needs the user-session helper. |
| Plugin model | Everything compiled in (`options.Handlers` hook exists for tests) | Signed modules with manifest and capabilities, ideally out-of-process. |
| Local policy cache | Only reactive; no persisted desired state | Persist signed policy, reconcile loop, drift report. |
| Inventory diffing | Full dump each cycle | Hash + delta, tiered schedule. |
| USB / device control | Reporting only | Device-installation restriction policy plus reporting. |
| Patch management | Registry policy + missing-patch read | Drive the Windows Update Agent API locally with deferral and reboot windows. |
| Compliance | `ComplianceCollector` empty | Local rule evaluation from signed policy. |
| Observability | EventLog + text files | Counters, self-health in check-in. |
| Code structure | `Handlers.cs` 6,172 lines; placeholder classes; download code duplicated three times (plus `Protection/Platform` downloader) | Split per handler, one shared downloader. |
| Update safety | See T6/T7 | Rings, health check, rollback. |
| Tests | 725 tests, mostly protection; none found for inventory, telemetry, installer, enrol path | Fake-server integration tests; VM tests on Windows 10/11 with Secure Boot/HVCI. |

## 9. Dependencies and licences

| Package | Version | Used by | Licence | Flag |
|---|---|---|---|---|
| BouncyCastle.Cryptography | 2.5.1 | Core (Ed25519) | MIT-style | OK |
| System.Diagnostics.EventLog | 8.0.0 | Core | MIT | OK |
| Microsoft.Extensions.Hosting.WindowsServices | 8.0.1 | Service, Freeze service | MIT | OK |
| Microsoft.NET.Test.Sdk 17.11.1, xunit 2.9.0, xunit.runner.visualstudio 2.8.2 | | Tests | MIT / Apache-2.0 | OK (dev only) |
| .NET 8 runtime (bundled self-contained) | 8.0 | Service, installer | MIT | Support end 2026 (verify) |
| WinForms | built-in | GuiInstaller | MIT | OK |
No GPL/AGPL/commercial NuGet dependency found in `agent/` or `freeze/` csproj files. The offline package cache is `agent/.nuget/packages` (`agent/NuGet.Config`). The Freeze driver builds with the WDK from NuGet (Microsoft EULA, build time only; assumption). Third-party **service** flagged: ip-api.com (free tier is non-commercial only). Licence statements are from general knowledge; verify at release.

## 10. Recommendations

### Preserve
- Signed envelope protocol (`dms.command.v1`), request signing, idempotent result reporting.
- `IJobHandler` abstraction and result schema (rollback hints, artifacts, protection notice).
- Maintenance orchestrator with command journal and resume after reboot; `SafeFile`/`SafeFolder`; secret redaction; the SYSTEM/Administrators-only engine pipe.
- Test discipline with fakes (725 green).

### Improve
- Pin trust (root key, CA pinning, mTLS), T1-T3.
- Mandatory hashes and signatures on all artifacts, server-origin URLs, T6/T7.
- Remove env-var security toggles from release builds, T4/T5.
- Persist replay state, one canonical form, T8/T9.
- Harden ProgramData ACL, service DACL, watchdog, server-side tamper alarms, T3/T10.
- Telemetry deltas and tiers; drop ip-api; raise minimum check-in interval.
- Split Handlers.cs; delete or implement placeholder classes; move to a supported .NET LTS.

### Replace
- GUI-installer-downloads-and-runs-PowerShell flow with a signed MSI (or a small signed bootstrapper that verifies hash and signature, supports silent `/qn` with server URL, token and CA thumbprint properties, creates an uninstall entry).
- PowerShell-based telemetry with native .NET/CIM/ETW collectors.
- Polling-only loop with push channel plus polling fallback.
- The "UWF everywhere" assumption: decide early between Enterprise/Education-only UWF and a native driver that needs attestation signing.

## 11. Top 10 actions

1. Pin the trust root: embed the org root public key in the installer, verify keyset signatures, require HTTPS, remove the `http://localhost` fallback (T1, T2).
2. Issue device certificates from an internal CA at enrolment and move to mTLS; protect the device key with DPAPI/TPM (T2, T3).
3. Create `%ProgramData%\DMS` with a SYSTEM+Administrators DACL before any secret is written; delete the enrolment token after success (T3, T11).
4. Make sha256 mandatory and verify a detached Ed25519 package signature for `update_agent` and all installs; restrict download origins (T6, T7).
5. Ship a staged self-updater with rollback and rings; stop running extracted scripts with `-ExecutionPolicy Bypass`.
6. Compile out `DMS_SIGNATURE_BYPASS` and the other env toggles in release; make `run_command` default-off or script-library based (T4, T5).
7. Remove the ip-api call; add inventory deltas and tiered telemetry (section 5).
8. Stand up an internal CA signing path: sign binaries, trust the root by GPO/enrolment, publish a WDAC supplemental policy, produce a signed MSI with silent install (section 6).
9. Add a WebSocket/MQTT push channel; persist replay state; service DACL and server-side offline/tamper alerts (T8, T10).
10. Refactor for portability and fill the missing capabilities (platform-neutral core, split Handlers.cs, build the user-session helper for remote support and classroom features); validate Freeze/UWF on real Windows 10/11 Enterprise/Education machines with Secure Boot and Memory Integrity before any protection claim.

## 12. Assumptions and limits
- Static review plus `dotnet test`; nothing installed, loaded or run on real endpoints; behaviour on Secure Boot/TPM/Memory Integrity machines is unproven.
- Server-side enrolment-token lifetime, keyset signing and rate limits were not audited (backend out of scope).
- Items labelled "assumption" or "verify" (winget under SYSTEM, WDAC on Pro, .NET support dates, licence texts, telemetry cost) were not confirmed.
