# First-run setup, internal PKI and dmsctl

Status: implemented on branch `feature/dms-freeze-native-protection`. Owner rules: no purchased certificates, encryption is never removed to save money, nothing organisation-specific is hard-coded, one-command install, secure by default.

## 1. First-run setup wizard

Route group: `routes/setup.php` (required once from `routes/web.php`). Code: `SetupWizardController`, `App\Services\Setup\SetupWizardService` (reuses `InitialSetupService` for RBAC, tenant and the admin account).

How it is protected (it is never an open installer):

| Rule | Mechanism |
|---|---|
| Only before setup is finished | `setup.completed_at` setting; once set every wizard URL answers 404 and `issueToken()` refuses. |
| Only on a fresh database | Available only when no user exists, or when the only user is the one this wizard created (`setup.wizard_admin_id`). Any other user (seeded, CLI-created, added behind its back) closes it. Existing installs therefore never see it. |
| Needs a one-time token | `php artisan dms:setup --web` (Docker: `dmsctl setup-token`, also printed by `dmsctl install`) prints `dms-xxxxxx-...`, valid 120 minutes (`DMS_SETUP_TOKEN_TTL_MINUTES`). Only an HMAC (APP_KEY) of it is stored, in an encrypted setting. Entering it is throttled (6/minute); re-running the command replaces it and invalidates open sessions. |
| No takeover after the admin step | Admin creation is refused when an admin already exists. The remaining steps still need the token session. |
| Mandatory MFA | The admin step creates the account and a TOTP secret; later steps stay closed until a valid code is confirmed (recovery codes are shown once). |

Steps: organization name + time zone, first administrator (12+ character password, confirmation, MFA), server public URL(s) (http/https root only; no credentials, path or query; first one becomes `app.url`), certificates (generate internal CA = default / import existing CA / public-ACME), summary. Every step is idempotent (re-posting a step updates it; the admin is created once; an existing CA is reused) and audited (`setup.*` actions in the audit log). "Finish" sets `setup.completed_at`, deletes the token and logs the user out.

Finishing the wizard also creates the **agent trust root** (`TrustRootService::ensure()`, audited as `trust.root.init.auto`, offer window closed): the Ed25519 key whose public half every agent pins and that signs the command keyset. Without it a freshly enrolled agent refuses the unsigned keyset (`not_provisioned`) and every job fails with `E_SIG_UNKNOWN_KID`. The summary step shows whether it exists. A failure here never blocks the setup; the dashboard then shows the missing root and offers the fix (below).

Time zone is stored (`org.timezone`) for the Organization settings page; the framework's `app.timezone` is unchanged.

## 2. Internal PKI

Code: `App\Services\Pki\PkiService`, `PkiKeyStore`, `SanList`, `DeviceCertificateGuard`; table `pki_certificates` (public certificates and status only); CLI `php artisan dms:pki ...`.

```
Root CA (ECDSA P-256, 20 y, pathlen 1)
  -> Issuing CA (ECDSA P-256, 5 y, pathlen 0)
       -> Server TLS certificate (90 d, SANs = the configured names/IPs, serverAuth)
       -> Device client certificates (90 d, CN = device id, SAN URI urn:dms:device:<id>, clientAuth)
```

* PHP OpenSSL only (no new dependency, nothing paid). A temporary 0600 `openssl.cnf` carries the extension profiles; SAN values come only from the validated `SanList` (host names, IPs; nothing else can reach the config text).
* Private keys: `storage/app/pki/*.key.enc` (`DMS_PKI_DIR`), directory 0700, files 0600, content `enc1:` + APP_KEY-encrypted PEM, same scheme as the command-signing and trust-root keys. Losing or changing APP_KEY makes them unreadable: back up `.env` with the keys (dmsctl backup does).
* Offline-style root: the root key is kept encrypted on the server by default because rotating the issuing CA needs it. For a real offline root run `dms:pki export-root-key --out=root.key` (passphrase-protected PEM), store it offline, then `dms:pki discard-root-key`. From then on rotate the issuing CA elsewhere and import it. `dms:pki init --no-root-key` skips keeping it at all.
* The one plaintext key on disk is the server TLS key in `storage/app/pki/deploy/privkey.pem` (0640): the reverse proxy cannot read Laravel-encrypted files. It sits in the shared storage volume, mounted read-only into nginx. Protect the host.
* Server certificate renewal: `dms:pki renew` runs daily (03:25 scheduler) and re-issues when fewer than `DMS_PKI_RENEW_BEFORE_DAYS` (30) remain; it rewrites the deploy files, so reload the proxy (`dmsctl reload-proxy`; nginx also re-reads on restart). The Certificates page shows a warning when the certificate is inside the window without having been renewed, when the issuing CA expires within a year, the root within two, or the CA key cannot be read.
* **Revocation decision: short-lived certificates, no CRL/OCSP.** Server and device certificates live 90 days and are renewed automatically, so a stolen certificate is useful for at most 90 days. A device that must be cut off is revoked in the inventory (`dms:pki revoke-device <id>`): the mTLS guard rejects it immediately and it cannot renew because the device's request signature is required to get a new one. A CRL would add a distribution point that the current agent and nginx setup do not consume; revisit if mTLS becomes mandatory. The agent's pinned-CA validator already sets `RevocationMode = NoCheck` for this reason.
* Import: `importCa` accepts a CA certificate (basicConstraints CA:TRUE, not expired) and its key (optional passphrase), checks they match, re-encrypts the key with APP_KEY, and optionally records the root. A self-signed CA is treated as root and issuer.
* step-ca (Apache-2.0) is an optional alternative if you want ACME for internal hosts, SCEP/EST for devices or HSM-backed keys. It is not required and not integrated: run it separately, then use "Import" (or the ACME mode) to point DMS at it. The embedded service is sufficient for one server and a few thousand devices.

