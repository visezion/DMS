# DMS Production Deployment Kit

## Install on a new server

### Ubuntu 22.04/24.04 and Debian 12 (one command)

On a fresh server, as a sudo user:

```bash
curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
```

If the menu closes at once (newer sudo versions run a piped command in the background, without keyboard input; the
installer tries to take the keyboard back and otherwise says so), start it this way, which always works:
`sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh)"`

In a terminal it opens a full-screen menu (Install, Upgrade, Configure Integrations, Manage Services, Backup & Restore,
System Diagnostics, Repair, Uninstall). Install asks for the server address and a confirmation, shows a progress screen and
installs **the newest stable release**
(a tag `vX.Y.Z`; never a pre-release or a branch unless you ask). Step-by-step guide for a test and a live server:
[`UBUNTU_GO_LIVE.md`](UBUNTU_GO_LIVE.md). Versions and releases: [`docs/RELEASING.md`](../docs/RELEASING.md).

Later, open the same menu with `sudo dms-setup` (or `sudo dmsctl menu`); `--demo` shows the screens without changing anything.
For scripts, give the answers: `... | sudo bash -s -- --url https://dms.example.org --yes` (plain text, no questions). Options: `--ref latest|vX.Y.Z|<branch>`
(default `latest`; branches only on test servers), `--dir /opt/dms`, `--port 80`, `--with-identity` (also start the Windows sign-in
Authentication Service), `--auth-port 9443`, `--repo URL`, `--yes` (no questions).

What it does (safe to run again; a re-run upgrades the existing install, with a database dump first and automatic rollback):

1. checks the server: OS (Ubuntu/Debian, amd64 or arm64), root, memory, free disk, port 80, clock synchronisation, internet;
2. asks for the address people and PCs will use, and whether to start Windows sign-in (skipped with `--url`/`--yes` or on an upgrade);
3. installs `ca-certificates curl git openssl tar gnupg age iproute2`, and Docker Engine + the compose plugin from Docker's official apt repository if they are missing, and enables the docker service;
4. downloads the newest stable release (or `--ref`) into `<dir>/repo` (default `/opt/dms/repo`);
5. runs `dmsctl install` (random database password and `APP_KEY`, build, start, migrate) or, on a re-run, `dmsctl upgrade`;
6. offers to open the ports in `ufw` when it is active, links `/usr/local/bin/dmsctl`, and prints the setup token and the next steps. No account and no default password exist: the browser wizard at `/setup` creates the first administrator.

The full output is in `/var/log/dms-install.log` (root only).

Ports to open in the server firewall: **80** (HTTP, and the redirect to HTTPS), **443** (production mode), and **9443** only with `--with-identity` (the PCs reach the sign-in service there). Database and cache are never published.

Printing (optional, pilot): the DMS server needs no new port. A print server (CUPS, optionally Samba) is a separate machine
that you run; open on **it** TCP 631 (IPP from the PCs), 445 and 135 plus the Samba RPC range (SMB printing only) and 22 from
the DMS server only. Details and the `ufw` lines: `UBUNTU_GO_LIVE.md` (A7, "a print server for the Printing module").

After install: open `http://<server>/setup`, enter the setup token, finish the wizard, then switch from testing mode (plain HTTP only, how a new server starts) to production mode (HTTPS only, HTTP redirected): `sudo dmsctl mode production`, or `sudo dms-setup` > Configure Integrations > Server mode. Add Windows sign-in later with `sudo dmsctl enable-identity` (details below). Upgrades: `sudo dmsctl version` shows the newest stable release, `sudo dmsctl upgrade` installs it. Deploying from GitHub with an approval step: `docs/RELEASING.md`.

### Windows Server

See [`deploy/windows/README.md`](windows/README.md).

---

This folder provides a practical production deployment flow for the Laravel backend in `backend/`.

## What You Get

