<?php

namespace App\Services\Jobs;

use App\Models\ControlPlaneSetting;
use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps jobs from staying open forever. A run waits for its device; when the device is deleted, the job has expired or
 * the device stopped reporting, nothing would ever close it. This closes such runs (cancelled or expired, with the reason
 * in last_error) and rolls the job status up from its runs.
 *
 * Protection commands are left alone: ProtectionCommandService::expireStale() owns their lifecycle.
 */
class JobHousekeeping
{
    public const OPEN_RUN_STATUSES = ['pending', 'acked', 'running'];

    public const OPEN_JOB_STATUSES = ['queued', 'pending', 'acked', 'running'];

    /** Jobs younger than this may still be getting their runs, so a job without runs is only closed after it. */
    private const ORPHAN_GRACE_MINUTES = 60;

    private const DEFAULT_STALE_RUNNING_HOURS = 24;

    /**
     * Rolls a job status up from its runs. A job without runs keeps its status (it may be waiting for approval or for its
     * runs to be created); housekeeping closes it if it stays that way.
     */
    public function syncStatus(string $jobId): void
    {
        $runs = JobRun::query()->where('job_id', $jobId)->pluck('status');
        if ($runs->isEmpty()) {
            return;
        }
        DmsJob::query()->where('id', $jobId)->update(['status' => self::rollUp($runs->all())]);
    }

    /** @param  list<string>  $runStatuses  at least one */
    public static function rollUp(array $runStatuses): string
    {
        $runs = collect($runStatuses);
        if ($runs->contains(fn ($s) => in_array($s, self::OPEN_RUN_STATUSES, true))) {
            return 'queued';
        }
        if ($runs->contains('failed') || $runs->contains('non_compliant')) {
            return 'failed';
        }
        if ($runs->every(fn ($s) => $s === 'success')) {
            return 'success';
        }
        if ($runs->contains('expired')) {
            return 'expired';
        }
        if ($runs->contains(fn ($s) => $s === 'cancelled' || $s === 'canceled')) {
            return 'cancelled';
        }

        return 'running';
    }

    /**
     * Cancels the open runs of these jobs and the jobs themselves (only those still open).
     *
     * @param  list<string>  $jobIds
     */
    public function cancelJobs(array $jobIds, string $reason): int
    {
        if ($jobIds === []) {
            return 0;
        }
        $this->closeRuns(JobRun::query()->whereIn('job_id', $jobIds), 'cancelled', $reason);

        return DmsJob::query()->whereIn('id', $jobIds)->whereIn('status', self::OPEN_JOB_STATUSES)
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /**
     * After a device's runs were removed (device deleted): jobs left without runs are cancelled, the others re-rolled.
     *
     * @param  list<string>  $jobIds  the jobs the device had runs in
     */
    public function afterDeviceRemoved(array $jobIds): void
    {
        foreach (array_unique($jobIds) as $jobId) {
            if (JobRun::query()->where('job_id', $jobId)->exists()) {
                $this->syncStatus($jobId);
            } else {
                DmsJob::query()->where('id', $jobId)->whereIn('status', self::OPEN_JOB_STATUSES)
                    ->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
        }
    }

    /** @return array{device_gone:int,job_closed:int,expired_undelivered:int,stale_running:int,orphan_jobs:int,approval_expired:int} */
    public function sweep(): array
    {
        $touched = [];
        $counts = [];

        // Command jobs nobody approved in time expire with their runs.
        $counts['approval_expired'] = app(PrivilegedJobApproval::class)->expireStale();

        // Runs for devices that no longer exist.
        $counts['device_gone'] = $this->closeRuns(
            $this->openRuns()->whereNotExists(fn (Builder $q) => $q->from('devices')->whereColumn('devices.id', 'job_runs.device_id')),
            'cancelled', 'cancelled: the device was deleted', $touched);

        // Runs still waiting in a job that was already cancelled or expired (they would otherwise still be handed out).
        $counts['job_closed'] = $this->closeRuns(
            $this->openRuns()->whereIn('job_id', DmsJob::query()->whereIn('status', ['cancelled', 'canceled', 'expired'])->select('id')),
            'cancelled', 'cancelled: the job was cancelled', $touched);

        // Never delivered before the job's expiry: check-in skips them, so they would wait forever.
        $counts['expired_undelivered'] = $this->closeRuns(
            JobRun::query()->where('status', 'pending')->whereNotIn('job_id', $this->protectionJobIds())
                ->whereIn('job_id', DmsJob::query()->whereNotNull('expires_at')->where('expires_at', '<', now())->select('id')),
            'expired', 'expired: not picked up by the device before the job expired', $touched);

        // Picked up but never answered (agent reinstalled, PC rebuilt): long past any real job.
        $hours = $this->staleRunningHours();
        $counts['stale_running'] = $this->closeRuns(
            JobRun::query()->whereIn('status', ['acked', 'running'])->whereNotIn('job_id', $this->protectionJobIds())
                ->where(fn ($q) => $q->where('started_at', '<', now()->subHours($hours))
                    ->orWhere(fn ($q) => $q->whereNull('started_at')->where('updated_at', '<', now()->subHours($hours)))),
            'expired', "expired: no result from the device within {$hours} hours", $touched);

        foreach (array_keys($touched) as $jobId) {
            $this->syncStatus($jobId);
        }

        // Open jobs with no runs at all (their device was deleted before this cleanup existed).
        $counts['orphan_jobs'] = DmsJob::query()->whereIn('status', ['queued', 'running'])
            ->where('created_at', '<', now()->subMinutes(self::ORPHAN_GRACE_MINUTES))
            ->whereNotExists(fn (Builder $q) => $q->from('job_runs')->whereColumn('job_runs.job_id', 'jobs.id'))
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        return $counts;
    }

    private function openRuns()
    {
        return JobRun::query()->whereIn('status', self::OPEN_RUN_STATUSES);
    }

    private function protectionJobIds(): Builder
    {
        return DB::table('protection_commands')->whereNotNull('job_id')->select('job_id');
    }

    /** @param  array<string,true>  $touched  job ids whose runs changed */
    private function closeRuns($query, string $status, string $reason, array &$touched = []): int
    {
        $closed = 0;
        $query->whereIn('status', self::OPEN_RUN_STATUSES)->select(['id', 'job_id'])->chunkById(500, function ($runs) use ($status, $reason, &$touched, &$closed) {
            $closed += JobRun::query()->whereIn('id', $runs->pluck('id'))->whereIn('status', self::OPEN_RUN_STATUSES)->update([
                'status' => $status,
                'finished_at' => now(),
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => now(),
            ]);
            foreach ($runs as $run) {
                $touched[$run->job_id] = true;
            }
        });

        return $closed;
    }

    private function staleRunningHours(): int
    {
        $setting = ControlPlaneSetting::query()->find('jobs.stale_running_hours');
        $hours = is_array($setting?->value) ? (int) ($setting->value['value'] ?? 0) : 0;

        return $hours >= 1 ? min($hours, 24 * 30) : self::DEFAULT_STALE_RUNNING_HOURS;
    }
}
