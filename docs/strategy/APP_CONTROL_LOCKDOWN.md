# App Control for Business lockdown: agent contract

Date: 2026-12-01. Branch `feature/dms-freeze-native-protection`. Scope: Windows agent (`agent/src/Dms.Agent.Core/Lockdown`) and this contract for the backend/dashboard work. Decisions D5/D6 of `DMS_STRATEGIC_ASSESSMENT.md`; matrix and threat model in `research/06-endpoint-protection-strategy.md`; trust and signed-job model in `AGENT_HARDENING.md`.

Labels: **[FACT]** read on a Microsoft Learn page in this pass (URL given). **[LAB]** observed on a machine in this pass. **[INF]** inference, to be settled by the lab script (`docs/strategy/lab/app-control-lab.ps1`). Nothing in this change was deployed on the owner's workstation: the only read-only checks done there were listing the inbox sample policies, checking that `ConvertFrom-CIPolicy` exists, and compiling generated test policies into a temp folder (no policy was activated).

## 1. What was built

| Piece | File |
|---|---|
| Rule config parse + validation, fingerprints | `Lockdown/AppControlConfig.cs` |
| Policy generation (base template, supplemental, allow-all, custom) | `Lockdown/AppControlPolicyBuilder.cs` |
| OS build branching, `CiTool --list-policies` parser | `Lockdown/CiToolOutputParser.cs` |
| Deploy/remove/list (CiTool, file placement + WMI refresh) | `Lockdown/AppControlDeployer.cs` |
| Audit-to-enforce safety gate, persistent state | `Lockdown/AppControlState.cs` |
| Orchestration, kill switch, removal, report | `Lockdown/AppControlRule.cs` |
| Event log summary (3076/3077), bounded | `Lockdown/CodeIntegrityEventSummarizer.cs` |
| Platform interfaces and real implementations | `Lockdown/AppControlPlatform.cs` |
| Jobs `app_control_revert_to_audit`, `app_control_remove`, `app_control_report` | `Lockdown/AppControlJobHandlers.cs` |
| Rule `device_control` (removable storage + device installation) | `Lockdown/DeviceControlRule.cs` |
| Hook in `apply_policy` (`app_control`, `device_control` types) | `Jobs/Handlers/PolicyApplyHandler.cs`, `Jobs/JobProcessor.cs` |
| Tests (118, all over fakes or temp folders) | `agent/src/Dms.Agent.Tests/Lockdown/` |

Everything touching the machine sits behind `IProcessExecutor`, `IAppControlOsInfo`, `IPolicyCompiler`, `ICodeIntegrityEventSource`, `IPolicyRegistry`. The agent never restarts the machine.

## 2. Facts this design rests on