- `scripts/deploy.sh`: release-based deployment (fetch, build, migrate, cache, switch symlink).
- `scripts/rollback.sh`: quick rollback to previous release.
- `scripts/smoke-check.sh`: post-deploy checks.
- `scripts/docker-deploy.sh`: Docker production deploy/update from GitHub.
- `scripts/install.sh`: one-command installer for a new Ubuntu/Debian server (installs Docker, clones, runs `dmsctl`).
- `scripts/dmsctl`: install, status, TLS, Windows sign-in, backup/restore, upgrade for the Docker stack.
- `scripts/bootstrap-docker-from-github.sh`: DEPRECATED wrapper around `install.sh`.
- `nginx/dms.conf`: Nginx site template.
- `supervisor/dms-queue.conf`: queue worker process template.
- `supervisor/dms-scheduler.conf`: scheduler worker process template.
- `docker/docker-compose.prod.yml`: Docker production stack (nginx, app, queue, scheduler, agent-backend, postgres, valkey).
- `docker/docker.env.example`: Docker compose env template.
- `docker/laravel.env.example`: Laravel env template for Docker mode.

## Recommended Server Stack

- Ubuntu 22.04+
- Nginx
- PHP-FPM 8.2 with required extensions (below)
- MySQL 8+ (or PostgreSQL if you prefer)
- Redis
- Supervisor

### Required PHP extensions

`ldap`, `sodium`, `fileinfo`, `intl`, `mbstring`, `openssl`, `pdo` with the driver of your database (`pdo_mysql`, `pdo_pgsql` or `pdo_sqlite`), `bcmath`, `curl`, `xml`, `zip`.
`ldap` is needed for directory sync (Active Directory, Samba AD, OpenLDAP, 389 DS) and Windows sign-in; `composer install` refuses to run without it (`ext-ldap` in `composer.json`), and `deploy/scripts/smoke-check.sh` checks it.

Ubuntu 22.04/24.04:

```bash
sudo apt-get install -y php8.2-fpm php8.2-cli php8.2-ldap php8.2-intl php8.2-mbstring php8.2-bcmath php8.2-curl php8.2-xml php8.2-zip php8.2-mysql php8.2-pgsql php8.2-sqlite3
```

Windows (XAMPP, lab only): in `C:\xampp\php\php.ini` remove the `;` in front of `extension=ldap`, then restart PHP (Apache, or `php artisan serve`).
The Docker image (`deploy/docker/php/Dockerfile`) already includes `ldap`.

## One-Time Server Setup

1. Create deployment base folders:
   - `/var/www/dms/repo`
   - `/var/www/dms/releases`
   - `/var/www/dms/shared`
2. Clone repo into `/var/www/dms/repo`.
3. Copy production env:
   - `cp /var/www/dms/repo/backend/.env.production.example /var/www/dms/shared/.env`
4. Edit `/var/www/dms/shared/.env` for your domain, DB, Redis, mail, and secrets.
5. Install Nginx site config from `deploy/nginx/dms.conf`.
6. Install Supervisor configs from `deploy/supervisor/*.conf`.

## Deploy (New Release)

Run on server:

```bash
cd /var/www/dms/repo
bash deploy/scripts/deploy.sh
```

Useful env overrides:

```bash
APP_BASE=/var/www/dms \
BRANCH=main \
RELEASES_TO_KEEP=5 \
ENABLE_ASSET_BUILD=0 \
bash deploy/scripts/deploy.sh
```

## Install with Docker

The stack is self-contained: PHP dependencies, built frontend assets and the agent/engine sources are baked into the
images, PostgreSQL 16 and Valkey 8 run on an internal network, and **only nginx publishes a port** (`APP_PORT`).

