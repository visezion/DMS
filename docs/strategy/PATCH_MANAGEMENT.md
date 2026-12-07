# Patch management (roadmap D8)

Status: implemented and tested over fakes only. The Windows Update Agent (WUA) COM calls and the registry writes were never run on a development
host; they are for the lab VM (section 8). Zero paid services. WSUS is an optional integration only (it needs a Windows Server licence).
Works on Windows 10 and 11 Pro.

## 1. What it does

| Piece | Where |
|---|---|
| Scan with the Windows Update Agent (`IsInstalled=0 and IsHidden=0`): KB, title, classification, MSRC severity, size, restart behaviour, release date, history | agent `Patch/WuaComClient.cs`, job `patch_scan` |
| Download and install the approved updates, one at a time, with result codes and restart detection | agent `Patch/WuaComClient.cs`, job `patch_install` |
| Windows Update for Business policy values (deferral, pause, target release, active hours, `AUOptions`, no auto restart with users, drivers) | agent `Patch/WuPolicyPlanner.cs`, job `patch_policy` |
| Protection awareness: never install while the system volume is frozen | agent `Patch/PatchJobHandlers.cs` (`PatchGuard`) |
| Catalogue, per-device missing updates, compliance, rings, approvals, auto-approval | backend `app/Services/Patch/*`, tables `patch_*` |
| Patch runs: thaw, install, restart (bounded), verify, refreeze | backend `PatchRunEngine`, command `dms:patch:tick` (every minute) |
| Pages: Updates (overview, update list, rings, patch runs, device card) | `/admin/updates`, permissions `patch.view`, `patch.approve`, `patch.run` |

Everything on the agent is C#. There is no PowerShell and no `-EncodedCommand` anywhere, so it keeps working when App Control puts PowerShell in
ConstrainedLanguage (`APP_CONTROL_LOCKDOWN.md` section 15).

## 2. Agent design

* `IWindowsUpdateClient` (scan, history, install, reboot flag), `IWuPolicyStore` (policy registry values) and `IPatchDiskProbe` are interfaces. Production
  uses `WuaComClient` (late-bound COM: `Microsoft.Update.Session`, `CreateUpdateSearcher().Search(criteria)`, `CreateUpdateDownloader`,
  `CreateUpdateInstaller`, `Microsoft.Update.SystemInfo.RebootRequired`), `RegistryWuPolicyStore` and `SystemPatchDiskProbe`. Tests use fakes (`PatchTests`).
* Installs run one update at a time (own result and progress step). The synchronous `Download`/`Install` calls are used; asynchronous `BeginInstall`
  with callbacks needs COM callback objects and is a follow-up. The agent runs as SYSTEM on the device itself, which `IUpdateInstaller.Install` requires.
* The agent never restarts the device after an install. It returns `reboot_required`; the server's patch run restarts it (bounded) while the device is still thawed.
* A single-flight gate stops two installs at once (`agent_busy`). A disk guard defers when free space on the system drive is below twice the download plus 2 GB
  (`low_disk_space`); the engine (0.5.1) additionally pauses Windows Update in a maintenance session when the host volume runs low
  (`freeze/docs/native-protection/VHDX_PROVIDER_DESIGN.md`, "Host-exhaustion guard"), so a run on a nearly full host reports failures instead of filling the disk.
* Results use the shared contract: a refusal is a failed job with `error_code: state_conflict`, `state: deferred`, `deferred: <code>`. The server never auto-retries it.

### Protection awareness (frozen sessions discard updates)

`PatchGuard.EvaluateProtection(ProtectionSnapshot)` reuses what the agent already has (`ProtectionSnapshot.SystemVolumeChangesDiscarded` and `MaintenanceActive`,
the same rule as software jobs and the engine installer):

| State | `patch_install` / `patch_policy` |
|---|---|
| system volume protected and no maintenance window | deferred, `frozen_session` |
| a frozen data volume only (native provider, C: writable) | allowed |
| thawed, unprotected, maintenance, or no engine | allowed |
| engine installed but state unknown or error | deferred, `protection_state_unknown` |

