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
shows requests, errors (with the HTTP codes) and p50/p95/p99/max latency per endpoint, and requests per second. The exit code is 1
when any request failed.

## What a result means

The agent checks in about once a minute. 2,000 PCs therefore mean roughly 35 check-ins and 100 requests per second in total at
peak, with every device spread over the minute. A staging run at that rate for 10 minutes with no errors and p95 under one second
is the bar for a site of that size. The device API is rate-limited to 240 requests per minute per device (`device-api`).

## Measured so far (2026-12-06)

Only on the developer PC, which cannot run the production stack: Apache 2.4 (XAMPP, 64 threads) and PHP 8.2 on Windows with
SQLite. At 8 parallel requests about 9% failed with "database is locked": SQLite takes one writer at a time and is not supported
for production. The PHP built-in server (`php artisan serve`) is single-threaded and not usable for load tests at all. **No
throughput figure for production exists yet**; it needs the run above on staging with PostgreSQL.
