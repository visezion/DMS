# 07 - Target Platform Architecture for DMS

Status: research / proposal. No code was changed. Research date: 2026-12-01.
Convention: **[F]** = fact (file path or URL cited), **[A]** = assumption or estimate, **[R]** = recommendation.

---

## 1. Summary

1. **Keep one deployable core: a modular monolith** (Laravel, one codebase, one database, enforced module boundaries) plus **one small satellite: an Agent Gateway / Relay** (stateless, the same binary runs in the datacentre and at branches). Do not split into microservices: the team is small, the product must install with one command, and every extra network hop is a new failure mode and attack surface.
2. **PostgreSQL becomes the only supported database.** It is already the `.env.example` default, but the compose file ships MySQL 8.4 - an inconsistency to resolve now. Telemetry uses native time partitioning with drop-partition retention. TimescaleDB and ClickHouse are optional later accelerators, never required. Queue and cache on **Valkey** (BSD) or Redis.
3. **Agent channel: HTTPS with per-device Ed25519 request signing (already built) stays the baseline, with mTLS turned on by default.** First fix the load profile (jitter, delta check-ins, heartbeat/inventory split), then add an **optional WebSocket "nudge" channel via the Gateway** for instant actions (remote, classroom). Reject EMQX (BSL, clustering needs a paid licence) and gRPC. Mosquitto is licence-clean but adds a second protocol, ACL system and broker for little gain.
4. **Relay/edge node** = the Gateway binary in relay mode: store-and-forward, content-addressed file cache, cached signed envelopes. Because command envelopes are already Ed25519-signed, an untrusted relay is safe by design (it can withhold, not forge).
5. **Tenancy:** single-organisation install as the default, with an Organisation > Site > Group hierarchy. Put `tenant_id` on every table now and enforce it with PostgreSQL row-level security as defence in depth, so a multi-tenant/MSP edition is configuration of the same code. Hard-isolation customers get a separate install.
6. **Integrations** go through a first-class **Connector framework** (manifest, JSON-schema config, health check, enable/disable, outbox). Nothing optional is ever on the check-in hot path.
7. **Deployment:** prebuilt, signed, version-pinned container images and a `dmsctl` tool (install, wizard, upgrade, rollback, backup, restore) on a Linux host or VM appliance. Today's deploy bind-mounts source code and builds the agent on the production server; that must go.
8. **Security gaps found in the repo:** (a) the command-signing private key is a plain base64 file on disk; (b) mTLS is off by default; (c) agent releases carry only a SHA-256, no signature, and are built on the prod host; (d) the audit hash chain is racy and does not cover the actor; (e) no WebAuthn. All fixable with free components.
9. **Licences:** the recommended stack is OSI-open or permissive. Avoid EMQX >= 5.9 (BSL), HashiCorp Vault >= 1.15 (BSL), and TimescaleDB Community features (TSL) as a hard dependency. Redis 8 offers AGPL; prefer Valkey.

---

## 2. Current runtime assessment

### 2.1 Facts

| Area | Finding | Source |
|---|---|---|
| Stack | Laravel `^11.0`, PHP `^8.2`, Sanctum. No Horizon, Reverb or Octane in composer.json | `backend/composer.json` |
| Deployment | Two modes: release-symlink deploy (nginx, php-fpm, supervisor) and Docker compose with `app, queue, scheduler, agent-backend, nginx, mysql 8.4, redis 7` | `deploy/README.md`, `deploy/docker/docker-compose.prod.yml` |
| Source in containers | Compose bind-mounts backend, agent and freeze source into the app container (image not immutable). The app image carries the .NET SDK and builds agents on the server | compose file, `deploy/docker/php/Dockerfile`, `backend/app/Services/AgentBuildService.php` |
| DB | `.env.example` says `pgsql`; compose ships `mysql:8.4` and publishes ports 3306 and 6379 to the host. Audit append-only triggers exist for sqlite and pgsql | `backend/.env.example`, compose, migration `2026_02_19_154501_make_audit_logs_append_only.php` |
| Queue, cache, session | `.env.example`: queue=redis, cache=redis, session=database. `config/queue.php` falls back to `database`. Only 5 job classes exist (intelligence, autonomous decision, backfill) | `.env.example`, `config/queue.php`, `app/Jobs/` |
| Scheduler | `schedule:run` in its own container: protection maintenance dispatch every minute, prune daily, approval expiry sweep | `routes/console.php`, `scripts/runtime/scheduler-worker.sh` |
| Real-time | `BROADCAST_CONNECTION=log`, i.e. no real-time channel; UI is request/response | `.env.example` |
| File storage | `FILESYSTEM_DISK=local` on one host volume; agent builds under `storage/app/agent-releases` | `.env.example`, `AgentBuildService.php` |
| Agent transport | Agent polls `POST /api/v1/device/checkin` every `CheckinIntervalSeconds` = 60 (server may set 15-300 s). Also `/device/heartbeat`, `/device/job-result`, `/device/behavior-log` (throttle 300/min), `/device/keyset` | `agent/src/Dms.Agent.Service/appsettings.json`, `Worker.cs` L90-135, `ApiClient.cs`, `backend/routes/api.php` L38-40, `DeviceCheckinController.php` L1655 |
| Per-check-in work | Validate body, load device, rewrite `devices.tags` JSON (inventory, diagnostics, protection merged in), update `last_seen_at`, dispatch an intelligence-build job, ingest protection report, sign and return job envelopes; nonce window 300 s | `DeviceCheckinController.php` L106-176, L1644 |
| Request auth | Per-device Ed25519 request signing (nonce + body hash). `DMS_ENFORCE_MTLS` default false | `ApiClient.cs` L640-690, `DeviceRequestAuthService.php`, `config/dms.php` |
| Command signing | Ed25519 envelopes (`kid`, `alg`) via libsodium; keyset at `/device/keyset`; private key read from a file path in key metadata (base64, plaintext) | `CommandEnvelopeSigner.php` L100-119 |
| Agent releases | `agent_releases` has `size_bytes` and `sha256` only; build runs on the server through PowerShell/sh | migration `2026_02_19_231000`, `AgentBuildService.php` |
| Audit | Hash chain: `prev_hash` = latest row's hash via `latest('id')->first()` (no lock). `row_hash` covers action, entity, before/after, prev_hash, request id, IP, UA, time but not `actor_user_id` / `actor_device_id` | `app/Services/AuditLogger.php` |
| Tenancy | `Tenant` model exists; `tenant_id` added only to a few tables (agent_releases, control_plane_settings, jobs and some domain tables); devices, policies, protection_* not scoped | migrations `2026_03_16_*`, `app/Models/Tenant.php` |
| Admin auth | TOTP MFA + `TotpService`; roles/permissions; `ApprovalRequest` and an approval guard for protection | migrations, `TotpService.php`, `ProtectionApprovalGuard.php` |
| Extra runtime | A Python `agent-backend` service (uvicorn, `app/main.py`) runs beside Laravel | `scripts/runtime/agent-backend.sh` |
| Agent resilience | 3 retries per cycle, escalating recovery delay, local behaviour spool, local autonomous remediation, protection engine works without server | `Worker.cs`, `docs/architecture/architecture.md` |
| Doc drift | architecture.md mentions Horizon and MeshCentral, but Horizon is not installed | architecture.md vs composer.json |

