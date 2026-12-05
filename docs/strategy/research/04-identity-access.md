# 04 - Identity and Access Architecture Research

Date: 2026-12-01. Scope: DMS (Laravel backend + Windows agent). Research only; no code changed. Not legal advice - every licence/CAL statement is flagged for legal review.

Legend: **[F-n]** = confirmed fact, source n in the Sources list. **[A]** = assumption/inference or weakly sourced. **[R]** = repo observation.

---

## 1. Summary

1. **Do not write an authentication protocol stack.** DMS should natively own the *directory model, RBAC, privileged-access workflow, LAPS-style local-admin rotation and audit*, and **federate** everything else (LDAP/AD bind and sync, OIDC/SAML login) to mature free software.
2. **Windows domain logon with org credentials and no Microsoft licences = Samba AD DC** (GPLv3, real domain join, Kerberos, GPO). It is the only free option that yields a real Windows domain. DMS should *automate and integrate* it as an **optional, separately installed component** (never linked into DMS code).
3. **Windows "Web sign-in" is not an answer**: it works only on Entra-joined / Entra-hybrid devices, "not supported for domain joined devices", needs Internet, no cached credentials [F-2]. FreeIPA is not a Windows domain (trust only) [A]. A custom credential provider is feasible (user-mode) but high-risk and needs a signing story.
4. **For standalone (non-domain) PCs** the agent-managed **local account sync + LAPS-style rotation** is the pragmatic zero-licence path. Honest UX: "same username, password pushed via DMS", not SSO. Recommended mainly for admin/break-glass accounts.
5. **IdP/SSO:** default = native DMS auth + built-in **OIDC/SAML/LDAP client connectors**. Recommended optional bundled IdP: **Keycloak (Apache-2.0)**; lightweight alternative **Kanidm (MPL-2.0)**; **LLDAP** for tiny LDAP-only sites. Avoid bundling **authentik** (Windows local device login, PAM, scheduled offboarding are paid Enterprise features [F-4]) and be careful with **Zitadel** (AGPL-3.0 [F-13]).
6. **Unavoidable costs:** Windows OS licences on endpoints (customer-owned); a code-signing certificate if you want SmartScreen/Smart App Control-friendly distribution (conflicts with "no purchased certs" - see Risks); Windows Server CALs only if customers use real Windows Server roles (Samba itself: no Windows Server licence, but see caveat in section 7).

---

## 2. Repo findings [R]