`patch_scan` is read only and always runs (it reports `frozen_session` and `protection_state`). `patch_policy` is deferred while frozen too, because registry
changes are discarded at the restart; a patch run sends the policy first thing after the thaw, so it becomes part of the next baseline.

## 3. Windows Update for Business keys

All values are under `HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate` (and its `AU` subkey): the local-policy values the "Windows Update" administrative
templates write. They need no domain and no Intune on Pro. DMS removes any value it manages that is no longer in the ring (so removing a setting removes it from the PC).
Sources are Microsoft Learn pages cited from memory of their stable titles: confirm each on the lab VM, especially the two rows marked CSP.

| Setting | Values | Notes and source |
|---|---|---|
| Defer quality updates | `DeferQualityUpdates=1`, `DeferQualityUpdatesPeriodInDays` 0-30 | "Select when Quality Updates are received". Win10 1607+, Pro/Enterprise/Education. Learn: Windows Update for Business, group policy and policy CSP `Update/DeferQualityUpdatesPeriodInDays` |
| Defer feature updates | `DeferFeatureUpdates=1`, `DeferFeatureUpdatesPeriodInDays` 0-365 | "Select when Preview Builds and Feature Updates are received". Win10 1607+. Policy CSP `Update/DeferFeatureUpdatesPeriodInDays` |
| Pause (35 days) | `PauseQualityUpdatesStartTime`, `PauseFeatureUpdatesStartTime` (`yyyy-MM-dd`) | CSP: `Update/PauseQualityUpdatesStartTime`, `PauseFeatureUpdatesStartTime`. Value names follow the CSP/ADMX mapping; verify in the lab |
| Stay on a Windows version | `TargetReleaseVersion=1`, `TargetReleaseVersionInfo` (`24H2`), `ProductVersion` (`Windows 11`) | "Select the target Feature Update version". Win10 1803+; `ProductVersion` from Win10 21H1/Win11. Policy CSP `Update/TargetReleaseVersion`, `ProductVersion` |
| Active hours | `SetActiveHours=1`, `ActiveHoursStart`, `ActiveHoursEnd` (0-23, at most 18 h) | Policy CSP `Update/ActiveHoursStart`, `ActiveHoursEnd`, `SetActiveHours`. Win10 1607+ |
| Automatic update behaviour | `AU\NoAutoUpdate` 0/1, `AU\AUOptions` 2 notify, 3 auto download + notify install, 4 auto download + scheduled install, 5 local admin chooses; `AU\ScheduledInstallDay` 0-7, `AU\ScheduledInstallTime` 0-23 | "Configure Automatic Updates". Learn: "Manage additional Windows Update settings" (`waas-wu-settings`) |
| No auto restart with signed-in users | `AU\NoAutoRebootWithLoggedOnUsers=1` | "No auto-restart with logged on users for scheduled automatic updates installations". Same Learn page |
| Leave drivers out | `ExcludeWUDriversInQualityUpdate=1` | Policy CSP `Update/ExcludeWUDriversInQualityUpdate`. Win10 1607+ |
| WSUS (optional) | `WUServer`, `WUStatusServer`, `AU\UseWUServer=1` | Optional integration only. WSUS needs Windows Server. Not exposed on the ring form yet; the agent supports it through the payload (`wsus_server`) |

Edition notes: the deferral, pause and target-release policies are honoured on Pro, Enterprise and Education, not on Home. Policy values never make Windows
patch a protected PC by itself: for protected PCs use "Only tell the user" (`AUOptions=2`) or `NoAutoUpdate=1`, so Windows does not fill the overlay with downloads.

## 4. Backend model

* `patch_updates`: one row per WUA update id (KB, title, classification, severity, size, restart behaviour, release date, first/last seen, summary status).
* `patch_device_updates`: per device and update, `missing`, `installed` or `failed`. A scan marks anything no longer offered as installed.
* `patch_device_scans`: latest scan per device (counts by severity, restart pending, history, last install).
* `patch_rings`: pilot, broad, late: group of PCs, deferral days, pause, target release, active hours, `AUOptions`, approval gate (`requires_approval`) and the auto-approve rule.
* `patch_approvals`: approve or decline per update, for every ring or one ring. A ring decision beats the general one; a decline always wins; a ring that does not
  require approval installs everything not declined.