### 2.2 Load estimate for 5,000 agents

Assumptions **[A]**: interval 60 s; 60-150 ms average server time per authenticated check-in (PHP-FPM, 2-4 SQL statements, sodium verify); `tags` JSON rewrite on every check-in; no agent jitter (not verified in `Worker.cs`).

| Metric | 500 agents | 5,000 agents | 20,000 agents |
|---|---|---|---|
| Check-ins/s (avg) | 8 | **83** | 333 |
| Check-ins/day | 0.72 M | **7.2 M** | 28.8 M |
| PHP workers needed (avg, 100 ms) | <1 | ~8 | ~33 |
| After outage/reboot herd (x10, no jitter) | ~8 | **~80** | ~330 |
| `devices` row updates/s (wide JSON row) | 8 | 83 | 333 |
| Queue jobs/s if intelligence job queued each check-in | 8 | 83 | 333 |
| Nonce keys in cache (300 s window) | 2.5 k | 25 k | 100 k |

Reading: average load at 5,000 agents is fine for one decent server (4-8 vCPU) if per-check-in work is reduced. The risks are not the averages:
- **Hot-row churn:** every check-in updates a wide `devices` row with a JSON column, producing heavy dead tuples and vacuum pressure. Move presence (`last_seen_at`, status) to a narrow `device_presence` table (or Valkey with periodic flush); write inventory/diagnostics only on change or daily.
- **Thundering herd:** synchronised 60 s ticks align after a restart. Add +/-20% jitter and server-driven back-off (the server already returns the interval).
- **Job per check-in:** move intelligence dispatch to scheduled batches.
- **Single host for everything:** app, queue, scheduler, DB, Redis, files; no HA, no read scaling.
- **Slow links:** full JSON every 60 s over a 128 kbps branch link is wasteful; delta/ETag responses fix it.

### 2.3 Telemetry and DB growth

Assumptions **[A]**: 20 behaviour events per device per hour, about 1 KB per row including indexes (`device_behavior_logs` has a composite index on device, type, time **[F]**); 4 snapshot/score rows per device per day at about 5 KB.

| | 500 | 5,000 | 20,000 |
|---|---|---|---|
| Behaviour events/day | 0.24 M | 2.4 M | 9.6 M |
| Storage/day | 0.24 GB | **2.4 GB** | 9.6 GB |
| 90-day retention | 22 GB | **216 GB** | 864 GB |
| Snapshots/scores per day | 10 MB | 100 MB | 400 MB |

A single unpartitioned table at 200+ GB is operable, but retention `DELETE` becomes the problem. Use time partitioning (retention = drop partition), agent-side sampling/aggregation, and per-event-type retention settings in the UI.

### 2.4 Single-server assumptions to remove
Local disk for packages/releases; `storage` shared by bind mount between containers (one host only); scheduler must be a single instance (no leader lock verified); sessions in DB; audit chain read-modify-write; agent has one `ApiBaseUrl` (no failover list).

---

## 3. Target architecture

### 3.1 Decision: modular monolith plus gateway