- `backend/app/Services/TotpService.php`: hand-rolled RFC 6238 TOTP (SHA1, 6 digits, 30 s, +-1 window), secret generator, otpauth URI. No replay protection (used-code cache), no WebAuthn. Secret stored with `Crypt::encryptString` in `users.mfa_secret` (migration `2026_02_25_170000_add_mfa_columns_to_users_table.php`).
- `Http/Controllers/Web/AdminAuthController.php`: local email+password (`Hash::check`), optional MFA gated by setting `auth.require_mfa`, session-based MFA step, `Auth::login`.
- RBAC: `Role`, `Permission` models, `RequirePermission` middleware, `User::hasPermission`, `super-admin` role, role `tenant_id` (multi-tenant via `ResolveTenantContext` + `BelongsToTenant` scope). Protection module has its own permission slugs and `ApprovalRequest` model (reusable for PAM approvals).
- `AuditLog` model exists. Laravel 11, PHP 8.2, Sanctum 4.
- **No LDAP, SAML, OIDC, Socialite or SCIM code found** (grep of app/config/routes/composer.json). Agent (C#) has job handlers but no dedicated local-account management handler was identified (not examined exhaustively).
- Gaps: no directory model for end users/OUs/user groups, no external IdP login, no WebAuthn/recovery codes, no JIT elevation, no secrets escrow.

---

## 3. Windows logon analysis

### 3.1 Option table

| Option | What Windows supports | Free? | Domain join / GPO / Kerberos | Offline logon | Verdict |
|---|---|---|---|---|---|
| **Samba AD DC** | Looks like a normal AD domain; default forest level 2008 R2, higher levels WIP and "not for production" [F-1] | Yes (GPLv3) | Join, Kerberos (bundled Heimdal; MIT KDC experimental), GPO supported but must be enabled in smb.conf [F-1] | Yes (Windows cached domain creds) | **Best for real org logon** |
| **Microsoft AD (customer-owned)** | Native | Customer pays | Yes | Yes | Integrate only |
| **Entra join + Web sign-in** | Entra-joined (Win11 22H2+) or hybrid (24H2+); not domain-joined; Internet required; no cached credentials [F-2] | Cloud dependency, Entra account | n/a | **No** | Reject (not org-independent) |
| **FreeIPA** | Linux/Unix realm; Windows interop is AD trust, Windows PCs do not join an IPA domain [A; FreeIPA page returned 404 during research] | Yes | No | n/a | Not a Windows logon solution |
| **Custom credential provider (pGINA-style)** | Third-party providers supported; user-mode COM (ICredentialProvider); providers gather/serialize credentials, local authority enforces; MS advises keeping a system provider as recovery path; wrapping system providers discouraged [F-3] | Own code | Logs into local/domain account | Only if built | Last resort |
| **Agent-synced local accounts + LAPS-style rotation** | Plain local accounts | Yes | No Kerberos/GPO | **Yes** | **Best for standalone PCs** |
| **authentik "Windows local device login"** | Listed under paid Enterprise tier [F-4] | No | - | - | Excluded by zero-paid rule |

### 3.2 Samba AD DC and GPLv3

- Facts [F-1]: AD backend is Samba's integrated LDAP only (OpenLDAP etc. unsupported as AD backend); DNS zone/realm cannot be renamed later (avoid `.local`); do not run file services on a DC; GPO enabled by config after provisioning.
- Windows 10 Pro/Enterprise/Education can join; Home cannot [F-5] (that page lists Windows 10 and does not mention Windows 11).
- Windows 11 works in practice but had Samba-specific Kerberos bugs (22H2, fixed by updating Samba/Heimdal) [F-6]. A third-party guide claims success with Samba 4.22 + Windows 11 24H2 [A, unverified].
- **Windows LAPS v2 vs Samba:** encrypted password backup needs the GKDI MS-RPC endpoint Samba lacks (Samba Bugzilla 16023); unencrypted backup reportedly works [F-6]. So DMS should implement its **own** rotation rather than rely on Windows LAPS + Samba.
- **GPLv3 implications [A - legal review required]:** obligations attach to *distributing* Samba (licence text, notices, source/offer). Running Samba as a **separate process** that DMS drives via `samba-tool`, LDAP, Kerberos, SMB/RPC is generally treated as arm's-length use and does not make DMS code GPL; **linking** Samba libraries or copying Samba code would. Lowest-risk model: DMS ships only documentation/automation scripts and the admin installs Samba from the distro (DMS does not redistribute it). Next: ship Samba as a separate package/container with licence and source offer. Samba DC needs a Linux/BSD host - an ops cost for Windows-only SMBs.

### 3.3 Custom credential provider: signing, SAC, WDAC

- It is a **user-mode COM DLL** loaded by LogonUI/Winlogon [F-3], not a kernel driver, so kernel-mode driver signing (WHQL/attestation) does not apply [A, inferred from architecture].
- **Smart App Control** (enforcement mode) blocks unknown/unsigned code unless recognised by Microsoft intelligence or signed by a CA in the Trusted Root Program [F-7]. An unsigned agent/DLL may be blocked on SAC devices. SAC is typically off on managed fleets that use App Control policies [A].
- **WDAC / App Control for Business** lets an organisation allow binaries by publisher, hash or its **own** signing certificate [A - page not retrieved]. So a private CA signature (no purchased cert) works for *managed* fleets only.
- Credential-provider bugs can block every logon; always leave the system password provider enabled [F-3].
- Conclusion: defer; prefer Samba AD or local-account sync.

### 3.4 Agent-managed local accounts ("LAPS-like") [A]

- Agent creates/enables/disables local users and groups from DMS state, sets passwords delivered over the existing device-authenticated channel, rotates the managed admin password after each use or on schedule, escrows it encrypted (per-device key / envelope encryption). Reveal requires permission + reason + approval + audit.
- Security: setting a user password requires the agent to receive the cleartext at set time. DMS must not store end-user passwords reversibly. For end users prefer domain/IdP; for admin/break-glass accounts use random per-device secrets.
- UX: offline works (local SAM); no Kerberos SSO to shares; no GPO.
- Windows LAPS itself backs up only to Entra ID or Windows Server AD, so it does not serve standalone PCs [F-8].

---

## 4. IdP / directory options matrix

| Product | Licence | LDAP server | OIDC/SAML | MFA/WebAuthn | SCIM | RADIUS | Windows logon | Notes |
|---|---|---|---|---|---|---|---|---|
| **Keycloak** | Apache-2.0 [F-9]; CNCF incubating [F-10] | No (federates to LDAP/AD) | OIDC, OAuth2, SAML 2.0, brokering [F-10] | 2FA yes; WebAuthn [A] | not core [A] | No | No | Java, heavy (roughly 1-2 GB RAM [A]); very mature |
| **authentik** | MIT core [A, not confirmed on fetched page] + paid Enterprise | LDAP provider | OIDC, SAML, SCIM, RADIUS, Kerberos, Proxy in free tier [F-4] | yes [A] | yes [F-4] | yes [F-4] | **Enterprise-only** [F-4] | PAM, Entra/Google integration, password-history, scheduled offboarding are paid [F-4]; vendor says no features move from open source to enterprise |
| **Kanidm** | MPL-2.0 [F-11] | Read-only LDAPS gateway | OAuth2/OIDC (SAML not listed) [F-11] | Passkeys, attested passkeys [F-11] | SCIM listed [F-12] | Yes [F-11] | No; Linux PAM with TPM offline auth [F-11] | Rust, light, 2-node HA; younger; not AD-compatible |
| **Zitadel** | AGPL-3.0 with Apache/MIT exceptions for some dirs [F-13] | No | OIDC, SAML [A] | yes [A] | yes [A] | No | No | Network copyleft; legal review before bundling |
| **Authelia** | Apache-2.0 [F-14] | No | OIDC provider [F-14] | TOTP, WebAuthn, Duo [F-14] | No | No | No | Forward-auth focus; no user admin UI found; breaking changes noted [F-14] |
| **Casdoor** | Apache-2.0 except `ee/` dirs (commercial, off without key) [F-15] | Serve or sync [F-15] | OIDC, SAML, SCIM, WebAuthn, TOTP listed [F-15] | yes | yes | - | No | Go, light; which features are ee-gated unclear |
| **LLDAP** | GPL-3.0 [F-16] | Simplified, "not a full LDAP server" [F-16] | None (pair with Keycloak/Authelia) [F-16] | - | - | - | Samba integration WIP [F-16] | Tiny, SQLite |
| **OpenLDAP** | OpenLDAP Public License 2.8, permissive, verbatim licence copy required [F-17] | Full | - | - | - | - | No | Mature; schema/ops work |
| **389 DS** | Code GPLv3, docs CC BY-SA 4.0 [F-18] | Full, multi-supplier replication | - | - | - | - | No | Mature (Red Hat) |
| **Samba AD DC** | GNU GPL (v3 [A]) [F-19] | Integrated AD LDAP | Kerberos | - | - | - | **Yes** | Linux-only host |
| **FreeIPA** | GPL [A] | 389 DS | Kerberos [A] | OTP [A] | - | - | No (trust) [A] | Linux ecosystem |

Maturity [A]: Samba AD, OpenLDAP, 389DS, Keycloak (very mature) > authentik, Authelia, Casdoor, Zitadel > Kanidm, LLDAP.

---

## 5. Recommended architecture

### 5.1 Principles
DMS owns data model and policy, not protocols. Every external dependency is optional and replaceable behind a connector interface. Nothing paid, no phone-home. Every privileged action is approved and audited by DMS regardless of directory source.

### 5.2 Diagram

```
                       +------------------------------------------+
 Admin / helpdesk ---> | DMS Console (Laravel)                    |
 (browser)             |  native auth: password + TOTP + WebAuthn*|
                       |  OIDC/SAML client, LDAP/AD bind login    |
                       +-------------------+----------------------+
                                           |
                  +------------------------v------------------------+
                  | DMS Identity Core (native)                      |
                  |  Directory: Org > OU tree > Users, Groups,      |
                  |             Computers, Service principals       |
                  |  RBAC (OU/group-scoped, tenant-scoped)          |
                  |  PAM: JIT elevation, approvals, break-glass     |
                  |  Secret escrow: local-admin passwords           |
                  |  Lifecycle (joiner/mover/leaver), hash-chained  |
                  |  audit                                          |
                  +---+-------------+----------------+--------------+
                      |             |                |
          Connector SPI             |                | device channel (existing, authenticated)
   +------------------+--+   +------v--------+  +----v------------------------+
   | LDAP/AD sync+bind   |   | OIDC/SAML IdP |  | Windows Agent               |
   | SCIM in/out*        |   | Keycloak /    |  |  local-admin rotation       |
   +---+--------+--------+   | Kanidm /      |  |  temp admin grant (timed)   |
       |        |            | Entra / Okta  |  |  local account sync         |
  Microsoft AD  Samba AD     | Google (ext.) |  |  offline auth bundle        |
  OpenLDAP/389  (optional    +---------------+  +-----------------------------+
  LLDAP         separate svc)
   * later phase
```

### 5.3 DMS-native
- **Directory model:** Organisation, OU tree, end-user identities (separate from console admins), Groups (static + rule-based), Computers (link `Device` to a principal), `source`/`external_id`/`sync_state`. Tenant-scoped like existing roles.
- **RBAC:** extend `Role/Permission` with scope (OU/group) and delegation; deny by default.
- **Console MFA:** keep TOTP; add replay protection, recovery codes, **WebAuthn via a maintained PHP library** [A, not verified]; enforce per role. Do not implement Kerberos/SAML/OIDC servers.
- **PAM / temporary admin:** request, approval (reuse `ApprovalRequest`), agent adds principal to local Administrators for N minutes, auto-revoke by timer and on heartbeat loss, reason/ticket in audit. Password rotated after every checkout.
- **Lifecycle:** joiner/mover/leaver; deprovision = disable in DMS, push disable of local accounts, revoke sessions/tokens, optionally disable in AD via connector.
- **Audit:** append-only, hash-chained, syslog/SIEM export.

### 5.4 Optional managed components (separate processes only)
- **Samba AD:** documented installer/Compose profile on a Linux host; DMS integrates via LDAP/`samba-tool`; agent performs domain join, checks DNS/time. Default: "bring your own", DMS ships automation only.
- **Keycloak** (preferred), Kanidm (light), LLDAP (tiny sites) as optional IdP/directory; Keycloak can federate to Samba AD/OpenLDAP.
- Any bundling carries each project's licence text and source offer.

### 5.5 Connectors and GPO coexistence
1. **LDAP/AD connector** (read-only sync + bind login): users, groups, OUs, computers, nested groups, paging, disable handling; LDAPS/StartTLS required. Works with Microsoft AD, Samba AD, OpenLDAP, 389, LLDAP. Candidate library: LdapRecord [A, unverified].
2. **OIDC login and SAML SP** with group-claim to role mapping and JIT user creation [A: libraries unverified].
3. **SCIM 2.0 server** (later) so Keycloak/Entra/Okta can provision DMS.
4. A `DirectoryProvider` interface (list, get, authenticate, changes).

**GPO coexistence [A]:** GPO stays authoritative for the settings it manages (reapplies about every 90 minutes and wins). DMS reads applied state through agent telemetry and flags drift; never writes keys a linked GPO sets unless an explicit override policy exists; owns what GPO is weak at (software, patching, remediation, inventory, local-admin rotation, temp admin, offline emergency access). Avoid two rotators on one account: disable the Windows LAPS policy for any account DMS manages. GPO authoring is not a DMS feature (RSAT from a Windows admin box works against Samba AD).

### 5.6 Offline and emergency access
- **Directory/DMS unreachable:** domain PCs rely on Windows cached credentials (default 10 logons [A]); standalone PCs on the local SAM; agent keeps last policy. **Offline authorization codes:** a one-time code derived from a per-device escrowed secret and counter (HOTP-style) or a signed time-limited token verified by the agent with the DMS public key; helpdesk reads it out for temp-admin when offline.
- **DMS console break-glass:** two sealed local super-admin accounts excluded from IdP SSO (password + TOTP + printed recovery codes), alert on any use, `artisan` reset via server shell, credentials stored offline. An IdP outage must not lock admins out.
- **Endpoint break-glass:** per-device random admin password escrowed, rotated after use, optional four-eyes approval. Keep the Windows system credential provider enabled [F-3].

---

## 6. Phased plan

| Phase | Content | Outcome |
|---|---|---|
| 0 | Harden console auth: TOTP replay cache, recovery codes, lockout/rate limit, auth audit events | Safe baseline |
| 1 | Directory model, scoped RBAC, local-admin escrow + rotation in agent, console break-glass | Core PAM without external dependencies |
| 2 | Temporary admin (JIT) with approval and auto-revoke; offline authorization codes | Complete PAM |
| 3 | LDAP/AD connector, OIDC + SAML login, WebAuthn | Directory options: none / LDAP / AD / IdP |
| 4 | Samba AD automation, agent-driven domain join, optional Keycloak profile | Org logon without Microsoft licences |
| 5 | SCIM server, standalone local-account sync (convenience tier), RADIUS via IdP | Provisioning + convenience |
| 6 | Linux/macOS agents using SSSD/Kerberos; evaluate custom credential provider only with demand + signing solution | Cross-platform |

---

## 7. Licence table and unavoidable costs

| Item | Licence | Redistribution / commercial notes | Source |
|---|---|---|---|
| Samba | GNU GPL (v3 [A]) | Notices + source offer if DMS ships it; separate process; never link | F-1, F-19 |
| Keycloak | Apache-2.0 | Permissive; keep licence/NOTICE | F-9 |
| authentik | MIT core [A] + proprietary Enterprise | PAM, Windows local login, scheduled offboarding etc. paid | F-4 |
| Kanidm | MPL-2.0 | File-level copyleft; unmodified bundling fine [A] | F-11 |
| Zitadel | AGPL-3.0 (+Apache/MIT dirs) | Network copyleft; legal review | F-13 |
| Authelia | Apache-2.0 | Permissive | F-14 |
| Casdoor | Apache-2.0 + commercial `ee/` | `ee` off without key | F-15 |
| LLDAP | GPL-3.0 | Separate service | F-16 |
| OpenLDAP | OpenLDAP Public License 2.8 | Include verbatim licence | F-17 |
| 389 DS | GPLv3 / docs CC BY-SA 4.0 | Separate service | F-18 |
| Windows LAPS | Free in Windows; AD backup no extra licence; Entra backup needs Entra Free+ | Not for standalone | F-8 |

**Unavoidable / possible costs**
- **Windows OS licences** on endpoints (customer's existing). Home edition cannot domain-join [F-5].
- **Windows Server CALs:** Microsoft's CAL page says a CAL "may be required" to access Windows Server software and is silent on third-party servers [F-20]. Samba AD DC is not Windows Server software, so a Windows Server licence/CAL for the DC itself is generally not expected; CALs matter where clients use actual Windows Server roles (e.g. WSUS, Windows file/print/DHCP/DNS servers). Evidence is community-level only (e.g. https://lists.samba.org/archive/samba/2013-November/176716.html); no authoritative Microsoft statement found [A]. **Flag for legal review.** The Microsoft Windows Server FAQ URL tried returned 404.
- **Code-signing certificate:** Windows does not require it to run user-mode code, but Smart App Control and reputation systems favour CA-signed binaries [F-7]. "No purchased certs" works for managed fleets via WDAC with own cert [A]; unmanaged PCs may see friction. Do not depend on free signing programmes (unverified).
- TLS certificates: free via ACME or private CA.
- Linux host/VM for Samba/Keycloak (infrastructure cost, not licence).

---

## 8. Risks and unknowns

1. Samba AD operational risk: no rename, 2008 R2 functional level, possible Windows 11 Kerberos regressions, LAPS v2 encryption unsupported [F-1, F-6]. Needs a test matrix (Win10 22H2, Win11 23H2/24H2+) per Samba release.
2. GPLv3 boundary: legal review on bundling vs separate install.
3. Open-core drift (authentik, Casdoor, Zitadel): pin versions, prefer Apache/MPL/permissive.
4. Smart App Control/WDAC may block an unsigned agent; "no purchased cert" conflicts with unmanaged distribution.
5. Custom credential provider can lock out users; deferred.
6. Local-account sync handles user password cleartext at set time; limit to admin/break-glass unless threat-modelled.
7. Home-grown TOTP: add replay protection and recovery; consider maintained libraries.
8. Dual rotation conflict with Windows LAPS GPO.
9. **Unverified, confirm before committing:** Keycloak WebAuthn/SCIM status; authentik core licence text; Zitadel licence change date; FreeIPA Windows statements; WDAC own-cert allow-listing; Samba GPL version wording; Microsoft CAL position for Samba; connector library names/licences.
10. Do not turn DMS into an LDAP/Kerberos server; use Samba/OpenLDAP/Kanidm.

---

## Sources

- F-1 https://wiki.samba.org/index.php/Setting_up_Samba_as_an_Active_Directory_Domain_Controller
- F-2 https://learn.microsoft.com/en-us/windows/security/identity-protection/web-sign-in/
- F-3 https://learn.microsoft.com/en-us/windows/win32/secauthn/credential-providers-in-windows
- F-4 https://goauthentik.io/pricing/
- F-5 https://wiki.samba.org/index.php/Joining_a_Windows_Client_or_Server_to_a_Domain
- F-6 https://answers.launchpad.net/bugs/1993934 ; https://bugzilla.samba.org/show_bug.cgi?id=16023 ; https://lists.samba.org/archive/samba/2023-May/245104.html ; https://lists.samba.org/archive/samba/2025-November/252370.html
- F-7 https://learn.microsoft.com/en-us/windows/apps/develop/smart-app-control/overview
- F-8 https://learn.microsoft.com/en-us/windows-server/identity/laps/laps-overview
- F-9 https://github.com/keycloak/keycloak
- F-10 https://www.keycloak.org/
- F-11 https://github.com/kanidm/kanidm
- F-12 https://kanidm.github.io/kanidm/stable/
- F-13 https://github.com/zitadel/zitadel
- F-14 https://github.com/authelia/authelia
- F-15 https://github.com/casdoor/casdoor
- F-16 https://github.com/lldap/lldap
- F-17 https://www.openldap.org/software/release/license.html
- F-18 https://www.port389.org/
- F-19 https://www.samba.org/samba/docs/
- F-20 https://www.microsoft.com/en-us/licensing/product-licensing/client-access-license