| # | Fact | Source |
|---|---|---|
| F1 | App Control for Business works on Windows 10, 11 and Server 2016+. The PowerShell cmdlets are not on Home, policies are effective on all editions. Pro, Pro Education, Education and Enterprise are supported (matrix in 06 sec 5). | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/feature-availability |
| F2 | Multiple-policy format (base + supplemental) needs Windows 10 1903+ or Windows 11. Path rules: no exclusions, runtime user-writeability check by default. Per-user rules do not exist: policies are device-wide. | [FACT] same page |
| F3 | Windows 11 22H2+ and Server 2025 have inbox `CiTool`: `--update-policy`, `--remove-policy {GUID}`, `--list-policies [-json]`, `--refresh`. Multiple-policy binaries are named `{PolicyId}.cip`. | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/operations/citool-commands and .../deployment/deploy-appcontrol-policies-with-script |
| F4 | Without CiTool: copy `{GUID}.cip` to `%windir%\System32\CodeIntegrity\CiPolicies\Active\` and refresh with `RefreshPolicy.exe` (a separate download, aka.ms/refreshpolicy) or WMI `PS_UpdateAndCompareCIPolicy.Update` (documented for versions "other than" 1903+/22H2; the multi-policy `.cip` over WMI is **[INF]**, lab experiment E2a on Win10). | [FACT] same deploy page |
| F5 | CiTool `--list-policies` prints blocks ("Policy ID:", "Base Policy ID:", "Friendly Name:", "Version:", "Platform Policy:", "Policy is Signed:", "Has File on Disk:", "Is Currently Enforced:", "Is Authorized:", "Status:"). `-json` has `IsSystemPolicy`, `IsEnforced` (Microsoft's own sample compares it with the string "True"). Windows-managed policies must never be removed. The parser accepts both text and JSON, bool or string. | [FACT] citool-commands page |
| F6 | Rule option "Enabled:Update Policy No Reboot" is in the inbox samples. Rule options used and their exact names were verified with `Set-RuleOption` on this host: `Enabled:Unsigned System Integrity Policy`, `Enabled:UMCI`, `Enabled:Audit Mode`, `Enabled:Advanced Boot Options Menu`, `Enabled:Boot Audit On Failure` (capital O: a wrong name fails `ConvertFrom-CIPolicy`; this was caught by the compile test), `Enabled:Update Policy No Reboot`, `Enabled:Allow Supplemental Policies`. | [LAB] + sample files |
| F7 | Event 3076 = would block (audit), 3077 = blocked (enforced), 3089 = signature info, 3099 = policy loaded, 3095/3097/3100 = refresh problems. Log: `Microsoft-Windows-CodeIntegrity/Operational`. Script/MSI/COM events are in `AppLocker - MSI and Script` (8028/8029/8036/8040). | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/operations/event-id-explanations |
| F8 | Rule precedence: explicit deny beats allow. Audit-mode policies do not use the file cache (some performance cost). Audit mode still changes script host behaviour and "Dynamic Code Security" when UMCI is on. `.NET` native images can give benign block events. MSI files count as user-writable on Windows 10, so a FilePath rule for MSI needs option 18. Before the April 2024 update only 32 policies may be active (boot crash above that). ECC signatures are not supported for signer rules. | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/operations/known-issues |
| F9 | Signed policies: PKCS#7, RSA 2048/3072/4096 only (no ECDSA), SHA-256/384/512; they must be deployed to the EFI system partition and take their anti-tamper effect after the first reboot and **only with UEFI Secure Boot enabled**; a signed policy without a matching `UpdatePolicySigner` rule cannot be changed or removed and "will lead to boot failure"; a lower version replacing a signed policy causes boot failure; Microsoft recommends options 9 and 10 while testing. Signed policies are "designed to detect administrative tampering ... will result in a boot failure or blue screen". | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/deployment/use-signed-policies-to-protect-appcontrol-against-tampering |
| F10 | Signing certificate sources: Microsoft Trusted Signing, a publicly issued code-signing certificate, or **a certificate issued by an internal CA**. Self-signed certificates appear in Microsoft's material only as a test approach. | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/deployment/create-code-signing-cert-for-appcontrol and .../deployment/use-code-signing-for-better-control-and-protection (search excerpts; the full pages were not retrieved, treat the self-signed wording as **[INF]**) |
| F11 | Microsoft recommended user-mode block list: "Applications that can bypass App Control and how to block them". The page embeds a policy with `Deny` rules (`FileName`, `MinimumFileVersion="0.0.0.0"`, `MaximumFileVersion="65535.65535.65535.65535"`) and two allow-all rules so it is safe stand-alone; Microsoft advises auditing first. | [FACT] https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/design/applications-that-can-bypass-appcontrol |
| F12 | Removable storage per class (Device scope, Pro/Ent/Edu, Windows 10 2004+ with KB5005101, Windows 11): `HKLM\Software\Policies\Microsoft\Windows\RemovableStorageDevices\{class GUID}` values `Deny_Read`, `Deny_Write`, `Deny_Execute`; `...\RemovableStorageDevices` value `Deny_All` (takes precedence). Classes: Removable Disks `{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}`, CD/DVD `{53f56308-...}`, Floppy `{53f56311-...}`, Tape `{53f5630b-...}`, WPD `{6AC27878-A6FA-4155-BA85-F98F491D4F33}`. | [FACT] https://learn.microsoft.com/windows/client-management/mdm/policy-csp-admx-removablestorage (the page text drops the backslash before the GUID; the registry path is the standard ADMX layout) |
| F13 | Device installation restrictions (Pro/Ent/Edu, Windows 10 1703+; instance IDs 2004+; layering 1809+ with KB or 2004 with KB5004296 / 21H2): key `HKLM\Software\Policies\Microsoft\Windows\DeviceInstall\Restrictions`, values `DenyDeviceIDs`, `DenyDeviceClasses`, `DenyInstanceIDs`, `AllowDeviceIDs`, `AllowDeviceClasses`, `AllowInstanceIDs`, `AllowDenyLayered`; lists are the numbered values "1","2",... Evaluation order with layering: instance IDs > device IDs > setup class > removable devices. Verify in `C:\Windows\INF\setupapi.dev.log`. The `...Retroactive` flag value names are **[INF]** (the page shows only the SyncML ids `DeviceInstall_*_Deny_Retroactive`). | [FACT] https://learn.microsoft.com/windows/client-management/mdm/policy-csp-deviceinstallation |
| F14 | This Windows 10 Pro 22H2 (19045) host has the inbox sample policies (`AllowAll`, `AllowMicrosoft`, `DefaultWindows_Audit/Enforced`, `DenyAllAudit`, `AllowAll_EnableHVCI`), `ConvertFrom-CIPolicy` (module ConfigCI) and no `CiTool.exe`. So on Pro, compilation works with the built-in cmdlet and Windows 10 must use file placement. | [LAB] read-only check |
| F15 | Policies generated by the agent (base audit, base enforce, supplemental) compile with the real `ConvertFrom-CIPolicy` (test `Generated_policies_compile_with_ConvertFrom_CIPolicy_when_available`, writes only to a temp folder; it runs wherever ConfigCI exists, so the lab VM re-checks it on every build). | [LAB] |

### Licence and attribution of the deny list

The deny list in `AppControlPolicyBuilder.MicrosoftRecommendedDenyFileNames` is the list of **file names** from F11. Names of binaries are facts; no Microsoft XML is copied (the agent writes its own `Deny` elements). The page itself states no licence in the fetched text. Microsoft Learn documentation repositories publish text under CC BY 4.0 and code samples under MIT **[INF, confirm in legal review]**. Attribution to the Microsoft Learn page is kept in the source comment and here. Deliberately not copied: the PowerShell hash rules, `system.management.automation.dll` (the DMS agent runs PowerShell), `webclnt.dll`/`davsvc.dll` (service DLL), and `dotnet.exe` (opt-in group `dotnet_host`).

## 3. Rule schema: `apply_policy` rule `app_control`

Rule envelope as for every `apply_policy` rule: `{ "type": "app_control", "enforce": true|false, "config": {...} }`.
`enforce` keeps its existing meaning: `true` applies, `false` only checks (no change on the machine). **Do not confuse it with `config.mode`**, which is the App Control mode (`audit` or `enforce`).

```jsonc
{
  "type": "app_control",
  "enforce": true,
  "config": {
    "mode": "audit",                       // "audit" | "enforce". Default "audit".
    "revision": 7,                         // integer 1..65535, REQUIRED to increase with every content change. Never decrease (refused: revision_rollback).
    "policy_name": "DMS App Control",      // shown in CiTool and in the report
    "policy_id": "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01",              // optional; default shown. Never A244370E-... (single-policy format) and never equal to supplemental id
    "supplemental_policy_id": "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac02", // optional; default shown
    "source": "template",                  // "template" (DMS generated) | "custom" (admin XML)
    "base_template": "allow_microsoft",    // "allow_microsoft" (Windows + Microsoft-signed products) | "default_windows" (Windows only). Derived from the inbox samples.
    "dms_paths": [],                       // extra path rules for DMS components; defaults always added: %ProgramFiles%\DMS Agent\*, %ProgramFiles%\DMS Freeze\*
    "include_default_deny": true,          // Microsoft recommended bypass-tool names (sec 2, F11)
    "deny_file_names": [],                 // extra plain file names to deny (not a tool DMS runs)
    "deny_exclude": [],                    // names to remove from the default list
    "deny_groups": [],                     // optional groups: "dotnet_host" (dotnet.exe), "tamper_tools" (regedit.exe, taskmgr.exe, mmc.exe, msconfig.exe)
    "allow_paths": [],                     // ORGANISATION allow rules, go to the SUPPLEMENTAL policy. Specific folders only (sec 7)
    "allow_hashes": [ { "name": "Chem lab tool 4.2", "sha256": "<64 hex, Authenticode SHA-256>" } ], // supplemental. Use the event field "SHA256 Hash", not the flat file hash
    "custom_xml_base64": "...",            // source=custom only: base policy XML
    "custom_sha256": "<64 hex of the decoded XML bytes>",   // required with custom_xml_base64
    "supplemental_xml_base64": "...",      // optional admin supplemental XML; wins over allow_paths/allow_hashes; relinked to the DMS base
    "min_audit_hours": 72,                 // clamp 1..720. Enforce is refused before this much audit on THIS device
    "advanced_boot_menu": true,            // options 9 and 10 (recovery from a bad policy). Keep true
    "approval": {                          // REQUIRED when mode = "enforce" (and the device is not already enforcing this exact content)
      "approval_id": "A-2026-1201-004",
      "approved_by": "admin@school.example",
      "approver_type": "human",            // anything else is refused by the agent
      "approved_at_utc": "2026-12-01T07:40:00Z"
    }
  }
}
```

Validation (`invalid_config`, nothing is changed): unknown mode/source/template/deny group; GUIDs; revision range; hash not 64 hex; custom without matching SHA-256 or larger than 2 MB; a deny name that is not a plain file name or is a tool DMS itself runs (`powershell.exe`, `cmd.exe`, `bcdedit.exe`, `diskpart.exe`, `reg.exe`, `dism.exe`, ... see `DmsRequiredTools`); path rules that are relative, contain `..`, put a wildcard outside the last segment, are not at least two folders deep when they use a wildcard (`C:\Program Files\*` is refused, `C:\Program Files\Vendor\*` is fine) or point into `Users`, `ProgramData`, `Temp`, `AppData`, `Downloads`. A pre-compiled `.cip` is **not** accepted: it could not be deployed in audit first.

Send the rule on every policy cycle (it is idempotent). The agent compares state, policy list and (without CiTool) the hash of the policy file, and only redeploys on drift.

### What the agent generates

* **Base policy** (`PolicyID = BasePolicyID = config.policy_id`, multiple-policy format): the inbox sample (`AllowMicrosoft.xml` or `DefaultWindows_Audit.xml`) with options `Unsigned System Integrity Policy`, `UMCI`, `Update Policy No Reboot`, `Allow Supplemental Policies`, plus (default) `Advanced Boot Options Menu` and `Boot Audit On Failure`; `Audit Mode` present in audit and removed in enforce; `Allow` FilePath rules for the DMS program folders; `Deny` rules from the deny list; all rule references in the user-mode signing scenario (Value 12). `VersionEx = 10.<revision>.0.<counter>`; the counter is the agent's own deployment counter (monotonic; resets to 1 when the revision increases).
* **Supplemental policy** (`PolicyType="Supplemental Policy"`, `BasePolicyID = base`): the organisation `allow_paths` and `allow_hashes`. No deny rules (not allowed in supplementals). Absent when there are no organisation rules; removed again when they go away.
* **Compile**: Windows PowerShell 5.1 `ConvertFrom-CIPolicy` (ConfigCI), run with `-EncodedCommand` (no script file, no execution-policy override). Available on Pro/Education/Enterprise [F1, F14]. On Home the rule reports `compiler_unavailable`; fallback: manage Home PCs with a build step that compiles elsewhere, not implemented (see open questions).

### Rule result

`apply_policy` result row, as for other rules, plus:

```jsonc
{ "type": "app_control", "enforce": true, "compliant": false,
  "message": "enforce_refused (audit_period_not_met): audit has run for 10 h, 72 h are required; running in audit mode",
  "mode": "audit",                // what is deployed now: none | audit | enforce
  "requested_mode": "enforce",
  "effective_mode": "audit",
  "changed": false,
  "reboot_required": false,
  "error_code": "enforce_refused", "refusal": "audit_period_not_met",
  "app_control_report": { /* sec 5 */ } }
