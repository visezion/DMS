# Agent Gateway and branch relay

Status: implemented in `gateway/` (relay, content cache, relay identity) and `agent/src/Dms.Agent.Core/Transport/EndpointFailover.cs` (agent side).
Server side (relay enrolment, relayed requests) is **specified here, not implemented** (the backend is owned by another change). Until it exists the relay works
for everything that is live pass-through, content caching, and the cached-command offline answer; delayed delivery of results needs the server contract in section 6.

Decisions covered: D1 (modular monolith plus one small gateway that doubles as the branch relay), D13 (agent channel stays HTTPS polling with signed requests),
innovation 5 (branch relay with store-and-forward and content cache). Background: `research/07-platform-architecture.md` sections 3.1, 3.2, 4, 5.

## 1. What it is

One .NET 8 binary (`dms-gateway`, Windows and Linux, ASP.NET Core minimal API, SQLite for state; dependencies: Microsoft.Data.Sqlite, BouncyCastle.Cryptography,
Microsoft.Extensions.Hosting.WindowsServices/Systemd, all MIT). YARP was evaluated and **not used**: the relay must see whole bodies (to queue them), keep raw bytes
exactly, and decide per route; a hand-written forwarder of about 150 lines is easier to audit than a proxy configuration plus transforms.

```
 agents (branch)  --HTTPS-->  relay  --HTTPS (internal CA, optional mTLS)-->  DMS server
                               |  SQLite: queue, envelope cache        (WAN may be down)
                               |  disk:   content cache (by SHA-256)
```

Modes (`Gateway:Mode`): `relay` (everything below) and `proxy` (pass-through and content cache only, never queues; for a central gateway in front of the core).

| Route (relative to the API prefix `/api/v1`) | Online | Offline |
|---|---|---|
| `POST device/checkin` | forwarded unchanged; the answer's signed command envelopes are cached per device | answered `200` with the cached, unexpired, not yet acknowledged envelopes in sequence order, `bootstrap: null`, `Retry-After`, `X-DMS-Relay: offline-cached-commands`; the check-in itself is queued (latest wins, only useful inside the server's replay window) |
| `POST device/job-ack`, `job-result`, `compliance-report` | forwarded unchanged; ack/result forget the cached envelope | stored durably, answered `202 {"queued":true}` (the agent treats 2xx as delivered); delivered in arrival order when the server returns |
| `POST device/heartbeat` | forwarded | queued (latest wins, window-limited) |
| `POST device/behavior-log` | forwarded | queued as bulk (oldest bulk item is dropped first when the queue is full) |
| `GET device/keyset` | forwarded, answer cached | served from cache (root-signed with anti-rollback on the agent) |
| `POST device/enroll`, `device/pki/certificate`, `GET device/policies`, `device/packages/*/download-meta`, any other `device/*` | forwarded | `503` + `Retry-After` (never queued: enrolment tokens are single use, certificates and signed URLs are time-bound) |
| content (`/api/v1/protection/engine-releases/{id}/download`, `/agent/releases/{id}/download`, `/packages/files/{id}/download`; patterns configurable) | pull-through cache keyed by SHA-256 (see 4) | cache hit served, miss `503` |
| anything else | `404` (the relay is not a general proxy) | `404` |

Other endpoints: `GET /_relay/healthz`, `GET /_relay/status` (queue, cache, recent items; loopback only).

## 2. Pass-through integrity (the relay never re-signs)

The device signs `METHOD \n path+query \n timestamp \n nonce \n device_id \n sha256(body)` (`ApiClient.BuildSignedDeviceRequest`; verified in
`DeviceRequestAuthService::authorize`). The relay therefore keeps method, path, query (taken from the raw encoded URL), every `X-DMS-*` header and the body bytes untouched,
disables response decompression and redirects towards the server, and returns the server's status, headers and body unchanged. It adds only `X-Forwarded-For` and
`X-DMS-Via-Relay`, which are outside the signed text. Tested: `PassThroughTests` (bytes, odd whitespace/unicode, signature headers, encoded query).

Consequence for deployments: **the agent's base path must equal the server's** (`https://relay/api/v1/` for `https://server/api/v1/`), because the path is signed. If the server
lives under a sub-path, the relay must be fronted so the same path is visible (or the agent and relay use the same prefix and the server accepts it).

