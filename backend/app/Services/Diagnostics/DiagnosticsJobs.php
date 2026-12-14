<?php

declare(strict_types=1);

namespace App\Services\Diagnostics;

use App\Models\Device;
use App\Models\Diagnostics\DeviceDiagnosis;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Agent\AgentVersionGuard;
use App\Services\AuditLogger;
use App\Services\Classroom\ClassroomJobs;
use App\Services\Health\HealthCheckRunner;
use Throwable;

/**
 * "Diagnose this PC": queues the read-only job collect_diagnostics, stores what the PC reports (cleaned) and works out the findings.
 *
 * A PC with an agent older than MIN_AGENT_VERSION, or one that is offline, gets no job: the diagnosis is made at once from what the
 * server knows and says why the PC's own part is missing. A PC that does not answer in time keeps the server-side findings and the
 * diagnosis becomes timed_out (a late answer still completes it). The last KEEP diagnoses per PC are kept.
 */
final class DiagnosticsJobs
{
    public const JOB_TYPE = 'collect_diagnostics';

    /** First agent version that runs collect_diagnostics. Must not exceed AgentVersionGuard::SOURCE_FEATURE_LEVEL. */
    public const MIN_AGENT_VERSION = '1.14.0';

    public const KEEP = 10;
    public const MANUAL_TIMEOUT_SECONDS = 180;
    public const HEALTH_TIMEOUT_SECONDS = 300;
    public const OFFLINE_MINUTES = 15;

    public const NOTE_OLD_AGENT = 'This PC runs an agent older than 1.14.0, which cannot run its own check. Update the agent to get the full diagnosis.';
    public const NOTE_OFFLINE = 'This PC is offline, so it could not run its own check.';
    public const NOTE_TIMEOUT = 'The PC did not answer within the waiting time, so only the findings from the server are shown. It may be turned off or busy.';
    public const NOTE_FAILED = 'The PC could not run its own check.';
    public const NOTE_BAD_REPORT = 'The PC sent a report that DMS could not read.';

    public function __construct(
        private readonly ClassroomJobs $jobs,
        private readonly DiagnosticsFacts $facts,
        private readonly AuditLogger $audit,
    ) {
    }