- One team, one release train. Microservices multiply deployment units, version skew and distributed transactions (approvals, jobs and audit must be atomic).
- The customer is the operator: every extra service is install, upgrade and backup burden. "One command install" is a hard requirement.
- Existing code is a Laravel monolith with `app/Domain/*` and `app/Services/Protection/*`, the seeds of modules.
- Separate only what has a different runtime profile: the **Agent Gateway** (many long-lived connections, bulk ingest, runs on small branch boxes) and **workers** (same code, different process).
- Extract a module only on proven independent scaling or isolation need (candidates: telemetry ingest, remote-session broker).

### 3.2 Text diagram

```
                       Admins (browser, WebAuthn/TOTP, optional SSO)
                                   | HTTPS
                          +--------v--------+
                          |  Reverse proxy  |  Caddy (ACME vs internal CA) or nginx
                          +---+---------+---+
                admin/API     |         |  agent traffic (mTLS)
        +---------------------v--+   +--v--------------------------+        Branch / campus / offline site
        | DMS Core (Laravel)     |   | Agent Gateway (stateless)   |<-------+------------------------+
        | modular monolith       |<--+ mTLS termination, Ed25519   |        | Relay (same binary)    |
        | web+API (php-fpm)      |   | verify, batching, rate limit|        | store & forward        |
        | workers (queues)       |   | WebSocket nudge             |        | content cache (SHA-256)|
        | scheduler (leader)     |   +-------------+---------------+        | envelope cache         |
        +----+-----------+-------+                 |                         +-----------+------------+
             |           |                         | internal API / queue                | HTTPS
   +---------v--+  +-----v-------+  +--------------v-+                                  v
   | PostgreSQL |  | Valkey      |  | File/object    |                          Windows agents
   | partitioned|  | queue, cache|  | store (disk or |                          (poll or WS nudge,
   | telemetry  |  | locks,pubsub|  | S3-compatible) |                          local spool, DMS Freeze)
   +-----+------+  +-------------+  +----------------+
         |
   pgBackRest / restic -> backup target
   Optional: step-ca (PKI), OpenBao (secrets), Prometheus/Loki, ClickHouse (analytics), Meilisearch (search)
```

### 3.3 Module map

Rule **[R]**: each module is `App\Modules\<Name>` with `Contracts/`, `Models/`, `Services/`, `Http/`, `Database/migrations`, `Policies`. Cross-module calls only via contracts or domain events; no cross-module Eloquent relations; enforce with deptrac (MIT) in CI; table prefix per module.

| Module | Owns | Seed in repo today |
|---|---|---|
| Platform (core) | Settings & Integrations, setup wizard, orgs/sites, feature flags, module registry, audit, secrets, notifications | `ControlPlaneSetting`, `AuditLogger`, `KeyMaterial`, `Tenant` |
| Identity & Access | admins, roles, MFA/WebAuthn, SSO connectors, approvals/SoD, API tokens | `User`, `Role`, `Permission`, `TotpService`, `ApprovalRequest` |
| Devices & Inventory | registry, enrollment, groups, hardware/software inventory, presence, device keys | `Device`, `DeviceGroup`, `EnrollmentToken`, `DeviceIdentity` |
| Agent Channel | check-in API, envelopes, device job queue, keyset, gateway protocol, relay registry | `DeviceCheckinController`, `CommandEnvelopeSigner`, `DmsJob`, `JobRun` |
| Policy & Compliance | policies, versions, rules, evaluation, drift | `Policy*`, `ComplianceResult` |
| Software & Patch | package catalogue, rings, patch status, file distribution | `PackageModel/Version/File`, `PackagePayloadBuilder` |
| Protection | DMS Freeze state, commands, maintenance windows, recovery | `App\Services\Protection\*`, `protection_*` |
| Remote | session broker (MeshCentral/RDP/own), consent, session metadata | `Domain/RemoteConnect` |
| Classroom | rooms, timetable, lock/broadcast, student device groups | new |
| Network | discovery, SNMP, IPAM-lite, WoL | `WakeOnLanPlanner` |
| Assets & Lifecycle | asset records, warranty, procurement, barcodes | new |
| Security | risk, findings, incidents, correlation, baselines | `Domain/Risk`, `Correlation`, `ThreatFinding`, `Behavior*` |
| ITSM | tickets, SLA, catalogue, change linking | new |
| Automation | workflows, runbooks, triggers, autonomous response | `Domain/Autonomy`, `Remediation` |
| AI | assistant, investigations, recommendations; pluggable local/remote LLM; guardrails | `Domain/Assistant`, `AiInvestigation`, `ActionGuardrail` |
| Backup | endpoint backup policies and DMS self-backup orchestration | new |
| Telemetry | ingest, partition management, retention, aggregates, export | `device_behavior_logs`, `EndpointIntelligence` |

Build order: Platform, Identity, Devices, Agent Channel, Telemetry first (everything depends on them); the rest are plug-in modules registering routes, permissions, menus and scheduled tasks through a `ModuleServiceProvider`.

### 3.4 Integration (connector) framework

