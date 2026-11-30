# DMS Freeze - Existing architecture audit (input to the certificate-free redirect)

Audit date: 2026-11-30. Branch `feature/dms-freeze-native-protection`; the custom kernel-driver work is preserved on `feature/dms-freeze-kernel-driver` (commit `ab881fd`).
Scope: read-only. Code was read, not only docs. Nothing was changed except this file.

Vocabulary used here: "kernel provider" = today's `native` provider (`DmsFreezeFlt.sys`). The proposed new "DMS Native Protection" (VHDX + BCD) must NOT reuse
the id `native`, which already means the kernel driver in code, reports, dashboards and stored policies (see section 7).

---

## 1. Components and responsibilities

### 1.1 `freeze/src` (4 projects, about 23.7k lines of C#, net8.0-windows)

| Project | Responsibility |
|---|---|
| `Dms.Freeze.Service` | Windows service host (`EngineWorker`, `ServiceLoops`), secure named pipe server (`Pipe/SecurePipe`, `PipeServer`, `WindowsCallerVerifier`: caller identity and kind), file logger, WTS session enumeration, and the composition root `Hosting/ServiceComposition.cs` that builds the provider list `[Uwf, Native]` and runs the state space bootstrap before the engine starts. |
| `Dms.Freeze.Core` | Everything else, split by folder (below). |
| `Dms.Freeze.Client` | Pipe client used by the agent (`FreezeEngineClient`, `NamedPipeTransport`) and `ProtectionReportCollector` (asks the engine, falls back to the read-only in-process probe). Referenced by `Dms.Agent.Core`. |
| `Dms.Freeze.Console` | `dmsfreeze` CLI (local admin tool), same pipe API. |

`Dms.Freeze.Core` folders:

- `Engine/` - `FreezeEngine` (partial classes: Modes 1091 lines, Boot 611, Status 331, Maintenance 318, Restart 283, Recovery, Commit, Durability), `StateMachine` (mode transition rules), `EffectiveStateCalculator` (effective_state from provider readback only), `StateDurability` (is the engine's own state durable on a frozen volume), `EngineContracts`, `EngineDependencies` (the DI bag: clock, runner, registry, fs, platform, system info, `Providers`, layout, secret protector, restart executor, sessions, `StateSpace`).
- Modes: `RequestedMode` = frozen, thawed, thawed_locked, thawed_restarts, maintenance, audit_only, emergency_recovery. Maintenance phases: preflight, thaw_requested, thawed_verified, executing, refreeze_requested, verifying, completed, failed, cancelled, timed_out. Effective state: protected, unprotected, partial, maintenance, error, unsupported, unknown (never defaulted: provider readback only).
- `Security/` - `LocalAuthService` + `LocalPasswordHasher` (console password), `RecoveryService` + `RecoveryCodes` (challenge/redeem recovery codes), DPAPI secret protector.
- `Persistence/SlotFileStore<T>` - two-slot (A/B) checksummed, sequence-numbered state files; "Corrupt" is distinguished from "Empty" so the engine never silently reinitialises.
- `Events/EventStore` - append-only `events.jsonl` plus `acks.jsonl`, at most 100 unacked events per report, server inserts idempotently by id.
- `Protocol/` - `Envelope`, `FrameCodec`, `OpDispatcher` (ops: hello, get_status, get_events, diagnostics, recovery_challenge/redeem, set_mode, configure, begin/update/end_maintenance, ack_events, ack_recovery_key, set_local_password, schedule/cancel_restart, commit_file, commit_registry), caller access matrix per op.
- `Reporting/` - `ReportBuilder` (the protection report), `ProtectionProbe` (read-only in-process probe used by the agent when the engine is absent; constructs `UwfProtectionProvider` and `NativeProtectionProvider` directly, see 7.1).
- `Exclusions/` - `ExclusionPolicy`, `ExclusionPresets`, `PathNormalizer` (provider-neutral, but only UWF can honour exclusions).
- `Platform/` - registry, process runner, PowerShell runner, system info (edition, BitLocker, firmware, Secure Boot), volume facts.
- `Providers/` - the abstraction (section 2), `Uwf/` (UWF via CIM, `uwfmgr` fallback, side-effect probe, edition policy), `Native/` (kernel provider, section 3).

### 1.2 `freeze/storage-engine` (C, user-mode reference implementation)
Copy-on-write core: block map, RAM and disk overlays, A/B control block (`dmsfz_ctl`), CRC32C, atomic slots, status. 65 tests (release and ASan builds) per `TEST_RESULTS.md`. It is the model that the kernel driver was ported from. Pure kernel-driver research asset; nothing in the C# engine links it, except that `NativeLayout.cs` (`Crc32C`, `ControlBlock`) re-implements its on-disk control block format in C#.

### 1.3 `freeze/driver` (kernel driver `DmsFreezeFlt`, about 3.1k lines of C)
Volume upper-filter driver (`src/DmsFreezeFlt*.c`: Io, Layout, Protect, Raw, Crypto, Xts, Platform), `include/DmsFreezeFltIoctl.h` (protocol 3 IOCTLs, `DMSFZ_CAP_*`), `inf/`, `build.ps1`, `BUILD.md`, `SIGNING.md` (test-signing now; a release needs EV cert and Hardware Dev Center, the reason for the redirect), VM lab scripts (`Install-TestFilter`, `Test-RamOverlay`, `Test-Protocol3`, verifier on/off) and host-side C tests (`tests/test_layout.c`, `test_overlay_io.c`).

### 1.4 Packaging and install
- `freeze/scripts/build-release.ps1` - builds the engine zip (`freeze/dist/dms-freeze-<ver>-win-x64.zip`, 0.1.0 to 0.3.4 present), SHA256SUMS, optional `-DriverPackage` -> `driver\` folder + generated `driver\driver.json` ({version, protocol_version, capabilities, signing = "test", sys_sha256}).
- `freeze/installer/install-engine.ps1` / `uninstall-engine.ps1` - service install, ACLs, copy of `driver\` (never installed unless `-InstallDriver`), recording of driver protocol/capabilities in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider`; the uninstaller removes volume filter entries, agent `DependOnService`, and refuses while a control block is frozen.

### 1.5 `agent/` (Dms.Agent.Core, Service, GuiInstaller, UiController)
`Dms.Agent.Core/Protection` (about 5.6k lines):
- `ProtectionCore` (`ProtectionSnapshot`: effective state, any-volume-protected current/next, `SystemVolumeChangesDiscarded`), `ProtectionReportService` (collect + submit), `ProtectionRuntime`, `ProtectionCommandJournal` (command lifecycle idempotency/journal), `RecoveryKeyGuard`, `SafeFile`/`SafeFolder`.
- Handlers: `EngineHandlers` (configure/set_mode via the engine client), `EngineLifecycleHandlers` (engine install/upgrade/uninstall from the release package; agent-uninstall guard asks "is the SYSTEM volume frozen"), `SystemActionHandlers` (restart, Wake-on-LAN related, power), `MaintenanceHandlers`.
- `Maintenance/MaintenanceOrchestrator` (1623 lines; thaw, run tasks, refreeze, verify; deadline and resilience) + `MaintenanceState`.
- `WorkstationProtectionRule` - the policy rule type `workstation_protection` (apply and read-only compliance `Drift`). Separate older `uwf` rule type lives in `Jobs/Handlers/Handlers.cs` (UWF-only legacy path, about line 930 and 3542).
- Provider-id awareness in the agent is minimal (section 7.2).

### 1.6 `backend/` (Laravel 11, PHP 8.2)
- API `/api/v1/protection/*` (routes `backend/routes/api.php` lines 135-196): overview, reports/summary, devices, groups, volumes, volumes/totals, persistent-spaces, events (+types, trend), policies (+validate), commands (+catalog, batches, idempotency), schedules, blackouts, maintenance-executions, releases (CRUD, activate, retire, deploy), recovery (response, operations, coverage, key forget), settings (+ local password set/clear/push). Permissions `protection.view|operate|manage|recovery|releases`.
- Services (`app/Services/Protection`): `ProtectionIngestionService`, `ProtectionReportNormalizer` (strict bounded normalisation of the engine report), `ProtectionStatus`, `ProtectionPresenter`, `ProtectionCommandService` + `ProtectionCommandValidator` + `ProtectionActionCatalog` + `ProtectionApprovalGuard` + `ProtectionJobLifecycle`, `WorkstationProtectionRuleValidator`, `EngineReleaseService`, `RecoveryCodeService`, `LocalPasswordService`, `WakeOnLanPlanner`, `MaintenanceTaskBuilder`, `Maintenance/*` (dispatcher, schedule, blackout, recurrence), `Queries/*` (12 read models), `ExclusionPolicy`.
- Dashboard (`resources/views/admin/protection`): overview, devices, device-detail, groups, group-detail, volumes, storage (persistent spaces), events, policies, releases, reports, recovery (+response), schedules (+detail, form), settings, batch review, plus partials. That is 17 top-level pages (the "12+ dashboard pages") and 15 partials.
- AI/risk: `Domain/Risk/RiskScoringService` (protection findings), `Domain/Common/DeviceProtectionFactsBuilder`, `Domain/Remediation/ProtectionAiActions` + `ProtectionJobGuard` (guardrail: reserved keys `protection_`, thaw, freeze, uwf, wake_on_lan, power_action, reboot_restore; reserved rule types `workstation_protection`, `uwf`, `reboot_restore_mode`), `Domain/Assistant/AssistantService` (read-only protection context; system prompt forbids state changes), `Domain/Autonomy`.
- DB: `device_protection_states` (`active_provider` varchar(32), providers/volumes/overlay/persistent_spaces JSON), engine releases table with driver columns (migration `2026_11_30_100000`).

### 1.7 deploy / CI
`.github/workflows/ci-cd.yml` has a Windows job running `dotnet test agent/Dms.Agent.sln` and `dotnet test freeze/Dms.Freeze.sln` (never executed, nothing pushed, per TEST_RESULTS section 6); `deploy/` is Docker, nginx, supervisor and scripts for the backend (no driver or freeze content). Freeze path filter `freeze/**` is in the workflow triggers. The driver and storage engine are not built in CI.

---

## 2. The provider abstraction

### 2.1 Selection (`Providers/ProviderSelector.cs`)
- `ProviderSelector(IEnumerable<IProtectionProvider> providers)`; **order is preference order**; the service passes `[Uwf, Native]`.
- `IsValidPreference`: `preference is "auto" or "uwf" or "native"` (hard-coded).
- `SelectAsync(preference)`: calls `DetectAsync` on EVERY provider each time (capabilities go to the report), picks the first `Available` provider whose id equals the request, or for `auto` simply the first available in list order (UWF, else native). Returns `ProviderSelection` (Requested, Capabilities, Active, PrimaryCapability). `RequireProvider()` throws the contract error for the primary capability's reason.
- Persistent config: `ProtectionConfiguration.Provider` (string, default `auto`, validated in `FreezeEngine.Modes.cs` line 320 via `IsValidPreference`). The engine selects on EVERY operation (about 20 call sites: Boot, Modes, Maintenance, Restart, Recovery, Commit, Durability, Status), so provider choice is stateless apart from the configured preference.
- `auto` semantics are documented as "UWF if available, else native if available, else none" (INTEGRATION_CONTRACT line 222). A new provider placed in the list changes what `auto` means, so the order must be deliberate.

### 2.2 Interface (`Providers/ProviderModels.cs`)
`IReadOnlyProtectionProvider` (what the agent's read-only probe may touch; a compile time guarantee that probing never mutates):
- `string Id`; `DetectAsync() -> ProviderCapability` (id, available, `ProviderReason`, details dictionary, `ProviderFeatures` flags: VolumeProtection, Overlay, FileExclusions, RegistryExclusions, CommitFile, CommitRegistry, ServicingMode, SafeRestart, DomainSecretPersistence); `ReadStateAsync(volumes) -> ProviderState`.

`ProviderState` is the tri-state readback (`bool?` everywhere, `ProbeOutcome` Ok/Partial/Failed): FilterCurrent/Next, per-volume `ProtectedCurrent/Next` (+ `Listed`, + `DriverVolumeDetail`), `OverlayProviderState`, `ExclusionProviderState` (null list = unknown), `ServicingProviderState`, `RestartRequired`, `PersistentSpaces`, `DurablePathsCurrent`, `Problems`, `Issues`, `Error`.

`IProtectionProvider` (mutating), required members: `ConfigureNextSessionAsync(NextSessionRequest{FilterEnabled, VolumeProtection, Mode, ThawRestarts})`, `ConfigureOverlayAsync`, `AddExclusionsAsync`, `RemoveExclusionsAsync`, `CommitFileAsync`, `CommitRegistryAsync`, `SetServicingModeAsync`, `EnsureFeatureInstalledAsync`, `SafeRestartAsync`.
Default interface members (added with Phase 5/6, so a new provider gets them for free): `SupportsExclusions` (true), `OverlayChangeNeedsFilterOff` (true), `PreflightProtectionAsync` (ok), `RepairAsync` (nothing), `CanPersistEngineData(path)` (false), `SupportsPersistentSpaces` (false), `ConfigurePersistentSpacesAsync` (ok only for an empty list), `ReleaseVolumeAsync` (ok), `OnEngineStartAsync` (nothing), `IsRestartRequiredAsync` (computed from `ReadStateAsync`).
Contract rule stated in the interface docs: every mutating call is followed by a readback by the engine before it claims success.

### 2.3 How easily can a new provider be added?
Verdict: **adding a provider class is easy; making the engine treat it as a first-class citizen needs a small, mechanical, contained refactor.**

Easy (no engine change): implement `IProtectionProvider` with a new `Id`, add it to the list in `ServiceComposition.cs` (line about 185) and to `ProtectionProbe.cs` (line 63-64), widen `ProviderSelector.IsValidPreference`. Test fakes already exist (`Support/FakeProvider.cs`, a configurable `IProtectionProvider` with any id; `Fakes.cs`; engine tests use `TestEngineHost`).

Needs a change in engine (provider-id special-casing, all in `Engine/`):
1. `FreezeEngine.Modes.cs` line 40, 526-527, 578-580, 594-597: install-feature and thaw-without-driver logic keyed on ids `"native"`/`"uwf"` and on `ProviderReason.DriverNotInstalled` / `FeatureNotInstalled`. Generalise into optional provider hooks (e.g. `PrerequisiteReason`, `CanServeThawWhenUnavailable`) instead of id checks.
2. `FreezeEngine.Status.cs` line 146 (preflight: native unavailable is a Warn, others Fail) and line 292 (`uwfRelevant` side-effect probe). A new provider needs an "optional/advisory" flag.
3. `EffectiveStateCalculator.Definitive` set: `DriverNotInstalled`, `DriverVersionMismatch` are provider reasons that mean "unsupported"; a new provider needs reasons such as `boot_environment_not_ready` (additive enum + wire string in `Enums.cs`, `ToErrorCode` mapping).
4. `ProviderSelection.Capabilities` doc: "(uwf, native)" order; the selector's `auto` rule.
5. `ProviderState` and `VolumeProviderState` carry kernel-driver-specific members (`Driver`, `PersistentSpaces`, `DurablePathsCurrent`, `Problems`); a VHDX provider can leave them empty, but the correct place for new provider facts is `ProviderCapability.Details` (already a free dictionary) or a new generic `Extras` bag.
6. Engine-level model assumptions that a boot-time (VHDX) provider challenges: protection unit is a VOLUME by drive letter (`VolumeProtection` dictionary); the engine assumes next session is configured while running and read back (BCD default entry/`bootsequence` can express that). A whole-OS-differencing-disk provider protects "the system" not individual volumes; it must map to `volumes[]` (system volume protected, others not) to keep reports/dashboards valid.

Contract-level: `ProviderReason` enum is closed and the report `providers[].reason` wire strings are enumerated in INTEGRATION_CONTRACT; backend `ProtectionReportNormalizer` bounds `providers[].id` handling (details typed only for `native`).

---

## 3. Dependencies on the custom kernel driver (DmsFreezeFlt)

Legend: **R** = reusable as-is; **RC** = reusable with changes; **DS** = driver-specific, keep only inside the kernel provider; **X** = to be replaced/retired from the main product path.

### 3.1 Engine (`freeze/src/Dms.Freeze.Core`, `.Service`)

| File / feature | What depends on the driver | Class |
|---|---|---|
| `Providers/Native/NativeProtectionProvider*.cs` (4 files, about 2.9k lines: main, Configure 1271, State 664, DriverUpdate 204) | The kernel provider itself: registry `Services\DmsFreezeFlt\Parameters\Volumes`, `UpperFilters`, control device, pnputil install/upgrade, readback | DS |
| `NativeDriverClient.cs`, `NativeDriverProtocol.cs` | IOCTL client, protocol 2/3 structs, capability mask | DS |
| `NativeLayout.cs` (`Crc32C`, `ControlBlock`) | C# mirror of `storage-engine` `dmsfz_ctl` control block, layout blob with pass-through extents | DS (Crc32C itself is generic: R) |
| `NativeVolumeDevices.cs` | drive letter -> device instance id via CfgMgr (the 0.2.1 fix), `UpperFilters` editing | DS (instance-id lookup is RC if any provider needs device ids) |
| `PersistentAreaProvisioner.cs`, `PersistentAreaModels.cs`, `PersistentAreaAbstractions.cs` (`IPersistentAreaFiles`, `IStateDirectoryOps`) | Provisioning of `<vol>\DMSFreeze\control.bin/overlay.bin/state.vhdx/spaces\*.vhdx` as FIXED, fully valid, cluster-pinned files whose extents are published as pass-through ranges; `layout_moved` verification | DS (the idea of persistent spaces is R; this implementation depends on pass-through extents) |
| `WindowsPersistentArea.cs` (628 lines) | Two halves: (a) `WindowsPersistentAreaFiles` + `AreaNative` (SetFileValidData, FSCTL_MARK_HANDLE, FSCTL_GET_RETRIEVAL_POINTERS) = driver-specific; (b) `WindowsVirtualDiskService` + `VirtDiskNative` (VirtDisk P/Invoke, create/open/attach VHDX, v2 parameter blocks, Storage-module format/mount) | (a) DS; (b) **R** (see 4) |
| `StateSpace.cs` (`StateSpaceManager`, `IStateDirectoryOps`, `WindowsStateDirectoryOps`) | Attach `state.vhdx`, mount at `C:\ProgramData\DMS\Persist`, two-phase junction migration of engine and agent state dirs, `StateSpaceInfo` (fails closed: `state_space_unavailable`). The mechanism is generic; the file location (`<C:>\DMSFreeze\state.vhdx` as a pass-through extent) and settings key (`HKLM\SOFTWARE\DMS\Freeze\NativeProvider`) are driver-flavoured | RC |
| `SystemVolumePreparer.cs` | Readiness gate for freezing C: (paging file moved, hiberfil off, Fast Startup off, System Restore off, defrag task off, no dump file, driver Start=0, agent `DependOnService=DmsFreeze`). Most checks are valid for any block-level/boot-level provider (VHDX differencing disk also loses hibernation, and pagefile placement matters); driver `Start=0` and dependency pieces are driver-only | RC |
| `Engine/EngineDependencies.StateSpace`, `FreezeEngine.cs` `InitializeDegraded`/`IsStateSpaceUnavailable`, `ServiceComposition.BootstrapStateSpace` | Fail-closed engine when state space cannot attach; engine state durability on a frozen system volume | RC (concept R; needed by any provider that freezes the volume holding engine state; for a VHDX-boot design the state would live on a separate persistent disk/partition instead) |
| `Engine/StateDurability.cs`, `Provider.CanPersistEngineData` | Decides if engine directories survive a restart on a protected volume | R (provider-neutral; UWF uses exclusions, kernel uses state space) |
| `Providers/ProviderModels.cs` members `DriverVolumeDetail`, `VolumeProviderState.Driver`, `ProviderState.PersistentSpaces/DurablePathsCurrent/Problems`, `ProviderFeatures`, `ProviderRepairResult`, `IProtectionProvider.RepairAsync/ConfigurePersistentSpacesAsync/ReleaseVolumeAsync/OnEngineStartAsync` | Added for the driver; default implementations keep other providers unaffected | RC (keep; rename `DriverVolumeDetail` generically only if the report is versioned) |
| `Models/Enums.cs` `ProviderReason.DriverNotInstalled/DriverVersionMismatch` and wire strings; `EffectiveStateCalculator.Definitive` | Driver reasons in the closed enum | RC (additive: add reasons; keep these for the kernel provider) |
| `ErrorCodes.cs`: `DriverFilterWithoutDriver`, `LayoutMoved`, `StateSpaceUnavailable`, `DriverUpdatePending` | Kernel-only error codes | DS |
| `Models/ReportModels.cs` `VolumeReport`: `instance_id, driver_state, overlay_max_mb, overlay_used_mb, overlay_status, writes_redirected, writes_failed, reads_served, last_error` (protocol 2) and `is_system, overlay_type, session_mode, next_mode, thaw_restarts_remaining, control_status, overlay_encrypted, pass_through_mb, layout_valid` (protocol 3); `persistent_spaces[]`; providers[native].details | All additive and omitted when null, so non-kernel providers simply do not emit them | DS fields, additive-safe (RC at the contract level: document as "kernel provider extension") |
| `Models/ConfigurationModels.cs`: `persistent_spaces`, `remove_layout`, doc comment for `provider` (`auto|uwf|native`) | `remove_layout` and persistent spaces are kernel-provider concepts (persistent spaces as a feature is R) | RC |
| `FreezeEngine.Modes.cs` lines 403-454 (persistent space validation uses `Providers.Native.PersistentAreaPaths` limits), 520-610 (driver install, thaw no-op) | Direct references to `Providers.Native` types from the engine | RC (move limits to a neutral location; hooks as in 2.3) |
| `Reporting/ReportBuilder.cs` line 201 (persistent spaces), `Reporting/ProtectionProbe.cs` (constructs `NativeProtectionProvider.CreateDefault`) | Probe and report know the kernel provider | RC |
| `Dms.Freeze.Service/Hosting/ServiceComposition.cs` (`CreateNativeProvider`, driver directory, `BootstrapStateSpace`) | Composition of kernel provider and VHDX state space | RC |
| Engine tests: `EngineNativeTests`, `EngineDriverUpdateTests`, `NativeDriverInstallSafetyTests`, `EngineControlBlockTests`, `EngineSystemVolumeTests`, `Phase6ContractTests`; `Providers/NativeProtocol*Tests`, `NativeProviderTests`, `PersistentAreaTests`, `SystemVolumeAndStateSpaceTests`; `Support/NativeFakes.cs`, `NativePersistenceFakes.cs`, `Phase6Rig.cs` | Cover the kernel provider (about 40 percent of the suite by file count) | DS (keep running while the kernel branch/provider exists) |

### 3.2 Packaging

| Item | Class |
|---|---|
| `freeze/driver/**` (sources, INF, `build.ps1`, `SIGNING.md`, lab scripts, tests) | DS (research; already preserved on `feature/dms-freeze-kernel-driver`) |
| `freeze/storage-engine/**` | DS (reference model for the driver) |
| `build-release.ps1 -DriverPackage`, `driver\driver.json` generation | RC (make the driver folder optional and clearly "kernel provider"; a future `recovery` or `vhdx` component manifest can reuse the pattern) |
| `install-engine.ps1`: `-InstallDriver`, driver copy, `DriverProtocol/DriverCapabilities` registry write; `uninstall-engine.ps1`: filter removal, frozen-control-block refusal | RC (split the driver steps behind a switch; the rest, service install, ACLs, SHA256SUMS verification, is R) |
| Cross-component registry key `HKLM\SOFTWARE\DMS\Freeze\NativeProvider` (engine settings: overlay budget, thresholds, `StateSpacePath`, `DriverVersionInstalled`) | RC (rename/namespace per provider; old name stays for kernel) |

### 3.3 Agent

| Item | Class |
|---|---|
| `WorkstationProtectionRule.Drift` (`request.Provider is "uwf" or "native"`) | RC (one line) |
| `ProtectionCore.SystemVolumeChangesDiscarded`, `EngineLifecycleHandlers` line 62 ("frozen data volume does not matter") and `AgentUninstall` guard use `SystemVolumeProtectedCurrent` | R (already provider-neutral: based on report fields) |
| `Handlers.cs` legacy `uwf` rule (lines about 930-950, 3542) | UWF-only, unaffected (R) |
| `Dms.Agent.Tests` Protection fakes (`FakeEngine.cs` reports `uwf`) | R |

The agent has essentially NO driver dependency apart from the one provider-id check above; it forwards configure/set_mode to the engine and reports what the engine says.

### 3.4 Backend

| File / feature | Class |
|---|---|
| `app/Services/Protection/NativeDriverFacts.php` (summarises provider `native`: failed volumes, readiness, warnings, persistent spaces, driver version, test signing) | DS (feeds several consumers below) |
| `ProtectionReportNormalizer.php` line 415-418 (`driver_state` allow-list `ProtectionStatus::DRIVER_STATES`), line 475 (`$providerId !== 'native'` typed details: implemented, driver_service_present, driver_package_bundled, test_signing, system_volume_supported, driver_version) | RC (generalise: typed-details handler per provider id; unknown ids keep the generic redacted object, which already works) |
| `ProtectionStatus::DRIVER_STATES`, `OVERLAY_TYPES` | RC (additive) |
| `WorkstationProtectionRuleValidator.php` (`PROVIDERS = ['auto','uwf','native']`; line 106/128 native-only rules: no exclusions, persistent space limits, size ranges) | RC (add ids; per-provider rule sets) |
| `ProtectionPresenter` (`native_driver`, `nativeRow`), `Queries/ProtectionOverviewQuery` (`nativeFleet`: native vs uwf counts, driver version histogram), `Queries/ProtectionDeviceQuery::PROVIDERS = ['uwf','native','none']`, `ProtectionVolumeQuery` (`driver_state` filter and count), `ProtectionReleaseQuery` (devices per driver version), `ProtectionReportQuery` | RC (provider-generic counters; keep native block for kernel) |
| `EngineReleaseService.php` (reads `driver/driver.json` from release zip), migration `2026_11_30_100000_add_driver_metadata_to_protection_engine_releases` (columns driver_version, driver_protocol_version, driver_signing, driver_sys_sha256), `ProtectionPresenter` release driver card | RC (nullable already; a release without a driver is valid; generalise to a `components` manifest later) |
| Dashboard: `partials/native-driver.blade.php`, `native-fleet.blade.php`, `native-advice.blade.php`; `device-detail` (line 83), `overview` (line 105), `reports` (line 123), `device-table` (line 65 driver summary), `volumes.blade.php` (driver state metric/filter, provider select lines 109-110), `actions/fields/configure-volume.blade.php` (lines 8-9), `configure-persistent.blade.php`, `storage.blade.php`, `policies.blade.php` (summary and presets lines 180-182, `native`/`native_system`), `releases.blade.php` (driver text) | RC/DS (cards are conditional on native facts, so they stay hidden for other providers; the provider `<select>`s and presets are the places to extend) |
| `Support/Protection/UiOperations.php` (lines 126, 278, 448: `Rule::in(['auto','uwf','native'])`, native specific guidance), `NativeTargetAdvisor.php` | RC |
| `ProtectionFormat.php` line 228 (provider_unavailable help text mentions native driver) | RC |
| `AdminConsoleController.php` line 9960: default policy template `workstation_protection_native_secondary` ("DMS Freeze native kernel driver ... test-signed, lab use") | DS (keep as kernel template; add templates for new providers) |
| AI/risk: `RiskScoringService` findings `protection_volume_failed`, `protection_layout_moved`, `protection_state_space_unavailable`, `protection_system_volume_not_ready`; `DeviceProtectionFactsBuilder` (`native_failed_volumes`, `native_warnings`, `system_volume_not_ready`), `AssistantService::nativeDriverContext` | DS findings, R framework (`protection_provider_unsupported` generic) |
| Backend tests: `NativeDriverIngestionAndApiTest`, native cases in `WorkstationProtectionPolicyTest`, `ProtectionIngestionTest`, etc. | DS |

### 3.5 Docs that describe the driver
`DRIVER_DESIGN.md`, `PHASE6_DESIGN.md`, `STORAGE_ENGINE_DESIGN.md`, driver `README/BUILD/SIGNING.md`, plus native sections in `INTEGRATION_CONTRACT.md` (provider enum, volumes[] additive fields), `api/DMS_PROTECTION_API.md` (lines 197, 514, 609-630, 1142), `api/LOCAL_ENGINE_API.md` (188, 317), `KNOWN_LIMITATIONS.md`, `THREAT_MODEL.md`, `RECOVERY_GUIDE.md`, `ADMINISTRATOR_GUIDE.md`, `INSTALLATION_GUIDE.md`, `TEST_PLAN.md`, `FEATURE_PARITY_MATRIX.md`, `WINDOWS_COMPATIBILITY.md`, `docs/architecture/architecture.md`. Class: DS for the driver design docs; RC for the contract and API docs.

---

## 4. Reusable assets for the new direction

Provider-neutral and already proven (tests plus, for several, the lab VM):

1. **Mode and state machine** (`StateMachine.cs`, `FreezeEngine.Modes.cs`): seven requested modes, effective state computed only from readback, tri-state discipline, `thawed_restarts` N-boot logic (engine counts boots; for kernel volumes with a layout the driver counted, with adoption at new boot; the engine-counted path is the one a VHDX provider would use), thawed_locked, audit_only (requires an `IChangeAuditor`, not supplied), emergency recovery. R.
2. **Maintenance orchestration**: engine side (`FreezeEngine.Maintenance.cs`: begin/update/end, phases, deadline, timeout) and agent side (`MaintenanceOrchestrator` 1623 lines, `MaintenanceState`, resilience and hardening tests) plus backend schedules/blackouts/dispatcher. R.
3. **Recovery**: `RecoveryService`, `RecoveryCodes` (challenge/redeem, single-use, throttled), backend `RecoveryCodeService`, recovery pages and RBAC (`protection.recovery`), key-forget, coverage. R. Fits the "DMS Recovery" provider ID idea as the front end for an offline/emergency flow.
4. **Console password**: `LocalAuthService`, `LocalPasswordHasher`, backend `LocalPasswordService` (set/clear/push). R.
5. **Event store** (`EventStore`), **two-slot persistence** (`SlotFileStore`), **durability hook** (`FreezeEngine.Durability`). R. Note a VHDX differencing boot discards C: each boot, so the engine data directory must live on a persistent volume; the existing state-space/junction idea and `StateDurability` check solve the same problem.
6. **Report pipeline**: `ReportBuilder` -> `ProtectionReportCollector` -> agent `ProtectionReportService` -> `/api/v1/device-checkin` ingestion -> `ProtectionReportNormalizer` -> `device_protection_states`. All fields beyond the core are additive and nullable. R.
7. **Command lifecycle**: backend `ProtectionCommandService/Validator/ActionCatalog/JobLifecycle`, idempotency keys, batches, **approvals** (`ProtectionApprovalGuard`), agent `ProtectionCommandJournal`. R.
8. **Releases / engine install**: `EngineReleaseService` (SHA-256, size, activate/retire/deploy), `EngineLifecycleHandlers` (install/upgrade/uninstall with the frozen-system-volume guard), `build-release.ps1`, `install-engine.ps1`. R (driver parts RC).
9. **Wake-on-LAN**: `WakeOnLanPlanner` (backend) and agent SystemActionHandlers; used by maintenance scheduling. R.
10. **Dashboard**: all 17 pages are provider-neutral except the native cards; schedules, blackouts, recovery, events, groups, settings, batch review are R.
11. **AI guardrails**: `ProtectionAiActions`/`ProtectionJobGuard` reserved keys and rule types (protection actions are never AI-initiated), assistant read-only context. R (add new provider ids to reserved patterns if they appear as rule types).
12. **Tests and fakes**: `FakeProvider`, `Fakes.cs`, `TestEngineHost`, `Phase6Rig`, agent `FakeEngine`/Support, backend factories. R.
13. **VHDX helpers** in `WindowsPersistentArea.cs` (`WindowsVirtualDiskService`, `VirtDiskNative`): `CreateVirtualDisk` with `CREATE_VIRTUAL_DISK_PARAMETERS` **version 2** (256-byte block, `MaximumSize` at offset 24, rest zero) and `VIRTUAL_DISK_ACCESS_NONE`; every `OpenVirtualDisk` with `OPEN_VIRTUAL_DISK_PARAMETERS` v2 (`GetInfoOnly` at 4); `AttachVirtualDisk` with `ATTACH_VIRTUAL_DISK_FLAG_PERMANENT_LIFETIME`; format (GPT + NTFS) and access-path mounting through the Storage PowerShell module. **The lab VM proved v2 is required** (v1 + access mask 0 -> `ERROR_ACCESS_DENIED`; CHANGELOG 0.3.1, pinned by a block-layout test). Current helper creates FIXED disks only; a differencing disk (parent path in the v2 `ParentPath` field at offset 48, `CreateVirtualDisk` without full-physical-allocation, `VIRTUAL_DISK_TYPE` VHDX) is not yet implemented but the pattern and the P/Invoke scaffolding transfer directly. Reuse as the basis of a `IVirtualDiskService` for the VHDX provider. R/RC.
14. **State-space junction approach** (`StateSpace.cs`): attach a VHDX before any state is opened, mount at a fixed path, migrate state with copy-while-running then swap-at-next-start behind directory junctions, fail closed when unavailable. Directly relevant to keeping engine/agent state while C: is a discarded differencing disk. RC.
15. **System volume readiness checks** (`SystemVolumePreparer`): paging file relocation, hibernation/Fast Startup off, System Restore off, dump-file check, defrag task off, readiness checklist surfaced as `system_volume_readiness` and in the dashboard/risk scoring. Mostly reusable for any provider that discards the system volume. RC.
16. **Engine safety patterns** worth keeping: `RepairAsync` (remove configuration that would break boot without the provider), "a thaw is always possible", never default unknown to false, preflight before changing anything, fail-closed on state corruption.
17. **UWF provider** (`Providers/Uwf`, about 2.2k lines, CIM parser, uwfmgr fallback, edition policy, side-effect probe): the optional Microsoft UWF provider; unaffected by the redirect. R.

Not present anywhere: any BCD/bcdedit manipulation for boot entries (only `bcdedit` for test signing in `driver/scripts/Install-TestFilter.ps1` and a mention in `UwfSideEffects.cs`), differencing-disk creation, native-boot VHDX deployment, WinRE/offline recovery entry, or boot-time (pre-service) orchestration. These are all net-new for the new provider.

---

## 5. Test inventory and baseline (run on 2026-11-30 on the development host, Windows 10 Pro 19045)

| Suite | Command | Result |
|---|---|---|
| Engine | `dotnet test freeze/tests/Dms.Freeze.Tests` | **1667 passed, 0 failed, 7 skipped** (1674 total), 8 s. The 7 skips are the opt-in real-host read-only probes (`VmFact`/`DMS_FREEZE_VM_TESTS=1`) and the real WTS enumeration. |
| Agent | `dotnet test agent/src/Dms.Agent.Tests` | **683 passed, 0 failed, 0 skipped**, 3 s |
| Backend | `C:\xampp\php\php.exe artisan test` (from `backend/`) | **962 passed, 7 failed, 23 skipped (9809 assertions)**, 202 s |
| Storage engine (not rerun) | `freeze/storage-engine/build.cmd` | 65/65 release and ASan builds per `TEST_RESULTS.md` section 4 |
| Driver host tests (not rerun) | `freeze/driver/tests/test_layout.c`, `test_overlay_io.c` | n/a, needs the WDK toolchain |

Backend failures are exactly the 7 known pre-existing, unrelated ones: 5 in `PolicyAndSoftwareLifecycleTest` (extensionless exe artifact name x2, notepad architecture variant, recurring power schedule preset, scheduled-task payload quote escaping) and 2 in `Web\PolicyJobRerunNormalizationTest` (scheduled-task command escaping). None touches protection.

No flaky test was observed in this single run, and Norton did not quarantine any file this time (TEST_RESULTS 5.3 records four earlier deletions on a prior run; if a backend test file goes missing again, report it, do not work around it). The earlier docs numbers (1441 / 679 / 913) are older baselines; use the numbers above as the current baseline.

Where the engine tests sit: `Engine/` 13 files, `Providers/` 10 files (UWF 4 + Native/persistent 5 + real-host), `Support/` 7 files (fakes), `Protocol/ Security/ Persistence/ Exclusions/ Reporting/ Service/ Client/ Console/`. A new provider should come with `XxxProviderTests` and `EngineXxxTests` in the same style, using `FakeProvider` and fake `IProcessRunner`.

---

## 6. Lab evidence so far (`TEST_RESULTS.md` 4a, 4b; CHANGELOG 0.2.x to 0.3.4)

Lab: VMware VM, Windows 11 Education 26300, Secure Boot OFF, **test signing ON**, BitLocker device encryption off, data disk E:. Driver test-signed.

Proven on the VM:
- Driver loads; attaches to data volume E:; RAM overlay freeze; writes redirected (13 writes, 1.07 MiB); a restart restores the baseline byte for byte (SHA-256 identical, new file gone); thaw works; removal clean.
- Through the product (dashboard -> agent 1.5.0 -> engine -> driver): engine install and upgrades 0.2.0 -> 0.2.3 via the release page; `configure` and `set_mode frozen` with the native provider; driver installed by the engine; dashboard restart; E: restored; dashboard shows `protected` and overlay counters; thaw; display status correct after 0.2.3; the dashboard pages render with the native cards.
- Bugs found and fixed through that cycle: drive letter -> device property code (0.2.1), a volume taken offline because an engine-written registry key was taken for "driver installed" (critical, 0.2.2), thaw without driver (0.2.2), false `driver_filter_without_driver` (0.2.3).
- Phase 6 (0.3.x): `CreateVirtualDisk` needs v2 parameters (0.3.1); `FSCTL_MARK_HANDLE` denied with every access mask so cluster pinning is best effort (0.3.2); RAW VHDX left by an interrupted run was never formatted (0.3.3); driver upgrade staging by pnputil, with a version compare (0.3.3); XTS fallback when CNG XTS is unusable at dispatch level (0.3.4).

NOT proven (explicitly listed as not run): the system volume (C:) frozen on real hardware with the Phase 6 driver end to end (design and engine tests exist; the 0.3.x entries are lab fixes), Driver Verifier, overlay exhaustion and fail-open `protection_failed`, paging file/crash dump on a protected volume, hibernation, Windows 10, removal from WinRE, UWF on a supported edition (never tested on real UWF), CodeQL, HLK, a real browser pass over the native pages. The release-signing blocker (no Microsoft-signed driver; Secure Boot must stay off with test signing) is the reason for the redirect and cannot be bypassed on production machines.

Reusable evidence for the VHDX direction: VirtDisk v2 create/attach/permanent-lifetime/format/mount worked on the VM (state space and persistent spaces on E:/C: lab runs), the dashboard-to-engine command loop, restart orchestration, and report/dashboard rendering are all validated.

---

## 7. Hard-coded provider ids ("uwf", "native") - complete list

### 7.1 Engine (`freeze/src`)
| Location | What |
|---|---|
| `Providers/ProviderSelector.cs` line 15 and 76-80 | `IsValidPreference`: `Auto or "uwf" or "native"`; error text "Use auto, uwf or native"; doc comments "(uwf, native)" order |
| `Providers/Uwf/UwfProtectionProvider.cs` line 55 | `ProviderId = "uwf"`; also `"uwf"` literals in `UwfCimParser.cs` lines 59, 101, 118 and `UwfmgrFallback.cs` lines 277, 314, 319 |
| `Providers/Native/NativeProtectionProvider.cs` line 61 | `ProviderId = "native"` |
| `Engine/FreezeEngine.Modes.cs` lines 40, 526, 527, 578, 580, 594, 597 | install-feature and thaw-without-driver logic keyed on ids |
| `Engine/FreezeEngine.Status.cs` lines 146 and 292 | preflight severity for native; `uwfRelevant` |
| `Engine/FreezeEngine.Modes.cs` line 311-320, `FreezeEngine.cs` line 568 | default/normalised `Provider` = auto; validation through `IsValidPreference` |
| `Models/ConfigurationModels.cs` line 13 | doc: `auto | uwf | native` |
| `Reporting/ProtectionProbe.cs` lines 63-64 | constructs the two providers |
| `Dms.Freeze.Service/Hosting/ServiceComposition.cs` lines about 62 and 185 | provider list `[Uwf, Native]` (order = auto preference) |
| Console (`Dms.Freeze.Console/Usage.cs`, `ConsoleApp*.cs`) | usage text for provider choices; verify when adding |

### 7.2 Agent (`agent/src`)
| Location | What |
|---|---|
| `Dms.Agent.Core/Protection/WorkstationProtectionRule.cs` line 115 | `request.Provider is "uwf" or "native"` drift check (a new id would silently skip the "provider differs" drift) |
| `Dms.Agent.Core/Jobs/Handlers/Handlers.cs` lines 932, 944, 950, 3542 | legacy `uwf` rule type (UWF only; `Uwf` data dir) - leave |
| Tests | `Protection/Support/FakeEngine.cs` 134-137, `WorkstationProtectionRuleTests` 120-212, `ReviewFixesHandlerTests` 770-904, `EngineHandlerTests` 234, `UwfPolicyRuleTests` |

### 7.3 Backend (`backend/`)
| Location | What |
|---|---|
| `app/Services/Protection/WorkstationProtectionRuleValidator.php` line 17 (`PROVIDERS`), 106, 128 (native-only rules) | rule validation |
| `app/Support/Protection/UiOperations.php` lines 278 and 448 (`Rule::in(['auto','uwf','native'])`), 126 text | UI form validation |
| `app/Services/Protection/Queries/ProtectionDeviceQuery.php` line 35 (`PROVIDERS = ['uwf','native','none']`), doc line 26 | device filter |
| `app/Services/Protection/Queries/ProtectionOverviewQuery.php` lines 92-93 | native vs uwf fleet counts |
| `app/Services/Protection/NativeDriverFacts.php` line 14 (`PROVIDER_ID = 'native'`) and its consumers: `ProtectionPresenter`, `ProtectionIngestionService` (112, 330), `ProtectionOverviewQuery`, `ProtectionReleaseQuery`, `DeviceProtectionFactsBuilder` (99), `NativeTargetAdvisor` (26), `AssistantService` | kernel facts |
| `app/Services/Protection/ProtectionReportNormalizer.php` line 475 | typed details only for `native`; line 415 driver_state allow-list |
| `app/Domain/Remediation/ProtectionJobGuard.php` line 35 (`RESERVED_RULE_TYPES`), `ProtectionAiActions.php` line 47 (`uwf` in reserved key regex) | AI guardrail |
| `app/Http/Controllers/Api/V1/DeviceCheckinController.php` lines 745, 769; `Web/AdminConsoleController.php` lines 3649, 3703, 3745, 3908, 8686, 8722-8725, 8974, 9958, 9960 | legacy `uwf` policy rule type; default templates (UWF lab template and `workstation_protection_native_secondary`) |
| Column `device_protection_states.active_provider` varchar(32) | stores any id up to 32 chars: no schema change needed for a new id |

### 7.4 Dashboard views (`backend/resources/views/admin`)
`protection/actions/fields/configure-volume.blade.php` lines 8-9 (provider `<option>` list), `protection/volumes.blade.php` lines 109-110 and 238, `protection/policies.blade.php` lines 5, 10 and presets at 180-182 (`uwf`, `native`, `native_system`), `protection/partials/native-advice.blade.php` line 41 (`provider.value === 'native'`), `protection/partials/native-fleet.blade.php` line 13 (`provider=native` link), `policies.blade.php`/`policy-detail.blade.php`/`catalog.blade.php`/`device-detail.blade.php` (legacy uwf rule UI).

### 7.5 Contract and docs
`freeze/docs/INTEGRATION_CONTRACT.md` lines 106-108, 222 (provider enum and auto semantics); `freeze/docs/api/DMS_PROTECTION_API.md` lines 197, 514, 525, 609, 630, 1142; `freeze/docs/api/LOCAL_ENGINE_API.md` lines 188, 317; `freeze/docs/API_DOCUMENTATION.md` line 25; plus the driver docs above.

### 7.6 Report schema
- `active_provider` (string|null, `uwf`, `native`, or null), `providers[].id` (open string, `reason` is a closed enum of 11 wire values), `volumes[]` with additive native-only keys (section 3.1), `persistent_spaces[]` with `kind` user/state, report errors `layout_moved`, `state_space_unavailable`, `driver_filter_without_driver`, `driver_update_pending`.
- The report schema is already additive, nullable and tolerant: unknown provider ids pass through `ProtectionReportNormalizer` (only the typed `details` of `native` are special), which is why a new provider needs few backend changes.

---

## 8. Recommendations (minimal changes for a four-provider model)

### 8.1 Naming and ids
Keep ids lowercase `[a-z0-9_]{1,32}` (matches `active_provider` varchar(32)). Do not reuse `native`.

| Product name | Provider id | Notes |
|---|---|---|
| DMS Native Protection (certificate-free, VHDX + BCD, per-boot differencing disk) | `vhdx` (alternative `dms_native`) | The user-visible brand says "Native"; the id must not collide with the legacy kernel `native`. Recommend `vhdx` as the technical id and "DMS Native Protection" as the display name. |
| DMS Recovery (offline/emergency) | `recovery` | A recovery/rescue provider rather than a write-protection provider: it should report `available`, never be selected by `auto` for protection, and expose recovery-related actions (see 8.2). It can be a provider only if the engine gets a "role" (below). |
| Microsoft UWF (optional) | `uwf` (unchanged) | |
| DMS Kernel Protection (existing driver, research) | keep the wire id `native` (display name "DMS Kernel Protection") | Renaming the id breaks stored `desired_config.provider`, saved policies and default templates; rename only the DISPLAY label now, and add `kernel` as an accepted ALIAS later with a migration. |

### 8.2 Engine changes (smallest set)
1. Add `ProviderCatalog` (static): id -> `{display name, role (protection | recovery), autoEligible, optionalPreflight}`; make `ProviderSelector.IsValidPreference` and the "Use ..." error text come from it; `auto` order becomes explicit: `vhdx`, `uwf`, `native` (never `recovery`; kernel only when explicitly chosen or when nothing else is available, to be decided by the owner). This is the only change needed in the selector. Existing tests that pin `auto` = uwf then native stay green if the new provider is absent from the test provider list or placed after.
2. Replace the id checks in `FreezeEngine.Modes.cs` (40, 526-527, 578-580, 594-597) and `Status.cs` (146, 292) with provider hooks using default interface members: `PrerequisiteInstallable(ProviderCapability)`, `ServesThawWhenUnavailable`, `IsAdvisoryInPreflight`, `OptionalSideEffectProbe`. Defaults preserve today's behaviour; Uwf/Native override to keep identical results (so `EngineNativeTests`, `EngineModeTests` remain green).
3. Add `ProviderReason` values (additive, with wire strings and `ToErrorCode`): e.g. `boot_environment_unsupported` (no UEFI/GPT/BitLocker conflict, Home edition without bcd support), `parent_vhdx_missing`, `bcd_entry_missing`; keep the Driver* values.
4. Add `ProviderCapability.Details` conventions for the new provider (boot entry id, parent/differencing paths, free space, current boot kind: `physical` vs `vhdx_native` vs `vhdx_differencing`), and a neutral `ProviderState.Extras` (or reuse `Details`), so reports do not need kernel-named fields.
5. Provider-neutral move: relocate `PersistentAreaPaths` limits used by `FreezeEngine.Modes.cs` into a neutral class; allow `SupportsPersistentSpaces` for `vhdx` later (a data VHDX attached at boot is the natural persistent space).
6. Mode semantics for the `vhdx` provider: `frozen` = BCD default (or `bootsequence`) points at a freshly created differencing child at every boot; `thawed` = BCD points at the base/parent; `thawed_restarts N` = engine-counted (reuse the engine path used for volumes without a layout); `maintenance` = thaw plus refreeze with the existing orchestration. `ConfigureNextSessionAsync` writes BCD, `ReadStateAsync` reads BCD and the running boot's VHD path (`current boot is a differencing child of X`) to give a tri-state `protected_current`, `SafeRestartAsync` reuses the shutdown executor. The engine's "readback after write" rule maps to bcdedit /enum readback.
7. Engine durability: put engine state (`State`, `Logs`, `Agent\state`) on a persistent location outside the differencing chain. Reuse `StateSpaceManager` + `StateDurability` with a neutral state-space provider id and a location that is not a pass-through extent (separate fixed state VHDX on the host partition, attached by the service before the engine opens state).
8. Keep the kernel provider compiled and tested but make it opt-in: stop bundling `driver\` by default in `build-release.ps1` (already optional) and keep the installer's `-InstallDriver` flag as is.

### 8.3 Contract / report changes (all additive)
- `INTEGRATION_CONTRACT.md`: provider enum becomes an open list `auto|vhdx|uwf|native|recovery`; add `providers[].role`, `providers[].display_name` (optional strings), new reason wire values; document `auto` order; mark `volumes[]` driver fields as "kernel provider extension".
- Report: optional `boot` object (`kind`, `base_vhdx`, `child_vhdx`, `bcd_entry_id`, `discard_at_next_boot: bool`) produced by the `vhdx` provider; `active_provider` is unchanged (string); `protected_current/next` per volume stay the effective-state input so `EffectiveStateCalculator` works unchanged.
- Add `ErrorCodes` for boot-provider failures (additive; contract error code list is closed in docs only).

### 8.4 Agent
One-line change in `WorkstationProtectionRule.Drift` (use a shared valid-provider list, or `!= "auto"`); a handler for BCD/VHDX preparation steps only if the agent (not the engine) must stage the base image; otherwise none. `Handlers.cs` legacy `uwf` rule type untouched.

### 8.5 Backend and dashboard
1. A single `ProtectionProviders` support class (id, label, role, auto-eligible, supports exclusions/persistent spaces/commit/servicing) replacing the lists in `WorkstationProtectionRuleValidator::PROVIDERS`, `UiOperations` (278, 448), `ProtectionDeviceQuery::PROVIDERS`, and the `<select>` options in `configure-volume.blade.php` and `volumes.blade.php`.
2. `WorkstationProtectionRuleValidator`: per-provider rule sets (kernel: no exclusions; `vhdx`: no file/registry exclusions at the block level but persistent spaces possible; `uwf`: unchanged). Existing tests stay green because `auto|uwf|native` rules do not change.
3. `ProtectionReportNormalizer`: make typed `details` pluggable per provider id (today `native` only); add a bounded `vhdx` details handler; unknown ids already pass as a redacted object.
4. Dashboard: turn the native-only blocks into per-provider cards (`native-driver` stays for kernel; add `provider-vhdx`), generalise `ProtectionOverviewQuery::nativeFleet` into `providerFleet` (counts by `active_provider`) while keeping the `native_driver` key for existing tests; show display names ("DMS Native Protection", "DMS Kernel Protection (research)", "Microsoft UWF", "DMS Recovery").
5. Releases: `driver.json` columns stay nullable; later add a generic `components` manifest. No migration is required for provider ids (`active_provider` varchar(32)).
6. Risk/AI: add `protection_boot_entry_missing`-style findings to `RiskScoringService`; keep reserved-key regex covering new action keys (`vhdx`, `bcd`); no AI action may change protection state (already enforced).
7. Templates: add default policy templates for `vhdx` next to `workstation_protection_native_secondary`.

### 8.6 Order of work that keeps all current tests green
1. Introduce the `ProviderCatalog` and hooks with defaults identical to today (pure refactor; 1667 + 683 + 962 baselines must be unchanged).
2. Add the `vhdx` provider behind fakes (`FakeBcd`, `FakeVirtualDiskService`, reuse `IProcessRunner` fakes) with its own tests; register it LAST in the provider list so `auto` stays unchanged until the owner flips the order.
3. Extend contract docs and backend validator/normalizer/dashboard additively.
4. Lab: base image + differencing child + BCD default flip on the Win11 VM (no test signing needed; Secure Boot can stay ON), then reuse the already-proven dashboard-to-engine loop.
5. `recovery` provider: model it as a role-restricted provider (no protection features; used for `emergency_recovery` mode, recovery codes, WinRE/boot-menu fallback entry), reusing `RecoveryService` and the recovery pages.

### 8.7 Risks to carry forward
- The engine's unit of protection is a volume by drive letter; a whole-OS differencing boot must be reported as "system volume protected" and must not claim data volumes.
- Engine state, agent state, logs and the event store must not live in the discarded child; this is the same problem the state space solved and must be solved first.
- BCD is a boot-critical store: apply `RepairAsync` style safety (never leave the default entry pointing at a missing VHDX; "a thaw is always possible"; verified readback; keep the original boot entry as the fallback) and test on a snapshot VM before anything else.
- BitLocker, Secure Boot, hibernation, Fast Startup, and page file location affect native VHD boot; `SystemVolumePreparer` and `UwfSideEffects` already model most of these checks.
- The v2 VirtDisk parameter requirement (proved on the lab VM) applies to differencing disk creation too (`ParentPath` is a v2 field).
