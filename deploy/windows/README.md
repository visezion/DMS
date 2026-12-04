# Installing DMS on Windows Server (no Docker)

This folder installs DMS natively on a fresh Windows machine with one PowerShell command. It is for Windows Server 2019, 2022 and 2025, and for Windows 10/11 Pro in a lab. Docker is not used (Windows Server cannot run the Linux containers DMS ships in). Every dependency is downloaded for you, and everything is free and open source.

For Linux, use the Docker deployment in `deploy/README.md` instead.

## What you need

- Windows Server 2019/2022/2025, or Windows 10 1809 / 11 Pro, 64-bit.
- A local administrator account. The installer refuses to run without elevation.
- Windows PowerShell 5.1 (already on every supported Windows). PowerShell 7 also works.
- About 6 GB of free disk space and internet access to GitHub, windows.php.net, nodejs.org, getcomposer.org, npmjs.org, packagist.org, nuget.org (only with `-WithIdentity`) and aka.ms / dot.net.
- A free TCP port 80 (stop IIS first if it is running, or pick another port with `-Port`).

## The one command

Open **Windows PowerShell as Administrator** and run (replace the address, and `main` with the branch or tag you want):

```powershell
& ([scriptblock]::Create((irm https://raw.githubusercontent.com/visezion/DMS/main/deploy/windows/install.ps1))) -Url https://dms.example.org -Ref main
```

For the branch that carries the Windows installer today:

```powershell
& ([scriptblock]::Create((irm https://raw.githubusercontent.com/visezion/DMS/feature/dms-freeze-native-protection/deploy/windows/install.ps1))) -Url https://dms.example.org -Ref feature/dms-freeze-native-protection
```

Use the same ref in the download address and in `-Ref`, so the installer and the code come from the same commit.

| Option | Meaning | Default |
|---|---|---|
| `-Url` | Public address of the server (web root only, no path). Required the first time. | none |
| `-Ref` | Git branch or tag to install. | `main` |
| `-Dir` | Install folder (no spaces). | `C:\DMS` |
| `-Port` | HTTP port. | `80` |
| `-Database` | `sqlite` or `pgsql`. | `sqlite` |
| `-WithIdentity` | Also install the DMS Authentication Service. | off |
| `-EnableTls` | Switch to HTTPS (see below). Run it after the setup wizard. | off |
| `-TlsPort`, `-AuthPort` | HTTPS port, Authentication Service port. | `443`, `9443` |
| `-PhpWorkers` | Number of PHP worker processes. | `8` |
| `-SetupToken` | Print a fresh one-time setup token and exit. | |
| `-SkipBackup` | Skip the pre-upgrade backup (not recommended). | |

When it finishes it prints the setup address (`http://<server>/setup`) and a one-time setup token, valid for 120 minutes. Open the address, enter the token and follow the wizard. The wizard creates your administrator (with MFA) and the internal certificate authority.

**SQLite or PostgreSQL?** SQLite is the default because it needs nothing else, and it is fine for a lab or a small site. For production use `-Database pgsql`: the installer then also installs PostgreSQL 17 (EDB build) bound to 127.0.0.1 only, and creates the `dms` database and user with a random password. You cannot switch an existing install from SQLite to PostgreSQL with the installer.

## What gets installed

All of it lives under the install folder (default `C:\DMS`). Nothing is added to the system PATH, and no other software on the machine is touched, apart from the Visual C++ runtime.

