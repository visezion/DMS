# Health check

A self-test of DMS under Settings, Health check (`/admin/health-check`, permission `settings.manage`). It runs on demand ("Run now"), once a day (04:10) and automatically two minutes after an upgrade is noticed, so a broken upgrade is found before the users find it.

## Checks

Server (read only): the database answers; no migrations are pending; the scheduler and the queue worker heartbeats are fresh; the storage folder is writable; a throwaway command is signed with the real signer and the signature verified (no key material is shown); an agent release is active and its file exists; a protection engine release is active (warning if not); a good backup is recent (warning if backups are off or old); the server disk has at least 10 percent free (`DMS_HEALTH_MIN_FREE_PERCENT`, warning).

Test PC (only when one is chosen): the PC contacted the server in the last 10 minutes; it answers a `collect_diagnostics` job within 5 minutes (the run stays "running"; the check-in finishes it, or the scheduler marks it failed after the timeout); its diagnosis has no critical findings (warning for warnings).

The daily run does not fail when the test PC is offline: a power schedule often switches it off at night, so that run records a warning ("The test PC was off; the PC part was skipped"), and says so when the PC is inside the off-window of an enabled power schedule (between its shutdown and the next wake). A manual or upgrade run still fails when the test PC is offline. In a multi-organization install, an organization's Run now runs only the test PC part, and its status is added up from the results that organization can see.

A run is `failed` when any check failed, `warning` when any warned, otherwise `passed`. The last 100 runs are kept; the page shows the last 20.

## After an upgrade

The scheduler tick (`dms:health:tick`, every minute) fingerprints what is deployed: the release number from the VERSION file when reachable, the number and newest name of the database migrations, and the git commit when a checkout is present. A new fingerprint is remembered, and 2 minutes later one run with trigger `upgrade` starts for each organization, exactly once per change.

## Command

`php artisan dms:health-check --trigger=manual|upgrade|daily` runs it for every organization and exits with 1 when a run failed.

## Overview and setup

The Overview shows an attention item when the last finished run failed or warned, and a quiet line "Health check passed ..." otherwise. Getting started has an optional step that is done when a test PC is chosen and the last run passed. Runs and setting changes are audited (`health_check.run`, `health_check.settings.changed`). In a multi-organization install the server checks are for the server operator; an organization sees only the test PC checks.