Goal: LDAP/AD, Entra/OIDC, SMTP, Slack/Teams/webhook, SIEM/syslog, MeshCentral, NetBox, Zabbix, backup targets, LLM providers, ticketing, SMS - all optional, UI-configured, never required for a core flow.

Contract sketch (PHP, in-process v1):
```php
interface Connector {
  public static function manifest(): Manifest;           // id, version, category, capabilities[], config JSON-Schema, secrets[], min_core
  public function validate(array $config): ValidationResult;
  public function health(ConnectorContext $ctx): Health;  // ok|degraded|down + reason + latency
  public function handle(ConnectorEvent $e): Outcome;     // event-driven connectors
}
// capability interfaces: IdentityProvider, Notifier, TicketSink, SiemSink, SecretsProvider, FileStore, LlmProvider, InventorySource
```
Rules:
- **Capability-typed:** core depends on `Notifier`, never on a vendor. No connector means a no-op or a UI hint.
- **Config schema generates the settings UI** (JSON Schema + UI hints), stored in `connector_instances(id, tenant_id, connector, config, secret_refs, enabled, state)`. Secrets go through the secret store, not config JSON.
- **Health checks** every 5 min by default plus on-demand "Test"; states `unconfigured > enabled > degraded > disabled`; circuit breaker with back-off; single Integrations page; metrics export.
- **Outbox:** outbound effects are written to `integration_outbox` in the same DB transaction as the domain event and delivered by workers with retry and dead-letter. The check-in path never calls an external system synchronously.
- **Enable/disable/uninstall** without destructive migrations; disabling never deletes data; per-connector kill switch.
- **Out-of-process v2:** the same manifest over a small HTTP/JSON contract (HMAC-signed webhooks in, REST out) so third parties and commercial add-ons ship without PHP and without running inside the core process.
- **Packaging:** connectors are Composer packages discovered via `extra.dms-module`; licence-gated commercial modules use an offline-verifiable signed licence file (Ed25519, same primitive already in use).

### 3.5 Tenancy

