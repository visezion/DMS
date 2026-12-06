# DMS load test

`dms-loadtest.php` acts like many enrolled agents against a DMS server. Every request is signed with the device's Ed25519 key the
way the agent signs it, so the server does the full device authentication, replay check and rate limit.

## Run it

Only against a staging copy of production (same stack: nginx, php-fpm, PostgreSQL, Redis), never against production itself.

1. On the staging server, create signed test devices (refused when `APP_ENV=production`):
   `php artisan dms:loadtest:devices seed --count=500 --out=devices.json`
2. Copy `devices.json` to the machine that runs the driver (it holds private keys: keep it private, delete it afterwards).
3. Run the driver (PHP 8.2 with curl and sodium; on Windows add `-d extension=sodium`):
   `php dms-loadtest.php --base=https://staging.example/api/v1 --devices=devices.json --concurrency=50 --duration=300 --json=report.json`
   Give several `--base` values to spread the load over several app servers.
4. Remove the test devices: `php artisan dms:loadtest:devices purge`.

The mix per device follows the agent loop: check-in, heartbeat, signed-in users, and every fifth cycle the policy list. The report
shows requests, errors (with the HTTP code and, for refused device requests, the server's reason such as `replay_detected` or
`invalid_signature`) and p50/p95/p99/max latency per endpoint, and requests per second. The exit code is 1 when any request failed.

## What a result means

The agent checks in about once a minute. 2,000 PCs therefore mean roughly 35 check-ins and 100 requests per second in total at
peak, with every device spread over the minute. A staging run at that rate for 10 minutes with no errors and p95 under one second
is the bar for a site of that size. The device API is rate-limited to 240 requests per minute per device (`device-api`).

## Measured so far (2026-12-06)

On the developer PC (Windows 10, 12 logical CPUs, the driver and other programs on the same machine), Apache 2.4 (XAMPP, 64
threads), PHP 8.2 with opcache, 500 signed test devices:

| Database | Laravel caches | Parallel | Requests/s | Errors | p95 |
|---|---|---|---|---|---|
| SQLite | none | 8 | - | about 9% "database is locked" | - |
| PostgreSQL 16 | none | 8 | 28 | 0 of 1,711 | 0.35 s |
| PostgreSQL 16 | none | 32 | 32 | 0 of 3,816 | 1.9 s |
| PostgreSQL 16 | config, route, event | 8 | 38 | 0 of 2,309 | 0.29 s |
| PostgreSQL 16 | config, route, event | 32 | 40 | 0 of 4,846 | 1.6 s |

All migrations ran on PostgreSQL 16 without changes. About 40 requests per second is roughly 800 PCs at the agent's one-minute
rhythm on this desktop; the Linux stack (nginx, php-fpm, Redis) is expected to do better but has not been measured. A site of
2,000 PCs needs the staging run above.

Two things that are not DMS faults but break a test on Windows:

- SQLite takes one writer at a time and is not supported for production. The PHP built-in server (`php artisan serve`) is
  single-threaded.
- Apache's threaded PHP module on Windows reads `.env` through process-wide environment variables, which is not thread-safe:
  without cached configuration some requests saw no `APP_TIMEZONE`, compared the device keys' start time in the wrong time zone
  and were refused with `missing_signing_identity` (about 2%). Cache the configuration (`php artisan config:cache`, as every
  production deployment does) or set the values with `SetEnv`. php-fpm (one process per request) is not affected.