* `patch_runs`, `patch_run_devices`: a run, and one row per PC with its state, installed and failed updates, timeline and error.

Compliance: critical = MSRC critical, or the Windows "Critical Updates" classification without an MSRC rating. A PC that was never scanned is shown as not scanned
and never as up to date; scans older than 7 days are counted.

Auto-approval (per ring, optional): the first ring approves after the update has been known for N days; a later ring approves after the update was approved in
the previous ring for N days, installed on at least one of its PCs and failed on none. Feature updates and drivers are never auto-approved.

AI guardrails: AI assistants and automation may recommend (the "Worth a look" box, suggestions only) but cannot approve updates, edit rings, schedule, approve or
cancel runs: every service method calls `PatchRules::assertHuman`. `patch_install` and `patch_policy` jobs are refused by `ProtectionJobGuard` and by the generic
job endpoint. There is no API route that approves or runs; only a signed-in person can.

## 5. Patch run sequence with DMS Freeze

The thaw and the re-freeze are ordinary protection commands (`set_mode` thawed/frozen with a restart, origin `system`), the restart is the protection `power`
command, and the jobs are normal device jobs. Nothing duplicates `ProtectionCommandService` or the maintenance scheduler. (The existing maintenance window always
re-freezes after its tasks, even when a task failed, and cannot restart in the middle; a run must keep a failed PC unfrozen and restart between install passes, so it uses
the commands directly.)

Protected PC:

```
scheduled -> window opens
  prescan          patch_scan (works while frozen)          nothing approved and missing -> done, nothing is thawed
  thawing          set_mode thawed + restart                wait until the PC reports unprotected (bounded 30 min)
  applying_policy  patch_policy of the ring                  a failure is noted, the run goes on
  installing       patch_install (approved updates only)
  rebooting        power restart (only when needed)          bounded: max_reboot_cycles (default 2), wait bounded 30 min
  verifying        patch_scan: no approved update missing, no restart pending, the PC answered
                   approved updates still offered -> another install pass (bounded to 3)
  refreezing       set_mode frozen + restart                 wait until the PC reports protected (bounded 45 min)
  done
```

Unprotected PC: the same without thawing and refreezing. A PC with an engine but an unknown protection state is skipped and not touched. Devices that are
offline wait inside the window; when the window closes they are skipped. A PC that already started is always driven to a safe end (its own bounded waits), never abandoned.

Approval: a run that includes protected PCs needs `protection.operate` and one password confirmation. An administrator scheduling it enters their own password on the form; the run is then
approved at once in their name (audit `patch.run.create.confirmed`, `patch.run.approve`). A run created without a person's confirmation (automation)
starts as `awaiting_approval` and one administrator with `patch.approve` and `protection.operate` approves it with their password
(`patch.run.approve.confirmed`); the requester may approve. There is no second-person rule and no config toggle.

## 6. Failure handling

* Any failure after a protected PC was thawed (install failed, updates still missing, restart pending or not allowed, verification or restart timeout, refreeze refused or timed out)
  puts the PC in **attention**: it stays unfrozen (in maintenance), the integrations outbox gets `patch.failed` (critical, once per PC), and the run ends as `needs_attention`.
  Nothing re-freezes it silently.
* The person then chooses on the run page: **Check again** (scan again; the run resumes and refreezes when the check passes), or **Freeze it as it is** (needs
  `protection.operate`, audited; the PC is frozen and the problem stays on record as failed).
* The run can instead be created with "Freeze it anyway and alert me" (`on_failure=refreeze_anyway`): for verification failures the PC is refrozen on purpose, the
  `patch.failed` alert is still raised and the PC ends as failed. Refreeze failures never refreeze anyway.
* Failures before the thaw (scan failed, thaw refused or timed out) leave the PC protected and untouched: it ends as failed with an alert.
* **Discard of the thaw** (return to the frozen baseline without keeping the changes) exists in the engine provider (`DiscardThawAsync`) but is not exposed through a
  protection command, so it is not offered here. Follow-up: add a `protection` action for it and offer it as a third choice.