## 3. Offline behaviour and what is safely replayable

Server rules that decide this (read from `DeviceRequestAuthService`):

* Timestamp must be within `nonce_window_seconds` of server time (default 300, minimum 60): `abs(now - X-DMS-Timestamp) <= window`, else `401 timestamp_out_of_window`.
* The nonce is remembered for `window` seconds (`Cache::add`, key = device + sha256(nonce)); a repeat is `401 replay_detected`.
* The signature covers the original timestamp and nonce, so a delayed request cannot be refreshed without the device.

What follows, per item class (`Queue:ServerWindowSeconds` mirrors the window):

| Class | Fate when the server is back after a delay |
|---|---|
| check-in, heartbeat | Valid only inside the window. The relay keeps the newest per device and **drops** it when it would arrive in the last 30 s of the window or later (counted as `dropped`). A short outage (under about 4 minutes) still delivers; a long one loses the stale presence data. The next live check-in restores state. Not a problem: they carry no one-time information. |
| job-ack, job-result, compliance-report | Must arrive. Today (server unchanged) a result older than the window is refused `timestamp_out_of_window` and ends in the relay's dead-letter list (state `rejected`, visible in `/_relay/status`, kept 14 days). **The server now accepts them under the rules of section 7.3 (up to `relay_max_age`, default 7 days); with an older server they are not delivered.** The relay already sends the relayed attestation headers, so the server contract works without any relay change. |
| behavior-log | Same window rule as results; dropped first under pressure. Loss is acceptable (bulk telemetry). |
| delivered twice | The relay stores each (device, nonce) once. If a delivery succeeded but the relay died before recording it, the retry gets `401 replay_detected`, which the relay counts as delivered. Job results are additionally idempotent by `job_run_id` and `idempotency_key` on the server. |

Order: arrival order (SQLite autoincrement); a transient failure (connect error, 502/503/504, 429) stops the round, so order is preserved; a permanent refusal (4xx) marks that item `rejected` and moves on; repeated 5xx on one item blocks only that device's later items, then the item is rejected after 5 attempts.

Durability: SQLite WAL with `synchronous=FULL`; the relay answers `202` only after the row is committed. Limits: `Queue:MaxItems` (50 000), `MaxBytes` (512 MB), `MaxItemsPerDevice` (1000), body 16 MB, items older than 30 days die. A full queue returns `503` for results, so the agent keeps its own copy and retries (the agent does not delete a result on a non-2xx).

Honest limits:

* The relay cannot verify device signatures (it holds no device keys). It queues anything that carries the signature headers. Mitigations: per-device quota, queue caps, TLS to the relay from the internal CA (and optionally client certificates on the relay's listener), and the server rejects forgeries at delivery (visible as `rejected`). A flooding LAN attacker can fill a device's quota with junk; this is DoS, not forgery.
* After `202` the agent believes the result is delivered. If the relay's disk dies before the WAN returns, those results are lost. Put the data directory on a durable disk, back it up if the branch matters, and never on a volume that is reset at reboot (do not run the relay on a machine protected by Freeze without excluding the data folder).
* The offline check-in answer re-serves cached envelopes the agent may already have processed. The agent's `ReplayProtector` (sequence must increase, command id plus nonce seen once) rejects duplicates harmlessly; the relay removes envelopes when it sees the ack/result, and expired envelopes are never served.
* `server_time` in an offline answer is the relay's clock.

## 4. Content cache

`Cache:*`. Cache key = SHA-256 of the bytes. The agent states the hash it expects from the signed command in `X-DMS-Expected-Sha256` (and its `X-DMS-Device-Id`). On a miss the relay fetches the same path and query from the server (so the server's signed-URL authorisation applies to the fill), streams into a temp file while hashing, and stores it **only if the hash equals the expected one**; otherwise `502 relay_hash_mismatch` and nothing is kept. A hit is served from disk with `Range` support, even while the server is offline. LRU eviction by last access to `Cache:MaxBytes`; per-object cap; the index is rebuilt at start and interrupted fills are removed; concurrent requests for one object cause one server fetch. Without the hint header a download is passed through, not cached.

A cache hit skips the server's authorisation (signed URL, expiry). The content is addressed by a hash that only a holder of the signed command knows, and hits require a device-id header (`RequireDeviceHeaderForHits`), but this is a deliberate trade: anyone on the branch LAN who learns a package hash can fetch that package from the relay. Do not cache artifacts that are confidential at branch level.

The agent verifies again (see 5): the cache is an optimisation, never a trust anchor.

## 5. Agent side

`Transport/EndpointFailover.cs`:

* `FailoverEndpoints`: ordered origins (primary first). Extra endpoints come from `DMS_API_FALLBACK_URLS` (comma/semicolon separated), `%ProgramData%\DMS\api-fallback-urls.txt` (one per line, `#` comments) or appsettings `Dms:FallbackApiBaseUrls`. Each entry must pass `TransportPolicy` (HTTPS, or the lab override), the primary is never repeated. Failure back-off per endpoint: 15 s, 30 s, 60 s ... capped at 15 min; reset by a success; when all are backing off the one returning first is tried anyway.
* `FailoverHandler` (a `DelegatingHandler` inside the existing `HttpClient`): rewrites only the origin of a request, keeping path, query, headers (device signature) and body; moves on after a connection error, time-out or 502/503/504 (not on 401/4xx: the relay does not second-guess the server). With no extra endpoint configured nothing changes (no handler is installed).
* The same pinned CA and client certificate apply to relays (a relay holds a certificate of the same internal CA).
* A check-in answered by a non-primary endpoint has its `server_time` discarded, so command expiry is judged on the agent's own clock. This closes a real issue: `Worker` uses `server_time` as the verification time of command expiry, so a relay that lied about the time could otherwise have kept an expired, withheld command alive. (The primary's `server_time` is still trusted as before.)
* `ArtifactFetcher`: for a download whose URL is on the DMS server origin, relays (the same configured list) are tried first, but **only if the relay origin is listed in the signed agent policy (`download_origins`)**, passes `DownloadGuard.ValidateUrl` (HTTPS) and the SHA-256 is still verified against the value in the signed command; package signature and `require_package_signature` still apply; a relay that is unreachable, refuses, or serves other bytes (event `relay_content_mismatch`) is skipped, ending at the server. Downloads from any other origin never use a relay. `DownloadMeasuredAsync` (protection engine, native images) only uses a relay when the caller passes `expectedSha256`; the current protection callers (`ArtifactDownloader`, `IArtifactDownloader.DownloadAsync(url, fileName, ct)`) do not have the hash in that interface, so engine downloads do not go through relays yet (one-parameter follow-up in `Protection/Platform`).

Failing over a signed request resends the same nonce. If a relay forwarded it and died before answering, the retry to the server gets `replay_detected`; the next check-in uses a new nonce and results are idempotent. Acceptable.

## 6. Trust analysis

The relay holds no signing keys and no database credentials. It has its own Ed25519 identity (`relay-key.b64`), used only for heartbeats and the relayed attestation; this key can never sign a command (agents verify commands against the pinned root-signed keyset, `CommandEnvelopeVerifier`) and never a device request (device private keys live DPAPI-protected on the device).

A **malicious or compromised relay can**:

| Action | Impact | Limit |
|---|---|---|
| Observe all traffic of its agents in clear (TLS ends at the relay): inventory, telemetry, job results, the behaviour ingest token and bootstrap data in check-in answers, package bytes | Confidentiality loss for that branch | Transport from relay to server is TLS to the pinned CA; use a relay only on machines you control. The agent withholds the protection recovery key only on an unsafe transport (`RecoveryKeyGuard`, decided from the HTTPS base address); a relay is HTTPS, so a recovery key in a result or report is visible to the relay in clear. Treat everything in a result as visible to the relay, or keep devices that report recovery keys on the primary endpoint |
| Delay or withhold commands, results, check-ins | Availability, freshness | Commands expire (`expires_at`); the agent's replay protector; the agent falls over to the primary after failures; the server sees the device go quiet |
| Drop results | Lost evidence | Results are idempotent; the server can re-dispatch |
| Replay cached commands to the device | None | `ReplayProtector`, device id inside the signed envelope (`WRONG_DEVICE`), expiry |
| Serve a stale keyset | None beyond what the root already allows | Root signature plus anti-rollback (`keyset_rollback`) on the agent |
| Serve wrong package/engine bytes | Refused | SHA-256 from the signed command, package signature, event `relay_content_mismatch`, fallback to server |
| Replay a device request later | Only inside the server's window, or with section 6.2 until its delay cap | Server nonce store; relayed attestation limits the age |
| Lie about the time | None | `server_time` from non-primary endpoints is ignored |
| Flood the server as that branch | DoS | server rate limits per device |

It **cannot**: forge or alter a command (Ed25519 root-pinned keysets, envelope signature), forge or alter a device request (signature covers path, query, timestamp, nonce, device id, body hash), forge a job result or make a device appear to have done something, add itself to an agent's download origins (signed policy), redirect an agent to another origin (agent rules, no redirects follow outside policy), or downgrade transport (agent policy).

Not covered: the relay can read what it relays (above); with `agent_transport.mtls` required on the server, the device certificate is not end-to-end through a relay (see 6.4), the device signature is the binding.

Operational trust: enrol a relay only on a machine under the same administration as a server; revoke by marking the relay revoked on the server (its attestation then stops being accepted).

## 7. Server contract (implemented in `backend/`)

Implemented on `feature/dms-freeze-native-protection`: these are the exact rules the relay follows, and section 7.6 lists how the backend realises them. The wire format is cross-checked by `gateway/tests/Dms.Gateway.Tests/ServerContractFixtureTests.cs` (writes/compares `backend/tests/Fixtures/relay_contract.json`) and `backend/tests/Feature/Relay/RelayContractFixtureTest.php`.

### 7.1 Relay enrolment

`POST {api}/relay/enroll`, no device auth, throttled. Body:

```json
{ "relay_id": "branch-north", "public_key_base64": "<32-byte Ed25519 public key, base64>", "enrolment_token": "<one-time token>", "version": "1.0.0.0" }
```

An administrator creates a relay record (name, site, optional notes) and gets a one-time token (stored hashed, expiry, single use). Success: `200 {"relay_id": "..."}`; the key is bound to the record. Optional: issue a client certificate from the internal CA (`CN=relay:<relay_id>`) through the existing PKI service. Revocation sets `revoked=true`.

### 7.2 Relay heartbeat

`POST {api}/relay/heartbeat`, headers `X-DMS-Relay-Id`, `X-DMS-Relay-Timestamp` (unix seconds), `X-DMS-Relay-Nonce`, `X-DMS-Relay-Signature` = base64 Ed25519 over
`POST\n{path+query}\n{timestamp}\n{nonce}\n{relay_id}\n{sha256_hex(body)}` (the device scheme with the relay id in the device place; same window and replay rules).
Body (relay status): `relay_id, version, mode, uptime_seconds, upstream_online, queue{pending,pending_bytes,delivered,rejected,dropped,oldest_pending_received_at}, envelope_cache{count}, content_cache{objects,bytes,max_bytes,hits,misses}`.
The server shows last seen, queue depth and rejected count per relay; alert when `rejected > 0` or `oldest_pending_received_at` is old.

### 7.3 Relayed (delayed) device requests

Headers added by the relay on delivery of a queued request (all other headers, the body, path and query are the device's, byte for byte):

* `X-DMS-Relayed: 1`
* `X-DMS-Relay-Id: <relay_id>`
* `X-DMS-Relay-Received-At: <unix seconds, relay clock>`
* `X-DMS-Relay-Signature: base64 Ed25519(relay key)` over
  `dms.relayed.v1\n{relay_id}\n{device_id}\n{nonce}\n{received_at}\n{sha256_hex(body)}\n{X-DMS-Signature value}`
* (also `X-DMS-Relay-Request-Id`, `X-DMS-Via-Relay`, `X-Forwarded-For`)

`DeviceRequestAuthService::authorize` changes, only when `X-DMS-Relayed: 1` is present:

1. The **device signature is verified exactly as today** (original timestamp, nonce, body hash, path and query). Nothing about it is relaxed.
2. Look up the relay by id: it must be enrolled and not revoked; verify `X-DMS-Relay-Signature` with its public key; else `401 relay_attestation_invalid`.
3. Replace the freshness test with: `abs(received_at - X-DMS-Timestamp) <= window` (the relay saw it close to the device's signing time) **and** `now - X-DMS-Timestamp <= relay_max_age` (configuration, default 7 days; a hard cap so a relay cannot hold a request indefinitely) and `received_at <= now + skew`. Else `401 timestamp_out_of_window` as today.
4. Replay store: the nonce must be remembered at least `relay_max_age`, in a durable store (unique `(device_id, sha256(nonce))` in the database; the 300 s cache entry is too short and volatile). Direct and relayed requests share the store, so a nonce seen directly cannot be replayed through a relay or the reverse.
5. Allowed routes: `device/job-ack`, `device/job-result`, `device/compliance-report`, `device/behavior-log`, `device/heartbeat`, `device/checkin`. Refused with `403 relayed_not_allowed`: `device/enroll`, `device/pki/certificate`, everything else.
6. **A relayed check-in or heartbeat must have no live side effects:** the response must be `200` with `commands: []`, no run may be marked dispatched, `last_seen` is set to `received_at` (not now), and the stored record gets `relayed_via` and `relayed_delay_seconds`. (The relay discards the answer; commands returned there would be marked delivered and lost.)
7. Job results/acks are idempotent: a result for a run already in a terminal state is `200` and ignored; acks for a run already acked are `200`. Use `job_run_id` and `idempotency_key`. Audit records include relay id and delay.
8. Rate limits and device-API throttles keyed by device still apply.

Server clocks: relay and server clocks must be within `window` of each other (NTP on the branch box); a relay with a wrong clock gets its attestation rejected, which is visible as `rejected` in its status.

### 7.4 mTLS

With `agent_transport.mtls=required`, `DeviceCertificateGuard` compares the presented client certificate with the device's. Through a relay the presented certificate is the relay's. Contract: for requests with a valid relay attestation (7.3) or an `X-DMS-Via-Relay` from a relay whose own client certificate (`CN=relay:<id>`) is presented and is registered, the guard accepts the relay certificate in place of the device certificate. End-to-end device certificate binding is lost behind a relay; the device signature remains the binding. Configure trusted proxies so `X-Forwarded-For` from the relay is honoured only from registered relays.

### 7.5 Optional

* Check-in `bootstrap.relays: [{"id","url","site"}]`, the relay list per device from the topology (Org, Site, Relay). Not consumed by the agent yet (the list is local configuration today).
* A relay-aware `download-meta` that returns the content hash in a header for cache priming.
* A relay-only role in RBAC to view relay status.

### 7.6 How the backend implements it

* **Registry.** Tables `relays` (tenant-scoped; status `pending` -> `active`, `disabled`, `revoked`; the relay's public key, optional client-certificate serial/fingerprint, optional site and URL, last heartbeat status), `relay_enrolment_tokens` (SHA-256 of the token, expiry 24 h by default, `used_at`, `revoked_at`) and `request_nonces`. `relay_id` is globally unique. Permissions `relays.view` and `relays.manage`; admin page `/admin/relays` (Devices, Branch relays). Creating a new token revokes the open one; enrolling again with a new token on an active relay rotates its key (audited `rekey`). Audit actions: `relay.create|update|token.create|token.revoke|enrol|enrol.refused|disable|enable|revoke|queue.rejected`, `job.ack`/`job.result` (with `relayed_via`, `relayed_delay_seconds`).
* **Enrolment** answers `401 enrolment_invalid` for every refusal (unknown/used/expired/revoked token, wrong relay id, revoked relay), the reason is audited. The token is consumed by a conditional update (single use even under concurrency) and a malformed key does not burn it. Throttled `30/min`.
* **Heartbeat.** `VerifyRelayRequest`: header presence, relay lookup, status (`relay_revoked`, `relay_disabled`, `relay_not_enrolled`), `|now - ts| <= nonce_window`, signature over the exact text of 7.2 (request URI or path), then the nonce is stored durably (scope `relay:<id>`, kept 2 windows). The relay's organisation becomes the tenant context. `X-DMS-Relay-*` are the only credentials; no session, no CSRF.
* **Relayed device requests** (`DeviceRequestAuthService::authorize`): `X-DMS-Relayed: 1` makes the device signature mandatory (no legacy-unsigned path), verifies it unchanged, then verifies the attestation (relay found inside the DEVICE's organisation, `active`, signature over `dms.relayed.v1
{relay}
{device lower-case}
{nonce}
{received_at}
{sha256(body)}
{X-DMS-Signature}`), and replaces the freshness test with `|received_at - ts| <= window`, `now - ts <= relay_max_age` (`config('relay.max_age_seconds')`, env `DMS_RELAY_MAX_AGE_SECONDS`), `received_at <= now + window`, `ts <= now + window`; else `401 timestamp_out_of_window`. Attestation failures are `401 relay_attestation_invalid`. Route allow-list (`RestrictRelayedRequests`, on the `api` group, so it also covers `device/enroll`): POST `device/{job-ack,job-result,compliance-report,behavior-log,heartbeat,checkin}`, else `403 relayed_not_allowed`.
* **Nonces.** Direct requests keep the volatile cache entry. Every relayed request, and every direct request of an organisation that has an active or disabled relay (flag cached for 60 s), also writes `request_nonces` (unique `(scope = device id, sha256(nonce))`) until `ts + relay_max_age + 60 s`; a replay on either path, or after a cache flush or restart, is `401 replay_detected`. An organisation with no relay keeps today's cache-only behaviour for direct traffic (nothing to replay through). Expired rows are purged opportunistically.
* **No live side effects.** A relayed check-in or heartbeat (any age: the relay discards the answer) answers `200` with `commands: []` and `bootstrap: null`, hands out no run, does not apply inventory/agent data, does not set the device online, sets `last_seen_at = max(last_seen_at, received_at)` (never backwards) and records `last_seen_via_relay_at` (the device's original signing time), `relayed_via`, `relayed_delay_seconds` on the device.
* **Idempotency.** `job-ack`: anything but a `pending` run answers `200 {"duplicate":true}` and changes nothing (also for direct requests: an ack can no longer move a finished run back). `job-result`: a result whose `idempotency_key` already has a `completed` event for that `job_run_id` is `200 duplicate`; a relayed result for a run in a terminal state (`success`, `failed`, `non_compliant`, `cancelled`, `expired`) is also `200 duplicate`. A failed run with a retry scheduled is `pending` again and accepts the next result.
* **Client address.** The mTLS guard or the attestation marks a request as coming through a registered relay; only then `X-Forwarded-For` is used, and only its LAST entry (the address the relay saw; earlier entries are client-supplied). It replaces `REMOTE_ADDR` for the request, so the audit log and the device's recorded request IP show the device, not the relay (the relay's address stays in the request attribute `relay_ip`). A live request that merely sends `X-DMS-Via-Relay` without a matching relay certificate or attestation is treated as a direct request.
* **mTLS (7.4).** With `agent_transport.mtls` `optional` or `required`, a presented, proxy-verified client certificate that is not the device's is accepted when its serial or SHA-256 fingerprint is the one registered on the relay named by the attestation (or `X-DMS-Via-Relay`) in the device's organisation and the relay is active. `required` without any certificate still fails `client_certificate_required`. The relay's certificate is not issued by DMS: enter the serial/fingerprint of the certificate you issued (CN `relay:<id>`) on the relay record.
* **`bootstrap.relays`** in the check-in/heartbeat answer: `[{"id","url","site"}]`, the active relays of the device's organisation that have a URL, those of the device's site (`tags.site`) first, at most 10, cached 60 s. The current agent ignores the field (relays are local configuration there).
* **Known limits.** The relayed presence update ignores the inventory and protection data of delayed check-ins and heartbeats (the next live check-in refreshes them). A relay holds your devices' traffic in clear (section 6): `received_at` is the relay's word, bounded by `relay_max_age` and the device-signed timestamp. Direct nonces of an organisation are made durable only once it has a relay, so a request captured before the first relay was registered can still be replayed through that relay until its timestamp is older than `relay_max_age`; this needs the relay's key.

## 8. Deployment

Files: `gateway/Dockerfile` (distroless, chiseled runtime-deps, non-root), `gateway/deploy/dms-gateway.service` (systemd, hardened), `gateway/deploy/README.md` (Windows service with `sc.exe`, firewall, ACLs), `gateway/deploy/gateway.env.sample`, `gateway/src/Dms.Gateway/Properties/PublishProfiles/{win-x64,linux-x64}.pubxml` (self-contained, single file, `dotnet publish src/Dms.Gateway -p:PublishProfile=linux-x64`).

Configuration (appsettings or `Gateway__...` environment variables): `Mode`, `Upstream:{Url,CaPemPath,ClientCertPath,ClientCertPassword,TimeoutSeconds,AllowInsecure}`, `StoragePath`, `Queue:{MaxItems,MaxBytes,MaxItemsPerDevice,ServerWindowSeconds,SendRelayedHeaders,MaxItemAgeDays}`, `Cache:{MaxBytes,MaxObjectBytes,ContentPathPatterns,RequireDeviceHeaderForHits}`, `Identity:{RelayId,EnrolmentToken,HeartbeatSeconds}`; listen URLs and the TLS certificate through Kestrel (`Urls`, `Kestrel__Endpoints__Https__*`; sample in `appsettings.tls.sample.json`).

Steps for a branch:

1. Server admin creates the relay and a token (7.1, once the server supports it; until then leave `EnrolmentToken` empty, the relay still works without enrolment).
2. Issue a TLS certificate from the internal CA for the relay's DNS name (see `SETUP_AND_PKI.md`); copy the CA PEM.
3. Install the service (systemd or Windows), set `Upstream:Url`, `Upstream:CaPemPath`, storage path on a durable disk, TLS certificate.
4. Agents: add `https://relay-name` to `api-fallback-urls.txt` (or `DMS_API_FALLBACK_URLS`). To make a branch prefer the relay, set the agent's primary (`api-base-url.txt`) to the relay and the real server as the fallback. Path must stay `/api/v1/`.
5. To use the relay for downloads: add its origin to `download_origins` in the signed `set_agent_policy` for those devices.

## 9. Lab test plan

Automated (run): gateway 37 tests (`dotnet test gateway/Dms.Gateway.sln`): pass-through bytes/headers/query, offline check-in answers (verbatim envelopes, order, expiry, acked removal), 202 queueing and dedup, quotas and full-queue behaviour, delivery order and resume after failure, replay-as-delivered, window drop, relayed attestation verified with the relay key, keyset cache, enrolment and signed heartbeat, content cache (fill, mismatch, Range, offline hit, device header, LRU, restart rebuild). Agent: 18 new tests in `Hardening/RelayFailoverTests.cs` (endpoint order and back-off, rewriting keeping the signature headers and body, gateway-error failover vs 401, relay `server_time` ignored, relay download allowed only by signed policy, hash mismatch fallback, signature still required, non-server origins never relayed). Agent suite 1149 passed, 0 failed (baseline 1131 plus 18).

Manual lab (two VMs + one agent VM; no change to production):

1. Online: agent to relay to server. Check-ins, a job, a package install succeed; server log shows device ids and `X-DMS-Via-Relay`; compare request hash on both sides.
2. Cut the relay's WAN (firewall rule). Agent keeps checking in (200, `X-DMS-Relay: offline-cached-commands`); dispatch a job on the server before the cut and confirm the agent still receives and runs it from cache, and acks/results show `202`.
3. Restore the WAN. Confirm queue drains in order (`/_relay/status` on the relay), results appear in the server; the delivery of results older than 5 minutes is refused until the server contract (7.3) exists, then accepted.
4. Content: install a package through the relay twice; second time no server traffic (`X-DMS-Relay: cache-hit`); cut WAN, install a third device from cache; corrupt a cache file on disk and confirm the agent refuses it (hash) and falls back to the server.
5. Malicious relay: point a relay at a modified upstream or edit a cached envelope; confirm the agent rejects the command (signature), a wrong package is rejected (hash event), a relay not in `download_origins` is never contacted.
6. Failover: stop the relay service; the agent falls to the server with back-off (15 s, 30 s, ...); start it and confirm return after the back-off.
7. Crash safety: kill the relay process during a drain and during a cache fill; restart; no duplicate results (server `replay_detected` counted as delivered), no partial cache object.
8. Time: set the relay clock 1 hour wrong and confirm an offline check-in answer does not extend an expired command on the agent.
