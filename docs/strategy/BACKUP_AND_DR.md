# Backup and disaster recovery (BACKUP_AND_DR)

Status: v1 built on branch `feature/dms-freeze-native-protection`. No paid service is needed anywhere. Related: `SETUP_AND_PKI.md` (`dmsctl`, the CA), `TENANCY.md` (backups are platform-level), `INTEGRATIONS_FRAMEWORK.md` (off-server targets and events), `research/05-build-vs-integrate.md` (restic, imaging) and `research/08-licence-verification.md` (licences).

## 1. What exists

| Piece | Where | What it does |
| --- | --- | --- |
| Server self-backup | Settings, **Backups and recovery** (`/admin/backups`), `php artisan dms:backup`, schedule `dms:backup tick` every minute | Encrypted archive of the database, `storage/app/keys`, the PKI folder, `APP_KEY`, `.env`, non-secret settings and integration configuration (optionally uploaded agent releases and package files), with a SHA-256 for every file |
| Integrity verification | Same page, daily automatic check | Checksum, container structure and manifest (no key needed); full decrypt and re-hash of every file when the administrator supplies the key for that one call |
| Restore drill | Same page, `dms:backup drill` | Loads the database of a backup into a **throw-away SQLite file** and runs consistency checks. Never touches the live database |
| Off-server copies | Integrations connectors `backup_local`, `backup_sftp`, `backup_s3` | Folder or mounted share, SFTP, any S3-compatible store. All optional |
| Configuration history | **Configuration history** (`/admin/config-history`) | A version of every policy, protection policy, application-control policy, agent policy and integration setting (secrets excluded), diff view, roll back as a new version |
| Endpoint file backup | `/admin/backups/endpoints`, agent job `backup_run` | Optional restic backup of user folders on Windows PCs, credentials sealed per device |
| Host tooling | `dmsctl backup`, `dmsctl restore`, `dmsctl upgrade` | Full-host backup and the only way to restore the live system |

Restoring the live system is deliberately **not** a web button. There is no restore route in the console (a test asserts it).

## 2. Server self-backup

### 2.1 What is in an archive

`dms-backup-<UTC time>-<id>.dmsb` (extension `.age` when encrypted with the `age` program) plus a clear sidecar `*.manifest.json` that lists file names, sizes and SHA-256 values and the archive hash (no contents). Inside, after decryption, `manifest.json` lists every file again:

* `database/` the database copy: `database.sqlite` (SQLite `VACUUM INTO`, a consistent online snapshot), `database.pgdump` (`pg_dump -Fc`), `database.sql` (`mysqldump --single-transaction`), or `database.jsonl` (portable logical export, used when no dump tool exists or SQLite is in memory). Tools are detected at run time; passwords reach them through the environment, never the command line.
* `storage/app/keys/` (command-signing keys), `storage/app/pki/` (CA, issuing CA and device certificate keys, still `enc1:` APP_KEY-encrypted, the reverse-proxy `deploy/` copy is skipped because it is regenerated)
* `secrets/app_key.txt` and, unless switched off, `secrets/dot-env`. **Without `APP_KEY` the encrypted keys and settings cannot be read**, so it is in the archive; the archive is therefore as sensitive as the server itself
* `config/platform_settings.json`, `config/integrations.json` (connector settings without secrets), `meta/info.json`
* optional (setting): `storage/app/agent-releases`, `uploads`, `private`. Package and release **metadata** is in the database either way

### 2.2 Encryption and keys

The server only ever holds a **public recipient**. Nothing that can decrypt a backup is stored on the server, so a stolen backup, or a stolen server, does not give the contents to the thief.

* Built-in container `DMSB1`: random 256-bit data key, AES-256-GCM in 1 MiB chunks (the final-chunk flag in the AAD detects truncation, reordering and tampering), the data key sealed to an X25519 public key with libsodium `crypto_box_seal`. Only openssl (AES-GCM) and libsodium are used; if `ext-sodium` is missing the already-required `paragonie/sodium_compat` polyfill supplies it (used on 32 bytes only).
* Recipient from a **passphrase**: key pair derived with PBKDF2-HMAC-SHA256 (600,000 iterations, random salt). The page asks for the passphrase once, keeps only the public key and the salt, and forgets the passphrase. To read a backup you type the passphrase again.
* Recipient from a **random key pair**: `php artisan dms:backup keygen` prints `dmsr1:...` (public, goes into DMS) and `dmsk1:...` (secret, shown once, never stored). Do this on a workstation, not on the server.
* **age**: if the `age` program is present and the recipient is an `age1...` public key, backups are encrypted with age instead (authenticated, widely reviewed). Decrypt with `age -d -i KEYFILE`. The built-in verification tools read DMSB1 only; for age archives the hash and manifest checks run and full decryption is yours.
* Refuses to write an unencrypted backup. Changing the key does not re-encrypt old backups; keep the old key for old archives. The key id (first 16 hex of SHA-256 of the public key) is shown next to every archive.