```bash
cd deploy/docker
mkdir -p /opt/dms/shared/storage
cp docker.env.example docker.env                 # set POSTGRES_PASSWORD, APP_PORT, APP_SHARED_DIR
cp laravel.env.example /opt/dms/shared/.env      # set APP_KEY, APP_URL, DB_PASSWORD (= POSTGRES_PASSWORD)
docker compose --env-file docker.env -f docker-compose.prod.yml up -d --build
docker compose --env-file docker.env -f docker-compose.prod.yml exec app php artisan key:generate --force   # first install only
docker compose --env-file docker.env -f docker-compose.prod.yml exec app php artisan migrate --force
docker compose --env-file docker.env -f docker-compose.prod.yml ps        # all services should report "healthy"
```

`deploy/scripts/docker-deploy.sh` performs the same steps (plus permission repair and cache warm-up) for updates.

### One-command install, TLS and backups (`dmsctl`)

`scripts/dmsctl` wraps the steps above for a Linux host (needs Docker with the compose plugin, openssl, curl). Full reference: `docs/strategy/SETUP_AND_PKI.md`.

```bash
deploy/scripts/dmsctl install --url https://dms.example.org   # env files with random secrets, compose up, migrate, creates the agent trust root, prints the setup token
# open http://<host>/setup, enter the token, finish the wizard (admin + MFA, server address, certificates)
deploy/scripts/dmsctl mode production                         # HTTPS only (nginx on 443, HTTP redirected) with the internal CA certificate
deploy/scripts/dmsctl mode testing                            # back to plain HTTP only (test servers); dmsctl mode shows the current mode
deploy/scripts/dmsctl status
DMS_BACKUP_AGE_RECIPIENT=age1... deploy/scripts/dmsctl backup # encrypted: DB + keys + CA + .env (never unencrypted)
deploy/scripts/dmsctl restore FILE --verify                   # check a backup without touching the system
deploy/scripts/dmsctl upgrade                                 # disk check, dump, pull, build, migrate, health check, rollback on failure, prune
```

Agent trust root: `install`, `upgrade` and `restore` (and `docker-deploy.sh`, `deploy.sh`, `deploy/windows/install.ps1` and the setup wizard) run `php artisan dms:trust-root ensure`. It creates the Ed25519 root that every agent pins and that signs the command keys, but only when none exists and no PC is enrolled yet; it never rotates and never replaces a root. Without it a new agent fails every job with `E_SIG_UNKNOWN_KID`. Check: `dmsctl status` prints `dms:trust-root status` (look for `Active root`), or Settings > Certificates & trust. A server that already has PCs and no root is only warned about (`NO TRUST ROOT`); create it on purpose with `dmsctl exec php artisan dms:trust-root init --offer-days=0` or with the button in Settings > Certificates & trust, then reinstall the agent on PCs that were installed before the root existed, with an installer built afterwards (Agent delivery refuses to build one while no root exists). A failing step is shown as a warning and never rolls back an install or upgrade. `install.sh` (menu, upgrade, repair, fresh install) then runs `dmsctl trust-check` and prints a console warning with the fix when there is still no root.

