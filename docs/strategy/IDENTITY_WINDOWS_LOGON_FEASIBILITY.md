# Transparent Windows logon with OpenLDAP credentials and Samba AD: feasibility study

Status: research and design only. No code was changed. Date: 2026-12-03.
Audience: project owner (technical, not a Windows-internals specialist).

How to read the evidence. The statements about Windows credential providers, Kerberos, Netlogon, Samba and OpenLDAP come from the vendors' public documentation. The links in section 4 are the canonical pages I rely on. They were cited from my knowledge of those docs and were not all re-fetched in this session, so open them before quoting. Items marked **[LAB]** are things I am confident about in principle but that must be proven in the lab before commitment (mainly Samba-specific behaviour and all timing numbers). Timing figures are engineering estimates, not measurements.

---

## 1. Verdict

**Yes, the brief is achievable, but only in one shape, and with hard limits.** The shape is a native custom Credential Provider (CP) tile on the normal Windows logon screen. It receives the password the user types, and hands it to a local DMS service. That service asks a separate "DMS Identity Bridge" to verify the password against OpenLDAP and, if Samba AD does not yet hold the same password, to set it there. The service then lets Windows perform a completely normal Kerberos/Negotiate domain logon against Samba AD. This is a supported, documented extension point. It is not "interception", and it needs no Microsoft or paid certificates.

The one fact that decides everything: **a Kerberos key or NT hash can only be computed from the plaintext password, and the only moment the plaintext exists is when the user types it.** OpenLDAP hashes cannot be converted. So "no reset, no portal, transparent first login" is possible only by capturing the password at the first login on a DMS-managed PC. The consequences are listed in section 6: a user who has never logged in through the DMS tile has no usable Samba AD password. The brief's "no activation step" is met for the user, but only on DMS-managed Windows machines, online, through the DMS tile.

The second decision: the code that handles plaintext must sit in a separate, small, hardened Identity Bridge, not in the Laravel backend. That satisfies "the DMS platform never sees secrets". The bridge itself becomes the most security-sensitive component (section 7).

Performance: the authentication step (verify, align, Kerberos) is realistically 0.3 to 1.5 s on a LAN with one pinned DC, so "under 2 s" is plausible. The desktop appearing in 3 to 8 s is not realistic for a first logon, and frozen PCs that wipe profiles pay the profile-creation cost on every logon (section 3.3, section 6).

---

## 2. Recommended architecture

```
  Windows 10/11 Pro/Ent/Edu PC (domain-joined to Samba AD)
 +--------------------------------------------------------------+
 | LogonUI.exe (SYSTEM)                                         |
 |   DmsCredentialProvider.dll  (native COM, own tile)          |
 |      |  password in memory only                              |
 |      v  named pipe, SYSTEM-only DACL, caller verified        |
 | DmsLogonService (Windows service, SYSTEM)                    |
 |   - policy cache (signed config from DMS agent)              |
 |   - DC/Bridge/LDAP discovery, timeouts, failover             |
 |   - AS-REQ probe via LogonUser(network)                      |
 | DMS Agent (existing) -- lifecycle only, never sees password  |
 +------|-------------------------------|-----------------------+
        | mTLS (device cert, internal CA)| Kerberos / LDAPS native
        v                                v
  +-------------------+          +-------------------------+
  | DMS Identity      |  LDAPS   | Samba AD DC 1 .. N      |
  | Bridge (2+ nodes) |--------->| (write target = pinned  |
  | - verify vs LDAP  | unicodePwd| DC, site-preferred)    |
  | - align AD pwd    |          +-------------------------+
  | - rate limit      |  LDAPS   +-------------------------+
  | - provision/sync  |--------->| OpenLDAP (authoritative)|
  +--------+----------+  bind    | ppolicy lockout/expiry  |
           | no passwords: events, metrics, status          |
           v
  DMS backend (Laravel): orchestration, admin UI, monitoring, signed
  commands to agents. NOT in the logon path. Holds no secrets.
```

Key rules:
1. The DMS tile is added next to the standard Windows tile. The standard tile is never hidden by default (the filter is off by default and can only be turned on by an explicit admin setting).
2. The DMS backend is never contacted during logon.
3. The bridge accepts "align password for user X" only after it has itself verified the typed password against OpenLDAP. A stolen device certificate therefore cannot reset arbitrary passwords.
4. The bridge holds the only credential that can write to Samba AD (Reset Password right on one OU, nothing else). No PC holds a privileged directory credential.
5. OpenLDAP stays authoritative. Samba AD is a derived store that is kept aligned.
6. Account lifecycle (create/disable/move/group) is synced OpenLDAP to AD by the bridge, with no passwords involved. New AD users start with a random unusable password.

---

## 3. Sequences and timing

### 3.1 First login ever (user has an AD account from sync but no usable AD password)

| # | Step | Estimate |
|---|------|----------|
| 1 | User types `jdoe` and password in the DMS tile, presses Enter | n/a |
| 2 | CP packs the request, writes to local pipe | 1 to 3 ms |
| 3 | Service asks bridge `verify_and_align(user, pwd, device)` over mTLS (pooled/kept-alive connection; a cold TLS 1.3 handshake adds 5 to 20 ms) | 5 to 25 ms |
| 4 | Bridge binds to OpenLDAP as the user (ppolicy control; handles locked, expired, must-change). Fast hash (SSHA) 2 to 10 ms; PBKDF2/Argon2 modules 20 to 150 ms | 5 to 150 ms |
| 5 | Bridge reads AD `pwdLastSet` / alignment marker; decides alignment is needed | 5 to 20 ms |
| 6 | Bridge sets `unicodePwd` over LDAPS on the pinned DC. Samba computes NT hash, AES Kerberos keys (PBKDF2), supplementalCredentials **[LAB]** | 30 to 150 ms |
| 7 | Bridge returns OK + DC name; writes the marker (last aligned OpenLDAP `pwdChangedTime`) to AD | 10 to 30 ms |
| 8 | Service runs a confirmation probe (network `LogonUser` = AS-REQ with pre-auth to the DC Windows will use). If it fails, short back-off retry up to a bounded limit (replication race, section 4.2) | 30 ms normally; up to 1 to 3 s worst case |
| 9 | CP returns `CPSI_SERIALIZED` with a packed `KERB_INTERACTIVE_UNLOCK_LOGON`; Winlogon/LSA performs the normal Negotiate logon | 50 to 300 ms for the logon itself |
| 10 | Windows creates the profile, runs GPO, starts the shell | **15 to 60+ s** (Windows, not DMS) |

