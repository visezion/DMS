# Stabilisation: CI, licences, deployment hygiene

Date: 2026-12-01. Scope: build/test/release automation and Docker deployment. No application, agent or engine code was changed.

## 1. What changed

### CI (`.github/`)
| File | Purpose |
|---|---|
| `workflows/backend.yml` | PHP 8.2 (composer.json `^8.2`), cached `composer install`, PHPUnit (in-memory SQLite) with a known-failure allow-list, plus a separate `composer audit --locked` job. |
| `workflows/agent-engine.yml` | `windows-latest`; `dotnet test` on `agent/Dms.Agent.sln` and `freeze/Dms.Freeze.sln`. Each restores with its own `NuGet.Config`. The kernel driver (`freeze/driver`) is in neither solution and is not built. |
| `workflows/licences.yml` | Runs `.github/scripts/licences.py`: generates `THIRD-PARTY-NOTICES.md` (uploaded as an artifact) and fails on GPL/AGPL/SSPL/BUSL/unknown licences in production dependencies. |
| `workflows/release.yml` | On tag `v*` (or manual): tests, publishes agent service and engine service/console as self-contained win-x64, zips them, writes `SHA256SUMS.txt`, uploads artifacts. Signing is a marked TODO (internal-PKI plan); no secrets in the repo. |
| `workflows/ci-cd.yml` (existing) | Removed on 2026-12-07: it duplicated the backend tests and deployed every push to `main`. Deployment is now `deploy.yml`, called by `release.yml` for stable releases only (docs/RELEASING.md). |
| `scripts/check-known-failures.php`, `known-backend-failures.txt` | Allow-list comparison (see below). |
| `scripts/licences.py`, `licence-overrides.json` | Licence generator/policy; overrides file is empty (`{}`). |

All runners are free GitHub-hosted; actions are pinned to major versions (`checkout@v4`, `setup-php@v2`, `setup-dotnet@v4`, `cache@v4`, `upload-artifact@v4`, `setup-node@v4`).

### Licence policy
- Composer: `composer licenses --no-dev`. NuGet: `dotnet list package --include-transitive` plus the `.nuspec` of each restored package (test projects excluded). npm: `license-checker` runs only if `backend/package.json` has `dependencies`; it currently has only `devDependencies`, so it is skipped.
- A package passes if at least one offered alternative is permissible; the first permissible one is recorded as the election. `nette/schema` and `nette/utils` (BSD-3-Clause / GPL-2.0 / GPL-3.0) are therefore recorded as BSD-3-Clause automatically.
- Local dry run: 109 production packages (77 composer, 32 NuGet), zero violations.
- `THIRD-PARTY-NOTICES.md` is generated in CI and not committed. Commit it (or attach to releases) once the owner wants it shipped with the product.

### Deployment (`deploy/docker/`)
- `docker-compose.prod.yml` rewritten:
  - PostgreSQL 16 replaces MySQL 8.4 (matches `backend/.env.example` and `backend/docker-compose.yml`).
  - Valkey 8 replaces Redis 7; service has a `redis` network alias so existing env values still resolve.
  - No DB/cache ports are published. Only nginx publishes `APP_PORT`.
  - No source bind mounts. Only `storage/` and the `.env` file (state/config) are mounted.
  - Healthchecks on app, queue (heartbeat file), agent-backend, nginx, postgres, valkey; `depends_on: service_healthy` for the data stores.
- `compose.dev.yml` (new) re-adds source mounts and publishes Postgres/Valkey on `127.0.0.1` only.
- `php/Dockerfile` is now multi-stage: `assets` (npm build), `app` (composer install `--no-dev`, code, agent and freeze sources baked in), `web` (nginx with `public/`).
- `docker.env.example`, `laravel.env.example`: Postgres/Valkey values; `POSTGRES_PASSWORD` is required by compose.
- `scripts/docker-deploy.sh`: removed the host-side `composer install` and Node build steps (now inside the image build). Everything else is unchanged.
- Root `.dockerignore`: no longer excludes `agent/` (needed for the image), excludes `.env*`, `bin/obj`, `dist`, `freeze/driver`.
- `deploy/README.md`: new "Install with Docker" section and migration note.

## 2. Running CI locally

```bash
# Backend (as CI does)
cd backend && cp -n .env.example .env && composer install
vendor/bin/phpunit --log-junit /tmp/junit.xml || true
php ../.github/scripts/check-known-failures.php /tmp/junit.xml ../.github/known-backend-failures.txt
composer audit --locked

# Agent + engine (Windows)
dotnet test agent/Dms.Agent.sln -c Release
dotnet test freeze/Dms.Freeze.sln -c Release

# Licences (after composer install --no-dev and dotnet restore of both solutions)
python .github/scripts/licences.py --out THIRD-PARTY-NOTICES.md

# Compose sanity
cd deploy/docker && cp docker.env.example docker.env && docker compose --env-file docker.env -f docker-compose.prod.yml config
```
`act` can run the Linux jobs; the Windows jobs need a Windows machine.