TLS files: the internal CA (or the wizard / Settings > Certificates & trust) writes `fullchain.pem`, `privkey.pem`, `ca.pem`, `ca-chain.pem` to
`${APP_SHARED_DIR}/storage/app/pki/deploy`. `docker/docker-compose.tls.yml` mounts that folder read-only into nginx and swaps in `docker/nginx/tls.conf`
(80 redirects to 443, TLS 1.2/1.3, HSTS off by default, proxy sets the `X-SSL-Client-*` headers used by the optional mutual-TLS mode). For Caddy see
`docker/Caddyfile.example` (internal CA files or automatic Let's Encrypt); for a host-level nginx point `ssl_certificate`/`ssl_certificate_key` at the same files and
copy the two `fastcgi_param HTTP_X_SSL_CLIENT_*` lines. Certificates renew automatically (scheduler, 30 days before expiry); run `dmsctl reload-proxy` afterwards.
Browsers on PCs that have not installed the root CA will warn; the Certificates page explains how to install it without Group Policy.

Local development: add the override to re-enable source bind mounts and publish Postgres/Valkey on `127.0.0.1` only:

```bash
docker compose --env-file docker.env -f docker-compose.prod.yml -f compose.dev.yml up -d --build
```

Upgrading an existing MySQL-based Docker install: the production compose now uses PostgreSQL. Dump your data first
(`php artisan` export or `mysqldump`), set `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_PORT=5432` in the shared `.env`,
add `POSTGRES_*` values to `docker.env`, and re-import. Data is not migrated automatically. See
`docs/strategy/STABILISATION.md`.

### Windows sign-in service in Docker (`dmsctl enable-identity`)

The DMS Authentication Service (`identity/auth-service`) is an optional compose service behind the profile `identity`:

```bash
dmsctl enable-identity [--port 9443]   # or: install.sh ... --with-identity
```

It builds `identity/auth-service/deploy/Dockerfile` (.NET 8, non-root), sets `COMPOSE_PROFILES=identity` and `AUTH_PORT` in `docker.env`, and publishes TCP 9443 (open it for your PC network). It reads the server certificate (`storage/app/pki/deploy/fullchain.pem`, `privkey.pem`) and the local token (`storage/app/identity/service.token`, created when you turn the service on under Windows sign-in in the dashboard) from read-only mounts.
The backend only answers the service on a loopback connection that presents that token. The container therefore shares nginx's network namespace and reaches the backend at `127.0.0.1:8000`, a loopback-only listener inside nginx that serves nothing but `/api/v1/identity/`; nothing about the backend rules is relaxed, and that listener is not published.

## Docker Deploy (One Command, GitHub-Connected) - DEPRECATED

> **Deprecated.** Use `scripts/install.sh` (see "Install on a new server" above). `bootstrap-docker-from-github.sh` now only forwards to `install.sh`; the options below (Apache, .NET, SQLite, seeders) no longer apply. `docker-deploy.sh` now defaults to `RUN_SEEDERS=0` and refuses to seed the default administrator password `admin123`; the setup wizard creates the first administrator.

Prerequisites on server:

- Debian/Ubuntu Linux server
- Root privileges or `sudo`
- Internet access to GitHub and Docker apt repository

The bootstrap script auto-installs required dependencies:

- Docker Engine
- Docker Compose plugin
- Git
- Curl + GnuPG + CA certificates
- Apache2 (enabled as reverse proxy by default)
- .NET SDK (8.0 by default, can switch to 10.0)

It may prompt for your sudo password during package installation.

For first-time install directly from GitHub on a clean server:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/bootstrap-docker-from-github.sh) https://github.com/visezion/DMS.git main /opt/dms
```

Customize bootstrap behavior:

```bash
WITH_APACHE=1 \
WITH_DOTNET=1 \
DOTNET_CHANNEL=8.0 \
APACHE_SERVER_NAME=dms.example.com \
APACHE_PUBLIC_PORT=8123 \
APACHE_TARGET_PORT=80 \
LARAVEL_DB_CONNECTION=sqlite \
bash <(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/bootstrap-docker-from-github.sh) https://github.com/visezion/DMS.git main /opt/dms
```

Optional flags:

- `WITH_APACHE=1|0` (default `1`)
- `WITH_DOTNET=1|0` (default `1`)
- `DOTNET_CHANNEL=8.0|10.0` (default `8.0`)
- `APACHE_SERVER_NAME` (default `_`)
- `APACHE_PUBLIC_PORT` (default `8123`)
- `APACHE_TARGET_PORT` (default `80`)
- `LARAVEL_DB_CONNECTION` (`mysql|pgsql|sqlite`, default keeps template value)
- `LARAVEL_SQLITE_PATH` (default `/var/www/html/storage/database/database.sqlite`)
- `AGENT_BACKEND_WORKDIR` (optional path containing `app/main.py`; Docker default `/var/www/html/agent-backend`)
- `AGENT_BACKEND_START_COMMAND` (optional launcher command)
- `AGENT_BACKEND_HOST` (optional health check host, Docker default `agent-backend`)
- `AGENT_BACKEND_PORT` (optional health check port, default `8000`)
- `AGENT_DIR` (optional host path for DMS agent source repository; default `${APP_BASE}/repo/agent`)
- `FREEZE_DIR` (optional host path for the DMS Freeze engine sources, which the agent project references; default `${APP_BASE}/repo/freeze`, mounted read-only at `/var/www/freeze`)
- `RUN_SEEDERS=1|0` (default `0`, runs `php artisan db:seed --force`; refused while the seeder password is a known default)

Seeder admin defaults:

- Seeder now uses generic env-based bootstrap credentials (no personal credentials in repo):
  - `DMS_SEED_TENANT_NAME="Default Tenant"`
  - `DMS_SEED_TENANT_SLUG=default`
  - `DMS_SEED_ADMIN_EMAIL=admin@example.com`
  - `DMS_SEED_ADMIN_PASSWORD=<your own strong one-off value>` (`admin123` is refused)
- Set these in `${APP_BASE}/shared/.env` before first deploy.
- Seeder creates the tenant plus a platform-scoped `super-admin` role and admin user if they do not exist.
- Reruns do not force-reset existing admin passwords.

Self-signup (SaaS onboarding):

- `DMS_SELF_SIGNUP_ENABLED=true|false` controls public `/admin/signup`.
- Signup creates:
  - a new active tenant (organization),
  - a tenant-scoped `super-admin` role,
  - the tenant admin user attached to that tenant.
- Tenant users are scoped to their own organization data by default.

Agent note:

- The DMS Windows agent targets `net8.0-windows`.
- Agent auto-build runs inside the `app` container. The app image now installs .NET SDK (`DOTNET_CHANNEL`, default `8.0`) and uses a Linux shell build fallback when PowerShell is unavailable.

Script source:

- `https://github.com/visezion/DMS/blob/main/deploy/scripts/bootstrap-docker-from-github.sh`