Authentication-related time for steps 2 to 9: typical 0.3 to 0.8 s, worst case about 3 s, depending on password hashing cost and the replication race. This is what the "< 2 s first-time" target can be measured against. Total time-to-desktop is a separate metric.

### 3.2 Subsequent login, already aligned

Two policy modes, selectable by the admin:

- **Strict (recommended default).** Same as 3.1 but step 6 is skipped. The bridge verifies against OpenLDAP (catches disabled/locked/expired accounts and the "old password still in AD" case) and confirms the marker matches OpenLDAP `pwdChangedTime`. Overhead on top of native: about 20 to 200 ms. If the bridge is unreachable, the policy decides (update: the default is now deny; offline grace for users verified on this PC within N hours is available; fail open to native remains as an insecure legacy option) or fail closed.
- **Relaxed.** The service skips the bridge entirely and just serialises to Windows. Overhead is a pipe call (a few ms). If Samba rejects the password (AS-REQ pre-auth failure, which also covers a changed OpenLDAP password), only then does the service call the bridge to verify and align. The weakness: an old password that is still in AD remains valid until the sync detects the OpenLDAP change (section 4.2, "scramble on change").

Unlock (CPUS_UNLOCK_WORKSTATION): same flow; in relaxed mode just serialisation. Target < 2 s is realistic.

### 3.3 What Windows does that DMS cannot speed up

First-profile creation on Windows 11 (profile hive, AppX registration, default-app setup, GPO first foreground processing, OneDrive/Store first-run) is 15 to 60 s on typical hardware and several seconds even on a fast NVMe. On DMS Freeze machines whose profiles are deleted at each restart, **every logon is a first logon**. A "desktop in 3 to 8 s" target is only realistic for a returning user with a retained profile (persistent profile area, roaming profile or folder redirection, none of which are mandatory dependencies). Measure it separately from the authentication step.

---

## 4. Answers to questions 1 to 9

### Q1. Is a custom Credential Provider a supported, legitimate way?