```

`compliant` is true only when the requested mode is deployed, present in the policy list (and the file hash matches without CiTool) and no restart is pending.

`error_code` values: `invalid_config`, `unsupported_os`, `revision_rollback`, `version_counter_exhausted`, `template_error`, `compiler_unavailable`, `compile_failed`, `deploy_failed`, `enforce_refused` (with `refusal` below).

`refusal` values: `approval_missing`, `approval_not_human`, `approval_in_future`, `approval_stale` (older than 30 days), `kill_switch_active`, `base_not_audited`, `audit_period_not_met`, `audit_events_unavailable`, `dms_component_would_block`.

## 4. Jobs

All jobs travel as signed commands and pass the existing verification (signature, device id, expiry, replay). None needs an approval object: they only move towards less enforcement.

| Job type | Payload | Effect | Result |
|---|---|---|---|
| `apply_policy` | `{ "rules": [ {type:"app_control",...}, {type:"device_control",...} ] }` | as sec 3 / sec 8 | `status` success / non_compliant, `rules[]` |
| `app_control_revert_to_audit` (kill switch) | `{ "reason": "text, max 300 chars used" }` | Rebuilds the last deployed config with `mode=audit`, no approval, redeploys (counter+1), clears the enforce marker, sets `kill_switch_at_utc`. Afterwards `mode=enforce` is refused until an approval **newer** than the kill switch arrives. If the audit rebuild fails the DMS policies are removed instead. Security event `app_control_kill_switch`. Use a short command expiry (minutes). | `{message, details:{mode, kill_switch_at_utc, reboot_required, app_control_report}}` |
| `app_control_remove` (rollback) | `{ "reason": "..." }` | Removes supplemental then base. Windows 11 22H2+: `CiTool --remove-policy`, no restart. Windows 10: swaps in an allow-all policy with the same id, refreshes, deletes the file (no restart when WMI accepts it; otherwise `reboot_required: true`, the policy stays loaded until the next restart). Clears the agent state. | `{message, details:{mode:"none", reboot_required, removed}}` |
| `app_control_report` | `{ "top": 10, "window_hours": 24 }` (top 1..25, window 1..336) | Returns the report (sec 5) without changing anything. | report object |

Restart statement: **the agent never restarts the machine.** A restart is needed only when (a) Windows 10 / Windows 11 21H2 refuses the WMI refresh (`reboot_required: true`, `message: pending_restart`, rule non-compliant until the next boot), (b) removal on those builds could not be neutralised, (c) signed policies (not implemented; sec 9). Windows 11 22H2+ uses CiTool and needs none for unsigned policies [F3, F9 note on signed base policies with memory integrity before 24H2].

## 5. Report

Returned in every `app_control` rule result (`app_control_report`) and by `app_control_report`:

| Field | Meaning |
|---|---|
| `collected_at`, `os_build`, `edition`, `display_version`, `secure_boot` (true/false/null) | Device facts |
| `deploy_method` | `CiTool`, `FilePlacement`, `Unsupported` |
| `compiler_expected` | false on Home |
| `mode` | `none`, `audit`, `enforce` (what the agent deployed) |
| `policy_id`, `supplemental_policy_id`, `revision`, `policy_version` (`10.rev.0.counter`), `deployed_at_utc` | Identity and version |
| `audit_started_utc`, `audit_hours` | Start of the current audit of this content, hours so far |
| `enforced_since_utc`, `kill_switch_at_utc` | Lifecycle |
| `reboot_required` | restart pending |
| `signed` | always false (sec 9) |
| `tamper_boundary` | fixed honest text |
| `active_policies[]` (max 64) | `policy_id`, `base_policy_id`, `name`, `version`, `system_policy`, `signed`, `enforced` (null on Windows 10: unknown), `source` (`citool` or `files`). Includes Windows-managed policies; the dashboard must not offer to remove `system_policy: true`. |
| `dms_policy_present` | the DMS base policy is in the list |
| `events` | null if the log could not be read, otherwise: `window_hours`, `events_scanned` (max 5000), `truncated`, `would_block_total` (3076), `blocked_total` (3077), `distinct_files`, `dms_component_would_block`, `dms_component_blocked`, `by_policy`, `top[]` (max 25) |
| `events.top[]` | `file` (max 260 chars), `sha256_authenticode`, `process`, `would_block`, `blocked`, `last_seen_utc`, `dms_component` |

Size: bounded by construction (about 10 KB worst case; tested below 20 KB).

## 6. Deployment by OS build

| Build | Method | Notes |
|---|---|---|
| >= 22621 (Windows 11 22H2+) | `CiTool --update-policy {GUID}.cip`, verify with `--list-policies -json` | No restart. |
| 18362 .. 22620 (Windows 10 1903+, Windows 11 21H2) | copy to `System32\CodeIntegrity\CiPolicies\Active\{GUID}.cip`, WMI `PS_UpdateAndCompareCIPolicy.Update`; hash-compare the file each cycle | Refresh over WMI for a multi-policy `.cip` is [INF]; refused refresh = `pending_restart`. Optional later: ship `RefreshPolicy.exe` through `ArtifactFetcher` (hash pinned). |
| < 18362 | none (`unsupported_os`) | No multiple-policy format. |

Windows 10 22H2 (19045) on Pro is the owner's own host: it takes the file-placement branch (F14).

## 7. Safety net: audit first, enforce only on evidence

The server asks for a mode. The agent decides what is safe on that device (`AppControlSafetyGate`):

1. **Every new base content starts in audit.** The agent remembers (state folder `%ProgramData%\DMS\Agent\state\app-control`, which survives a protected restart) when this exact base content first ran in audit.
2. **Enforce is only granted** when all hold: a human approval in the rule (`approver_type: "human"`, not in the future, not older than 30 days); the same base content ran in audit on this device for at least `min_audit_hours` (default 72, floor 1, ceiling 720); the Code Integrity log was readable and shows **no would-block event for a DMS component** (paths under the DMS program folders) for that base policy since the audit started; no kill switch is newer than the approval.
3. **Refusal is safe**: the device runs the audit version, the rule is non-compliant with `enforce_refused` and the reason, security event `app_control_enforce_refused`.
4. **Changing the base content while enforcing sends it back through audit.** The deny list, DMS paths, template or custom XML are base content. **Supplemental rules (organisation allow paths/hashes) can be changed while enforcing without a new audit** (they only add allowed software), still with the approval object on the rule.
5. **Kill switch** (`app_control_revert_to_audit`): immediate, signed, no approval; blocks re-enforcement until a newer approval.
6. A damaged or missing state file is treated as "never audited": enforce is refused, never granted.
7. Recovery options 9 and 10 stay in the policy by default (Advanced Boot Options Menu: "Disable Code Integrity Checks" from F8). Never ship without them until a signed rollout is tested.

### Tools that cannot be denied (important finding)

App Control is device-wide (F2). DMS itself runs `bcdedit`, `diskpart`, `vssadmin`, `reg`, `sc`, `schtasks`, `netsh`, `dism`, `icacls`, PowerShell and `cmd` (agent and engine). Denying them by name would break DMS, so the builder refuses such names (`DmsRequiredTools`). The 06 idea "block bcdedit/diskpart for students with App Control" therefore does not work; students are kept away from those tools by **not being administrators** (they are denied by Windows permissions, which the lab script records), and App Control blocks what they could bring in (unsigned programs, scripts, bypass tools, portable apps). Per-user restrictions would need AppLocker (per-user rules, supported on Pro for Windows 10 2004+/11 [06 sec 5]); not part of this change.

## 8. Rule schema: `apply_policy` rule `device_control`

Existing coverage checked: the agent had no USB or device-installation rule (only the generic single-value `registry` rule, which cannot manage the numbered list keys and has no safety checks). `device_control` is new and does not duplicate it.

```jsonc
{
  "type": "device_control", "enforce": true,
  "config": {
    "removable_storage": {
      "removable_disks": "read_only",   // "allow" | "read_only" | "deny"  (USB sticks and disks)
      "cd_dvd": "allow", "floppy": "deny", "tape": "deny", "wpd": "read_only",
      "deny_all": false                 // Deny_All takes precedence over per-class settings (F12)
    },
    "device_install": {
      "deny_device_classes":  ["{6bdd1fc6-810f-11d0-bec7-08002be2092f}"],   // setup class GUIDs in braces
      "deny_device_ids":      ["USB\\VID_0781&PID_5530"],
      "deny_instance_ids":    [],
      "allow_device_classes": [], "allow_device_ids": [], "allow_instance_ids": [],
      "layered": true,                  // AllowDenyLayered: more specific match wins (F13)
      "retroactive": false              // also remove already installed matching devices [INF value names]
    }
  }
}
```

Semantics: only the classes/lists present in the config are touched. `allow` removes the deny values of that class; an empty list disables that list (flag value and numbered values removed); lists are written authoritatively (replaced, not merged). Mapping: `deny` = `Deny_Read=1` + `Deny_Write=1`, `read_only` = `Deny_Write=1` only. All at HKLM, so every user is covered; policy is read by Windows for removable storage on Pro [F12].
Refused (`invalid_config`): wildcards in IDs; non-GUID classes; **denying** these classes: HIDClass, Keyboard, Mouse, USB (controllers/hubs), DiskDrive, SCSIAdapter, hdc, Volume, System, Net, Display, Monitor (`ProtectedClasses`; they may be allow-listed); more than 200 entries per list. `DenyUnspecified` ("deny everything not listed") is deliberately not offered: it can brick input devices.
Result `extra`: `settings`, `lists`, `drift[]`. `enforce:false` reports drift without writing.
Verification on the lab VM (E3): plug a USB stick, check read/write; check `setupapi.dev.log` for "Device Installation Restrictions Policy Check". Whether the policy returns after each protected restart depends on the baseline; the rule re-asserts it every policy cycle.

## 9. Honest boundary (copy-ready)

> **What this does.** DMS can deploy App Control for Business policies from the dashboard, first in audit mode so that nothing is blocked while it learns which programs a device really runs, then in enforce mode after an administrator approved the audit result. In enforce mode a standard user cannot start programs that are not part of Windows, not signed by Microsoft and not approved by the organisation, and cannot use the well-known bypass tools on Microsoft's block list.
>
> **What this does not do.** The policies DMS deploys are **not signed**. A local administrator can remove an unsigned policy (CiTool, deleting the policy file, or by swapping it). DMS notices, re-deploys the policy on its next cycle and reports the drift, but it cannot prevent the removal. This is prevention against standard users, malware without administrator rights and accidents; it is not an anti-administrator boundary. It also cannot stop `bcdedit`, `diskpart`, `reg`, `cmd` or PowerShell, because DMS itself needs them; it relies on standard-user accounts for that.

### Unsigned versus signed policies

* **Unsigned (what DMS does).** Works on Pro without any certificate. [INF, experiment E4a on the lab VM: removable by a local admin; the lab script records it, with and without restart.] The policy file on the OS volume is restored with the baseline on a protected device; the agent re-asserts it.
* **Signed.** Per F9 a signed policy is deployed to the EFI partition, its tamper protection applies after the first reboot and needs UEFI Secure Boot, and removing it needs a matching `UpdatePolicySigner` and a signed replacement; getting this wrong gives a boot failure. Per F10 the certificate may come from an **internal CA**: Microsoft lists "an internal CA" as a legitimate source next to a purchased certificate, requires RSA 2048-4096, and the policy signer need not be trusted by the whole world because App Control validates the policy signature against the signer rule inside the policy, not against a public root **[INF]**. Self-signed certificates are described as testing-grade. Consequences for DMS: no purchased certificate is needed in principle, but the signing key becomes the most valuable secret of the fleet (loss = devices that cannot be changed), a mistake bricks boot, the EFI partition has to be mounted by the agent (the lab already does this for native boot), and Windows 11 builds before 24H2 with memory integrity need a restart for a new signed base policy (F9 note). **Not implemented.** Plan: experiment E4c (signed policy with an internal-CA code-signing certificate on a throw-away VM, Secure Boot on, two reboots, then removal with the signed AllowAll replacement), then decide. Until then the product claim is "unsigned, re-asserted".

### Impact checklist (to show in the dashboard before enforce)

* Audit mode costs a little performance (no file cache, F8) and can change script-host behaviour when UMCI is on. Plan the audit period (default 72 h) to include a full school week of typical use.
* PowerShell runs in Constrained Language Mode for unapproved scripts once enforced (lab records the language mode); DMS scripts must be approved (hash) or signed.
* MSI installers from a path rule on Windows 10 need option 18 (F8) or a hash rule; installers started from a URL are blocked.
* New software (updates change hashes) appears as would-block/blocked until approved: publisher rules are a better long-term mechanism than hashes (future: signer rules from event 3089).
* Reboot-restore: an App Control policy file lives on the OS volume. With DMS Protection the baseline decides what comes back; capture the baseline after the audit-approved policy is in place, or let the agent re-deploy (it starts in audit again if the state was lost: the state folder is part of the agent state exclusion).
* Windows-managed policies appear in `CiTool -lp`; DMS never touches them (it only manages its own two ids).

## 10. Dashboard UX suggestions

1. **Device/group > Lockdown tab**: current mode (none/audit/enforce), audit hours, `would_block_total`, `distinct_files`, DMS-component warning (red), pending restart, last refusal reason in plain words, a prominent "Revert to audit" (kill switch) button and "Remove App Control".
2. **Audit results screen** (aggregate `events.top[]` across the group): table of file, process, count, devices, first/last seen, signature state; filters "only unsigned", "only seen on >= N devices". Group by hash across devices.
3. **"Approve these apps" flow**: select rows > "Allow by hash" (adds `allow_hashes` with name and `sha256_authenticode`; hashes from events that lack the field cannot be approved this way) or "Allow folder" (only admin-writable folders; the agent validates) > preview the supplemental change > revision +1 > apply. Supplemental changes while enforcing do not restart the audit. Show a diff of the rule before approval.
4. **Enforce wizard**: shows per device whether the gate would pass (audit hours >= minimum, no DMS would-block, human approver), the impact checklist (sec 9), a required typed confirmation and the unsigned-policy boundary text. The approval object is created by the server at that moment.
5. **Tamper view**: device whose policy disappeared (`dms_policy_present: false`, `mode: none` while desired is audit/enforce) or whose file hash changed is flagged "App Control drift" with the time of re-assertion (rule status + security events).
6. Never show a remove button for `system_policy: true` entries.

## 11. Permissions, approvals, AI guardrail

| Action | Required permission | Approval |
|---|---|---|
| View lockdown report / audit results | `app_control.view` | none |
| Deploy or edit audit-mode policy, edit supplemental allow rules in audit | `app_control.audit` | none (nothing blocks) |
| **Switch to enforce, or change the base content of an enforcing policy** | `app_control.enforce` | **human approval, recorded** (approval id, user, time); step-up authentication recommended; four-eyes optional per tenant |
| Add approved apps while enforcing (supplemental) | `app_control.enforce` | human approval |
| Kill switch / revert to audit, remove policy | `app_control.killswitch` | none (safe direction); audit-logged with reason; any operator with the permission |
| Device control rule (USB) | `device_control.edit` | enforce-like approval recommended for deny of whole storage classes |

**AI guardrail.** An AI assistant (or any automation/API token) may read reports, summarise audit results, and **propose** a draft policy or approvals; it may **never** switch a policy to enforce, create or sign an approval, or change an enforcing policy. Server rules: (1) the endpoint that creates an `approval` object only accepts an interactive human session and sets `approver_type: "human"`; tokens issued to AI/automation produce `approver_type: "ai"` or `"service"` and the server rejects `mode: "enforce"` for them; (2) the server never fills `approval` from an AI request; (3) the agent independently refuses anything but `approver_type: "human"`, a missing approval, a future or older-than-30-day approval, and an approval older than the last kill switch. The AI may call the kill switch (safe direction) only if the tenant explicitly allows it; default off.

## 12. Experiments (lab script `docs/strategy/lab/app-control-lab.ps1`)

| Exp | Stage(s) | Pass criterion | Records |
|---|---|---|---|
| E2 | Preflight, DeployAudit, VerifyAudit, Enforce, VerifyEnforce | Audit: everything runs, 3076 names the unsigned exe and mshta. Enforce: unsigned exe (also copied to `%TEMP%`) and denied mshta blocked, exe in an admin-only allowed folder and Windows tools run, DMS services still running | per-test result as standard user, language mode, 3076/3077 samples, service states |
| E3 | (device_control is exercised through the agent rule: `PrintAgentRule`-style JSON) | USB blocked/read-only, `setupapi.dev.log` check | manual |
| E4a | AdminRemoval | admin removes the unsigned policy; blocks stop (with or without restart) | `localAdminCanRemoveUnsignedPolicy`, `restartNeededForRemovalToTakeEffect` |
| E4b | Reassert, PostReboot | policy returns after Reassert; after a reboot the policy is still loaded and enforcing (plain VM), and after a DMS Protection restore (baseline dependent) | `PostReboot` block |
| E4c (later) | not scripted | signed policy with internal CA | boot, removal procedure |

Safety of the script: refuses on physical machines, needs `-SnapshotTaken`, enforce needs a passed audit verification, arms a SYSTEM dead-man task (timer and next-startup) that removes or neutralises the lab policy, and keeps options 9/10. Panic by hand: delete `{LAB-GUID}.cip` from `CiPolicies\Active` in Safe Mode/WinRE, or `CiTool --remove-policy`.

## 13. Open questions

1. Win10 refresh: does WMI `PS_UpdateAndCompareCIPolicy.Update` activate a new multiple-policy `.cip` without restart on 19045? (E2a decides; otherwise ship `RefreshPolicy.exe` via `ArtifactFetcher`.)
2. Is a FilePath wildcard (`C:\Program Files\DMS Agent\*`) recursive for the agent's subfolders and loaded DLLs? (VerifyAudit/Enforce show DMS would-block events if not; the gate then refuses enforce.)
3. Windows-managed AppId/inbox policies interacting with a base that inherits the default Windows policy (option "Inherit Default Policy" from the samples).
4. Home edition: no ConfigCI, so no compile. Options: build the compile step server-side (needs a Windows build host) or exclude Home (06 already scopes Home out).
5. Signed policies via internal CA (E4c) and where the signing key lives (offline root, as the command-signing roots in `AGENT_HARDENING.md`).
6. Policy-cycle cadence: the rule reads the Code Integrity log on every cycle; if cycles are frequent, add a cache (the log read is bounded to 5000 events).
7. Event `PolicyGUID` field name and `SHA256 Hash` field name are taken from the event schema as documented/observed in the field; confirm on the lab VM against a real 3076 (the lab script prints sample events).
8. Backend: persistence of `revision`, approvals, kill-switch events; the `approver_type` rule (sec 11).

## 14. Backend and dashboard: implemented (2026-12-01)

Open question 8 is answered. Code: `backend/app/Services/Lockdown/*`, `backend/app/Http/Controllers/Web/Lockdown/*`, `backend/routes/lockdown.php`, views `resources/views/admin/lockdown/*`, migration `2026_12_01_120000_create_lockdown_tables.php`, tests `backend/tests/Feature/Lockdown/*`.

* **Rules.** `app_control` and `device_control` are accepted by the policy forms and by `POST /api/v1/admin/policies/{id}/versions` (validators mirror the agent: modes, GUIDs, revision 1..65535, hashes, deny names that DMS needs, path rules, protected device classes, list limits). Catalog presets: "App Control — audit (recommended start)", "App Control — enforce (after audit)", "Block USB storage", "Read-only USB storage". Versioning and assignment use the normal policy tables; each content change is also stored in `lockdown_revisions` (revision, mode, config hash, who, kind, approval).
* **Enforce gate (server side).** `mode: enforce` is refused by the validator unless `config.approval` names an approval this server recorded: status approved, human, a different person than the requester (`lockdown.require_second_person`, default on), bound to the SHA-256 of exactly this content (any change invalidates it), not older than 30 days. An approval request is created only if every PC the policy reaches has, in its own latest report: a DMS policy present, audit hours >= `min_audit_hours` on the current base content (supplemental changes do not restart it), readable event log, no would-block event for a DMS component, and a report younger than 48 h. The gate is evaluated again when the second person decides, and a request goes stale if the policy changed meanwhile. The server builds the `approval` object; `approver_type` is always `human`.
* **Kill switch.** One click on the device page (`app_control_revert_to_audit`, 15 minute expiry) or "Back to audit for every PC" on the policy page (publishes the audit version, sends the kill switch to every PC, rejects pending requests). No approval; audited (`lockdown.kill_switch`, table `lockdown_kill_switch_events`). Remove from a PC (`app_control_remove`) needs a typed word.
* **Report ingestion.** `AppControlReportIngestor` reads `rules[].app_control_report` of `apply_policy` results, the result of `app_control_report` (the report itself) and `details.app_control_report` of the kill switch/remove results. Latest report per PC in `app_control_reports`, files in `app_control_observations` (replaced per report, clamped to 25).
* **Screens.** `/admin/lockdown` (per-PC mode and audit progress, "Apps to approve" with "Allow this app" by Authenticode hash or whole folder, "Ready to enforce", approvals waiting for a second person), `/admin/lockdown/policies`, `/admin/lockdown/policies/{id}` (gate table, enforce request with typed confirmation, history), `/admin/lockdown/devices/{id}`, and a Lockdown card on the device page. Allowing an app while the policy audits publishes at once (revision + 1); while it enforces it becomes an approval request. Publisher rules are not offered: the contract has hash and path only.
* **Permissions** (migration, granted to super-admin): `app_control.view|audit|enforce|killswitch`, `device_control.edit`.
* **AI guardrail.** `app_control` and `device_control` are in `ProtectionJobGuard::RESERVED_RULE_TYPES`; every `app_control_*` job type is reserved (remediation, rollback, autonomy, `POST /api/v1/admin/jobs`). All Lockdown service actions refuse a non-human actor (`human_required`); there is no API route that creates or decides an approval; an API token is never a human session. The kill switch is closed to AI unless `lockdown.ai_may_use_kill_switch` (env `DMS_LOCKDOWN_AI_KILL_SWITCH`) is on.
* **Honest notes shown on every page.** Unsigned policies: a local administrator can remove them; DMS detects this and re-applies. Students should not be local administrators. DMS needs PowerShell, cmd, reg and similar tools, so they cannot be blocked.
* **Not done.** Server-side downgrade of enforce for a single non-ready PC at check-in (the agent's own gate covers it); per-PC kill-switch reapproval view beyond the report's `kill_switch_at_utc`; publisher (signer) rules.

## 15. Lab results — Windows 11 Pro VM (2026-12-01)

Machine: lab VM, Windows 11 **Pro** build 26300 (26H2), Secure Boot ON, Memory Integrity running, DMS Native Protection frozen session (every change discarded at the next restart, which served as the experiment's safety net instead of a hypervisor snapshot).

| # | Experiment | Result |
|---|---|---|
| L1 | Tooling on Pro | `ConvertFrom-CIPolicy` (ConfigCI) and `CiTool.exe` present; deploy method `CiTool --update-policy` | 
| L2 | **CiTool waits for input** | Without `--json`, CiTool ends with "Press Enter to Continue" and blocks on an open stdin (an SSH session hung for 15 min; the policy had in fact been applied). Fixed: agent passes `--json` on update/remove and every agent child process gets a closed stdin; the test fake refuses policy changes without `--json` |
| L3 | Deploy audit policy (E2a) | CiTool, **no restart**, policy listed and file hash matches, DMSAgent and DmsFreeze kept running |
| L4 | Verify audit (E2b) | **PASS**: everything ran; Code Integrity event 3076 (would block) logged for the unsigned test program, its copy in %TEMP% and mshta.exe, with the DMS lab policy GUID and SHA-256; the copy in the admin-only allowed folder was not logged (path rule works) |
| L5 | Deploy enforce (E3a) | CiTool, no restart, DMS services kept running (agent and engine binaries allowed by the path rules) |
| L6 | **Enforce puts PowerShell into Constrained Language Mode** | Any script not allowed by the policy runs in ConstrainedLanguage (`Method invocation is supported only on core types`), and the administrator's own interactive/remote PowerShell session is ConstrainedLanguage too. A policy-allowed script file then failed when dot-sourcing across language modes |
| L7 | Cleanup | `CiTool --remove-policy {GUID} --json` → OperationResult 0; after one restart the frozen session discarded the lab folder, test user and policy; PowerShell back to FullLanguage |
| L8 | Standard-user probes | A scheduled task as a standard user never starts on a default client (no "Log on as a batch job" right, last result 267011); probes ran as the admin instead (App Control is device-wide) |

**Consequences (must be addressed before any enforce on a managed PC):**
1. **The DMS agent's PowerShell usage is not enforce-compatible yet.** Inventory/telemetry scripts, `-EncodedCommand` invocations (always ConstrainedLanguage under enforce), the updater and policy compilation (`ConvertFrom-CIPolicy`) will be restricted. Work item: move these to C# or to script files shipped under `Program Files\DMS Agent` that the base policy allows (path rule or internal-CA signer rule), avoid `-EncodedCommand`/inline scripts, and add an enforce-mode integration test on the lab VM.
2. Remote administration over PowerShell is constrained under enforce; document for admins, and prefer DMS jobs over ad-hoc remote PowerShell.
3. Experiments still open: E3b (the full enforce verification incl. blocked counts, needs the script runnable under enforce), E4 (local-admin removal and reassert), post-reboot persistence on a thawed machine, Windows 10 file-placement path.