For updates after first install:

```bash
GITHUB_REPO=https://github.com/visezion/DMS.git BRANCH=main APP_BASE=/opt/dms bash /opt/dms/repo/deploy/scripts/docker-deploy.sh
```

Common command examples:

```bash
# Fresh install on custom app port and run seeders
WITH_APACHE=0 APP_PORT=8089 RUN_SEEDERS=1 \
bash <(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/bootstrap-docker-from-github.sh) \
https://github.com/visezion/DMS.git main /opt/dms

# Update existing install, set app port, and skip seeders
APP_BASE=/opt/dms GITHUB_REPO=https://github.com/visezion/DMS.git BRANCH=main APP_PORT=8089 RUN_SEEDERS=0 \
bash /opt/dms/repo/deploy/scripts/docker-deploy.sh

# Run only seeders manually later (if needed)
docker compose --env-file /opt/dms/shared/docker.env -f /opt/dms/repo/deploy/docker/docker-compose.prod.yml exec -T app php artisan db:seed --force
```

Docker mode files created on first run:

- `/opt/dms/shared/.env` (Laravel runtime env)
- `/opt/dms/shared/docker.env` (Docker compose env)

Edit both files for production secrets and ports, then re-run the same deploy command.

Service startup behavior:

- Docker service is enabled and started.
- Apache service is enabled and started when `WITH_APACHE=1`.
- App containers are started: `nginx`, `app`, `queue`, `scheduler`, `agent-backend`, `postgres`, `valkey`.
- Post-start automation runs: `migrate --force`, `db:seed --force` (default), cache warmup.

## Docker Troubleshooting

- Every page answers 500 and the brand shows "DMS" after `php artisan config:clear`
  - `shared/.env` is mode 600 (root only), so the app runs from the configuration cache. Rebuild it: `sudo dmsctl exec php artisan config:cache`. Never clear it on a Docker install; after editing `.env`, run `sudo dmsctl restart` (it re-caches) or `dmsctl upgrade --no-pull`.
- `Bind for 0.0.0.0:8080 failed: port is already allocated`
  - Ensure `/opt/dms/shared/docker.env` has `APP_PORT=80` (for Apache proxy `8123 -> 80`), then rerun deploy.
