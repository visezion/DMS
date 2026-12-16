<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomAttendance;
use App\Models\Classroom\ClassroomDeviceState;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomRunDevice;
use App\Models\Device;
use App\Models\DmsJob;
use Illuminate\Support\Str;

/** Stores what the agents report: who is signed in (live state and sign-in records) and whether a profile was applied or taken off. */
class ClassroomResultIngestor
{
    /** @param array<string,mixed> $result */
    public function ingestJobResult(Device $device, DmsJob $job, array $result): void
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        match ($job->job_type) {
            ClassroomRules::JOB_REPORT => $this->report($device, $result),
            ClassroomRules::JOB_APPLY => $this->runDevice($device, $result, 'apply_state', (string) ($payload['run_id'] ?? '')),
            ClassroomRules::JOB_REVERT => $this->runDevice($device, $result, 'revert_state', (string) ($payload['run_id'] ?? '')),
            default => null,
        };
        // Reports are only asked for during a session, so after the revert or unlock at the end the live state kept saying
        // "profile active" / "locked" until the next session (lab test 2026-12-15). A successful job now updates it at once.
        $live = match ($job->job_type) {
            ClassroomRules::JOB_APPLY => ['profile_active' => true],
            ClassroomRules::JOB_REVERT => ['profile_active' => false],
            ClassroomRules::JOB_LOCK => ['locked' => true],
            ClassroomRules::JOB_UNLOCK => ['locked' => false],
            default => [],
        };
        if ($live !== [] && ! isset($result['error_code']) && ! isset($result['error'])) {
            ClassroomDeviceState::query()->whereKey($device->id)->update($live);
        }
    }

    /** @param array<string,mixed> $result */
    private function runDevice(Device $device, array $result, string $column, string $runId): void
    {
        if ($runId === '') {
            return;
        }
        $failed = isset($result['error_code']) || isset($result['error']);
        $row = ClassroomRunDevice::query()->where('run_id', $runId)->where('device_id', $device->id)->first();
        if ($row === null) {
            return;
        }
        $row->forceFill([
            $column => $failed ? 'failed' : ($column === 'apply_state' ? 'applied' : 'reverted'),
            'error' => $failed ? mb_substr((string) ($result['error'] ?? $result['message'] ?? 'failed'), 0, 480) : $row->error,
        ])->save();
    }

    /** @param array<string,mixed> $result */
    private function report(Device $device, array $result): void
    {
        $roomId = ClassroomRoomDevice::query()->where('device_id', $device->id)->value('room_id');
        $users = [];
        foreach ((array) ($result['users'] ?? []) as $u) {
            if (is_array($u) && is_string($u['user'] ?? null) && $u['user'] !== '') {
                $users[] = ['user' => mb_substr($u['user'], 0, 190), 'state' => (string) ($u['state'] ?? ''), 'locked' => (bool) ($u['locked'] ?? false)];
            }
        }
        $state = ClassroomDeviceState::query()->find($device->id) ?? new ClassroomDeviceState();
        $state->forceFill([
            'device_id' => $device->id, 'room_id' => $roomId, 'users' => $users, 'locked' => (bool) ($result['locked'] ?? false),
            'profile_active' => (bool) ($result['profile_active'] ?? false), 'killed_count' => (int) ($result['killed_count'] ?? 0),
            'helper_installed' => (bool) ($result['helper_installed'] ?? false), 'reported_at' => now(),
        ])->save();

        if ($roomId === null) {
            return;
        }
        $run = ClassroomRun::query()->where('room_id', $roomId)->where('state', 'active')->orderByDesc('started_at')->first();
        foreach ($users as $u) {
            $open = ClassroomAttendance::query()->where('device_id', $device->id)->where('username', $u['user'])
                ->where('last_seen_at', '>=', now()->subMinutes(30))
                ->when($run, fn ($q) => $q->where('run_id', $run->id), fn ($q) => $q->whereNull('run_id'))
                ->orderByDesc('last_seen_at')->first();
            if ($open) {
                $open->forceFill(['last_seen_at' => now()])->save();
            } else {
                ClassroomAttendance::query()->create([
                    'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'room_id' => $roomId, 'device_id' => $device->id,
                    'run_id' => $run?->id, 'username' => $u['user'], 'first_seen_at' => now(), 'last_seen_at' => now(),
                ]);
            }
        }
    }
}
