# DMS Credential Provider (C++)

The "University sign-in" tile for the Windows sign-in, unlock and change-password screens. Experimental, lab only.
Contract: `docs/strategy/IDENTITY_LOGON_CONTRACT.md` sections 1, 2, 7, 8.

## What it does

- Scenarios: sign-in (`CPUS_LOGON`), unlock (`CPUS_UNLOCK_WORKSTATION`), change password (`CPUS_CHANGE_PASSWORD`). `CPUS_CREDUI` and anything else returns `E_NOTIMPL`.
- One tile. Fields: logo, title, user name, password (or current/new/confirm for change), submit button, status text, help text. Title and help come from `%ProgramData%\DMS\Identity\config.json` (`tile_label`, `tile_help`; `university_only` is described below), with safe defaults ("University sign-in").
- It does not enumerate or wrap other providers. The standard Windows tile stays, unless the optional filter is on (see "University sign-in only mode"). The provider is a V2 provider (`ICredentialProviderSetUserArray`, package 0.2.1): LogonUI hands it the user list, which it keeps but does not use; its single credential is not tied to a user (`GetUserSid` returns `S_FALSE`), so it is shown as its own tile even when the password provider is filtered out.
- It is only offered on a computer joined to a domain (package 0.2.2). On a workgroup computer the provider shows no tile and the filter hides nothing, so Windows keeps its normal sign-in screen. It asks to be the pre-selected tile only in University sign-in only mode; otherwise Windows keeps its own choice (the last user, a local account). Package 0.1.0 always asked to be pre-selected, which on the workgroup lab PC CIU opened the screen on a tile that cannot sign anyone in there.
- With `university_only` the DMS agent also sets the Windows policy `DontDisplayLastUserName=1` (it remembers the previous value and restores it when `university_only` is turned off and on uninstall), so LogonUI opens directly on this tile.
- On submit it sends one request over `\\.\pipe\DmsLogon.v1` (4-byte little-endian length plus UTF-8 JSON) and waits at most 8 seconds. Before any password is written it checks that the process on the other end of the pipe runs as LocalSystem; otherwise nothing is sent.
- Result `ok`: it packs `KERB_INTERACTIVE_UNLOCK_LOGON` (logon or workstation-unlock message type) with the domain and user name returned by the service and the typed password, for the Negotiate package, and returns `CPGSR_RETURN_CREDENTIAL_FINISHED`. Windows then performs the native logon. Any other result shows the service's sentence and keeps the tile open (`CPGSR_NO_CREDENTIAL_NOT_FINISHED`). `ReportResult` turns the NTSTATUS Windows reports (wrong password, locked, disabled, no domain controller, lost trust...) into plain text.
- Password handling: fixed-size buffers that are wiped with `SecureZeroMemory` after packing/sending, when the tile is deselected, after a failed attempt and on destruction. The JSON request is written directly into a wiped buffer. Field values are never logged (the DLL does no logging at all). No network code.
- Robustness: every COM method catches all C++ exceptions, all pointers are checked, the call is bounded to 8 seconds.

## Files

| Path | Purpose |
|---|---|
| `src/Clsid.h` | The one place for the provider CLSID `{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}`, the filter CLSID `{E2BE36B5-6890-4C18-942E-6A6E58BA606F}` and the pipe name |
| `src/Dll.cpp`, `Provider.*`, `Credential.*` | COM entry points, provider, tile |
| `src/ProviderFilter.*`, `FilterRules.*`, `LocalAccount.*` | The `ICredentialProviderFilter`, its pure decision function, the pure `.\name` local-account classifier |
| `src/Protocol.*`, `Json.*` | Request/response framing and a tiny JSON reader |
| `src/KerbPack.*` | `KERB_INTERACTIVE_UNLOCK_LOGON` packing |
| `src/FieldState.*`, `Messages.*`, `TileConfig.*` | Field rules and input checks, message texts, tile texts |
| `src/PipeClient.*` | The pipe call with server identity check and 8 s deadline |
| `tests/` | Test program (own small harness, no dependency) |
| `register/` | `register.reg`, `unregister.reg`, `Register-/Unregister-DmsCredentialProvider.ps1`: LAB PCs only |

## University sign-in only mode

Set `"university_only": true` (a JSON boolean, default `false`; anything that is not a literal `true` means `false`) in `%ProgramData%\DMS\Identity\config.json`, next to `tile_label` / `tile_help`. The filter (`ICredentialProviderFilter`, own CLSID `{E2BE36B5-6890-4C18-942E-6A6E58BA606F}`, registered under `Credential Provider Filters` by the register script) then hides every other provider (password, PIN, picture password, smart card, Windows Hello...) so only the DMS tile is shown.