- Health check says `http://localhost/up` failed while app is up on custom port
  - Deploy now checks `http://127.0.0.1:${APP_PORT}/up` first, then falls back to `APP_URL`.
  - For first-time install, if `APP_URL` is still `http://localhost`, deploy auto-sets it to `http://127.0.0.1:${APP_PORT}`.
- `Bind for 0.0.0.0:80 failed: port is already allocated`
  - Another host service is using port `80` (often Apache/Nginx).
  - If using Apache public `8123`, disable host `Listen 80` and restart Apache, then recreate `nginx` container.
- Use SQLite in automation (no manual `.env` edits)
  - Add `LARAVEL_DB_CONNECTION=sqlite` to bootstrap/deploy command.
  - Deploy script auto-creates SQLite file from `DB_DATABASE` path before migrations.
  - If you hit HTTP 500 after switching to SQLite, fix storage ownership/permissions and clear Laravel caches.
- `APP_KEY` empty and `php artisan key:generate` fails with read-only `.env`
  - In Docker mode, `.env` is mounted read-only into the app container by design.
  - Set `APP_KEY` in `/opt/dms/shared/.env` on host, then clear/cache config.
- `Backend start command expects app/main.py` in Agent Delivery
  - DMS includes a bundled Python API at `backend/agent-backend/app/main.py` for default startup.
  - Set `AGENT_BACKEND_WORKDIR` to your Python project folder (must contain `app/main.py` for the default command), then redeploy or update `/opt/dms/shared/.env`.
  - If you override `AGENT_BACKEND_WORKDIR`, ensure that folder contains `app/main.py`.
- Agent backend not reachable after app/container recreate
  - Use the built-in `agent-backend` service in Docker compose (started automatically by deploy).
  - Service startup now uses `scripts/runtime/agent-backend.sh`, which auto-discovers valid workdirs such as:
    - `/var/www/html/agent-backend`
    - `/var/www/html/backend/agent-backend`
  - Python dependencies are installed in `/opt/agent-backend-venv` inside the app image (PEP 668 safe), and launcher uses that venv automatically.
  - Keep `AGENT_BACKEND_HOST=agent-backend` in `/opt/dms/shared/.env`.
- Agent auto-build fails with `Agent repository folder not found at: /var/www/agent`
  - Docker deploy now mounts host `AGENT_DIR` into app container as `/var/www/agent`.
  - Default host source is `${APP_BASE}/repo/agent`; override with `AGENT_DIR=/path/to/agent`.
  - Laravel runtime env is auto-corrected to `AGENT_BUILD_REPO_PATH=/var/www/agent` by default.
  - Deploy now fails fast if `${AGENT_DIR}/src/Dms.Agent.Service/Dms.Agent.Service.csproj` is missing.
  - The agent project references `freeze/src/Dms.Freeze.Client`, so deploy also mounts `FREEZE_DIR` (default `${APP_BASE}/repo/freeze`) as `/var/www/freeze` and fails fast if its client project is missing. The build script copies the engine sources into its own work folder, so the mount can stay read-only.
- Agent auto-build fails with `Permission denied` under `storage/app/agent-releases/builds/.work`
  - Deploy now auto-repairs permissions inside the running `app` container and verifies writable access as uid `82` before migrations/cache warmup.
  - This removes the need for manual `chown/chmod` after one-command install/update.
- Agent auto-build fails with `PowerShell runtime was not found inside the app environment`
  - Auto-build no longer requires PowerShell on Linux: it falls back to `backend/scripts/build-agent.sh`.
  - Rebuild and restart the app image so .NET SDK is present in the container:
    `docker compose --env-file /opt/dms/shared/docker.env -f /opt/dms/repo/deploy/docker/docker-compose.prod.yml up -d --build app nginx queue scheduler agent-backend`