## 3. Backend test baseline

The 7 pre-existing failures were investigated. All are application gaps that the tests describe correctly, not wrong expectations, so fixing them means behaviour changes in controllers other work is editing. They are tracked in `.github/known-backend-failures.txt` instead:

| Test(s) | Root cause |
|---|---|
| `..._extensionless_exe_artifact_name` (device, group) | `PackagePayloadBuilder` and `AdminConsoleController` decide install type only from the file extension; a file named `download` with `package_type=exe` is rejected. Fix: fall back to `package_type`. |
| `software_inventory_matches_notepad_architecture_variant...` | Managed-package matching in `collectSoftwareInventorySummary` does not normalise `(64-bit x64)` suffixes. |
| `policy_catalog_includes_recurring_power_schedule_preset` | No `recurring_power_schedule` preset exists in the catalog (the UI has Daily Shutdown/Reboot options only). |
| `scheduled_task_dispatch_payload_escapes_embedded_quotes`, 2x `PolicyJobRerunNormalization` | Dispatch and rerun no longer backslash-escape embedded `"` in `scheduled_task` commands. Confirm intent with the agent side before "fixing" (it may have been removed deliberately). |

CI fails on any new failure, and also when a listed test starts passing, so the list only shrinks. Open item for the owner: either implement these four behaviours or delete the obsolete tests.

## 4. Decision notes

**PostgreSQL.** `.env.example` and the dev compose already used pgsql while production compose shipped MySQL, so production ran a database the team does not develop against. Postgres 16 is permissively licensed, and the dev setup already uses it. Caveat: CI tests on SQLite only; Postgres-specific behaviour (and the MySQL-flavoured `--log-bin-trust-function-creators` flag that was removed) is not covered. Add a Postgres service job to `backend.yml` when time allows. Existing MySQL installs need a manual data migration.

**Valkey instead of Redis.** Redis 7.4+ is under RSALv2/SSPL (Redis 8 adds AGPL); Redis 7.2 and earlier is BSD. Valkey is the BSD-3 Linux Foundation fork, wire-compatible, and phpredis works unchanged. Pinned to the 8.x line. Switch back by changing the image if a customer insists on Redis.

**`backend/agent-backend` (Python/FastAPI).** It is a 19-line stub: `GET /` and `GET /health` returning static JSON. Nothing in the Laravel app calls it for work; the admin console only has a "start/probe agent backend" feature that checks the port. It forces Python, a venv, and `fastapi`/`uvicorn` into the PHP image and an extra container. Recommendation: remove it (script, compose service, venv install in the Dockerfile, the admin probe/start code). It is kept for now, flagged as a removal candidate in compose. Removing it touches `AdminConsoleController` and views, so do it in a coordinated change.

**Agent builds in the image.** Agent and freeze sources are copied into the app image, so the in-app builder still works without source mounts. This does not fix the finding that agents are built on the production server (the image also ships the .NET SDK); the release workflow is the replacement path.

## 5. Remaining gaps
- Release artifacts are unsigned (TODO in `release.yml`; needs the internal-PKI code-signing certificate in a protected GitHub Environment). Existing install/update flow still builds on the server and does not consume CI artifacts or checksums.
- Not verified locally: Docker image builds and `docker compose up` (no Docker run here); the GitHub workflows themselves (no runner). Validate by opening a PR. `licences.py` and the allow-list checker were run locally.
- Healthchecks assume `wget` exists in the nginx/alpine images (it does) and that the worker scripts write `storage/runtime/queue-heartbeat` (they do). The `app` check only confirms php-fpm accepts connections.
- Postgres is not exercised in CI. No Postgres backup/restore job or documentation yet. Valkey has no password (internal network only); add `--requirepass` if the network is shared.
- `composer audit` may fail on existing advisories once it first runs; triage rather than disabling.
- Deployment runs only from `release.yml` after every check passed on the tagged commit (`deploy.yml`, approval environment `production`). Make the backend, licence and agent checks required for `main` via branch protection (docs/RELEASING.md).
- Dependabot/Renovate, SBOM (CycloneDX) and secret scanning are not set up.
- GitHub repository settings required: see the report (branch protection with required checks "Backend / Tests", "Backend / Composer audit", "Agent and engine / dotnet test", "Licences / ...", and Actions enabled with read-only default token).
