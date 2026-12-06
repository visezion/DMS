<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Patch\PatchDeviceScan;
use App\Services\Patch\PatchApprovalService;
use App\Services\Patch\PatchJobs;
use App\Services\Patch\PatchRules;
use App\Services\Patch\PatchRunEngine;
use Illuminate\Console\Command;

/** One step of patch management: automatic approvals, a daily read-only scan of devices that are due, and the patch runs. Scheduled every minute. */
class PatchTick extends Command
{
    protected $signature = 'dms:patch:tick {--skip-scans : Do not queue scans}';
    protected $description = 'Advance patch runs, apply automatic approval rules and queue due update scans';

    public function handle(PatchRunEngine $engine, PatchApprovalService $approvals, PatchJobs $jobs): int
    {
        $approved = $approvals->runAutoApprovals();
        $queued = $this->option('skip-scans') ? 0 : $this->queueDueScans($jobs, 25);
        $stats = $engine->tick();

        $this->info("Auto-approved: {$approved}; scans queued: {$queued}; runs started: {$stats['started']}; device steps: {$stats['advanced']}; runs finished: {$stats['finished']}");

        return self::SUCCESS;
    }

    /** Scans are read-only and safe on protected devices. At most $limit per tick, never twice while one is still open. */
    private function queueDueScans(PatchJobs $jobs, int $limit): int
    {
        $dueBefore = now()->subHours((int) config('patch.auto_scan_after_hours', 24));
        $recent = now()->subMinutes((int) config('patch.offline_after_minutes', 20));
        $scanned = PatchDeviceScan::query()->where('scanned_at', '>=', $dueBefore)->pluck('device_id')->all();
        $open = DmsJob::query()->where('job_type', PatchRules::JOB_SCAN)->whereIn('status', ['queued', 'running', 'pending'])
            ->where('expires_at', '>', now())->pluck('target_id')->all();

        $count = 0;
        foreach (Device::query()->where('last_seen_at', '>=', $recent)->whereNotIn('id', array_merge($scanned, $open))->limit($limit)->get() as $device) {
            $jobs->queue($device, PatchRules::JOB_SCAN, ['history' => 20, 'source' => 'schedule'], null, 60, 30);
            $count++;
        }

        return $count;
    }
}