| Folder | Content |
|---|---|
| `repo\` | The DMS source (git checkout of the ref you chose). |
| `shared\` | `.env` (secrets), `storage\` (database file for SQLite, keys, CA, uploads), `backups\`. Survives upgrades. |
| `tools\` | PHP, Composer, Node.js, Git, Caddy, WinSW, and (only when needed) the .NET SDK, PostgreSQL binaries, the built Authentication Service. |
| `services\` | WinSW service wrappers and their XML files. |
| `logs\` | Service logs (`DmsWeb.err.log`, `DmsPhp.out.log`, ...), `php-error.log`, install logs. |
| `secrets\` | PostgreSQL superuser password (only with `-Database pgsql`). |
| `pgdata\` | PostgreSQL data (only with `-Database pgsql`). |

The install folder is locked down on first creation: only Administrators and SYSTEM can open it, and each service account is granted just the folders it needs.

| Component | Version | License | How the download is verified |
|---|---|---|---|
| MinGit (Git for Windows) | 2.56.1.2 | GPL-2.0 | Pinned SHA-256 (GitHub release digest, rechecked by download) |
| Visual C++ 2015-2022 x64 runtime | latest from Microsoft | Microsoft redistributable (free) | Authenticode signature must be valid and issued to Microsoft Corporation. No fixed hash exists because Microsoft only publishes "latest". Skipped if already installed. |
| PHP (NTS, x64) | 8.3.37 | PHP License 3.01 | Pinned SHA-256 from windows.php.net `releases.json` |
| CA bundle for PHP | current | MPL-2.0 (curl.se) | Compared with the publisher's `cacert.pem.sha256`, fetched in the same run |
| Composer | 2.11.3 | MIT | Pinned SHA-256 from getcomposer.org (`composer.phar.sha256sum`) |
| Node.js LTS | 22.23.5 | MIT | Pinned SHA-256 from nodejs.org `SHASUMS256.txt` |
| Caddy | 2.11.9 | Apache-2.0 | Pinned SHA-256 (GitHub digest); matches the SHA-512 in the release's `checksums.txt` |
| WinSW | 2.14.2 | MIT | Pinned SHA-256 (GitHub release digest) |
| .NET SDK (only with `-WithIdentity`) | channel 8.0 | MIT | Installed with Microsoft's `dotnet-install.ps1`, whose Authenticode signature must be valid and issued to Microsoft Corporation. The script then checks the SDK against Microsoft's own checksums. |
| PostgreSQL (EDB installer, only with `-Database pgsql`) | 17.12-2 | PostgreSQL License | Pinned SHA-256 (EDB publishes no checksum file; the hash was taken from the official download) **and** a valid Authenticode signature issued to EnterpriseDB Corporation |

All versions and hashes sit in one table at the top of `install.ps1` (`$script:Manifest`). A download that fails its check is deleted and the installer stops.

PHP gets exactly the extensions DMS needs (`ldap`, `sodium`, `intl`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`, `bcmath`, `pdo_sqlite`, `sqlite3`, `pdo_pgsql`, `pgsql`, `gd`, OPcache; the rest are built in), and the installer checks that they all load.

**Why Caddy and not nginx?** Caddy is a single executable under Apache-2.0, its config is short, and it reads the PEM files DMS writes (`fullchain.pem`, `privkey.pem`) directly. The nginx build for Windows is marked experimental upstream and needs more hand-written FastCGI glue. Caddy talks to a pool of `php-cgi` processes (PHP on Windows serves one request per process, so there are several).

The queue and cache use the database (there is no Redis on Windows).

## Windows services

All start automatically, restart on failure (after 5, 10 and 30 seconds), and run as their own low-privilege virtual accounts (`NT SERVICE\<name>`).

| Service | Does |
|---|---|
| `DmsPhp` | The `php-cgi` worker pool on 127.0.0.1:9000 and up (loopback only). |
| `DmsWeb` | Caddy: HTTP on `-Port`, HTTPS on `-TlsPort` after `-EnableTls`. |
| `DmsQueue` | `php artisan queue:work` (database queue). |
| `DmsScheduler` | `php artisan schedule:work`. |
| `DmsAuthService` | Only with `-WithIdentity`: the DMS Authentication Service. |
| `DmsPostgres` | Only with `-Database pgsql`. |

## Ports and firewall

| Port | Use | Opened in Windows Firewall |
|---|---|---|
| 80 (`-Port`) | HTTP. After `-EnableTls` it only redirects to HTTPS (the public root certificate stays on HTTP). | yes |
| 443 (`-TlsPort`) | HTTPS, after `-EnableTls`. | yes |
| 9443 (`-AuthPort`) | Authentication Service, only with `-WithIdentity`. | yes |
| 8081 | Loopback only. Backend channel for the Authentication Service. | no |
| 9000 and up | Loopback only. PHP workers. | no |
| 5432 | Loopback only. PostgreSQL. | no |

The rules belong to the firewall group "DMS". Cloud or network firewalls in front of the server are yours to configure.

## Upgrading

Run the same one-liner again (with a newer `-Ref` if you want a different branch or tag). It remembers your earlier choices (URL, ports, database, identity), so `-Url` is not needed again. An upgrade:

1. stops the DMS services,
2. copies the database, `.env`, and the keys and CA folders to `shared\backups\pre-upgrade-<date>` (the ten newest are kept),
3. updates the tools whose pinned version changed, pulls the code, runs `composer install --no-dev -o`, `npm ci && npm run build`, `php artisan migrate --force`, `storage:link` and `config:cache`,
4. restarts the services and checks the site.