### Distribution and honest limits

* Agents: `TrustRootService::caCertificatePem()` falls back to the internal root when `DMS_TRUST_CA_CERT_PATH` is unset (and returns nothing in ACME mode), so `php artisan dms:trust-root export-public --json`, the installer config (`CaCertificatePem`) and `trust-bundle.json` carry it. The agent pins that CA (`PinnedCaValidator`): a certificate for the same name from a public CA is refused.
* Public root URL: `GET /pki/root-ca.pem` (no secret in it; compare the SHA-256 fingerprint shown in the wizard/settings page before trusting it anywhere).
* **Agent trust root (separate from the CA).** `dms:trust-root` manages it; `php artisan dms:trust-root ensure` is the idempotent step that `dmsctl install`, `dmsctl upgrade`, `dmsctl restore`, `docker-deploy.sh`, `deploy.sh`, `deploy/windows/install.ps1` and the setup wizard run: it creates the root only when none exists AND no device is enrolled (offer window closed, or `--offer-days=N`), never rotates, audits `trust.root.init.auto` (kid and fingerprint only) and exits 0 when one already exists. On a server that already has enrolled PCs and no root it creates nothing and prints a loud warning (those agents may be in their legacy migration window; creating a root is the operator's decision: `dms:trust-root init --offer-days=N` or the dashboard button); `--require` turns that warning into exit 1. A failing step is shown loudly by the scripts but never rolls back an install or upgrade.
* **Dashboard.** Settings, Certificates and trust has an *Agent trust root* card (key id, fingerprint, offer window, devices that do not trust it yet). With no root it shows a red warning and a *Create the agent trust root* form (platform.admin only, password confirmation, throttled, audited as `trust.root.init.web`, refused when a root exists; the offer-days field always defaults to 0; a migration window for already enrolled agents opens only when the operator types a number). Agent delivery and Enroll Devices warn in red and **refuse to build an installer** while there is no root (an agent installed without it can never run a job); the signed install-script link answers 409 for the same reason. Security hardening has an *Agent trust root* control, and the setup summary shows the state.
* **PCs installed before the root existed** cannot be repaired remotely (they cannot verify any command). Create the root, then reinstall the agent on them with an installer downloaded from this server afterwards; or place `trust-bundle.json` (from `dms:trust-root export-public --json`) in the agent data folder (or set `DMS_TRUST_ROOT_PUBLIC_KEY`) and restart the service. Job details and the device page explain `E_SIG_UNKNOWN_KID` and a `not_provisioned` / `rejected` keyset status in plain words.
* Browsers/other tools on PCs that do not have the root installed will show a certificate warning. That is inherent to a private CA; the only ways around it are installing the root (Windows without GPO/Intune: `certutil -addstore -f Root dms-root-ca.pem` as administrator, or double-click, Install Certificate, Local Machine, Trusted Root Certification Authorities; Linux `update-ca-certificates`; Firefox has its own store; Android/iOS install as CA certificate) or the "Public/ACME" mode with a real DNS name. HSTS is deliberately off in the shipped nginx TLS config for the same reason.

## 3. Device client certificates and mutual TLS

Does the agent support CSRs? **Yes (2026-12-01).** See "Agent side" below. The server side is ready and mTLS is off by default; devices always authenticate with the Ed25519 request signature, the client certificate is an additional factor.

**Agent side** (`Dms.Agent.Core/Pki`, `MtlsHttpClientFactory`, `ApiClient`):

* The mode comes from the check-in response `bootstrap.mtls` (`off|optional|required`; missing or unknown means off). **The backend does not send this field yet**: add `'mtls' => (string) settings->get('agent_transport.mtls','off')` to the `bootstrap` array of `DeviceCheckinController` (next to `behavior_ingest_token`) and of `EnrollmentController`. As a fallback the agent also reacts to a 401 whose body contains `client_certificate_required` or `client_certificate_invalid`: it then issues a certificate as if the mode were `required`, so the next check-in succeeds.
* `off`: nothing is generated, submitted or presented (the key store is not touched); check-in is unchanged. The last announced mode is remembered in `Security\mtls-state.json`, so a restarted agent presents its certificate on the first check-in.
* `optional` / `required`: after a successful check-in, when there is no valid certificate or fewer than 30 days remain, the agent creates a new EC P-256 CNG key (Microsoft Software KSP, **machine scope**, export policy None, DACL SYSTEM only; falls back to the default machine-key ACL if the provider refuses the descriptor), builds a CSR with subject exactly `CN=<device id>` and no extensions, sends it with `POST device/pki/certificate` (normal device-signed request), verifies that the returned certificate carries the key and subject it asked for, stores it in `LocalMachine\My` (key association via `CopyWithPrivateKey`) and removes the superseded certificate and key. No CA is added to any trust store.
* The certificate is presented through `SslOptions.LocalCertificateSelectionCallback`, only while it is within its validity (an expired certificate would make even `optional` mode fail at the proxy), so new connections pick up an issued or renewed certificate without rebuilding the client (pooled connections live at most 10 minutes).
* Failures never break check-in. Back-off: 15 minutes, doubling per consecutive failure, capped at 6 hours, persisted across restarts; the old certificate stays in use until it expires. Security events: `mtls_certificate_issued`, `mtls_certificate_failed`.
* Lab check: `certlm.msc` shows `CN=<device id>` under Personal with a private key; `certutil -store My` shows the provider `Microsoft Software Key Storage Provider`; `certutil -repairstore` / export of the private key must fail (non-exportable); with `required` and nginx verifying, `X-SSL-Client-Verify: SUCCESS` reaches the app and `dms:pki` lists the serial for the device.

Contract (for the agent work):

```
POST /api/v1/device/pki/certificate        (device.auth: normal signed device request)
{ "csr_pem": "-----BEGIN CERTIFICATE REQUEST-----..." }
201 { "certificate_pem", "chain_pem" (issuing CA + root), "serial", "not_after", "fingerprint_sha256" }
```

CSR rules: subject exactly `CN=<device id>` (nothing else; extensions in the request are ignored), key ECDSA P-256/P-384 or RSA 2048+. The private key never leaves the device; the agent should create it with `CngKey`/`ECDsa.Create(ECCurve.NamedCurves.nistP256)` as non-exportable, store the certificate in the machine store, and renew when 30 days remain. The device must prove possession by using the key in the TLS handshake. (PHP OpenSSL does not verify the CSR self-signature; the request itself is signed with the device key, and the certificate is bound to the authenticated device id, so a CSR carrying someone else's public key gains nothing.) The endpoint is exempt from the mTLS check so a device can bootstrap even in `required` mode. Issuing again supersedes the previous certificate.

Setting `agent_transport.mtls` (Settings, Certificates & trust, password re-entry, audited):

* `off` (default): headers ignored.
* `optional`: no certificate is fine; a presented one must be valid and belong to the authenticated device.
* `required`: a verified certificate of the authenticated device is mandatory for every device request except the issuing endpoint. The page refuses `required` while no device has a certificate.

Enforcement lives in `VerifyDeviceRequest` (after the request signature is verified) via `DeviceCertificateGuard`. TLS terminates at the proxy, which must verify the client certificate against `ca-chain.pem` and always set `X-SSL-Client-Verify` (`SUCCESS`/`NONE`/`FAILED...`) and `X-SSL-Client-Serial`, overwriting anything the client sent. `deploy/docker/nginx/tls.conf` does this with `fastcgi_param` (and has the `ssl_verify_client optional` lines ready to uncomment). If the app is reachable by a path that bypasses the proxy, do not enable mTLS.

## 4. Settings page

`Settings > Certificates & trust` (`/admin/settings/certificates`, platform.admin only, one nav link): mode, root/issuing/server status with SHA-256, expiry and days left, warnings, root download, distribution guidance, re-issue server certificate (optionally with new names), rotate issuing CA (needs the root key on the server), mTLS mode, recent device certificates. Every change asks for the operator's password and is audited (`pki.*`).

## 5. dmsctl (`deploy/scripts/dmsctl`, bash, Linux hosts)

| Command | What it does |
|---|---|
| `install [--url U] [--port P] [--dir D]` | creates `shared/.env` and `docker.env` from the templates with a random DB password and APP_KEY (never default secrets), starts the stack, migrates, prints the setup token. Not destructive on re-run (existing env files are kept). |
| `install` / `upgrade` / `restore` (trust root) | after the migration (install, upgrade) or the restart (restore) they run `php artisan dms:trust-root ensure`; see "Agent trust root" above. |
| `status` | compose ps, HTTP health, `dms:pki status`, `dms:trust-root status`, disk, latest backup age. |
| `setup-token` | issues a new wizard token. |
| `mode [testing\|production] [--url U]` | server mode, stored as `DMS_SERVER_MODE` in `shared/.env` (the app reads it too). **testing**: plain HTTP only (no `docker-compose.tls.yml` even when a certificate exists), `SESSION_SECURE_COOKIE=false`, `APP_URL` http. **production**: refuses unless `fullchain.pem` exists, has not expired and names the address (`openssl x509 -checkhost/-checkip`); then adds `docker-compose.tls.yml` (nginx on 443, HTTP redirected), `SESSION_SECURE_COOKIE=true`, `APP_URL` https, and the app forces https links and secure cookies over the Settings values. A switch recreates nginx, rebuilds the config cache, restarts app/queue/scheduler and checks health; on failure the previous values are written back. Without a mode (installations before it) TLS follows `fullchain.pem` as before. `install` sets testing on a new server. `enable-tls` = `mode production`. |
| `reload-proxy` | reloads nginx after a certificate renewal. |
| `backup [--out DIR]` | PostgreSQL custom-format dump + `storage/app/keys` + `storage/app/pki` + `.env` + `docker.env`, manifest of SHA-256 hashes, tar+gzip, encrypted with **age** (`DMS_BACKUP_AGE_RECIPIENT`, recommended: non-interactive, authenticated) or **openssl** AES-256-CBC/PBKDF2 600k iterations with `DMS_BACKUP_PASSPHRASE_FILE`. Refuses to write an unencrypted backup. Outer `.sha256` file next to it. The archive contains APP_KEY: store it, and the key/passphrase, off the server. (openssl `enc` has no authentication; the manifest and outer checksum detect tampering, age is stronger.) |
| `restore FILE --verify` | decrypt, check outer checksum, manifest, `APP_KEY` presence, that `pg_restore --list` can read the dump. Changes nothing. |
| `restore FILE --yes` | stops the app services, restores the DB, keys, CA and `.env` (old `.env` kept as `.env.pre-restore.<time>`), starts again. |
| `upgrade [--branch B]` | pre-upgrade DB dump, tags current images `:rollback`, fast-forward `git` pull, build, up, wait, `migrate --force`, HTTP health check; on any failure re-tags the old images and restarts them. Migrations are not reverted automatically; set `DMS_UPGRADE_RESTORE_DB=1` to also restore the pre-upgrade dump. |
| `exec CMD...` | run a command in the app container (e.g. `dmsctl exec php artisan dms:pki status`). |

Tested here: `bash -n`, `help`/unknown command, and the age-less openssl encrypt/decrypt + manifest round-trip (including wrong-passphrase failure). Not run here (no Docker on the owner workstation by design): install, backup, restore, upgrade, TLS. Treat the first run on a lab server as the test, and run `restore --verify` on a real backup before relying on it. A PowerShell equivalent was not written (optional).

## 6. What the owner does on a real server

1. Linux host with Docker + compose plugin, a checkout of the repo, `openssl`, `curl`. Choose the public name(s) or IP(s) people and agents will use.
2. `deploy/scripts/dmsctl install --url https://dms.example.org` and note the token. Open `http://<host>/setup`, finish the wizard (authenticator app ready), choose "internal CA".
3. `dmsctl mode production` (the server starts in testing mode, plain HTTP only). Open `https://<host>` and install the root on your own PC (Settings, Certificates & trust shows how); compare the fingerprint.
4. Build agent installers after the CA exists (Agent delivery, or `dms:trust-root export-public --json`) so they carry the root. The agent trust root is created for you (`dmsctl install` and the wizard); check it with `dmsctl status` (`dms:trust-root status`) or Settings, Certificates & trust. Agent delivery refuses to build an installer while no root exists.
5. Set up backups now: generate an age key pair off-server (`age-keygen`), put the public key in `DMS_BACKUP_AGE_RECIPIENT`, cron `dmsctl backup`, copy archives off the host, and test `dmsctl restore FILE --verify`.
6. Make sure the scheduler container runs (renewal depends on it) and that `dmsctl reload-proxy` follows a renewal (nginx also reloads on restart; add a weekly `dmsctl reload-proxy` cron).
7. Optional: export and discard the root key for an offline root; enable mTLS (`optional` first) once the check-in bootstrap announces `mtls` (see section 3, Agent side) and the lab check passes.

**In-app backups.** The Backups page and `php artisan dms:backup` create encrypted archives of the same material (`.dmsb`, key never stored on the server) and `dmsctl restore FILE.dmsb --verify|--yes` restores them (set `DMS_BACKUP_KEY_FILE`). See `BACKUP_AND_DR.md`, which also holds the full server-loss and failed-upgrade runbooks.
