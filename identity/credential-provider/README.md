# DMS Credential Provider (C++)

The "University sign-in" tile for the Windows sign-in, unlock and change-password screens. Experimental, lab only.
Contract: `docs/strategy/IDENTITY_LOGON_CONTRACT.md` sections 1, 2, 7, 8.

## What it does

- Scenarios: sign-in (`CPUS_LOGON`), unlock (`CPUS_UNLOCK_WORKSTATION`), change password (`CPUS_CHANGE_PASSWORD`). `CPUS_CREDUI` and anything else returns `E_NOTIMPL`.
- One tile. Fields: logo, title, user name, password (or current/new/confirm for change), submit button, status text, help text. Title and help come from `%ProgramData%\DMS\Identity\config.json` (`tile_label`, `tile_help`), with safe defaults ("University sign-in").
- It does not enumerate or wrap other providers and does not implement `ICredentialProviderFilter`. The standard Windows tile stays.
- On submit it sends one request over `\\.\pipe\DmsLogon.v1` (4-byte little-endian length plus UTF-8 JSON) and waits at most 8 seconds. Before any password is written it checks that the process on the other end of the pipe runs as LocalSystem; otherwise nothing is sent.
- Result `ok`: it packs `KERB_INTERACTIVE_UNLOCK_LOGON` (logon or workstation-unlock message type) with the domain and user name returned by the service and the typed password, for the Negotiate package, and returns `CPGSR_RETURN_CREDENTIAL_FINISHED`. Windows then performs the native logon. Any other result shows the service's sentence and keeps the tile open (`CPGSR_NO_CREDENTIAL_NOT_FINISHED`). `ReportResult` turns the NTSTATUS Windows reports (wrong password, locked, disabled, no domain controller, lost trust...) into plain text.
- Password handling: fixed-size buffers that are wiped with `SecureZeroMemory` after packing/sending, when the tile is deselected, after a failed attempt and on destruction. The JSON request is written directly into a wiped buffer. Field values are never logged (the DLL does no logging at all). No network code.
- Robustness: every COM method catches all C++ exceptions, all pointers are checked, the call is bounded to 8 seconds.

## Files

| Path | Purpose |
|---|---|
| `src/Clsid.h` | The one place for the CLSID `{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}` and the pipe name |
| `src/Dll.cpp`, `Provider.*`, `Credential.*` | COM entry points, provider, tile |
| `src/Protocol.*`, `Json.*` | Request/response framing and a tiny JSON reader |
| `src/KerbPack.*` | `KERB_INTERACTIVE_UNLOCK_LOGON` packing |
| `src/FieldState.*`, `Messages.*`, `TileConfig.*` | Field rules and input checks, message texts, tile texts |
| `src/PipeClient.*` | The pipe call with server identity check and 8 s deadline |
| `tests/` | Test program (own small harness, no dependency) |
| `register/` | `register.reg`, `unregister.reg`, `Register-/Unregister-DmsCredentialProvider.ps1`: LAB PCs only |

## Build and test

Needs Visual Studio 2022 (or Build Tools) with the "Desktop development with C++" workload and a Windows 10/11 SDK.

```
MSBuild DmsCredentialProvider.sln -p:Configuration=Release -p:Platform=x64
build\Release\DmsCredentialProviderTests.exe
```

The tests cover: request/response framing and JSON, escaping and UTF-8, size limits, KERB packing (offsets and lengths read back), the field state machine and input checks, message mapping, and the pipe client against an in-process fake service (round trip, service not running, timeout, oversized reply, non-SYSTEM server). They never load anything into LogonUI.

The DLL is built with the static CRT, `/guard:cf`, Spectre mitigation and CET compatibility, with warnings as errors.

## Installing on a LAB PC

Normal path: the DMS agent job `identity_logon_install` copies the files, starts `DmsLogonService`, waits for the pipe and then writes `HKLM\SOFTWARE\Classes\CLSID\{clsid}\InprocServer32` (ThreadingModel Apartment) and `HKLM\...\Authentication\Credential Providers\{clsid}`.

Manual (lab VM with a checkpoint only): `register\Register-DmsCredentialProvider.ps1 -ConfirmLabPc`. It refuses physical machines, a missing service or pipe, and a non-x64 DLL, and exports the previous registry keys first. `register.reg` is the same thing as a template.

## If the tile misbehaves

1. The standard Windows tile is still there: use it ("Sign-in options" on Windows 11).
2. Unregister: `register\Unregister-DmsCredentialProvider.ps1 -ConfirmLabPc`, or import `register\unregister.reg`, or `reg delete` the two keys (the commands are in the script header).
3. If you cannot reach any sign-in: start in Safe Mode (only Microsoft providers load), or use the recovery command prompt and `reg delete` the keys; the local administrator account (LAPS) is the emergency path.
4. The agent unregisters the provider automatically after a LogonUI crash loop and reports `crash_unregistered=true`.
5. On a VM, revert to the checkpoint.

## Deviations and notes

- A small JSON reader is inside the DLL (the feasibility study wanted none). It reads only the local service answer and two keys of the config file, has hard size and depth limits and is unit-tested; it avoids a second pipe format.
- Password change: on `ok` for `change_password` the bridge has already changed OpenLDAP and Samba AD, so the tile reports "Your password was changed" and returns `CPGSR_NO_CREDENTIAL_FINISHED` instead of serialising a `KERB_CHANGEPASSWORD_REQUEST` (Windows would try to change the already-changed password again).
- The DLL has no `DllRegisterServer` export on purpose.

## Only verifiable in the Windows 11 lab VM

- That LogonUI loads the DLL, shows the tile and the logo bitmap, field order and focus.
- Logon, unlock and change-password flows end to end against a real service, Samba AD and OpenLDAP; the Negotiate serialization accepted by Winlogon for both message types.
- That `CPGSR_NO_CREDENTIAL_FINISHED` closes the change-password dialog cleanly and that status text/icons render as intended.
- Behaviour with Smart App Control, WDAC/App Control signer rules, LSA protection, HVCI, Windows Hello/PIN, Safe Mode.
- The pipe server identity check when `DmsLogonService` runs as a real service (token of the service process opened from LogonUI).
- No crash in LogonUI over repeated lock/unlock/logon cycles (soak), memory behaviour, default tile selection ("last used" provider).
- The 8-second cap in practice and what the user sees when the service is stopped or the pipe is busy.