    public static function isDiagnosticsJobType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_TYPE;
    }

    /** A diagnosis is a snapshot of now: a failed run is not repeated by itself (the person asks again). */
    public static function disablesAutoRetry(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_TYPE;
    }

    /** The reason a PC cannot run the check now, or null when it can. */
    public function refusal(Device $device): ?string
    {
        $agent = AgentVersionGuard::normalize($device->agent_version);
        if ($agent === null || version_compare($agent, self::MIN_AGENT_VERSION, '<')) {
            return self::NOTE_OLD_AGENT;
        }
        if ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes(self::OFFLINE_MINUTES))) {
            return self::NOTE_OFFLINE;
        }

        return null;
    }

    public function request(Device $device, ?int $userId = null, string $trigger = 'manual'): DeviceDiagnosis
    {
        $note = $this->refusal($device);
        $diagnosis = new DeviceDiagnosis([
            'device_id' => $device->id, 'tenant_id' => $device->tenant_id, 'trigger' => $trigger, 'requested_by' => $userId, 'requested_at' => now(),
            'status' => DeviceDiagnosis::REQUESTED,
        ]);

        if ($note !== null) {
            $findings = DiagnosticsRules::findings($this->facts->forDevice($device, $note), null);
            $diagnosis->fill(['status' => DeviceDiagnosis::RECEIVED, 'received_at' => now(), 'note' => $note, 'findings' => $findings, 'worst' => DiagnosticsRules::worst($findings)]);
            $diagnosis->save();
        } else {
            $job = $this->jobs->queue($device, self::JOB_TYPE, ['sections' => ['agent', 'os', 'disks', 'services', 'network', 'events', 'agent_log', 'protection', 'printing'], 'event_hours' => 24], $userId, now()->addMinutes(10), 90);
            $runId = JobRun::query()->where('job_id', $job->id)->value('id');
            $findings = DiagnosticsRules::findings($this->facts->forDevice($device), null);
            $diagnosis->fill(['job_id' => $job->id, 'job_run_id' => $runId, 'findings' => $findings, 'worst' => DiagnosticsRules::worst($findings)]);
            $diagnosis->save();
        }
        $this->prune($device);
        if ($trigger === 'manual') {
            $this->audit->log('device.diagnose.requested', 'device', (string) $device->id, null, ['diagnosis_id' => $diagnosis->id, 'status' => $diagnosis->status, 'note' => $note], $userId);
        }

        return $diagnosis;
    }

    /** Stores the report of a collect_diagnostics result (called from the check-in). Ignores anything that is not a waiting request for this PC. */
    public function ingestJobResult(Device $device, DmsJob $job, ?array $result, string $runStatus): void
    {
        if ($job->job_type !== self::JOB_TYPE || (string) $job->target_id !== (string) $device->id) {
            return;
        }
        $runStatus = strtolower($runStatus);
        if (in_array($runStatus, ['running', 'pending', 'queued', 'acked'], true)) {
            return;
        }
        $diagnosis = DeviceDiagnosis::query()->where('job_id', $job->id)->where('device_id', $device->id)
            ->whereIn('status', [DeviceDiagnosis::REQUESTED, DeviceDiagnosis::TIMED_OUT])->first();
        if ($diagnosis === null) {
            return;
        }

        $report = null;
        $note = null;
        $status = DeviceDiagnosis::RECEIVED;
        if (! in_array($runStatus, ['success', 'completed'], true)) {
            $status = DeviceDiagnosis::FAILED;
            $message = is_array($result) ? DiagnosticsReportCleaner::text($result['error'] ?? $result['message'] ?? '', 300) : '';
            $note = $message !== '' ? self::NOTE_FAILED.' '.$message : self::NOTE_FAILED;
        } else {
            $report = is_array($result) ? DiagnosticsReportCleaner::clean($result) : null;
            if ($report === null) {
                $status = DeviceDiagnosis::FAILED;
                $note = self::NOTE_BAD_REPORT;
            }
        }

        $findings = DiagnosticsRules::findings($this->facts->forDevice($device, $note), $report);
        $diagnosis->forceFill(['status' => $status, 'received_at' => now(), 'report' => $report, 'note' => $note, 'findings' => $findings, 'worst' => DiagnosticsRules::worst($findings)])->save();
        $this->finishHealthCheck($diagnosis);
    }

    /** Marks waiting diagnoses older than their waiting time as timed_out and keeps the server-side findings. Returns how many. */
    public function expireStale(?string $deviceId = null): int
    {
        $count = 0;
        $waiting = DeviceDiagnosis::query()->where('status', DeviceDiagnosis::REQUESTED)->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))->get();
        foreach ($waiting as $diagnosis) {
            $limit = $diagnosis->trigger === 'health_check' ? self::HEALTH_TIMEOUT_SECONDS : self::MANUAL_TIMEOUT_SECONDS;
            if ($diagnosis->requested_at === null || $diagnosis->requested_at->gt(now()->subSeconds($limit))) {
                continue;
            }
            $device = Device::query()->find($diagnosis->device_id);
            $findings = $device !== null ? DiagnosticsRules::findings($this->facts->forDevice($device, self::NOTE_TIMEOUT), null) : (array) $diagnosis->findings;
            $diagnosis->forceFill(['status' => DeviceDiagnosis::TIMED_OUT, 'note' => self::NOTE_TIMEOUT, 'findings' => $findings, 'worst' => DiagnosticsRules::worst($findings)])->save();
            $this->finishHealthCheck($diagnosis);
            $count++;
        }

        return $count;
    }

    private function finishHealthCheck(DeviceDiagnosis $diagnosis): void
    {
        if ($diagnosis->trigger !== 'health_check') {
            return;
        }
        try {
            app(HealthCheckRunner::class)->onDiagnosisFinished($diagnosis);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function prune(Device $device): void
    {
        $old = DeviceDiagnosis::query()->where('device_id', $device->id)->orderByDesc('requested_at')->orderByDesc('created_at')->skip(self::KEEP)->take(1000)->pluck('id');
        if ($old->isNotEmpty()) {
            DeviceDiagnosis::query()->whereIn('id', $old->all())->delete();
        }
    }
}