- Agent auto-build fails with `.NET SDK was not found in the app runtime`
  - Ensure app image was rebuilt after pull and that `dotnet` exists in app container:
    `docker compose --env-file /opt/dms/shared/docker.env -f /opt/dms/repo/deploy/docker/docker-compose.prod.yml exec -T app dotnet --list-sdks`
- AI Runtime shows offline while `queue`/`scheduler` containers are up
  - Docker queue/scheduler now write heartbeat files in `storage/runtime`.
  - Redeploy so compose uses `scripts/runtime/queue-worker.sh` and `scripts/runtime/scheduler-worker.sh`.
  - Verify files exist in shared storage:
    - `/opt/dms/shared/storage/runtime/queue-heartbeat`
    - `/opt/dms/shared/storage/runtime/scheduler-heartbeat`
- `.env` parse error for AGENT_BACKEND_START_COMMAND
  - If you set this value manually in `.env`, wrap it in quotes:
    `AGENT_BACKEND_START_COMMAND="python -m uvicorn app.main:app --host 127.0.0.1 --port 8000"`.
  - `deploy/scripts/docker-deploy.sh` now normalizes this value to a quoted dotenv-safe format on each run.
- MySQL migration error `SQLSTATE[HY000]: 1419` while creating triggers
  - The Docker MySQL service is configured with `--log-bin-trust-function-creators=1`.
  - Recreate MySQL service so the option is applied, then rerun migrations.

## Rollback

Rollback to previous release:

```bash
cd /var/www/dms/repo
bash deploy/scripts/rollback.sh
```

Rollback to a specific release folder name:

```bash
APP_BASE=/var/www/dms \
bash deploy/scripts/rollback.sh 20260313_171500
```

## Smoke Check Only

```bash
bash deploy/scripts/smoke-check.sh /var/www/dms/current/backend
```

## Notes

- Keep `APP_DEBUG=false` in production.
- Keep queue/scheduler always running via Supervisor.
- Ensure `/var/www/dms/shared/storage` is writable by your web user.
- Run backups for DB and shared storage on schedule.
- Video tutorials (Docs > Video tutorials): the MP4 files are not in git. Copy them into `storage/app/tutorials` (Docker: `<install folder>/shared/storage/app/tutorials`, for example `/opt/dms/shared/storage/app/tutorials`; make the files readable, e.g. `chmod 644`). Another folder can be set with `DMS_TUTORIALS_PATH`. Only the 45 file names in `App\Support\Docs\TutorialVideos` are served.
- Group Policy (Samba AD): nothing is set up on the domain controller by hand. Add the Samba AD connection (domain controllers, base DN, realm, NetBIOS name) and enable it; then open Group Policy > Domain connection and run "Set up automatically" with the domain's built-in Administrator login. DMS creates its Windows sign-in account with only the rights it needs and keeps the Administrator login (encrypted) for Group Policy, because Samba writes GPO files correctly only for that account. The Docker image includes `samba-tool` (channel "local"; the containers need TCP 389 and 445 to the DC, and the DC name must resolve inside them). A Windows DMS server uses channel "ssh": give an existing SSH login of a Linux host with the Samba tools (a DC works) and trust its host key on the Domain connection page.

## GitHub Actions Integration

Pushes to `main` never deploy. Pull requests and `main` run the checks (Backend, Agent and engine, Licences, CodeQL). A tag
`vX.Y.Z` runs `.github/workflows/release.yml`, which publishes the GitHub release only after every check passed, and then
`.github/workflows/deploy.yml` installs that stable release on your server (`dmsctl upgrade --version vX.Y.Z` over SSH,
with a pinned host key and an approval step). Deployment is off until you add the secrets `DEPLOY_HOST`, `DEPLOY_USER`,
`DEPLOY_SSH_KEY` and `DEPLOY_KNOWN_HOSTS`. Setup, the restricted sudo rule and the approval environment:
[`docs/RELEASING.md`](../docs/RELEASING.md). The old push-to-main workflow (`ci-cd.yml`) was removed.
