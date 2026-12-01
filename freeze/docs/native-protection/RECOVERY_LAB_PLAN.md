# Recovery provider — lab plan (E6, E7 and part of E8)

For the lead, on the lab VM only (Windows 11 Pro, Secure Boot ON, Memory Integrity/HVCI on). Everything here is **unverified**: record what actually happens, do not assume. Design: `RECOVERY_PROVIDER_DESIGN.md`.
Numbering follows `docs/strategy/research/06-endpoint-protection-strategy.md` section 9: **E6** = WinPE ramdisk recovery entry outside the VHDX with Secure Boot ON, plus USB boot; **E7** = BitLocker with stock WinRE / custom WinPE;
**E8** = servicing vs a custom `winre.wim` (only the baseline part here). (The task brief said E5-E6; in the research file E5 is the Defender/ASR experiment, which this plan does not touch.)

**Do not run this on the owner's workstation.** `dmsfreeze recovery reimage` really erases the Windows volume.

## 0. VM preparation

- Hyper-V **Generation 2** VM, Secure Boot ON (template "Microsoft Windows"), **virtual TPM enabled** (needed for E7), >= 4 GB RAM (WinPE ramdisk: the whole `boot.wim` must fit in contiguous RAM; base WinPE needs 512 MB, with the added packages more: note the boot.wim size), 100 GB disk.
- Windows 11 Pro installed, **physical (not VHDX-booted) layout**, a local administrator, test marker data (step 6). Take a **checkpoint** ("before-recovery") and keep a second one after step 1.
- Unzip `dms-freeze-0.6.0-preview-win-x64.zip` to `C:\DmsFreeze` (the console does not need the service or the agent: `recovery` works on this machine).

## 1. Downloads and installation (the owner/lead does this; free from Microsoft; DMS never ships them)

Page with both installers: https://learn.microsoft.com/en-us/windows-hardware/get-started/adk-install

1. **Windows ADK** (`adksetup.exe`) — newest listed for Windows 11; for the 2023-CA-signed boot media (`/bootex`) it must be **10.1.26100.2454 (December 2024) or later**.
2. **Windows PE add-on for the ADK** (`adkwinpesetup.exe`) — the **same** ADK release.
3. Install (elevated PowerShell; the `/features` ids are the commonly documented ones: confirm with `adksetup.exe /?` if a command is rejected):

```powershell
.\adksetup.exe /quiet /norestart /features OptionId.DeploymentTools
.\adkwinpesetup.exe /quiet /norestart /features OptionId.WindowsPreinstallationEnvironment
Test-Path "${env:ProgramFiles(x86)}\Windows Kits\10\Assessment and Deployment Kit\Windows Preinstallation Environment\amd64\en-us\winpe.wim"   # must be True
```

(or run the two installers interactively and tick "Deployment Tools" and the WinPE add-on). Apply current Windows updates to the VM **before** building (boot-manager revocations: the WinPE must match, design section 3).

## 2. Baseline checks (read only)

```powershell
cd C:\DmsFreeze\bin
.\dmsfreeze.exe recovery preflight                  # expect: adk pass, winpe_present/baseline_present fail, bitlocker pass (off)
.\dmsfreeze.exe recovery preflight --json > $env:TEMP\preflight0.json
bcdedit /enum all /v > C:\lab\bcd-before.txt        # keep it: compare after the entry is created
```
Record: Secure Boot (`Confirm-SecureBootUEFI`), HVCI state, OS build.

## 3. Build the WinPE (E6)

```powershell
.\dmsfreeze.exe recovery build-winpe --dry-run      # read the plan: package order WMI, NetFX, Scripting, PowerShell, StorageWMI, DismCmdlets, SecureStartup
Measure-Command { .\dmsfreeze.exe recovery build-winpe }   # record the duration
Get-Item C:\DMSRecovery\winpe\boot.wim | Select Length; Get-Content C:\DMSRecovery\winpe\winpe-manifest.json
.\dmsfreeze.exe recovery preflight                  # winpe_present + winpe_hash pass
```
Record: boot.wim size, any DISM errors (a dependency error would mean the documented order is wrong), whether a leftover mount remains (`dism /Get-MountedWimInfo`).

