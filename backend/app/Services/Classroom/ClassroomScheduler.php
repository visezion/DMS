<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomAttendance;
use App\Models\Classroom\ClassroomDeviceState;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomRunDevice;
use App\Models\Classroom\ClassroomSession;
use App\Models\Device;
use App\Models\DmsJob;
use App\Services\AuditLogger;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Context-aware policy: the bookings decide when a room profile applies. Driven by `dms:classroom:tick` (every minute):
 * turn occurrences into runs, start due runs (apply the profile to the room's PCs), end finished runs (revert, then clean up),
 * ask PCs of running sessions who is signed in, and drop old sign-in records.
 */
class ClassroomScheduler
{
    public function __construct(private readonly ClassroomJobs $jobs, private readonly ProtectionCommandService $protection, private readonly AuditLogger $audit)
    {
    }

    /** @return array{materialized:int,started:int,ended:int,reports:int,pruned:int} */
    public function tick(?CarbonInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        return [
            'materialized' => $this->materialize($now),
            'ended' => $this->endDue($now),
            'started' => $this->startDue($now),
            'reports' => $this->queueReports($now),
            'pruned' => $this->prune($now),
        ];
    }

    /** Occurrences of every active session in [now - 1 day, now + horizon] become runs (once). */
    public function materialize(CarbonImmutable $now): int
    {
        $horizon = $now->addHours((int) config('classroom.materialize_hours', 36));
        $created = 0;
        foreach (ClassroomSession::query()->where('status', 'active')->get() as $session) {
            foreach ($this->occurrences($session, $now->subDay(), $horizon) as $start) {
                $end = $start->addMinutes((int) $session->duration_minutes);
                if ($end->lessThanOrEqualTo($now)) {
                    continue; // already over: never start a session in the past
                }
                $exists = ClassroomRun::query()->where('session_id', $session->id)->where('starts_at', $start)->exists();
                if ($exists) {
                    continue;
                }
                $profile = $session->profile_id ? ClassroomProfile::query()->find($session->profile_id) : null;
                ClassroomRun::query()->create([
                    'id' => (string) Str::orderedUuid(),
                    'tenant_id' => $session->tenant_id,
                    'session_id' => $session->id,
                    'room_id' => $session->room_id,
                    'profile_id' => $session->profile_id,
                    'lecturer_id' => $session->lecturer_id,
                    'title' => $session->title,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'state' => 'scheduled',
                    'exam_mode' => (bool) ($profile?->exam_mode),
                ]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Start times of a session inside a window. Recurrence keeps the local wall-clock time across daylight saving changes.
     *
     * @return list<CarbonImmutable>
     */
    public function occurrences(ClassroomSession $session, CarbonInterface $from, CarbonInterface $to): array
    {
        $tz = (string) config('app.timezone', 'UTC');
        $first = CarbonImmutable::instance($session->first_starts_at)->setTimezone($tz);
        $until = $session->recurrence_until ? CarbonImmutable::instance($session->recurrence_until)->setTimezone($tz)->endOfDay() : null;
        $out = [];
        if ($session->recurrence === 'none') {
            $starts = [$first];
        } else {
            $step = $session->recurrence === 'weekly' ? 7 : 1;
            $starts = [];
            $daysFromFirst = max(0, (int) floor($first->diffInDays(CarbonImmutable::instance($from)->setTimezone($tz), false)));
            $k = intdiv($daysFromFirst, $step);
            for ($i = max(0, $k - 1); $i < $k + 400; $i++) {
                $s = $first->addDays($i * $step);
                if ($s->greaterThan($to) || ($until !== null && $s->greaterThan($until))) {
                    break;
                }
                $starts[] = $s;
            }
        }
        foreach ($starts as $s) {
            $utc = $s->setTimezone('UTC');
            if ($utc->greaterThanOrEqualTo($from->copy()->subMinutes($session->duration_minutes)) && $utc->lessThanOrEqualTo($to)) {
                $out[] = $utc;
            }
        }

        return $out;
    }

    public function startDue(CarbonImmutable $now): int
    {
        $started = 0;
        $due = ClassroomRun::query()->where('state', 'scheduled')->where('starts_at', '<=', $now)->orderBy('starts_at')->get();
        foreach ($due as $run) {
            if ($run->ends_at->lessThanOrEqualTo($now)) {
                $run->forceFill(['state' => 'cancelled', 'end_note' => 'missed: the session was over before it could start'])->save();
                continue;
            }
            // One session per room at a time: a run waits for the previous one to end (and is dropped when its own time is over).
            if (ClassroomRun::query()->where('room_id', $run->room_id)->where('state', 'active')->exists()) {
                continue;
            }
            $this->start($run, $now);
            $started++;
        }

        return $started;
    }

    public function start(ClassroomRun $run, CarbonInterface $now): void
    {
        $profile = $run->profile_id ? ClassroomProfile::query()->find($run->profile_id) : null;
        $run->forceFill(['state' => 'active', 'started_at' => $now])->save();
        $devices = Device::query()->whereIn('id', ClassroomRoomDevice::query()->where('room_id', $run->room_id)->pluck('device_id'))->get();
        foreach ($devices as $device) {
            $row = ClassroomRunDevice::query()->firstOrCreate(['run_id' => $run->id, 'device_id' => $device->id], ['id' => (string) Str::uuid()]);
            if ($profile === null) {
                $row->forceFill(['apply_state' => 'applied'])->save();
                continue;
            }
            try {
                $job = $this->jobs->queue($device, ClassroomRules::JOB_APPLY, [
                    'run_id' => $run->id,
                    'ends_at' => $run->ends_at->toIso8601String(),
                    'profile' => $this->profilePayload($profile),
                ], null, $run->ends_at, 95);
                $row->forceFill(['apply_state' => 'queued', 'apply_job_id' => $job->id])->save();
            } catch (\Throwable $e) {
                // A broken profile used to stop here silently: the session showed as running, nothing reached the PCs and no error
                // was recorded (lab test 2026-12-15). The PC now shows the failure and the other PCs of the room still get theirs.
                report($e);
                $row->forceFill(['apply_state' => 'failed', 'error' => mb_substr('The room profile could not be sent: '.$e->getMessage(), 0, 250)])->save();
            }
        }
        $this->audit->log('classroom.run.start', 'classroom_run', $run->id, null, ['room_id' => $run->room_id, 'profile_id' => $run->profile_id, 'devices' => $devices->count(), 'exam_mode' => $run->exam_mode]);
    }

    /** @return array<string,mixed> */
    public function profilePayload(ClassroomProfile $p): array
    {
        return [
            'app_mode' => $p->app_mode,
            'allowed_apps' => array_values($p->allowed_apps ?? []),
            'blocked_apps' => array_values($p->blocked_apps ?? []),
            'web_mode' => $p->web_mode,
            'web_domains' => array_values($p->web_domains ?? []),
            'usb_block' => (bool) $p->usb_block,
            'exam_mode' => (bool) $p->exam_mode,
            'block_messaging' => (bool) $p->block_messaging,
            'enforce_interval_seconds' => (int) $p->enforce_interval_seconds,
        ];
    }

    public function endDue(CarbonImmutable $now): int
    {
        $ended = 0;
        foreach (ClassroomRun::query()->where('state', 'active')->where('ends_at', '<=', $now)->get() as $run) {
            $this->end($run, 'The session reached its end time.', null);
            $ended++;
        }

        return $ended;
    }

    /** Reverts the profile and unlocks on every PC of the room, then runs the profile's cleanup (log off / restart: a clean state on a protected PC). */
    public function end(ClassroomRun $run, string $note, ?int $userId): void
    {
        if ($run->state !== 'active' && $run->state !== 'scheduled') {
            return;
        }
        $wasActive = $run->state === 'active';
        $run->forceFill(['state' => 'ended', 'ended_at' => now(), 'end_note' => mb_substr($note, 0, 250)])->save();
        if (! $wasActive) {
            return;
        }

        $profile = $run->profile_id ? ClassroomProfile::query()->find($run->profile_id) : null;
        $deviceIds = ClassroomRoomDevice::query()->where('room_id', $run->room_id)->pluck('device_id')->all();
        foreach (Device::query()->whereIn('id', $deviceIds)->get() as $device) {
            $row = ClassroomRunDevice::query()->firstOrCreate(['run_id' => $run->id, 'device_id' => $device->id], ['id' => (string) Str::uuid()]);
            $expires = now()->addHours(2);
            // Revert first (higher priority than the cleanup restart); the unlock is part of the revert on the agent.
            $job = $this->jobs->queue($device, ClassroomRules::JOB_REVERT, ['run_id' => $run->id], $userId, $expires, 120);
            $row->forceFill(['revert_state' => 'queued', 'revert_job_id' => $job->id])->save();
            $this->jobs->queue($device, ClassroomRules::JOB_UNLOCK, ['run_id' => $run->id], $userId, $expires, 119);
        }

        $cleanup = $profile?->end_cleanup ?? 'logoff';
        $cleanupError = null;
        if ($cleanup !== 'none' && $deviceIds !== []) {
            try {
                $this->protection->submit(new CommandSubmission(
                    ProtectionActionCatalog::POWER,
                    ['action' => $cleanup === 'restart' ? 'restart' : 'logoff', 'delay_seconds' => $cleanup === 'restart' ? (int) config('classroom.cleanup_restart_delay_seconds', 30) : 0,
                        'message' => 'The session has ended. This computer is being reset for the next session.'],
                    deviceIds: $deviceIds,
                    reason: 'Room: end of session '.$run->title,
                    origin: ClassroomRules::SYSTEM,
                    requestedBy: $userId,
                    expiresInMinutes: 30,
                ));
            } catch (\Throwable $e) {
                $cleanupError = $e->getMessage();
                report($e);
            }
        }
        $this->audit->log('classroom.run.end', 'classroom_run', $run->id, null, ['note' => $note, 'cleanup' => $cleanup, 'cleanup_error' => $cleanupError], $userId);
    }

    /** Cancels a run that has not started, or one that is running. */
    public function cancel(ClassroomRun $run, ?int $userId): void
    {
        if ($run->state === 'scheduled') {
            $run->forceFill(['state' => 'cancelled', 'end_note' => 'cancelled'])->save();
            $this->audit->log('classroom.run.cancel', 'classroom_run', $run->id, null, [], $userId);

            return;
        }
        $this->end($run, 'Ended early.', $userId);
    }

    /** Asks the PCs of running sessions who is signed in, at most once per report interval and never twice at the same time. */
    public function queueReports(CarbonImmutable $now): int
    {
        $count = 0;
        $interval = max(1, (int) config('classroom.report_interval_minutes', 3));
        $online = $now->subMinutes((int) config('classroom.online_minutes', 10));
        foreach (ClassroomRun::query()->where('state', 'active')->get() as $run) {
            $deviceIds = ClassroomRoomDevice::query()->where('room_id', $run->room_id)->pluck('device_id')->all();
            $open = DmsJob::query()->where('job_type', ClassroomRules::JOB_REPORT)->whereIn('status', ['queued', 'running', 'pending'])
                ->where('expires_at', '>', $now)->pluck('target_id')->all();
            $fresh = ClassroomDeviceState::query()->whereIn('device_id', $deviceIds)->where('reported_at', '>=', $now->subMinutes($interval))->pluck('device_id')->all();
            foreach (Device::query()->whereIn('id', $deviceIds)->where('last_seen_at', '>=', $online)->whereNotIn('id', array_merge($open, $fresh))->get() as $device) {
                $this->jobs->queue($device, ClassroomRules::JOB_REPORT, ['run_id' => $run->id], null, $now->addMinutes(10), 60);
                $count++;
            }
        }

        return $count;
    }

    public function prune(CarbonImmutable $now): int
    {
        $days = (int) config('classroom.attendance_retention_days', 180);
        if ($days <= 0) {
            return 0;
        }
        // Once a day is plenty, but the delete is cheap and idempotent.
        return ClassroomAttendance::query()->withoutGlobalScopes()->where('last_seen_at', '<', $now->subDays($days))->delete();
    }
}