Filter rules (`src/FilterRules.cpp`, unit-tested):

- Only for `CPUS_LOGON`, `CPUS_UNLOCK_WORKSTATION`, `CPUS_CHANGE_PASSWORD`. `CPUS_CREDUI` (UAC and credential prompts) and every other usage is never filtered.
- Safe Mode (`SM_CLEANBOOT`) and remote sessions (`SM_REMOTESESSION`) are never filtered.
- Config missing, unreadable or without `university_only: true`: nothing is filtered. If the DMS provider is not in the list Windows passes in, nothing is filtered either (the screen is never left empty). The file is read on every filter call.
- `UpdateRemoteCredential` returns `E_NOTIMPL`.

Sign-in availability and local accounts: the local-account check runs before the pipe call and before any policy, so break-glass and DMS-managed LAPS administrator sign-in works in every sign-in availability mode (`deny`, `offline_grace`, `native`); the logon service repeats the same rule. In `deny` mode the tile shows the service message ("The DMS sign-in service is unavailable ..."). The tile itself never decides a fallback; Windows cached logons through the standard Windows tile are separate (see `logon-service/README.md`, CachedLogonsCount). No C++ change was needed for the availability policy.

Break-glass local account: a user name of the form `.\name` or `<this computer's NetBIOS name>\name` (case-insensitive) is NOT sent to the DMS service. For sign-in and unlock the tile packs `KERB_INTERACTIVE_UNLOCK_LOGON` with domain = the computer name and the typed user and password, so Windows authenticates the local account itself. For change password the tile says "Local accounts: change the password in Windows settings." Domain-qualified names (`DMSLAB\x`, `x@realm`) still go to the service; there is no domain bypass. With `university_only` on, this tile is the only way to reach a local account, so the local administrator must be typed as `.\name`.

Ways out of a lock-out: set `university_only` to `false`, start Safe Mode, or run the unregister script / `unregister.reg` (they remove provider and filter).

## Build and test

Needs Visual Studio 2022 (or Build Tools) with the "Desktop development with C++" workload and a Windows 10/11 SDK.

```
MSBuild DmsCredentialProvider.sln -p:Configuration=Release -p:Platform=x64
build\Release\DmsCredentialProviderTests.exe
```

The tests cover: request/response framing and JSON, escaping and UTF-8, size limits, KERB packing (offsets and lengths read back), the field state machine and input checks, message mapping, and the pipe client against an in-process fake service (round trip, service not running, timeout, oversized reply, non-SYSTEM server), the filter decision rules, the `university_only` parsing and the local-account name classification. They never load anything into LogonUI.

The DLL is built with the static CRT, `/guard:cf`, Spectre mitigation and CET compatibility, with warnings as errors.

## Installing on a LAB PC

Normal path: the DMS agent job `identity_logon_install` copies the files, starts `DmsLogonService`, waits for the pipe and then writes `HKLM\SOFTWARE\Classes\CLSID\{clsid}\InprocServer32` (ThreadingModel Apartment) and `HKLM\...\Authentication\Credential Providers\{clsid}`. The filter needs the same two keys for its own CLSID, with `Credential Provider Filters` instead of `Credential Providers`; the manifest carries it as `filter_clsid` (package 0.2.0).

Manual (lab VM with a checkpoint only): `register\Register-DmsCredentialProvider.ps1 -ConfirmLabPc`. It refuses physical machines, a missing service or pipe, and a non-x64 DLL, and exports the previous registry keys first. `register.reg` is the same thing as a template.

## If the tile misbehaves

1. The standard Windows tile is still there: use it ("Sign-in options" on Windows 11).
2. Unregister: `register\Unregister-DmsCredentialProvider.ps1 -ConfirmLabPc`, or import `register\unregister.reg`, or `reg delete` the keys, filter first (the commands are in the script header).
3. If you cannot reach any sign-in: start in Safe Mode (only Microsoft providers load), or use the recovery command prompt and `reg delete` the keys; the local administrator account (LAPS) is the emergency path.
4. The agent unregisters the provider automatically after a LogonUI crash loop and reports `crash_unregistered=true`.
5. On a VM, revert to the checkpoint.

## Deviations and notes

- A small JSON reader is inside the DLL (the feasibility study wanted none). It reads only the local service answer and three keys of the config file, has hard size and depth limits and is unit-tested; it avoids a second pipe format.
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
