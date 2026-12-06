# DMS Identity: Windows sign-in with university accounts

Status: experimental, lab only. Nothing here is registered or installed on any machine by building or testing it.
Design background: `docs/strategy/IDENTITY_LOGON_CONTRACT.md` (the contract) and `docs/strategy/IDENTITY_WINDOWS_LOGON_FEASIBILITY.md` (why it is built this way and its limits).

## The idea in plain English

Staff and students should sign in on the normal Windows sign-in screen with the user name and password they already have (stored in OpenLDAP), and get a real domain session (Kerberos, Group Policy, file shares) from Samba AD. Windows cannot ask OpenLDAP directly, and Samba AD cannot copy passwords out of OpenLDAP, so something has to see the password once, at the moment it is typed, and make sure both directories agree on it. Then Windows does its normal domain sign-in.

## The three pieces on a PC and how they fit

```
 sign-in screen (LogonUI)
   |  "University sign-in" tile                         <- credential-provider/  (C++ DLL)
   |  local named pipe \\.\pipe\DmsLogon.v1 (SYSTEM only)
   v
 DmsLogonService (Windows service, SYSTEM)              <- logon-service/        (.NET 8)
   |  HTTPS + device certificate (mutual TLS), pinned DMS CA
   v
 DMS bridge (verifies against OpenLDAP, aligns Samba AD) <- built into the DMS server; configured by URL
```

1. **Credential provider** (`credential-provider/`). A small native DLL that Windows loads into the sign-in screen. It shows one extra tile next to the standard Windows tile, collects user name and password, sends them to the local service, and, if the service says "ok", hands Windows a normal logon request. Windows, not DMS, decides whether the sign-in succeeds. It has no network code, no logging of what you type, and it never hides or replaces the standard tile.
2. **DmsLogonService** (`logon-service/`). A Windows service. It listens on the local pipe (SYSTEM only), asks the bridge over a mutually authenticated HTTPS connection (using the device certificate the DMS agent already issues), and turns the answer into a plain verdict for the tile. If the bridge cannot be reached it follows the configured policy: let already-aligned users sign in natively, or refuse. It never talks to the DMS backend.
3. **DMS agent lifecycle** (existing agent, `agent/src/Dms.Agent.Core/Identity/Logon/`). Installs the two files above from a signed package, writes `%ProgramData%\DMS\Identity\config.json`, registers the provider after the service is running, reports health, and removes the provider again if the sign-in screen starts crashing.

## Building and packaging (no registration)

- `credential-provider/DmsCredentialProvider.sln`: MSBuild, x64 Release, produces `build\Release\DmsCredentialProvider.dll` and the test program.
- `logon-service/Dms.Identity.LogonService.sln`: `dotnet test` / `dotnet build`.
- `package.ps1`: builds both and writes `dist\dms-identity-logon-<version>.zip` with `DmsCredentialProvider.dll`, `DmsLogonService.exe` (self-contained single file) and `identity-manifest.json` (version, CLSID, sha256 of every file). It only builds.

## Sign-in availability (when DMS cannot be reached)

Default `deny` (strict online). `offline_grace` allows a native fallback only for a user DMS verified on that PC within the last 1 to 720 hours (default 24), remembered as a keyed hash in a DPAPI-protected, SYSTEM-only file. `native` is the legacy insecure mode and needs an explicit confirmation in the dashboard. Local accounts always sign in through Windows; password changes never fall back; unknown values mean `deny`. Windows cached logons through the standard tile are not controlled by this: use `university_only` and the `CachedLogonsCount` Group Policy. Details: `logon-service/README.md`, `docs/strategy/IDENTITY_LOGON_CONTRACT.md`.

## Safety summary

- The standard Windows sign-in tile is never filtered or hidden.
- The provider is a plain COM DLL. It exports no self-registration function, so `regsvr32` cannot register it by accident.
- Registration is done only by the DMS agent on lab PCs, or by the lab scripts in `credential-provider/register/` (which refuse to run unless told it is a lab PC and refuse physical machines by default).
- Recovery if the tile misbehaves is described in `credential-provider/README.md`.

## What can only be proven in the Windows 11 lab VM

See the list at the end of `credential-provider/README.md`.