The backups are plain copies and contain `APP_KEY` and every secret: copy them off the server too. If an upgrade stops half-way, fix the error shown and run the command again; your data was backed up first. To go back, stop the services, put the backed-up files back in `shared\`, and install the older ref.

The in-app backup (`C:\DMS\tools\bin\dms-artisan.cmd dms:backup`) is the supported way to make regular encrypted backups.

## Turning on HTTPS (internal CA)

1. Install with an `https://` address, finish the setup wizard in the browser over HTTP, and let it create the internal CA and the server certificate (or run `C:\DMS\tools\bin\dms-artisan.cmd dms:pki init --host=dms.example.org`).
2. Run, as Administrator:

```powershell
& 'C:\DMS\repo\deploy\windows\install.ps1' -EnableTls
```

Caddy then serves HTTPS on 443 using `shared\storage\app\pki\deploy\fullchain.pem` and `privkey.pem`, port 80 redirects, `APP_URL` becomes `https://...`, session cookies become secure, and the firewall opens 443. A scheduled task ("DMS TLS reload", 03:40 daily) restarts the web server after DMS renews the certificate (DMS renews at 03:25). With `-WithIdentity`, this step also starts the Authentication Service, which needs those same certificate files.

PCs and browsers must trust the DMS root CA. Download `/pki/root-ca.pem`, compare its SHA-256 fingerprint with the wizard, then run `certutil -addstore -f Root dms-root-ca.pem` as administrator (or deploy it by Group Policy).

## Everyday commands

```powershell
C:\DMS\tools\bin\dms-artisan.cmd dms:setup --web      # new one-time setup token (before setup is finished)
C:\DMS\tools\bin\dms-artisan.cmd about
Get-Service Dms*                                      # state of the services
Restart-Service DmsWeb, DmsPhp, DmsQueue, DmsScheduler
```

## Uninstalling

```powershell
C:\DMS\repo\deploy\windows\uninstall.ps1               # removes services, firewall rules and the task; keeps all data
C:\DMS\repo\deploy\windows\uninstall.ps1 -RemoveData   # also removes PostgreSQL and DELETES C:\DMS (asks you to type DELETE)
```

After the first form you can run the installer again and DMS comes back with the same data and the same `APP_KEY`.

## Troubleshooting

- **"must run as Administrator"**: right-click Windows PowerShell, Run as administrator.
- **"TCP port 80 is already used by ..."**: stop that program (often IIS: `iisreset /stop`, then set the site and "World Wide Web Publishing Service" to manual) or install with `-Port 8080`.
- **A download "SHA-256 mismatch" or "Authenticode ... not valid"**: the file was discarded and nothing was installed. Check for a proxy or TLS-inspecting firewall that rewrites downloads, then run again. If it keeps failing on a pinned URL, upstream may have replaced the file: use a newer `-Ref`.
- **`git fetch` fails**: check the `-Ref` name exists on GitHub and that the server can reach github.com.
- **`composer install` or `npm ci` fails**: the server needs internet access to packagist.org / github.com and registry.npmjs.org. Re-run; the logs are in `logs\install-*.log`.
- **The site does not answer**: `Get-Service Dms*`, then read `logs\DmsWeb.err.log`, `logs\DmsPhp.out.log`, `logs\php-error.log` and `shared\storage\logs\`. A blank page after an upgrade usually means a service did not start.
- **Setup token expired or lost**: `C:\DMS\tools\bin\dms-artisan.cmd dms:setup --web` (works only until setup is finished).
- **Authentication Service not running**: it needs the server certificate; do the certificates step in the wizard, then `install.ps1 -EnableTls`. Look at `logs\DmsAuthService.err.log`.
- **Agent builds from the admin console**: the build script downloads its own .NET SDK (version from `agent/global.json`) into `repo\agent\.dotnet` on the first build, so the server needs internet access then.
- **Antivirus** may slow or block `node_modules` and `php-cgi.exe`. Exclude `C:\DMS` if builds are very slow.

## Notes and limits

- Services run without a Windows profile, so temporary files go to `shared\tmp` and tool caches to `shared\runtime`.
- The small Python "agent backend" stub that the Docker stack starts is not installed on Windows (it only answers a health check and nothing in DMS depends on it).
- This installer has to be run on the machine itself. There is no remote or unattended-from-GPO mode.
- Group Policy (Samba AD) on a Windows server: Windows has no `samba-tool`, so set "Where samba-tool runs" to `ssh` in the Samba AD connection and give an existing SSH login of a Linux host with the Samba tools (a domain controller works; no root or sudo needed). Then trust its host key and run "Set up automatically" on Group Policy > Domain connection. Nothing is configured on the domain controller by hand.