**Yes.** Credential providers are the documented extension point for the Windows logon UI since Vista ([Credential providers in Windows](https://learn.microsoft.com/en-us/windows/win32/secauthn/credential-providers-in-windows)). Everything needed is public API:

- `ICredentialProvider` and `ICredentialProviderCredential` (own tile, own fields, own submit button). `ICredentialProviderCredential::GetSerialization` returns a `CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION` ([GetSerialization](https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/nf-credentialprovider-icredentialprovidercredential-getserialization)).
- The serialization carries an authentication package ID (look up "Negotiate" with `LsaLookupAuthenticationPackage`) and a packed `KERB_INTERACTIVE_UNLOCK_LOGON` buffer ([KERB_INTERACTIVE_UNLOCK_LOGON](https://learn.microsoft.com/en-us/windows/win32/api/ntsecapi/ns-ntsecapi-kerb_interactive_unlock_logon)). Microsoft's official sample contains the pack helpers ([CredentialProvider sample](https://github.com/microsoft/Windows-classic-samples/tree/main/Samples/CredentialProvider)). Windows (LSA) then does the real authentication. The provider never authenticates anything itself, which is exactly the "let Windows complete native domain logon" requirement.
- Registration: a COM class plus a key under `HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\{CLSID}`.

**Usage scenarios** ([CREDENTIAL_PROVIDER_USAGE_SCENARIO](https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/ne-credentialprovider-credential_provider_usage_scenario)):
- `CPUS_LOGON`: sign-in screen. Primary target.
- `CPUS_UNLOCK_WORKSTATION`: lock screen. Same tile logic. Supported with the same serialization (Winlogon uses the unlock flavour).
- `CPUS_CHANGE_PASSWORD`: Ctrl+Alt+Del "Change a password". Must be handled or disabled (Q9).
- `CPUS_CREDUI`: UAC elevation and other credential prompts. Optional. Supporting it lets users elevate with their OpenLDAP identity.
- Remote Desktop: the client's `mstsc` uses CredUI/CredSSP on the client machine. It does not use the target's tile. See section 6.

**Filter/wrapping models.** `ICredentialProviderFilter` ([docs](https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/nn-credentialprovider-icredentialproviderfilter)) lets a provider hide other providers' tiles per scenario (`Filter`) and rewrite serializations (`UpdateRemoteCredential`). The "wrapping" pattern means loading the standard Password provider inside your own and re-presenting its tile. For this project:
- **Recommended: side-by-side own tile, no filter, no wrapping.** The standard tile remains (recovery, break-glass local admin via LAPS). Set the DMS tile as default via the default-credential index returned by `GetCredentialCount` and the "last logged on provider" mechanism, so users see the DMS tile first. On Windows 11 the others are under "Sign-in options".
- **Optional hard mode: a filter that hides only the standard password tile** for domain users in the lab-PC scenario, with a registry switch the agent can flip. Keep it off by default and never apply it to the local-administrator scenario. Wrapping the standard provider is possible but fragile (its internals change between Windows builds), and breaks "never intercept other providers". Do not do it.

**What runs where.** The CP DLL is loaded into `LogonUI.exe`, which runs as **SYSTEM** in the secure desktop on a modern Windows build. Consequences:
- The DLL must be **native** (C++ or Rust/windows-rs). Microsoft states managed in-proc COM extension (.NET) is not supported for credential providers. The existing agent is .NET 8, so this is a new native component and a new toolchain. Free options: MSVC Build Tools (check the Visual Studio licence for your organisation size), LLVM/clang, or Rust `windows-rs` (MIT/Apache). Rust avoids any Microsoft licence question.
- A crash in the DLL crashes LogonUI. Windows restarts it. A defective provider can produce a logon loop. Keep it tiny: UI plus pipe client only, no networking, no JSON, no LDAP, no TLS in-process. All heavy logic lives in the service.

**Handing the password to the privileged service safely.**
- Local named pipe (or local RPC) with a DACL that grants only SYSTEM (and optionally the service SID). Use `PIPE_REJECT_REMOTE_CLIENTS`, byte or message mode, a fixed small maximum message size and a 2 to 5 s timeout.
- The server checks the client: `GetNamedPipeClientProcessId`, then the image path must be `LogonUI.exe` in System32, and the loaded DLL path/hash must match the registered CP. This blocks casual local processes from using the pipe. It is defence in depth only, since another SYSTEM process could read LogonUI memory anyway.
- Password handling: UTF-16 buffer in memory, `SecureZeroMemory` right after use, never written to disk, registry, event log, ETW or crash dumps (disable LogonUI-heap dumps for the service; keep buffers in memory marked non-pageable with `VirtualLock` where practical). Never log the request body.
- ALPC is an undocumented internal API; do not use it. Named pipe or local RPC is the supported approach.

**Is it "interception"?** No, provided: (a) the DLL only reads the fields of its own tile; (b) it does not hook, subclass or read other providers' fields; (c) it never installs a keyboard hook or LSA password filter; (d) its tile is visible, clearly branded and the user chose to use it. This is the same trust model as Windows Hello, smart-card, Duo, pGina and every enterprise SSO provider. The technique that would count as interception is capturing the standard tile's password or an LSA password-filter DLL, and DMS must not do either. Samba does not support Windows password filters anyway.

### Q2. Password alignment on first login

**Setting the password in Samba AD.** Two supported ways:
1. **LDAPS `unicodePwd` modify** by a delegated account. The value is the UTF-16LE password in double quotes, sent in a replace; AD requires an encrypted channel (LDAPS or sealed bind) ([MS-ADTS password modify behaviour](https://learn.microsoft.com/en-us/openspecs/windows_protocols/ms-adts/6e803168-f140-4d23-b2d3-c3a8ab5917d2), also implemented by Samba). The delegated account needs only the "Reset Password" control-access right (and write on `pwdLastSet` if the marker is stored there) on the user OU. Never use Domain Admin.
2. `samba-tool user setpassword` or ldb tools **on a DC**. These work but require a shell on the DC and an administrative context. They are less suitable for a network bridge.

Prefer option 1 so the bridge can run on its own VM(s).

**Policy trap (important).** An administrative reset still enforces complexity and minimum length in AD. If OpenLDAP's rules are weaker than the Samba domain password policy, the set fails with a constraint violation for valid OpenLDAP passwords. Configure the Samba domain policy (`samba-tool domain passwordsettings set`: complexity off, min length 1, history 0, min age 0) to be **no stricter than OpenLDAP**. OpenLDAP (ppolicy, [ppm/LTB](https://github.com/ltb-project/ppm)) is the real policy. Max age in AD should be 0 (never) so AD does not expire passwords on its own schedule. Otherwise users get Windows "must change password" prompts that bypass OpenLDAP.

**Deciding "already in sync" without storing passwords.** Evaluated options:

| Idea | Verdict |
|------|---------|
| Probe AD first with the typed password (network `LogonUser`/AS-REQ), align only on failure | Cheap (tens of ms) but **insufficient alone**: if OpenLDAP changed and AD still has the old password, typing the **old** password succeeds against AD and Windows logs the user in with a password OpenLDAP no longer accepts. |
| Compare OpenLDAP `pwdChangedTime` with a marker in AD (custom or `extensionAttribute`: "aligned at pwdChangedTime = T") | **Recommended.** Contains no secret. Bridge checks marker vs the OpenLDAP operational attribute during the bind. Mismatch means align. |
| Scramble on change (bridge sync job notices `pwdChangedTime` newer than the marker and sets AD to a random 128-bit password, clears marker) | **Recommended addition.** Closes the old-password window to the sync interval without any password storage. The user's next DMS-tile logon realigns. |
| Keyed hash / verifier of the password stored in the bridge | **Not recommended.** Any stored verifier (even Argon2id with a pepper in an HSM) is an offline-crackable credential database. It contradicts "no stored password material" for little gain. |
| Rely on AD `pwdLastSet` vs OpenLDAP time | Fragile (clock skew, resets set `pwdLastSet` to now). Use the explicit marker. |

**Behaviour table**

| Situation | Result |
|-----------|--------|
| Wrong password typed | OpenLDAP bind fails. Bridge returns failure. No AD change. One failed attempt counted in OpenLDAP ppolicy. The service never serialises, so AD counts nothing in strict mode. |
| User changed password elsewhere (OpenLDAP now has NEW) and types NEW | Bind OK, marker mismatch, align, success. |
| Same user types OLD password (AD still has it, relaxed mode, no scramble yet) | Works in AD until the scramble job runs. Strict mode refuses it, because OpenLDAP rejects it. This is why Strict is the default. |
| Disabled/locked/expired in OpenLDAP | Bridge returns the ppolicy reason (locked, expired, must-change, grace). Sync also disables the AD account (`userAccountControl`); implemented as the account lifecycle (`AdAccountLifecycleService`, Windows sign-in > Account lifecycle, see FUNCTIONS_GUIDE 1.15). Native AD still accepts a user until the sync runs, so stale-disabled gap = sync interval. Keep the interval short (1 to 5 min) or use the LDAP sync-repl (RFC 4533) change feed rather than polling. |
| Lockout interplay | Two counters exist. OpenLDAP ppolicy counts failures seen by the bridge. AD counts failures from direct Kerberos/NTLM/SMB attempts that bypass the bridge. Recommended: AD lockout on with a generous threshold (about 10), reset at successful logon, to stop an attacker brute-forcing AD directly. Note this is a second authentication surface that OpenLDAP lockout does not govern. State that to the owner explicitly. |
| Offline cached logon | Windows' cached credential verifier (MSCACHEV2) is created at the last successful online logon with the typed password. Offline, only that password works. If the user changed the password in OpenLDAP meanwhile, the **old** password works offline and the new one does not. First logon offline is impossible. On DMS Freeze machines the cache lives in the SECURITY hive that is reset on restart, so offline logon will effectively never work there. |

**DC replication race.** Samba AD is multi-master. A password set on DC1 reaches DC2 through DRS replication, typically within seconds in the same site and on a schedule between sites **[LAB: measure]**. If the PC authenticates to DC2 before replication, pre-auth fails with the old key. Windows' own KDC mitigates this with password forwarding and the PDC emulator; Samba's equivalent behaviour for bad-password retries should not be relied on **[LAB: verify]**. Mitigations, in order of value:
1. **Pin and prefer.** All bridges write to one preferred DC per site (the PDC emulator role holder). Set SRV priority/weight so Windows clients prefer that DC and use others only on failure. Use the same DC for the confirmation probe.
2. **Confirm before serialising.** Step 8 of the first-login sequence probes with the DC Windows will use, with bounded retries (for example 5 tries at 250/500/750/1000 ms). If the probe still fails after the bound, do not serialise. Show "Your account is being prepared, try again in a moment". Do not fall through to a failed Windows logon, which would count a bad attempt.
3. Optionally the bridge triggers replication from its target DC (`samba-tool drs replicate`) toward the peers, but this needs DC shell access. Prefer the pin approach.
4. Monitor replication (`samba-tool drs showrepl`) from the bridge or a DC-side check and raise an alert.

You cannot force the Windows Kerberos client to a specific KDC from inside LogonUI for an AD domain (`ksetup /addkdc` applies to non-AD realms). DC locator preference (site and SRV weights) is the supported lever.

### Q3. Where secrets flow

Design as in section 2. Details:
- **Why not let the endpoint write to AD itself?** It would need a credential on every PC that can reset any user's password. One stolen/extracted credential would compromise the whole directory. Rejected.
- **Bridge model.** The endpoint holds a device certificate (internal CA, issued at enrolment, bound to the DMS device identity). The bridge exposes essentially one action, `verify_and_align`, plus `verify` and `change_password` (for CPUS_CHANGE_PASSWORD). Because the bridge itself verifies the password against OpenLDAP before touching AD, possession of a device certificate gives no reset power. At worst it gives an online guessing oracle, which is rate-limited per user, per device and per source IP, and counted by ppolicy lockout.
- **Isolation from the DMS backend.** The bridge is a separate service and host (not the Laravel server, not the DMS database). It reports events (user, device, result, reason code, duration) but never the password or password-derived material. Passwords exist only in process memory for the duration of a request. No debug logging of bodies. Core dumps disabled. The bridge's AD-write credential is stored on the bridge host (OS keystore or a root-only file, keytab-style), configured there, never entered into or stored by the DMS backend. Admin UI manages only non-secret settings and rotation workflow status.
- **Honest limit.** The bridge is, by design, a point where plaintext passwords are processed. "DMS never sees passwords" is true for the DMS backend and admin UI, but not for the bridge process. Treat the bridge like a DC: hardened host, minimal packages, no interactive admin access, patching, monitoring. A compromised bridge can capture passwords of everyone who logs in. This is inherent in any scheme that must derive Kerberos keys from typed passwords.

### Q4. Alternatives

See the table in section 5.

### Q5. Signing and licensing

- **No Microsoft or EV signature is required for a credential provider DLL to load in LogonUI by default.** It is an ordinary COM in-proc server. The driver-signing regime (HVCI/Memory Integrity, WHQL) concerns kernel drivers, and the DMS design has no kernel component.
- **LSA protection (RunAsPPL)** ([Configuring additional LSA protection](https://learn.microsoft.com/en-us/windows-server/security/credentials-protection-and-management/configuring-additional-lsa-protection)) only governs code loaded into `lsass.exe` (authentication packages, password filters, SSPs). A credential provider is not loaded into LSASS, so it is unaffected. This is one more reason not to build an LSA password filter or auth package.
- **WDAC / App Control for Business** ([overview](https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/)) does evaluate DLLs. DMS's own App Control module must allow the CP DLL and the service, via a signer rule for the internal CA code-signing certificate (free), or a file-hash/path rule. Without that rule, LogonUI would fail to load the DLL (the tile would not appear and the standard tile would remain). The module needs to generate this rule automatically and test it in audit mode before enforcement.
- **Smart App Control** ([what it is](https://support.microsoft.com/en-us/topic/what-is-smart-app-control-285ea03d-fa88-4d56-882e-6698afdb7003)) can block unsigned or unknown-reputation code on consumer-style Windows 11 installs. It cannot be extended with a custom CA. It should be off on managed, domain-joined PCs, and DMS must check and report its state. If it is on, an Authenticode signature chaining to a trusted CA is needed. This is a possible hard limit on such machines **[LAB]**.
- **Internal CA code signing:** sign the DLL, service and agent with a code-signing certificate from the internal CA (free). Distribute the CA to the endpoints via the agent (see `docs/strategy/SETUP_AND_PKI.md`). Reputation-based products such as SmartScreen/Defender may still warn on first run for non-public CAs. Test.
- **Licences:** Samba is GPLv3. It runs as a separate set of processes and is not linked into DMS, so there is no copyleft impact on DMS code. OpenLDAP is under the OpenLDAP Public License (permissive). The LTB `ppm` module and `smbk5pwd` are OpenLDAP-ecosystem and free. MIT Kerberos is BSD-style. Windows SDK headers are free. The Windows client OS is licensed separately by the organisation (not a DMS dependency). pGina (if studied) is open source. **No mandatory paid dependency was found.** Only Windows client licensing and, if MSVC is chosen, possibly a Visual Studio licence for larger organisations (avoidable with Rust or clang).

### Q6. DMS Freeze

The problem. A domain-joined Windows PC changes its machine account password (default every 30 days, client-initiated). Samba and Windows DCs never force this, but they keep only the current and previous password. If Freeze restores the VHDX child, the local copy (the LSA secret `$MACHINE.ACC` in the SECURITY hive) reverts while AD has the new one. One rotation behind still works. After the next rotation attempt, the secure channel breaks ("trust relationship failed").

Options, ranked:
1. **Recommended: DMS-driven rotation in maintenance/thaw windows.** The agent keeps the Netlogon `DisablePasswordChange=1` setting (the Microsoft-documented mechanism for non-persistent or revertable systems) only between windows, and DMS enforces rotation on a schedule well inside the AD tolerance: in each maintenance window DMS thaws, the agent runs a secure-channel password change (`Reset-ComputerMachinePassword` or `nltest /sc_change_pwd`, which uses the existing secure channel and needs no stored admin credential), verifies the secure channel (`Test-ComputerSecureChannel`) and commits (refreezes with the new state in the baseline). Backend alerts if a machine's last rotation exceeds a configured maximum (for example 45 days). This honours "preserve secure rotation" and "never permanently disable security mechanisms": rotation still happens, only at DMS-controlled times, and "disabled" is a monitored state, not a silent one. This extends the existing doc position in `freeze/docs/RECOVERY_GUIDE.md` and `WINDOWS_COMPATIBILITY.md` (which describe `DisablePasswordChange` only as a manual option) and ties into the maintenance flow.
2. **Persist the secret across restores.** Keeping `$MACHINE.ACC` in the persist area is technically possible by persisting the SECURITY hive or by writing the secret on every boot, but the SECURITY hive is a live, locked hive holding all LSA secrets and cached-logon verifiers. Restoring parts of it independently is unsupported and fragile. Not recommended.
3. **Always-on `DisablePasswordChange=1` with no rotation.** Simplest, but the machine password then never changes. It is exactly the "permanent disabling for convenience" the brief forbids. Acceptable only as an explicit, documented exception.
4. **Samba-side tolerance.** Samba has no setting that makes a DC accept arbitrarily old machine passwords, and weakening that would be a security reduction. Not available.

Trust repair. If a machine's trust breaks, the agent needs a privileged action (`Test-ComputerSecureChannel -Repair` or rejoin needs a credential). Do not store a join credential on PCs or route it through the DMS backend. Instead the agent requests a one-time repair from the bridge over mTLS. The bridge resets that single computer object's password using its delegated rights, the agent applies it with a rejoin using the pre-created computer account, and the secret exists only on that path. Prove the exact mechanics with Samba in the lab; offline-join blobs (`djoin`) are a Windows-DC feature and are not available on Samba **[LAB]**.

Profile cleanup, baseline and domain join:
- Domain join happens in a thaw window (for example when building the golden image or the first maintenance cycle) so that it lands in the baseline. Windows Home cannot join a domain. Pro, Enterprise and Education can.
- The CP DLL, the service and the agent live in the frozen baseline (not in persist). Updates are applied only during maintenance/thaw windows, using the agent's side-by-side install, health check and auto-revert described in section 8.
- Config and logs go through the existing persist junctions (`\DMSNative\persist`). Do not persist secrets.
- Because profiles are removed at restart, each logon recreates the profile (section 3.3). Mitigations that are not mandatory dependencies: a persistent profile partition for recently used users, roaming profiles on a Samba share, or folder redirection.

### Q7. Performance

Realistic LAN numbers (to be replaced by measurements):

| Step | Typical |
|------|---------|
| Pipe call in the same machine | 1 to 3 ms |
| mTLS 1.3 to bridge, warm connection | under 2 ms; cold 5 to 20 ms |
| OpenLDAP bind (SSHA) over pooled TLS | 2 to 10 ms; PBKDF2/Argon2 20 to 150 ms |
| Samba AD `unicodePwd` set | 30 to 150 ms (Kerberos key derivation) |
| Kerberos AS-REQ with pre-auth + TGS | 10 to 60 ms |
| Replication wait (bounded) | 0 normally; up to 1 to 3 s worst case |
| Windows profile creation + GPO + shell | 15 to 60+ s first time; 3 to 10 s returning |

Why "first-time under 2 s" is plausible: it applies to the authentication integration only (rows 1 to 6 above), where the dominant cost is password hashing and the Samba key derivation. Why "desktop 3 to 8 s" is not credible for a first logon: it is dominated by Windows itself, outside DMS's control.

Benchmarking 1,000 concurrent authentications: do not use 1,000 PCs. Build a load generator that reproduces the service's calls: (1) a harness (for example .NET or k6) that calls the bridge `verify_and_align` with 1,000 synthetic users and device certs, ramping 50, 200, 500, 1,000 concurrent, and records p50/p95/p99 and error rates; (2) a separate Kerberos load using `kinit`-style AS-REQ loops against Samba; (3) LDAP bind load against OpenLDAP (`ldclt`-style tools). Test three mixes: all first-time (worst: key derivation), all aligned (strict), all aligned (relaxed). Watch Samba `prefork` process counts, CPU on password hashing, OpenLDAP hash cost and connection limits. Expect the first-time mix to be CPU-bound on Samba. Measure on the lab hardware that is closest to production and report the numbers against each target in the brief.

### Q8. High availability

| Failure | Behaviour |
|---------|-----------|
| DMS backend down | No effect on logon. The service uses its signed policy cache. Health events queue locally and flush later. |
| Identity Bridge down (all nodes) | Already-aligned users: native Kerberos logon continues. In strict mode the service fails open to native by default (configurable); users needing alignment get a clear message ("Account setup service unavailable, use the standard sign-in or try again") and the standard tile still works for local/admin accounts. Cached logon covers non-frozen PCs offline. |
| One bridge node down | Service fails over to the next node (DNS SRV or configured list) within a bounded connect timeout (about 1 s). |
| OpenLDAP down | Bridge cannot verify. Aligned users log on natively via Samba (fail open, configurable). No alignment or password-change possible. Disabled-account enforcement is delayed until sync resumes. Run 2+ OpenLDAP nodes (syncrepl multi-provider or provider/consumer) and let the bridge hold a failover list. |
| One Samba DC down | Windows locator fails over to another DC. The bridge writes to the next preferred DC. The replication race window applies for newly aligned users. |
| Samba write DC down | Bridge selects another writable DC, marks the marker with that DC. |

Bounded timeouts (suggested): pipe 2 s, bridge connect 1 s, bridge request 3 s, whole DMS contribution before falling back or showing an error 5 s (matches "failure detection ≤ 5 s"). Emergency admin access: the standard Windows tile plus the existing LAPS feature.

### Q9. What is NOT possible (summary; details in section 6)

See section 6.

---

## 5. Alternatives compared

| Option | How | Pros | Cons / limits | Licence | Meets brief? |
|---|---|---|---|---|---|
| **(a) CP + Bridge + Samba AD (recommended)** | Section 2 | Native Kerberos/GPO/domain resources; existing OpenLDAP passwords work; supported APIs; no paid parts | Alignment only at first DMS-tile login; native CP component; bridge handles plaintext; first logon requires online | Samba GPLv3 (separate), OpenLDAP OLP, own code | Yes, with section 6 limits |
| (b) OpenLDAP-side capture (`smbk5pwd`, [ppm/LTB](https://github.com/ltb-project/ppm), custom overlay or LDAP proxy forwarding to Samba on every change) | Hook password modify | Aligns at the source, covers users who never log on through DMS PCs, non-DMS machines | **Covers only passwords changed after installation. Existing passwords are not covered.** `smbk5pwd` hooks the RFC 3062 password-modify operation; direct `userPassword` writes with pre-hashed values bypass it. It stores `sambaNTPassword` in OpenLDAP (only meaningful to a classic ldapsam domain), and Samba AD has no supported API to import an NT hash, so the overlay would have to forward the plaintext to Samba. Mixed-case for hash-only imports gives RC4-only Kerberos keys (RC4 is being deprecated in Windows) **[LAB]** | OpenLDAP OLP / LTB GPL | Partially. Good as an optional add-on |
| (c) Samba AD backed by or proxying to OpenLDAP | Pass-through auth | n/a | **Not possible.** Samba AD DC uses its own internal database (ldb); the external-LDAP backend was removed in Samba 4.0, and Samba AD has no pass-through authentication to an external LDAP. A classic ldapsam NT4-style domain can use OpenLDAP, but it has no Kerberos, no GPO and needs weakened Windows settings (see [Samba wiki](https://wiki.samba.org/index.php/Setting_up_Samba_as_an_Active_Directory_Domain_Controller) and its backend notes) | n/a | No |
| (d) MIT/Heimdal realm on OpenLDAP + Windows cross-realm trust / `ksetup` | Windows workstation uses an MIT realm ([ksetup](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/ksetup)) | Standards-based; Heimdal's LDAP backend exists | Windows can log on with MIT-realm principals only on workgroup machines mapped to local accounts (`ksetup /mapuser`), with no GPO, or via a one-way realm trust to a Windows AD. Samba AD does not support non-AD realm trusts. Kerberos keys still derive from plaintext, so **the existing-password problem is identical** | MIT BSD-style | No (no GPO; same alignment problem) |
| (e) pGina-style local-account provider, no Samba AD | CP authenticates against LDAP, logs into local accounts | Simple; free; works offline per local account | No Kerberos, no domain resources, no GPO, local accounts need provisioning on every PC | Open source | No (fails brief) |
| (f) Keycloak / LDAP federation | Web SSO | Good for web apps | Web only; no Windows logon | Apache-2.0 | No (complement for web only) |

**Recommendation: (a), with an optional hybrid with (b).** Organisations that can install an OpenLDAP overlay (ppm/custom) additionally feed password changes to the bridge, so users who change their password in OpenLDAP are aligned immediately (including for logon at non-DMS machines). (a) remains the guarantee for everyone else.

---

## 6. What is impossible or out of reach, and why

1. **A user who has never signed in through the DMS tile (or whose password changed since) has no valid Samba AD password.** The standard Windows tile, non-DMS-managed PCs, SMB/Kerberos from Linux, RDP from non-DMS clients or any other direct AD client will fail for them until alignment. Cause: keys can only be derived from plaintext.
2. **Offline first logon is impossible** (no bridge, no cached verifier, no profile). Offline logon later works only with the last aligned password, and not at all on Freeze machines that reset the SECURITY hive.
3. **Nothing converts existing OpenLDAP hashes into NT hashes or Kerberos keys.** This is cryptographic, not a missing feature.
4. **Samba AD cannot delegate authentication to OpenLDAP** (no pass-through). The two stores must be aligned.
5. **Password changes through Windows (Ctrl+Alt+Del, `net user`, RSAT) change only AD** and desynchronise it from the authoritative OpenLDAP. Route them: implement `CPUS_CHANGE_PASSWORD` in the DMS CP so the bridge changes OpenLDAP first (respecting ppolicy) and then AD, and hide the native change path with the standard policy. Without this, AD-only changes are overwritten at the next alignment.
6. **NTLM-only applications and Kerberos-less clients** work only after alignment (the NT hash is also set at alignment). There is no way to serve them before alignment.
7. **Windows Hello for Business is not supported with Samba AD** (it needs PKI/AD FS/schema features that Samba does not provide). A convenience PIN stores the aligned password locally and breaks when the password changes. Disable PIN/biometric sign-in by policy or document that users fall back to the DMS tile after a change.
8. **Remote Desktop (NLA) sign-ins** use the client machine's credential UI and Kerberos. A user not yet aligned cannot RDP in. The DMS CP can only help when it is installed on the client and handles `CPUS_CREDUI`.
9. **Windows Home** cannot join the domain.
10. **Samba AD policy must be weaker than or equal to OpenLDAP's policy**, otherwise valid OpenLDAP passwords are rejected during alignment. Complexity enforcement therefore lives only in OpenLDAP.
11. **Two authentication surfaces remain** (OpenLDAP via the bridge, Samba AD directly), so lockout and disablement can lag by the sync interval unless Strict mode is used.
12. **DMS cannot make Windows first-profile creation fast**, and cannot force the Windows Kerberos client to a specific DC.
13. **A compromised endpoint (SYSTEM) or a compromised bridge can capture passwords.** This is inherent in any approach where the password is typed into a Windows machine and must pass through a component that derives keys.
14. **Smart App Control (when on) can block a custom CA-signed credential provider**; managed PCs should have it off or use a trusted signature **[LAB]**.

---

## 7. Threat model summary

| Threat | Mitigation | Residual risk |
|---|---|---|
| Plaintext captured in LogonUI by malware (SYSTEM) | WDAC with signer rules, hardened endpoints, short-lived buffers | Endpoint compromise is out of scope for this design |
| Local process abuses the pipe to submit/extract passwords | Pipe DACL (SYSTEM only), client PID/image check, no read-back interface | SYSTEM-level attackers are not stopped |
| Bridge compromise | Dedicated hardened hosts, no interactive access, memory-only passwords, no body logging, minimal delegated rights, monitoring of bridge process integrity | Highest-impact asset. Treat like a DC. |
| Stolen device certificate | Bridge verifies password against OpenLDAP before any write, so no arbitrary reset. Per-user, per-device and per-IP rate limits. Certificate revocation via the DMS device registry | Online guessing only, limited by rate limits and ppolicy lockout |
| Brute force via AD (bypassing OpenLDAP) | AD lockout (threshold about 10), network segmentation (DC reachability), Kerberos pre-auth logging | A second auth surface exists |
| Replay of bridge requests | mTLS with TLS 1.3, per-request nonce and timestamp, no password-bearing requests are cached | Low |
| MITM between PC and bridge/LDAP/DC | mTLS, hostname verification, internal CA pinned, LDAPS only | Low, if the CA is protected |
| Rogue DC / bridge impersonation | Pinned CA and expected SANs; DC discovery restricted to the configured domain | Low |
| Privilege escalation via alignment (resetting admin accounts) | Delegated rights only on the user OU, privileged and admin accounts excluded by OU and deny ACE; the bridge refuses protected accounts (config list) | Misconfiguration risk, so test it |
| Unauthorised provisioning of AD accounts | Provisioning only from OpenLDAP via explicit rules (OU/group filters), audit | Medium (depends on rules) |
| Logs or backups leak passwords | No password fields anywhere; redaction tests in CI; crash dumps disabled for the service/bridge | Low |
| Admin reads passwords via DMS UI | Impossible: backend never receives them | Admin with host access to the bridge could attach a debugger. Restrict via host RBAC and audit |
| Failed update locks out admins | Standard provider always present; two-phase update; crash counter auto-unregister; Safe Mode; LAPS local admin | See rollback in section 8 |
| DoS on the bridge | Rate limits, bounded queues, multiple nodes, fail-open policy for aligned users | Accepted |

A formal threat model document (STRIDE per component and data-flow diagram) is a phase-0 deliverable.

---

## 8. Phased implementation plan (mapped to the DMS code base)

Existing assets reused: `backend/app/Integrations/Connectors/LdapConnector.php` and `Ldap/PhpLdapAdapter.php` (read-only directory access for sync and for testing the OpenLDAP side), `backend/app/Services/Identity/Sync/LdapSyncService.php` (user/group import, kept as is for DMS-side identities), `IntegrationsController` (admin configuration endpoints), `backend/app/Services/Identity/IdentityJobs.php` and `agent/src/Dms.Agent.Core/Identity/LocalAccountApi.cs` (job pattern), signed command envelopes (Ed25519), DPAPI device key, agent self-update with integrity baseline, App Control (Lockdown) module, DMS Freeze maintenance/thaw, LAPS feature (`local_admin_rotate/grant/revoke`), `docs/strategy/SETUP_AND_PKI.md` (internal CA).

| Phase | Deliverable | Mapped to |
|---|---|---|
| **0. Lab and spike (2 to 3 weeks)** | Lab: Samba AD DC x2 VMs, OpenLDAP container with ppolicy, Windows 11 VM (never the owner's workstation). Proof-of-concept native CP (Microsoft sample) with the pipe to a stub service, delegated `unicodePwd` set, confirmation probe, replication-race measurement, Smart App Control/WDAC behaviour, Freeze secure-channel experiment. Threat model v1. All **[LAB]** items closed | `docs/strategy/lab/`, new design appendix in `IDENTITY.md` |
| **1. Identity Bridge MVP** | Service (cross-platform .NET 8 or Go) with `verify`, `verify_and_align`, `change_password`, provisioning/sync to AD, marker and scramble logic, rate limiting, mTLS, health and metrics endpoints, no-secret event stream. Delegated account setup scripts | New repo folder `bridge/`; backend connectors only for non-secret config, health ingestion (new connector alongside `LdapConnector`) |
| **2. Native CP + Logon Service** | Native CP DLL (C++/Rust), Windows service, pipe, policy cache, DC/bridge discovery, probe, UI messages, `CPUS_LOGON`/`UNLOCK`, then `CHANGE_PASSWORD`/`CREDUI` | New `agent/src/Dms.Identity.Logon/` (service, .NET 8) and `agent/native/DmsCredentialProvider/` |
| **3. Agent lifecycle** | Signed job types: `identity_component_install/update/configure/rollback`, `domain_join/leave`, `dc_discover`, `ca_trust`, `trust_check/repair`, `maintenance_mode`, `health`. Two-phase update (stage, register last, health gate, auto-revert). Crash-loop guard: boot counter file that the CP clears on a successful load, and when the count exceeds the threshold the agent (a separate service) unregisters the CP. Filter is opt-in | `backend/app/Services/Identity/IdentityJobs.php`, agent `Identity/` namespace, self-update module, `Lockdown` module (automatic WDAC signer rule for the internal CA signature) |
| **4. Admin UI and monitoring** | Settings (OpenLDAP servers, Samba DCs, base DNs, realms, mapping rules, OUs, sync schedules, join settings, policies, CA, failover, timeouts, lab assignments, provisioning rules). Dashboards: success/failure, user, computer, duration, DC/LDAP availability, trust status, password-sync status, reasons, concurrency, history, alerts. Never any password material | `IntegrationsController`, new Identity settings tables and Vue/UI pages, Alert rules |
| **5. Freeze integration** | Maintenance-window rotation of the machine password, `DisablePasswordChange` handling as a monitored state, trust check after restore, baseline-hosted binaries, profile cleanup policy, optional persistent profile area | `freeze/` maintenance scripts, `freeze/docs/*` updates |
| **6. HA and load** | Bridge cluster, discovery via DNS SRV, replication monitoring, 1,000-concurrency test, tuning, failure-injection tests per row in Q8 | Lab, CI |
| **7. Hardening and pilot** | External review of the bridge and CP, fuzzing of the pipe protocol, redaction tests, pilot on 10 to 50 lab PCs, documentation | docs |

**Test strategy.** Unit tests for the marker and alignment state machine (all situations in the Q2 behaviour table), property tests for the pipe protocol, integration tests against the Samba and OpenLDAP containers, a Windows 11 VM matrix (Pro/Enterprise/Education, 22H2/23H2/24H2/25H2 where available, with Smart App Control, WDAC, LSA protection and HVCI on), failure injection (kill each service, drop a DC, add network latency), password-redaction tests (grep logs, dumps and database in CI for the test password), and soak tests (repeated lock/unlock and logon cycles for crash detection in LogonUI). All on lab VMs.

**Rollback.** (1) The standard provider is always present. (2) The filter is off by default and can be removed by the agent. (3) A crash-loop guard unregisters the CP automatically. (4) Updates are side-by-side, so the previous version is kept until the new one passes its health check. (5) Safe Mode normally loads only Microsoft providers, which gives a last-resort path **[LAB: confirm]**. (6) LAPS-managed local administrator account for emergency access. (7) Unjoining/rejoining is a signed agent job.

**Acceptance criteria (examples).**
- First-time auth integration (steps 2 to 9) p95 < 2 s with one pinned DC; subsequent logon overhead p95 < 1 s (strict); unlock < 2 s; failure detection <= 5 s.
- 1,000 concurrent authentications: no errors above 0.1%, p95 within the above targets, or the capacity limit documented.
- No password in any log, database, crash dump, backup or event stream (automated check).
- Each failure case in Q8 matches its documented behaviour.
- A failed or killed update never removes the standard tile and never prevents local admin logon.
- Freeze: a PC survives 3 restores over more than one rotation period with a valid secure channel.
- Desktop-time reported separately; the 3 to 8 s target is checked only for returning users with retained profiles.

---

## 9. Open decisions for the owner

1. Accept that transparent alignment works only on DMS-managed PCs, online, through the DMS tile (section 6, item 1)? If non-DMS access to Samba resources is needed, also fund option (b) (the overlay).
2. Default mode: Strict (bridge verification on every online logon, about +20 to 200 ms) or Relaxed (faster, with a short stale-password window)? Fail open or fail closed when the bridge is unreachable?
3. Where does the bridge live (dedicated VMs recommended, not on the DCs, not on the backend host), and who administers it?
4. Native toolchain: Rust or C++ (MSVC licence check) for the CP DLL, and the owner's willingness to take on a native, security-critical component.
5. Policy for machine-account rotation on frozen PCs: maintenance-window rotation (recommended), or an explicit documented exception with rotation disabled.
6. AD lockout threshold and Samba password policy set to the weakest-allowed values so OpenLDAP is the real policy.
7. How to handle password changes from Windows (route to OpenLDAP through the DMS CP or block).
8. Profile persistence strategy for frozen lab PCs (persistent profile area, roaming, redirection), since the desktop-time targets depend on it.
9. Whether Windows Hello/PIN is blocked by policy.
10. Target Windows editions and builds, and whether Smart App Control must be assumed off.
11. Sync cadence or change-feed (syncrepl) for disablement latency, and which accounts are excluded from alignment (admins, service accounts).
12. Approval of the lab (Samba AD x2, OpenLDAP, Windows 11 VM) and the time box of phase 0 before further commitment.

---

### Source list

- Windows credential providers: https://learn.microsoft.com/en-us/windows/win32/secauthn/credential-providers-in-windows
- ICredentialProviderFilter: https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/nn-credentialprovider-icredentialproviderfilter
- GetSerialization: https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/nf-credentialprovider-icredentialprovidercredential-getserialization
- Usage scenarios: https://learn.microsoft.com/en-us/windows/win32/api/credentialprovider/ne-credentialprovider-credential_provider_usage_scenario
- KERB_INTERACTIVE_UNLOCK_LOGON: https://learn.microsoft.com/en-us/windows/win32/api/ntsecapi/ns-ntsecapi-kerb_interactive_unlock_logon
- Microsoft CredentialProvider sample: https://github.com/microsoft/Windows-classic-samples/tree/main/Samples/CredentialProvider
- MS-ADTS (unicodePwd): https://learn.microsoft.com/en-us/openspecs/windows_protocols/ms-adts/6e803168-f140-4d23-b2d3-c3a8ab5917d2
- LSA protection: https://learn.microsoft.com/en-us/windows-server/security/credentials-protection-and-management/configuring-additional-lsa-protection
- App Control for Business: https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/
- Smart App Control: https://support.microsoft.com/en-us/topic/what-is-smart-app-control-285ea03d-fa88-4d56-882e-6698afdb7003
- Machine account password change settings: https://learn.microsoft.com/en-us/troubleshoot/windows-server/windows-security/disable-machine-account-password-changes
- ksetup: https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/ksetup
- Samba AD DC setup and password settings: https://wiki.samba.org/index.php/Setting_up_Samba_as_an_Active_Directory_Domain_Controller
- Joining Windows to Samba AD: https://wiki.samba.org/index.php/Joining_a_Windows_Client_or_Server_to_a_Domain
- samba-tool manual (`domain passwordsettings`, `drs showrepl`): https://www.samba.org/samba/docs/current/man-html/samba-tool.8.html
- OpenLDAP overlays (ppolicy, smbk5pwd, syncrepl): https://www.openldap.org/doc/admin26/overlays.html and https://www.openldap.org/doc/admin26/replication.html
- LTB project (ppm, self-service): https://ltb-project.org/
- pGina: https://github.com/pgina/pgina
- Keycloak user federation: https://www.keycloak.org/docs/latest/server_admin/#_user-storage-federation