## 4. Capture a baseline

```powershell
.\dmsfreeze.exe recovery capture gold1 --dry-run
Measure-Command { .\dmsfreeze.exe recovery capture gold1 }   # record duration and C:\DMSRecovery\images\baseline-gold1.wim size
.\dmsfreeze.exe recovery status
```
Record: capture time, WIM size vs used space (the real compression ratio), VSS errors. Check the WIM does **not** contain `\DMSRecovery` (`dism /Get-WimInfo`, mount read-only and look).

## 5. E6a — does the WinPE ramdisk entry boot under Secure Boot?

```powershell
.\dmsfreeze.exe recovery boot-once --dry-run
.\dmsfreeze.exe recovery boot-once
bcdedit /enum all /v > C:\lab\bcd-armed.txt         # the entry "DMS Recovery (WinPE)": device ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{ramdiskoptions}; bootsequence set; NOT in displayorder; default unchanged
.\dmsfreeze.exe recovery status                     # one-time boot ARMED
shutdown /r /t 0
```
In the VM console watch the boot. **Pass:** WinPE starts, prints `read_request` and `shell`, stops at a command prompt, with Secure Boot still ON. In WinPE run `reg query HKLM\SYSTEM\CurrentControlSet\Control\SecureBoot\State /v UEFISecureBootEnabled` (expect `0x1`), `wmic logicaldisk get name,size` / `diskpart` + `list vol` (note the drive letters), `type <host>:\DMSRecovery\result.json`.
**Record failures verbatim:** boot manager error codes (`0xc0000428` = signature, `0xc000000f`/`0xc0000225` = BCD/device), black screen, time from firmware to command prompt. If it fails to boot: try `/bootex`-style media (step 8) to separate "WinPE generation vs the system's boot manager" from "ramdisk entry wrong".
Then `wpeutil reboot`; back in Windows: `bcdedit /enum all /v` -> bootsequence cleared by the boot manager (E6 expectation); `.\dmsfreeze.exe recovery status` -> last result `boot_once shell started`.

## 6. E6b — re-image (BitLocker off)

1. Make changes that must disappear: `New-Item C:\marker-gone.txt`; `reg add HKLM\SOFTWARE\DmsLab /v Marker /d changed /f`; install or delete a harmless app; delete one non-critical file under `C:\Windows`. Make data that must **stay**: `New-Item C:\Persistent -ItemType Directory; echo keep > C:\Persistent\keep.txt`.
2. ```powershell
   .\dmsfreeze.exe recovery reimage --dry-run
   .\dmsfreeze.exe recovery reimage --keep Persistent
   .\dmsfreeze.exe recovery status
   shutdown /r /t 0
   ```
3. Watch: WinPE start, hash verification (reads the whole image: note the duration), purge, apply (DISM percentage), reboot into Windows. Record the wall-clock times (also in `result.json`, `steps[].at`).
4. Verify: `marker-gone.txt` and the registry marker are gone, the deleted file is back, `C:\Persistent\keep.txt` is still there, Windows boots without a long first-boot, `.\dmsfreeze.exe recovery status` shows `reimage ok`, `bcdedit /enum` unchanged (default entry, menu).
5. Record **to-be-measured numbers**: total time restart -> desktop, WinPE boot time, hash time, purge time, apply time, first-boot time, image size, boot.wim size. Open questions to answer: does robocopy `/MIR /B` remove TrustedInstaller-owned files in WinPE? Did anything remain under `C:\Windows`? Is `Windows` fully replaced (compare `dism /Get-Packages` / file counts)?

## 7. E7 — BitLocker

Enable: `manage-bde -on C: -RecoveryPassword -EncryptionMethod XtsAes256` (vTPM), wait for 100%, then `manage-bde -protectors -get C:` and **save the 48-digit recovery password outside the VM**.