Keep the secret key or passphrase **off the server**: password manager, a printed copy in a safe, a second person. If it is lost every backup made with it is unreadable. That is the design.

### 2.3 Schedule, retention, destinations

Settings are in `platform_settings` under `backup.*` (hourly, daily or weekly at a server time). Retention keeps the newest N successful backups **plus** everything younger than D days, and never deletes the newest one; pruning removes the local file and its manifest and asks every configured destination to delete the same names (best effort; a destination that is down keeps its copy until you clean it). A failed attempt is retried after 30 minutes, not every minute. The page warns when the last success is older than 36 hours (`DMS_BACKUP_STALE_HOURS`).

Destinations are ordinary Integrations connector instances (category `backup`, capability `backup_target`):

| Connector | Notes |
| --- | --- |
| `backup_local` | An absolute folder, for example a mounted NAS share or a USB disk. Writes `*.part` then renames |
| `backup_s3` | Any S3-compatible store (MinIO, Ceph, Backblaze B2, Wasabi, AWS S3), path-style, own minimal SigV4 signer (checked against AWS's published example), no SDK. Private-network endpoints need an explicit option; the address is vetted and pinned like the webhook connector |
| `backup_sftp` | Needs the optional library `phpseclib/phpseclib` (MIT; **not bundled**, `composer require phpseclib/phpseclib`). The server host key is pinned by SHA-256 fingerprint; password or private key kept as encrypted connector secrets. Without the library the connector reports that clearly and nothing else is affected |

Only the encrypted archive and its sidecar manifest are ever handed to a target; targets only accept and list names that begin with `dms-backup-`.

### 2.4 Verification and restore drills

* **Structure check** (daily automatic, no key): file present, SHA-256 equals the one recorded at backup time, DMSB1 header and chunk framing intact, sidecar manifest names the same archive hash.
* **Full check** (you type the secret key or passphrase; it is used once and never stored): every chunk is decrypted and authenticated, every file inside is re-hashed, the file list equals the manifest recorded at backup time.
* **Restore drill**, two flavours, both against a temporary SQLite file in `storage/app/backups/.tmp` that is deleted at the end:
  * *Inline* (setting on by default): right after the dump, while the plaintext exists, so a **scheduled** drill needs no key on the server. It tests the dump that goes into the archive, not the stored file.
  * *Stored archive*: you supply the key; the stored archive is decrypted, every file re-hashed, and the database is loaded and checked.
  Checks: SQLite `integrity_check`, `foreign_key_check`, the core tables exist (`migrations`, `users`, `permissions`, `platform_settings`), migrations recorded, at least one user, and row counts equal the manifest. For MySQL/PostgreSQL dumps the drill checks structure only (completion trailer or `PGDMP` header, core tables present) because the dump tools and a scratch server are not assumed. A real restore rehearsal on a spare host (section 5) is still the strongest test.
* Results (status, level, per-check report, time) are stored on the backup row and shown on the page.

Events for the Integrations outbox: `backup.failed` (the backup or an off-server copy failed), `backup.verify_failed` (a verification or drill failed). Route them to mail, a webhook or syslog like any other event.

### 2.5 Permissions and access

* `backup.view` status and results; `backup.manage` settings, key, run, verify, drill.
* **Download** of an archive needs `platform.admin` and the user's password again, and is audited (`backup.download`, `backup.download.denied`). The file is the encrypted archive.
* In multi-tenant mode the page is for platform users only (a tenant user gets 403 even with the permission): `BackupRun` is registered as a platform-level model in `TenancyRegistry` with its reason, and the page contains no organisation data.
* Every action is written to the audit log.

## 3. Configuration versioning and rollback

Model hooks (`BackupServiceProvider`) record a snapshot whenever a policy (and its rules), an agent policy or an integration changes; identical content is stored once (hash). Types: `policy`, `protection_policy` (a policy whose rules include `workstation_protection`), `lockdown` (`app_control` or `device_control`), `agent_policy`, `integration`. Integration snapshots never contain connector secrets (fields marked `x-secret` are removed).

Rollback applies an old snapshot as a **new** change through the owning module, so its rules still apply:

| Type | What roll back does | Approval |
| --- | --- | --- |
| policy, protection policy | A new **draft** policy version with the old rules; you publish it from Policies as usual | The normal publishing rules |
| application control | `LockdownPolicyService::restoreConfig`: a new revision. An audit-mode configuration is published and sent; a configuration that enforces is approved in the same step in the acting admin's name; the admin confirms with their own password first (the app_control.enforce permission is needed to restore an enforcing configuration) | Password confirmation |
| agent policy | `AgentPolicyService::propose` | The admin's own password when `run_command` is enabled or widened (applies at once) |
| integration | `ConnectorManager::update` with the old non-secret settings; stored secrets stay as they are; test the connection afterwards | none |

Needs `config.history.rollback` and the module's write permission (`policies.write`, or `settings.manage` for integrations); audited as `config.rollback`; the new state is recorded with source `rollback` and a link to the version it came from. Old versions are never edited. Tenant isolation follows the entity (versions are tenant-scoped rows; a platform policy has a null tenant).

Limits in v1: protection and application-control assignments are not part of a policy snapshot (assignments move with the new version where the owning module carries them over); a rollback of a policy creates a draft, it does not publish.

## 4. Endpoint file backup (optional)

* **restic** (BSD-2-Clause, verified in `research/08`) is **not bundled**. The policy names the absolute path of `restic.exe` on the PCs and its SHA-256; the agent refuses to start any other file. If you later decide to ship it, BSD-2 permits redistribution with its copyright and licence notice; add that notice to `THIRD-PARTY-NOTICES.md` first and re-verify the licence of the exact version.
* Policy: folders (user data only; the server and the agent both refuse Windows, Program Files, `C:\ProgramData\DMS`, `C:\DMSRecovery`, `C:\DMSNative`, whole drives, `..`), excludes, interval, keep-last, repository (`s3:`, `sftp:`, a share, or any restic location), storage credentials as environment variables.
* **DMS Freeze PCs**: the protected system volume reverts at restart. Keep user data in persistent folders or on a data drive (see `freeze/docs/native-protection/RECOVERY_PROVIDER_DESIGN.md`, persistent data), back **those** up, and restore to a data drive; a restore folder on the frozen volume is discarded at the next restart. The re-image recovery provider restores the baseline system image; it is not a file backup, and these two features are complementary.
* **Credentials per device**: the server generates the repository password (kept encrypted with APP_KEY) and seals the credentials to each device's own key with `dms-backup-v1` (P-256 ECDH, HKDF-SHA256, AES-256-GCM, AAD binds key id and device id), the reverse direction of `dms-laps-v1`. First use runs an `init` job: the agent creates a P-256 key (PKCS#8 file in the agent state folder, restricted to SYSTEM and Administrators) and returns only the public key. The sealed blob is removed from the stored job once the result is in. Another PC, another key or a changed blob fails to open (tested, and a PHP-made and a C#-made vector are pinned in both test suites).
* Job type `backup_run` (action `init | run | snapshots | restore`) can only be created by the Backups service, never through the generic job endpoint. Scheduling: `dms:backup tick` queues due devices; a failed run is retried after an hour.
* Restore-file: a snapshot id (hex) and an optional path inside it, restored into a **new** folder `restore_root\<snapshot>-<time>`; never over the originals.
* The agent code is C# only (no PowerShell) and runs restic with an argument list, credentials in that one process's environment, output scrubbed of them. Tests use a fake runner; restic is never run on a development host.

The restic repository of a policy must be a backend address (`s3:`, `sftp:`, `rest:`, `b2:`, `azure:`, `gs:`, `swift:`, `rclone:`), a network share
(`\\server\share`) or a folder path (`D:\Backups`, `/srv/backups`); free text is refused when the policy is created.

## 5. Disaster recovery runbook

### 5.0 Before the disaster (do this today)

1. Set a backup key (section 2.2). Write the secret down and store it away from the server.
2. Enable the schedule and add at least one off-server destination (or copy `storage/app/backups` off the host by hand).
3. Run **Back up now**, then **Verify** with the key (full), then **Restore drill** with the key. Repeat after every upgrade.
4. On the host: `dmsctl backup` regularly as well (full host archive, includes `docker.env`), and rehearse `dmsctl restore FILE --verify` quarterly. Keep a copy of the age identity or passphrase file off the server.
5. Record where the DNS name, the reverse proxy certificate (or ACME settings), and `docker.env` come from. The CA is in the backup; the public DNS record is not.

### 5.1 Server lost: new host, restore, agents reconnect

Goal: agents keep trusting the new server without re-enrolment. They do if the **trust root and signing keys** come back, because agents pin the Ed25519 trust root and verify commands against the key set it signs, and device certificates chain to the internal CA; all of these live in `storage/app/keys`, `storage/app/pki` and the database, which the backup holds. The same **DNS name** must point to the new host (agents call the server by name).

1. Provision a host (same OS family, Docker, Git). Point the DNS name at it.
2. `dmsctl install` (same branch/version as the backup, see `meta/info.json`; `dmsctl status` afterwards). This creates a fresh, empty deployment with a new APP_KEY: it is replaced in the next steps.
3. Copy the archive and your key file to the host. Put the secret key or passphrase in a file, `chmod 600`, and set `DMS_BACKUP_KEY_FILE=/path/key`.
4. `dmsctl restore dms-backup-....dmsb --verify`: decrypts in a container, verifies every file hash, checks the database dump readable. Nothing is changed.
5. `dmsctl restore dms-backup-....dmsb --yes`: stops the app services, restores the database with `pg_restore`, replaces `storage/app/keys` and `storage/app/pki`, restores `.env` (the old one is kept as `.env.pre-restore.<time>`; it contains the original APP_KEY, so encrypted keys and settings read again), starts everything.
   * `dmsctl` restores `pg-dump` archives (the production Postgres deployment; the app image now includes `postgresql-client`). An archive that holds a `database.jsonl` or SQLite copy is restored by hand: extract with `php artisan dms:backup extract --file=... --out=EMPTYDIR --key-file=KEY`, put `secrets/dot-env`, `storage/app/keys`, `storage/app/pki` in place, then for SQLite copy `database/database.sqlite` to the configured path; for a logical export run `php artisan migrate --force` and load the rows from `database.jsonl` (one JSON object per line, `type: table|row|end`).
6. **TLS**: `php artisan dms:pki status`. The internal server certificate is in the backup; if the host name changed run `dms:pki issue-server --host NEW.NAME`. For ACME/imported certificates re-apply them.
7. **Verification checklist**
   * [ ] `dmsctl status` healthy, login works, MFA works
   * [ ] Certificates page: root, issuing and server certificates present and in date; `php artisan dms:trust-root status` shows the same root fingerprint as before (compare with a note or an agent)
   * [ ] **Settings, Integrations**: connectors that need secrets still show them set (APP_KEY was restored); run Test on mail and the backup target
   * [ ] A test PC checks in within a few minutes (Devices, last seen), receives and runs a harmless job, and its result arrives
   * [ ] Command signing: a signed job is accepted by an agent (the key set is unchanged)
   * [ ] Branch relays: **Branch relays** page shows each relay's heartbeat resuming and its queue draining (see 5.3)
   * [ ] Automation workflows, patch rings and lockdown policies are present; **Backups**: run a new backup, verify and drill it on the new host
   * [ ] Re-set the backup key if you rebuilt the recipient, and re-enable the schedule
8. If a device does not reconnect: its clock, the DNS name, or (with mutual TLS required) a certificate issued by a different CA. Devices that were enrolled after the backup was taken are unknown to the restored server: re-enrol them with a new token; they keep their local state.

What is lost: everything after the last backup (jobs, check-ins, audit rows, results). Restore objective = the backup interval.

### 5.2 Failed upgrade: rollback

`dmsctl upgrade` already: checks free disk first (at least `DMS_UPGRADE_MIN_FREE_GB`, default 5 GB, on the shared folder and on Docker's folder; it removes unused image layers and old build cache before giving up), dumps the database (keeping the newest `DMS_UPGRADE_KEEP_DUMPS`, default 10, pre-upgrade dumps; `dmsctl backup` archives are never deleted), tags the running images `:rollback`, builds and starts, runs migrations, health-checks (the `/up` route and the sign-in page), and on success removes untagged image layers and build cache older than a week (`DMS_BUILD_CACHE_KEEP`); on any failure it re-tags the old images and restarts them. Migrations are **not** reverted automatically; if the new migrations ran and you must go back to the old code with the old schema, set `DMS_UPGRADE_RESTORE_DB=1` (restores the pre-upgrade dump) or run `dmsctl restore` with the backup you took before upgrading. Procedure: before every upgrade take **Back up now** and a `dmsctl backup`; after it run **Verify** and a drill; if the upgrade fails and the images were rolled back but the database is wrong, `dmsctl restore LASTGOOD --yes`.

### 5.3 Branch relays and continuity during the outage

The Agent Gateway queues: while the server is down a branch relay (see `AGENT_GATEWAY.md`) keeps devices working, queues their check-ins, results and reports (accepted later up to `DMS_RELAY_MAX_AGE_SECONDS`, 7 days by default, each still verified against the device's own signature) and serves cached downloads. Devices without a relay retry with back-off and keep enforcing their last policy (DMS Freeze keeps protecting; patch windows and maintenance already scheduled on the PC still run from local state). After the restore, relays deliver their queues; check **Branch relays**: queue falling, "refused by server" staying at 0. Work done by the queue before the last backup is in the database already; anything a relay held is delivered once.

During a long outage: protected PCs stay protected, nothing new is deployed, local administrator passwords are not rotated (they rotate after maintenance), and approvals wait. Business continuity plan: name who holds the backup key, who can run `dmsctl`, where the off-server copies are, and who tells users what.

### 5.4 Endpoint recovery

* A broken PC (system volume): the re-image recovery provider (Freeze native protection) restores the captured baseline; user data in persistent folders/data drive survives, then restore files from the restic repository (Backups, Endpoint file backup, list snapshots, restore into the data drive).
* A lost PC: re-enrol the replacement, restore files from the repository to the new PC (the repository password is generated by DMS and kept encrypted on the server; the sealed copy on the old PC is not needed).
* Management-server recovery is section 5.1; configuration mistakes: section 3.

## 6. Tenancy registry note

`backup_runs` is **platform-level** (one server, one backup history). `config_versions`, `endpoint_backup_policies`, `device_backup_keys` and `endpoint_backup_runs` are tenant-scoped (`BelongsToTenant`, fail closed; `config_versions` allows a null tenant for platform policies and connectors). See the inventory in `TENANCY.md`. In multi-tenant mode a PostgreSQL RLS policy for the new tenant tables can be added to the list in `2026_12_07_100200_enable_postgres_tenant_rls.php`; the application scope already protects them.

## 7. Decisions and limits (v1)

* One backup archive format and one place for the key: the administrator. No escrow, no key stored on the server: a lost key means unreadable backups.
* The drill proves the database in the backup is loadable and consistent; it does not prove a full host restore. Rehearse section 5.1 on a spare host at least once.
* `dmsctl` restores `pg-dump` archives. Other database kinds restore by hand (5.1 step 5). MySQL/PostgreSQL drills are structural.
* The scheduler runs inside the minute tick (`dms:backup tick`): the Laravel scheduler (`schedule:run`, already required by DMS) must be running.
* Backups can be large when artifacts are included and `VACUUM INTO`/`pg_dump` take a moment: schedule outside working hours.
* Not built: incremental server backups, point-in-time recovery, automatic failover, restore of a single table, and a web restore (by design).

## 8. Verify on a real server (not done on the development host)

* A real daily run on the production database (PostgreSQL): `pg_dump` from the app container, size and time.
* `dmsctl restore FILE.dmsb --verify` and `--yes` on a lab copy: the container decrypt path (`compose run -v ...`), `pg_restore`, key/CA restore, services restart.
* Full server-loss rehearsal with two real agents and a relay: they reconnect to the new host without re-enrolment.
* S3-compatible and SFTP uploads against the real store (the signer matches AWS's published vector and is faked in tests; SFTP needs phpseclib installed and was not run).
* `age` installed on the host and an `age1` recipient end to end.
* restic on a real Windows PC: `init`, `backup`, `forget --prune`, `snapshots --json` output format of the restic version you pin, `restore` to a data drive, VSS is not used in v1.
* PostgreSQL `pg_dump` client version against the server version (the app image installs Alpine's `postgresql-client`; pin it if they differ).