* Install jobs are never retried by the generic job retry; the run drives retries (bounded passes).

## 7. Open items

* CVE linkage (KB to MSRC CVEs through the MSRC CVRF API, free; terms of use to be confirmed per research 08) is not built. The `patch_updates.cve_ids` column is reserved.
* Asynchronous download/install progress inside a single update (WUA `BeginInstall` callbacks). Live progress today is per phase and per update.
* WSUS fields on the ring form (the agent already accepts them).
* Third-party applications (winget upgrade) are a separate item.
* Maintenance windows from the existing protection scheduler cannot trigger a patch run; a run has its own window.

## 8. Lab test plan (VM, Windows 10/11 Pro, DMS Freeze native provider)

Never on the owner's workstation. Take a VM snapshot first.

1. Scan: queue `patch_scan` (Scan now on the device card). Expect pending updates with KB, classification, severity, size, restart behaviour; compare with Settings > Windows Update.
   Check `IsInstalled=0 and IsHidden=0` results match; check a fully patched VM reports none.
2. Policy: `patch_policy` on an unprotected VM; check each value in `HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate` and `...\AU`; open Settings > Windows Update
   ("Some settings are managed by your organization"); confirm deferral, target version, active hours, `AUOptions`. Confirm the two CSP-only rows (pause start times); correct the names if needed.
   Re-send a ring with fewer settings and confirm the removed ones disappear.
3. Install on an unprotected VM: approve one small update; run. Expect installed result, restart detection, a second scan with nothing missing.
4. Frozen deferral: freeze the VM; send `patch_install` through a run bypass (database job). Expect `deferred: frozen_session` and no change. Send `patch_policy`: deferred.
5. Full protected run: frozen VM, approve a cumulative update, schedule a run with a second administrator approving. Watch: prescan, thaw restart, policy, install, restart, verify, refreeze restart, protected.
   After the final restart confirm the update persists (winver / `Get-HotFix` equivalent in the GUI) and the VM is frozen. Confirm a restart after refreeze keeps the update.
6. Failure: make the install fail (block `wuauserv` with a service stop and disable, or approve an update the VM cannot install). Expect `attention`, VM still thawed, the `patch.failed` event in the outbox/webhook,
   no refreeze. Fix, press Check again, expect the refreeze. Repeat with "Freeze it as it is".
7. Reboot bound: approve two updates that need two restarts; set restarts allowed to 1. Expect `reboot_not_allowed` and attention.
8. Low disk: shrink free space below the guard on the VM, or use a small host volume. Expect `low_disk_space` (unprotected) or attention (thawed); confirm the engine's own update pause (`maintenance_updates_paused`) and that the pause values are restored before refreeze.
9. Offline: power the VM off during the window. Expect it to wait, then be skipped when the window closes; a PC lost during `thawing` ends as failed with the PC still protected.
10. App Control: with enforce on, confirm the agent still scans and installs (no PowerShell used) and that nothing logs a Code Integrity block for the agent.
11. Cancel: cancel a run with one PC mid-install; confirm the PC is taken to a safe end.

## 9. Files

Agent: `agent/src/Dms.Agent.Core/Patch/*`, one line in `Jobs/JobProcessor.cs`; tests `agent/src/Dms.Agent.Tests/Patch/PatchTests.cs`.
Backend: `database/migrations/2026_12_03_100000_create_patch_tables.php`, `app/Models/Patch/*`, `app/Services/Patch/*`, `app/Http/Controllers/Web/Patch/PatchController.php`,
`app/Console/Commands/PatchTick.php`, `config/patch.php`, `routes/patch.php`, views `resources/views/admin/patch/*` and `components/patch/page.blade.php`, tests `tests/Feature/Patch`.
Small additive edits: `routes/web.php` (one require), `routes/console.php` (one schedule), `admin-layout` (one nav link in the desktop and mobile menus), `DeviceCheckinController`
(result ingestion hook, retry exclusion), `ProtectionJobGuard` and `JobAdminController` (AI and generic-job guard), `EventCatalog` (`patch.failed`), `admin/docs` (update log entry).
Run `php artisan migrate` on upgrade; the migration adds the three `patch.*` permissions to super-admin roles.