Options: single-tenant per install, shared multi-tenant, or both. **[R] Both, default single.**
- Hierarchy: Organisation (tenant) > Site/Campus > Building/Room > Group. Policies, packages and settings inherit downwards with overrides at any level. Admin scope is a node in the tree.
- `tenant_id NOT NULL` on every business table now; today only a few tables have it **[F]**, so each missed table is a later leak risk and a heavy backfill.
- Defence in depth: PostgreSQL row-level security keyed on `SET LOCAL app.tenant_id` per request and job; global Eloquent scope as first line; CI test that every model is scoped.
- Hard isolation (e.g. an MSP's bank customer) = separate install; the one-command install makes this cheap. Per-tenant data-encryption keys allow crypto-shredding.
- Device identity binds to tenant and site at enrollment (token carries both; embedded in the device certificate SAN).

---

## 4. Agent channel decision

| Option | Pros | Cons | Verdict |
|---|---|---|---|
| HTTPS polling (today) | Passes every proxy, offline-tolerant, stateless, implemented and signed | Latency = interval, constant load, wasteful on slow links | **Baseline; optimise** |
| HTTPS long-poll | Near-instant, plain HTTP | Holds a PHP-FPM worker per agent; impossible at scale outside a non-FPM gateway | Only inside the Gateway |
| WebSocket (mTLS) via Gateway | Instant nudge, bidirectional, 443 | Needs an evented server; reconnect logic; some TLS-inspecting proxies break it | **Optional nudge channel (phase 3)** |
| MQTT with Mosquitto | Light, QoS | Second protocol and broker, per-client ACLs, port 8883 often blocked, identity must map to device keys. Licence EPL-2.0 or BSD-3 (current notices) | Not needed |
| MQTT with EMQX | Rich, scalable | **BSL 1.1 from 5.9.0 (announced 2025-05-07); single node free, multi-node clusters need a licence** | **Reject** |
| gRPC | Typed, streaming | HTTP/2 plus TLS-inspection issues, tooling weight, no gain here | Reject |

Decision **[R]**:
1. **Phase 1 (no protocol change):** jitter, `Retry-After`, server-set interval per device class (labs 120 s, servers 30 s), conditional check-in (`If-None-Match` on policy/job version, `204` when nothing changed), split `heartbeat` (about 200 B) from `inventory` (daily/on change) and `behavior` (batched, gzip).
2. **Phase 2:** Gateway terminates mTLS, verifies request signatures, batches writes, applies per-device rate limits; PHP core is called only for state changes.
3. **Phase 3:** optional WebSocket carrying only nudges ("check in now", "session waiting"). Data and commands still travel over the signed HTTPS path, so there is one security model and the WS channel can be down without functional loss.
4. Agent config becomes an ordered endpoint list (core, gateway, relays) with failover; today it is a single `ApiBaseUrl` **[F]**.

---

## 5. Relay / edge nodes

Purpose: branches with slow or intermittent WAN, offline campuses, less server load and fewer WAN bytes.
- **Same Gateway binary in relay mode** (a single static executable: Linux container, Windows service on a branch server, or an elected workstation as last resort). Enrolled with its own client certificate from the internal CA.
- Functions: terminate agent connections locally; **store-and-forward** check-ins and telemetry in an embedded store (SQLite) with batching and compression; **cache signed envelopes** (verifiable offline with the keyset; they carry expiry **[F]**); **content-addressed file cache** (packages, agent updates, Freeze engine releases) with pull-through from core once per branch.
- The relay holds **no signing keys and no DB credentials**: compromise yields DoS or replay of expiring, nonce-bound data, not command forgery.
- Offline: the agent already works without a server **[F]**; the relay lets a campus keep serving cached jobs and packages during WAN loss; results queue and replay with idempotency keys (`idempotency_key` exists in job-result **[F]**).
- Topology Org > Site > Relay; the check-in response hands the agent its relay list.

**File distribution / P2P:** start with relay pull-through cache, HTTP Range/resume and SHA-256 verification. Optionally use Windows Delivery Optimization / BranchCache (built in, no licence cost). Do not build a custom P2P protocol until measured WAN cost justifies the security and support surface.

---

## 6. Data and telemetry design

- **Primary DB: PostgreSQL 16/17.** Already the `.env.example` default; native partitioning, row-level security, `jsonb` with GIN, advisory locks, free HA (streaming replication, Patroni). Dropping MySQL/MariaDB removes a test matrix and the current mismatch **[F]**.
- **Table classes:**
  1. Relational core (devices, policies, jobs, users): normal tables, narrow hot rows.
  2. Presence (`device_presence`: device_id, last_seen, status, ip, agent_version): tiny, UNLOGGED or Valkey-backed with periodic flush.
  3. Time series and events (behaviour logs, protection events, metric samples): **partitioned by day/week**, BRIN on time plus btree on `(device_id, time)`; managed by `pg_partman` or a small in-app manager; retention = detach/drop; per-type retention in UI.
  4. Snapshots (inventory, health score): latest row plus history table, written on change.
  5. Audit: own schema and DB role (INSERT only), hash-chained (8.5).
- **TimescaleDB:** the core is Apache-2.0, but compression and continuous aggregates are under the Timescale License (TSL); the "Apache 2 Edition" lacks them (https://www.tigerdata.com/docs/about/latest/timescaledb-editions). TSL prevents offering it as a hosted service; fine for self-use but a licence ambiguity for an owner who may ship an appliance or commercialise. **[R] Do not depend on it.** Native partitioning plus rollup tables cover 5,000-20,000 devices.
- **ClickHouse** (Apache-2.0, https://github.com/ClickHouse/ClickHouse/blob/master/LICENSE) as an optional analytics sink once events exceed about 10^9 rows or 1 year+ reporting is wanted; fed through the connector/outbox framework. Never required for core screens.
- **Search:** PostgreSQL full-text plus `pg_trgm` in v1; optional Meilisearch connector later.
- **Job orchestration:** keep `jobs / job_runs / job_events` plus signed envelopes as the device-facing model; add rollout rings and concurrency waves (exist for maintenance), per-job TTL (exists), and a workflow engine (DAG with approvals) in Automation on the same tables and Laravel queues. No Temporal/Airflow now.
- **Queues:** Laravel on Valkey/Redis; separate queues `default`, `ingest`, `intelligence`, `integrations`, `mail`; Horizon (MIT) optional.
- **Real-time UI:** Laravel Reverb (MIT) optional (currently `BROADCAST_CONNECTION=log` **[F]**); UI falls back to polling.
- **Files:** disk driver by default; S3-compatible interface so a NAS or Garage/MinIO (AGPL, verify before bundling) can be plugged in; store by content hash.

---

## 7. Deployment, upgrade, DR

### 7.1 Install paths
1. **Linux host (primary):** install script or offline bundle installs Docker Engine, loads **prebuilt, version-pinned, cosign-signed images**, writes `/opt/dms`, starts the stack, opens the setup wizard. Offline tar of images for air-gapped campuses.
2. **VM appliance:** prebuilt Debian/Ubuntu image (VHDX/OVA/qcow2) with the same compose stack, for Windows-centric shops on Hyper-V.
3. **Windows Server native install of the core:** not recommended (PHP/Postgres/Valkey on Windows are poorly supported); use the appliance on Hyper-V. Gateway/relay may run on Windows as a service.

Remove from prod compose: source bind mounts, the .NET SDK and on-server agent builds, published DB/Redis ports, and the Python `agent-backend` unless proven required (decide in Phase 0).

### 7.2 Setup wizard (first boot)
1. Prerequisite checks (time sync, disk, ports, DNS name).
2. Generate secrets: `APP_KEY`, DB and Valkey passwords, master key (KEK) in a root-only dir; show once for escrow.
3. Create the **internal CA** (step-ca; root exportable for offline storage, online intermediate) and issue the server TLS certificate; offer an "install this root via GPO/Intune/script" download. Alternatives: import an org CA, or ACME/Let's Encrypt if public DNS exists.
4. Create the first admin with mandatory MFA (WebAuthn or TOTP).
5. Organisation name, first site, timezone, language - no hardcoded org config.
6. Optional SMTP, directory and notification connectors (all skippable).
7. Generate the agent installer bound to this server's CA and signing keys.
8. Schedule the first backup and prompt a restore test.

### 7.3 Upgrades and rollback
- Versioned images; `dmsctl upgrade`: preflight, automatic backup, pull, maintenance mode, migrate, health check, switch. On failure `dmsctl rollback` restores previous images and, if a destructive migration ran, the DB snapshot.
- **Expand/contract migrations** so N and N-1 code run on the same schema; CI refuses destructive migrations without a flag.
- Server supports agents N-2; agent update rings with automatic rollback on failed health report; protocol version in every request.
- Existing `deploy.sh`/`rollback.sh` **[F]** remain only for the non-container dev flow.

### 7.4 Backup, restore, DR, HA, observability
- Back up everything needed for a true restore: PostgreSQL (base backup + WAL via pgBackRest), **secrets and keys** (KEK, `APP_KEY`, signing keys, CA material, encrypted to offline escrow), file store (restic), `/opt/dms` config.
- `dmsctl backup` (encrypted with age/restic); `dmsctl restore --verify` restores into a scratch DB and runs integrity checks; weekly automatic restore test with result on the dashboard.
- Targets: single node RPO 24 h / RTO 2 h; with WAL shipping RPO <= 5 min.
- **Free HA by size:** S (<=500 devices) single node, backups, VM snapshots. M (<=5,000) two app nodes behind HAProxy/keepalived or Caddy, PostgreSQL streaming replica with manual or Patroni failover, Valkey Sentinel, shared object store. L adds read replica for reports, dedicated ingest gateways, relay per site. The scheduler uses a leader lock.
- Agents hold endpoint lists, so failover to a DR site needs no re-enrolment (same CA and signing keyset replicated).
- **Observability:** `/healthz`, `/readyz`, a System Health page (queue depth, check-in lag, DB size, partition status, cert expiry, last backup, connector health), token-protected `/metrics` (Prometheus format), Laravel Pulse; optional Prometheus + Loki + Grafana compose profile (Grafana and Loki are AGPL - separate optional tools); structured JSON logs with request id (`X-Request-ID` already used in audit **[F]**).

---

## 8. Security architecture

Principle: assume the DMS server is the crown jewel; reduce what a compromise yields and make tampering detectable.

### 8.1 Secrets and keys
| Gap [F] | Recommendation [R] |
|---|---|
| Signing private key is a base64 file path (`CommandEnvelopeSigner::readSecretKey`) | Envelope encryption under a **KEK** kept outside the DB and not on the same volume: (1) boot passphrase or TPM-sealed file (`systemd-creds` / `age`), (2) **OpenBao** Transit as an optional connector (key never leaves it), (3) env var for dev only |
| Single `APP_KEY` encrypts everything | Per-class DEKs (device secrets, recovery keys, connector secrets, tenant) wrapped by the KEK; use Laravel `APP_PREVIOUS_KEYS` for rotation; `dmsctl keys rotate` |
| Recovery keys stored with Laravel `Crypt` (architecture.md) | Move under a tenant DEK; decrypt only via an audited, approval-gated code path |
| No key ceremony | Root signing key offline (8.3); online keys are short-lived intermediates |

Vault moved to BSL 1.1 in August 2023; OpenBao forked from the last MPL release (1.14.x) and is MPL-2.0 under the Linux Foundation family (OpenSSF per recent coverage; sources differ). OpenBao stays optional: a mandatory secrets server adds install burden, so the default is the file-based KEK.

### 8.2 PKI and agent identity
- **step-ca** as internal CA: ACME for server certs (Caddy), device certificate issuance at enrollment (short-lived, 30-90 days, auto-renewed over the signed channel).
- **Turn mTLS on by default** at the Gateway/proxy (`DMS_ENFORCE_MTLS` is false today **[F]**); keep per-request Ed25519 signing as application-layer proof bound to the device key; certificate SAN carries device id and tenant.
- Revocation: short lifetimes plus a deny-list distributed with check-in; a "quarantine device" action revokes key and certificate.
- Agent pins the CA root and the signing keyset root, not just "valid TLS for this name".

### 8.3 Signed updates and supply chain
- **[F]** Releases have SHA-256 only and are built on the prod server. **[R]** Build in CI. Every release (agent, Freeze engine, packages) gets a detached Ed25519 signature over a manifest (version, hash, size, min-version, channel, expiry) from an **offline release key**; the agent pins the release public key (rotatable via a rotation statement signed by the old key) and refuses unsigned or older releases (anti-rollback counter). No paid certificate needed; libsodium and BouncyCastle are already in the two stacks **[F]**.
- Authenticode is unnecessary for updates the agent verifies itself. **Caveat [A]:** a Windows kernel driver (DMS Freeze `freeze/driver`) normally needs Microsoft attestation signing, which requires an EV code-signing certificate (paid) - this collides with the zero-paid-certs rule. Keep the UWF provider path as the zero-cost route and flag the driver to the owner as a budget decision.
- SBOM (CycloneDX) per release, cosign-signed images, pinned digests, dependency review in CI.

### 8.4 Admin authentication, separation of duties, approvals
- WebAuthn/passkeys plus TOTP fallback (TOTP exists **[F]**); mandatory MFA for roles with manage permissions; idle timeout; step-up re-auth for dangerous actions (recovery codes, key export, mass wipe).
- Generalise `ProtectionApprovalGuard` into a platform approval service: requester != approver, quorum (2-of-N) for risky classes (policy push to more than N devices, recovery reveal, signing key rotation, admin role grant), expiry (exists **[F]**), full audit.
- Sealed break-glass admin with alerts on use. Rate limiting and lockout on admin login and recovery endpoints (partly exists: `throttle:protection-recovery` **[F]**).

### 8.5 Audit immutability
Current chain **[F]**: (1) race - concurrent writers read the same `prev` and fork the chain; (2) the hash omits actor ids, so changing who did something does not break verification; (3) plain SHA-256, so an attacker with DB write can recompute the chain; (4) triggers block UPDATE/DELETE but not TRUNCATE, superuser or trigger disabling.
**[R]:**
- Serialise with `pg_advisory_xact_lock`; hash all fields (actor, tenant, sequence); use HMAC-SHA-256 with an audit key held outside the DB, or sign periodic checkpoints.
- **External anchoring:** every N minutes ship the chain head to an append-only external sink (syslog/SIEM connector, a separate host, optionally an RFC 3161 timestamp from a free TSA); `dmsctl audit verify` detects tampering and truncation.
- Separate `dms_audit` DB role with INSERT only; app role cannot alter schema; `REVOKE TRUNCATE`; monthly partitions archived read-only.
- Tenant-scoped chains to allow per-tenant export and crypto-shredding.

### 8.6 Hardening summary
Containers: read-only root FS, non-root, dropped capabilities, no published DB/Valkey ports (they are published today **[F]**), internal networks only. CSP/HSTS. Agent endpoints on a separate hostname/port from the admin UI; optional IP restriction for admin. Least-privilege DB roles. Upload scanning for packages. Keep the SSRF guard for package URL hashing (`package_hash_allow_private_hosts` **[F]**).

---

## 9. Licence table (recommended stack)

"Verified" = fetched or searched with the cited URL this session. "Not re-verified" = prior knowledge; confirm before shipping (GitHub LICENSE pages returned HTTP 503 during research).

| Component | Role | Licence | Verdict | Verification |
|---|---|---|---|---|
| Laravel, Sanctum, Reverb, Horizon, Pulse | App framework | MIT | OK | Not re-verified |
| PHP | Runtime | PHP Licence 3.01 | OK | Not re-verified. PHP 8.2 security support and Laravel 11 security fixes end by about end of 2026/March 2026 per release policies **[A]**; plan upgrade |
| PostgreSQL | Primary DB | PostgreSQL Licence (BSD-like) | OK | Not re-verified |
| pgBackRest, pg_partman, Patroni | Backup, partitions, HA | MIT / PostgreSQL / MIT | OK | Not re-verified |
| Valkey | Queue/cache | BSD-3 | OK (preferred) | Not re-verified |
| Redis 8 | Alt. queue/cache | Redis 7.4+: RSALv2/SSPL; Redis 8: AGPLv3 added as option | OK as separate unmodified service; prefer Valkey | https://redis.io/blog/agplv3/ (verified) |
| TimescaleDB | Time series | Apache-2.0 core plus Timescale License for compression and continuous aggregates | **Do not require** | https://www.tigerdata.com/docs/about/latest/timescaledb-editions (verified via search) |
| ClickHouse | Optional analytics | Apache-2.0 | OK (optional) | https://github.com/ClickHouse/ClickHouse/blob/master/LICENSE (verified) |
| EMQX | MQTT broker | **BSL 1.1 from 5.9.0**; single node free, clustering needs licence; converts to Apache-2.0 four years after each version; <=5.8 Apache-2.0 | **Reject** | https://www.emqx.com/en/content/license-faq , https://www.emqx.com/en/blog/adopting-business-source-license-to-accelerate-mqtt-and-ai-innovation (verified via search; licence text not read) |
| Mosquitto | MQTT broker | EPL-2.0 or BSD-3-Clause (current notices); EDL-1.0 on older versions | Licence OK; not selected | https://projects.eclipse.org/projects/iot.mosquitto (search; check the exact release's LICENSE) |
| HashiCorp Vault | Secrets | **BSL 1.1 since Aug 2023** | Reject | https://www.hashicorp.com/en/blog/hashicorp-adopts-business-source-license (verified via search) |
| OpenBao | Optional secrets | MPL-2.0 (Vault 1.14 fork, LF/OpenSSF) | OK (optional) | https://github.com/openbao/openbao (MPL-2.0 verified; foundation per press, sources differ) |
| step-ca | Internal CA | Apache-2.0 | OK | **Not re-verified** |
| Caddy | Proxy, auto-TLS | Apache-2.0 | OK (nginx BSD-2 alternative) | Not re-verified |
| Docker Engine, Compose plugin | Runtime | Apache-2.0 (Docker Desktop is paid for large orgs; never require it) | OK on Linux | Not re-verified |
| cosign / Sigstore, restic, age | Signing, backup, encryption | Apache-2.0 / BSD | OK | Not re-verified |
| Prometheus, OpenTelemetry | Metrics | Apache-2.0 | OK | Not re-verified |
| Grafana, Loki | Dashboards/logs | AGPL-3.0 | Optional, separate process, legal review before bundling | Not re-verified |
| MinIO / Garage | S3 store | AGPL-3.0 | Optional, legal review before bundling | Not re-verified |
| Meilisearch | Optional search | MIT community, some enterprise-only features | Optional | Not re-verified |
| MeshCentral | Optional remote | Apache-2.0 | OK optional | Not re-verified |
| libsodium, BouncyCastle | Ed25519 | ISC / MIT-style | OK | Not re-verified; in use **[F]** (`CommandEnvelopeSigner.php`, `ApiClient.cs`) |

Commercialisation: AGPL tools are acceptable as unmodified, separately installed services; anything linked into or modified by the product would impose source-offer duties (none in the recommended set). Run a licence scanner (`composer licenses`, `dotnet-project-licenses`, ScanCode) in CI and keep a third-party notices file.

---

## 10. Migration path from today (phased, no big-bang)

Strangler approach; each phase ships value; the agent protocol stays backward compatible.

**Phase 0 - Stabilise and decide (2-4 weeks)**
- Choose PostgreSQL; fix compose (replace mysql, unpublish ports, remove source bind mounts, build images in CI).
- Decide the fate of the Python `agent-backend`; fix stale architecture docs.
- Plan the Laravel/PHP upgrade.
- Load test: simulate 5,000 agents against the current check-in to replace the estimates in 2.2 with measurements.

**Phase 1 - Cheap scalability and hardening (4-8 weeks)**
- Jitter, `Retry-After`, delta check-in, heartbeat/inventory split; narrow `device_presence`; intelligence dispatch out of the hot path.
- Partition telemetry; retention UI; `tenant_id` everywhere (backfill to a default tenant); global scope and RLS tests.
- Audit chain fix (lock, actor in hash, HMAC, external anchor, `dmsctl audit verify`).
- Signing key under KEK; agent release signing with CI builds; mTLS opt-in, then default.

**Phase 2 - Platform shell (6-10 weeks)**
- `dmsctl`, setup wizard, internal CA, backup/restore/upgrade/rollback; Settings & Integrations page with connector registry and outbox; first connectors (SMTP, webhook, syslog, LDAP/OIDC).
- Introduce `App\Modules\*` by moving existing code (Protection, Devices, Identity) behind contracts with deptrac in CI; no behaviour change.

**Phase 3 - Edge and real-time (6-10 weeks)**
- Agent Gateway; relay mode with file cache and store-and-forward; endpoint failover list in the agent; WebSocket nudge; Reverb for live admin UI.

**Phase 4 - Feature modules and editions**
- Remote, Classroom, Network, Assets, ITSM, Backup on the framework; WebAuthn and generalised approvals; OpenBao/ClickHouse/Meilisearch connectors; HA recipes (M/L); multi-tenant edition and licence-file mechanism.

Exit tests per phase: load numbers, restore drill, upgrade/rollback drill, agent N-1 compatibility test.

---

## 11. Risks

| # | Risk | Likelihood / impact | Mitigation |
|---|---|---|---|
| 1 | Estimates in 2.2/2.3 are wrong | M / M | Phase 0 load test before further design |
| 2 | Retrofitting `tenant_id`; a missed table leaks data | M / H | Do it now; CI enumerates tables/models; RLS; separate install for hard isolation |
| 3 | Laravel 11 / PHP 8.2 end-of-support exposure | H / M | Upgrade in Phase 0-1 |
| 4 | Gateway adds a second codebase/language | M / M | Keep it protocol-thin with shared test vectors; or implement it in PHP (Reverb/Swoole) if one language is preferred; decide in Phase 2 |
| 5 | Offline release key mismanagement | M / H | Documented ceremony, 2-of-N, escrow, rotation statement |
| 6 | Internal CA misconfiguration locks out all agents | M / H | Staged rollout, long-lived bootstrap trust plus short-lived leaf, renewal over the signed channel, break-glass re-enrol |
| 7 | Kernel driver signing needs a paid EV certificate | H / H for the driver | Keep UWF as the free path; budget decision |
| 8 | Upgrade breaks agents or servers in the field | M / H | Expand/contract migrations, N-2 support, rings, auto-rollback |
| 9 | Dependency licence drift (Redis/Vault/EMQX pattern) | M / M | Prefer permissive or foundation-governed projects; CI licence scan; capability interfaces keep components swappable |
| 10 | Scope creep across 15+ modules | H / H | Fixed module order, each behind a flag, platform shell first |
| 11 | Backups that cannot restore (missing keys) | M / H | Key escrow in wizard, automatic restore tests, dashboard alert |
| 12 | AGPL/BSL/TSL contamination in a commercial bundle | L / H | Licence table in repo, per-release review |

---

## 12. Facts vs assumptions

- **Facts:** every item tagged [F] with file paths (sections 2 and 8); licence statements marked "verified" with URLs (section 9).
- **To validate:** absence of agent jitter, 20 behaviour events/hour/device, average check-in cost, intelligence-job throttle behaviour, licences of step-ca, Valkey, Caddy, Grafana, MinIO, Meilisearch (not re-fetched), the EV certificate requirement for the driver, Laravel/PHP end-of-support dates, OpenBao's foundation (sources differ), and the mysql audit-trigger branch (only the sqlite and pgsql branches were read).
