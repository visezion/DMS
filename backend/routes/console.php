<?php

use App\Jobs\BackfillBehaviorDatasetJob;
use App\Models\ApprovalRequest;
use App\Models\DeviceIdentity;
use App\Services\AuditLogger;
use App\Services\CommandEnvelopeSigner;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('dms:keys:rotate {kid?}', function (CommandEnvelopeSigner $signer) {
    $key = $signer->rotate($this->argument('kid'));
    $this->info('Activated signing key: '.$key->kid);
})->purpose('Rotate DMS command-signing key');

// A verified device request renews its key (DeviceRequestAuthService); this is for a device that was silent until its key expired.
Artisan::command('dms:device-keys:renew {device_id?*} {--expired : Every unrevoked key whose end date has passed}', function (AuditLogger $audit) {
    $deviceIds = array_values(array_filter(array_map('trim', (array) $this->argument('device_id'))));
    $expiredOnly = (bool) $this->option('expired');
    if ($deviceIds === [] && ! $expiredOnly) {
        $this->error('Name one or more device ids, or use --expired.');

        return 1;
    }

    $identities = DeviceIdentity::query()
        ->where('identity_type', 'request_signing_ed25519')
        ->where('revoked', false)
        ->whereNotNull('valid_to')
        ->when($deviceIds !== [], fn ($query) => $query->whereIn('device_id', $deviceIds))
        ->when($expiredOnly, fn ($query) => $query->where('valid_to', '<=', now()))
        ->get();

    foreach ($identities as $identity) {
        $before = ['device_id' => $identity->device_id, 'valid_to' => $identity->valid_to->toIso8601String()];
        $identity->forceFill(['valid_to' => now()->addYear()])->save();
        $audit->log('device.signing_key.renewed', 'device_identity', (string) $identity->id, $before, [
            'device_id' => $identity->device_id,
            'valid_to' => $identity->valid_to->toIso8601String(),
        ]);
        $this->line($identity->device_id.' valid until '.$identity->valid_to->toDateString());
    }

    foreach (array_diff($deviceIds, $identities->pluck('device_id')->all()) as $deviceId) {
        $this->warn($deviceId.': nothing renewed (no unrevoked request-signing key with an end date'.($expiredOnly ? ' that has passed' : '').').');
    }

    $this->info('Renewed request-signing keys: '.$identities->count());

    return 0;
})->purpose('Give device request-signing keys another year');

Artisan::command('dms:behavior:dataset:backfill {--days=30}', function () {
    $days = (int) $this->option('days');
    BackfillBehaviorDatasetJob::dispatch(max(1, $days));
    $this->info('Queued behavior dataset backfill job.');
})->purpose('Rebuild behavior training dataset from stored behavior logs');

Artisan::command('dms:approvals:sweep', function () {
    $expired = ApprovalRequest::query()
        ->where('status', 'pending')
        ->where('request_type', '!=', \App\Services\Policies\PrivilegedExecutionService::REQUEST_TYPE) // audited by dms:policies:expire-privileged
        ->whereNotNull('expires_at')
        ->where('expires_at', '<=', now())
        ->update([
            'status' => 'expired',
            'decision_note' => 'Expired by scheduled approval sweep.',
            'decided_at' => now(),
        ]);

    $breached = ApprovalRequest::query()
        ->where('status', 'pending')
        ->where('created_at', '<=', now()->subMinutes(30))
        ->count();

    $this->info('Expired approvals: '.$expired);
    $this->info('Pending approvals past SLA: '.$breached);
})->purpose('Expire old approval requests and report SLA breaches')->everyFiveMinutes();

Artisan::command('dms:policies:expire-privileged', function () {
    $expired = app(\App\Services\Policies\PrivilegedExecutionService::class)->expireStale();
    $this->info('Expired privileged policy approvals: '.$expired);
})->purpose('Expire privileged policy approvals that were not used in time (audited)')->hourly();

// Workstation Protection: open/dispatch/end maintenance windows every minute, prune old events daily.
Schedule::command('dms:protection:dispatch-maintenance')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('dms:protection:prune-events')->dailyAt('03:15');

// Endpoint intelligence: every check-in adds health/risk history rows; keep DMS_INTELLIGENCE_HISTORY_DAYS (default 30).
Schedule::command('dms:intelligence:prune')->dailyAt('03:20')->withoutOverlapping(60);

// Patch management (Updates): runs, automatic approvals and daily read-only scans.
Schedule::command('dms:patch:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('dms:automation:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('dms:classroom:tick')->everyMinute()->withoutOverlapping(10);
// Power schedules: wake PCs before the first class and shut them down after the last one (each action once, at most 10 minutes late).
Schedule::command('dms:power:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('dms:network:tick')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('dms:gpo:tick')->hourly()->withoutOverlapping(10);
Schedule::command('dms:printing:tick')->everyFiveMinutes()->withoutOverlapping(10);

// Jobs: close runs of deleted devices, expired jobs and devices that never answered, so nothing stays queued forever.
Schedule::command('dms:jobs:housekeeping')->everyFifteenMinutes()->withoutOverlapping(10);

// Dynamic device groups follow their rules (OU, host name, OS); joining and leaving queue the group policies and packages.
Schedule::command('dms:groups:sync-dynamic')->everyFifteenMinutes()->withoutOverlapping(10);

// Imaging: hash and inspect complete uploads no queue worker took, delete abandoned uploads.
Schedule::command('dms:imaging:process')->everyMinute()->withoutOverlapping(60);
// Imaging: scheduled re-images and group replacements, stalled re-images.
Schedule::command('dms:imaging:tick')->everyFiveMinutes()->withoutOverlapping(10);

// Packages: the winget catalog search index (App catalog). Hourly with --if-stale, so a server that was off at night still gets
// it within the hour; it downloads at most about once a day.
Schedule::command('dms:packages:winget-index --if-stale')->hourly()->withoutOverlapping(30);

// Workstation Protection: this server builds and registers the engine itself (Engine updates page). Every minute it only checks
// whether a build was asked for or an organisation lacks the engine version in the source; the build itself runs in the background.
Schedule::command('dms:protection:engine-build --if-needed')->everyMinute()->withoutOverlapping(60)->runInBackground();

// Agent hardening: tamper-detection counterpart of the service ACL (missed check-ins) and event retention.
Schedule::command('dms:agent-security:maintain --skip-prune')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('dms:agent-security:maintain --skip-missed')->dailyAt('03:40');

// Integrations framework: health probes (with back-off/circuit breaker) and outbox delivery. Both are safe to overlap-skip.
Schedule::command('dms:integrations:health')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('dms:integrations:deliver')->everyMinute()->withoutOverlapping(10);
Schedule::command('dms:integrations:deliver --prune')->dailyAt('03:50');

// Internal PKI: renew the server certificate inside its renewal window (docs/strategy/SETUP_AND_PKI.md).
Schedule::command('dms:pki renew')->dailyAt('03:25')->withoutOverlapping(30);

// Health check: finish waiting diagnoses and runs, run once after an upgrade; a full self-test every day.
Schedule::command('dms:health:tick')->everyMinute()->withoutOverlapping(10);
Schedule::command('dms:health-check --trigger=daily')->dailyAt('04:10')->withoutOverlapping(30);
// Software usage: keep 400 days of per-program usage.
Schedule::command('dms:software-usage:prune')->dailyAt('03:55')->withoutOverlapping(30);