- **7a. Unattended (suspend), key escrow attested:** `.\dmsfreeze.exe recovery reimage --key-escrow-confirmed`. Expect first a refusal **without** the flag (`key_escrow_not_confirmed`). After arming: `manage-bde -status C:` (protection Off = suspended). Restart. Record: (i) does WinPE read the volume (runner log: `bitlocker_unlock` "volume readable")? or is it **Locked** (then the runner must have stopped untouched: verify nothing was erased and Windows boots)? (ii) after the apply, does Windows boot **without** asking for the recovery key? (iii) `manage-bde -status C:` after boot: is protection resumed by itself or still suspended (the engine does not resume it yet: do it by hand `manage-bde -protectors -enable C:` and note it).
- **7b. Attended:** `.\dmsfreeze.exe recovery reimage --bitlocker-unlock recovery_key` (no suspension); in WinPE the runner prompts for the recovery password; enter it. Record the outcome; try a wrong key (must stop untouched).
- **7c. Stock WinRE vs custom WinPE:** `reagentc /boottore` (stock WinRE): does it ask for the recovery key? Compare with 7a/5 (custom WinPE entry): this is the E7 question for the BitLocker story.
- **7d.** Is the volume still encrypted after the apply (`manage-bde -status`: Percentage Encrypted)?

## 8. E6c — USB/ISO boot (emergency path) and recovery of an interrupted re-image

```cmd
:: elevated "Deployment and Imaging Tools Environment"
copype amd64 C:\WinPE_usb
copy /Y C:\DMSRecovery\winpe\boot.wim C:\WinPE_usb\media\sources\boot.wim
MakeWinPEMedia /ISO C:\WinPE_usb C:\lab\dms-winpe.iso /bootex       :: ADK >= 10.1.26100.2454; drop /bootex for the 2011-CA-signed media
```
Attach the ISO as the VM's DVD, set it first in firmware boot order (or use the firmware boot menu), Secure Boot ON. Record: boots? the same runner runs and, with no pending request, prints "no pending request" and stays at the prompt.
**Interrupted re-image drill:** arm a re-image (`recovery reimage`), restart, and **reset the VM during the DISM apply** (Hyper-V "Reset"). Windows will not boot. Boot the ISO: the runner finds the still-present `pending-op.json` and re-runs the request. Record whether it recovers the PC. (Also test the manual command in the runner header.)

## 9. E6d — tamper checks (documents the known gap)

1. Flip one byte of `C:\DMSRecovery\winpe\boot.wim` (copy first, restore after): `recovery preflight` must show `winpe_hash fail`, `recovery reimage` and `boot-once` must refuse and arm nothing.
2. **With the tampered file**, arm by hand (`bcdedit /bootsequence {entry}`) and boot: record whether Secure Boot lets a modified WIM boot (expected yes: it does not validate WIM contents) — this proves why the pinned trust anchor (design section 11) is needed.
3. Change `baseline-gold1.wim` -> preflight `baseline_hash fail`, reimage refused. Change the **manifest** to match -> preflight passes (the manifest is not a trust anchor).
4. `recovery cancel` after arming: boot sequence cleared, request deleted, (BitLocker case) protection resumed.
5. Boot-once while a request is pending -> `operation_pending`.

## 10. E8 (baseline part)

`reagentc /info` and the hash of `C:\Windows\System32\Recovery\Winre.wim` before and after a cumulative update on the VM: confirms the stock WinRE is serviced independently of `\DMSRecovery\winpe\boot.wim` (our entry does not depend on `reagentc`). Not a custom-`winre.wim` test (option A is not built).

## 11. What to report back

Pass/fail for 5, 6, 7a-d, 8, 9 with the screenshots/log lines named above, and the table: boot.wim size, image size, capture time, WinPE boot time, hash time, purge time, apply time, restart -> desktop. Plus: `result.json` of every run, `bcd-before/armed.txt`, any DISM error text, and whether the vhdx upkeep issue (design section 14 item 1) needs a vhdx-layout VM test next (arm `recovery boot-once` on a vhdx machine from the service OS and see whether the upkeep clears the boot sequence).
