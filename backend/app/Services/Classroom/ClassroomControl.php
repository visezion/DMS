<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Device;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Support\Collection;

/**
 * What a lecturer (or an administrator) can do to the PCs of a room, and who is allowed to.
 *
 * Scope: `classroom.manage` controls any room at any time. `classroom.teach` controls a room only while a class is running in it
 * that the person teaches (the timetable session's lecturer is a directory person linked to this console account). Everyone else,
 * including students, has no access. Every action is audited with the person and the room.
 */
class ClassroomControl
{
    public function __construct(
        private readonly ClassroomJobs $jobs,
        private readonly ProtectionCommandService $protection,
        private readonly ClassroomScheduler $scheduler,
        private readonly AuditLogger $audit,
    ) {
    }

    /** The directory person who is this console user (null when the account is not linked to a directory person). */
    public function lecturerFor(User $user): ?DirectoryUser
    {
        return DirectoryUser::query()->where('console_user_id', $user->id)->where('state', 'active')->first();
    }

    /** The running class in a room that this person may teach, or null. */
    public function teachableRun(User $user, ClassroomRoom $room): ?ClassroomRun
    {
        if (! $user->hasPermission('classroom.teach')) {
            return null;
        }
        $lecturer = $this->lecturerFor($user);
        if ($lecturer === null) {
            return null;
        }

        return ClassroomRun::query()->where('room_id', $room->id)->where('state', 'active')->where('lecturer_id', $lecturer->id)->orderByDesc('started_at')->first();
    }

    public function activeRun(ClassroomRoom $room): ?ClassroomRun
    {
        return ClassroomRun::query()->where('room_id', $room->id)->where('state', 'active')->orderByDesc('started_at')->first();
    }

    /** Whether this person may open and operate this room right now. */
    public function canControl(User $user, ClassroomRoom $room): bool
    {
        return $user->hasPermission('classroom.manage') || $this->teachableRun($user, $room) !== null;
    }

    /** @throws ClassroomException */
    public function authorize(User $user, ClassroomRoom $room): ?ClassroomRun
    {
        if ($user->hasPermission('classroom.manage')) {
            return $this->activeRun($room);
        }
        $run = $this->teachableRun($user, $room);
        if ($run === null) {
            throw new ClassroomException('not_your_class', 'You can control this room only while one of your own classes is running in it.');
        }

        return $run;
    }

    /**
     * @param  list<string>|null  $deviceIds  a subset of the room's PCs, or null for all of them
     * @return Collection<int,Device>
     */
    public function targets(ClassroomRoom $room, ?array $deviceIds): Collection
    {
        $roomIds = ClassroomRoomDevice::query()->where('room_id', $room->id)->pluck('device_id')->all();
        $ids = $deviceIds === null || $deviceIds === [] ? $roomIds : array_values(array_intersect($roomIds, $deviceIds));
        if ($ids === []) {
            throw new ClassroomException('no_devices', 'There are no PCs in this room to act on.');
        }

        return Device::query()->whereIn('id', $ids)->get();
    }

    /** @param list<string>|null $deviceIds */
    public function lock(User $user, ClassroomRoom $room, string $message, ?array $deviceIds = null, string $origin = ClassroomRules::HUMAN): int
    {
        ClassroomRules::assertNotAi($origin, 'lock screens');
        $run = $this->authorize($user, $room);
        $devices = $this->targets($room, $deviceIds);
        $max = (int) config('classroom.max_lock_minutes', 120);
        $minutes = $run ? max(1, min($max, (int) ceil(now()->diffInMinutes($run->ends_at, false)))) : $max;
        $payload = ['run_id' => $run?->id ?? '', 'title' => 'This computer is locked', 'message' => $message !== '' ? $message : 'Please look at the front of the room.', 'minutes' => $minutes];
        foreach ($devices as $device) {
            $this->jobs->queue($device, ClassroomRules::JOB_LOCK, $payload, $user->id, now()->addMinutes(10), 110);
        }
        $this->record($user, $room, 'lock', $devices->count(), ['message' => $message]);

        return $devices->count();
    }

    /** @param list<string>|null $deviceIds */
    public function unlock(User $user, ClassroomRoom $room, ?array $deviceIds = null): int
    {
        $run = $this->authorize($user, $room);
        $devices = $this->targets($room, $deviceIds);
        foreach ($devices as $device) {
            $this->jobs->queue($device, ClassroomRules::JOB_UNLOCK, ['run_id' => $run?->id ?? ''], $user->id, now()->addMinutes(10), 115);
        }
        $this->record($user, $room, 'unlock', $devices->count());

        return $devices->count();
    }

    /** @param list<string>|null $deviceIds */
    public function message(User $user, ClassroomRoom $room, string $text, ?array $deviceIds = null, string $origin = ClassroomRules::HUMAN): int
    {
        ClassroomRules::assertNotAi($origin, 'send messages to students');
        $this->authorize($user, $room);
        $devices = $this->targets($room, $deviceIds);
        $this->submit($user, $room, $devices, ProtectionActionCatalog::NOTIFY, ['title' => 'Message from your teacher', 'message' => $text, 'timeout_seconds' => 120], 'Classroom message');
        $this->record($user, $room, 'message', $devices->count(), ['message' => $text]);

        return $devices->count();
    }

    /** @param list<string>|null $deviceIds */
    public function logoff(User $user, ClassroomRoom $room, ?array $deviceIds = null, string $origin = ClassroomRules::HUMAN): int
    {
        ClassroomRules::assertNotAi($origin, 'log users off');

        return $this->power($user, $room, 'logoff', $deviceIds, 0);
    }

    /** @param list<string>|null $deviceIds */
    public function power(User $user, ClassroomRoom $room, string $action, ?array $deviceIds = null, int $delay = 30): int
    {
        if (! in_array($action, ['logoff', 'restart', 'shutdown'], true)) {
            throw new ClassroomException('bad_action', 'Unknown power action.');
        }
        $this->authorize($user, $room);
        $devices = $this->targets($room, $deviceIds);
        $this->submit($user, $room, $devices, ProtectionActionCatalog::POWER, [
            'action' => $action, 'delay_seconds' => $delay, 'message' => 'Your teacher is '.($action === 'logoff' ? 'signing you out.' : 'restarting this computer.'),
        ], 'Classroom '.$action);
        $this->record($user, $room, $action, $devices->count());

        return $devices->count();
    }

    /** End class: revert the profile, unlock, then the profile's cleanup (log off, or restart so a protected PC returns to its clean state). */
    public function endClass(User $user, ClassroomRoom $room, string $origin = ClassroomRules::HUMAN): void
    {
        ClassroomRules::assertNotAi($origin, 'end a class');
        $run = $this->authorize($user, $room);
        if ($run === null) {
            throw new ClassroomException('no_class', 'No class is running in this room.');
        }
        $this->scheduler->end($run, 'Ended by '.$user->name.'.', $user->id);
        $this->record($user, $room, 'end_class', 0, ['run_id' => $run->id]);
    }

    /**
     * @param  Collection<int,Device>  $devices
     * @param  array<string,mixed>  $params
     */
    private function submit(User $user, ClassroomRoom $room, Collection $devices, string $action, array $params, string $reason): void
    {
        $this->protection->submit(new CommandSubmission($action, $params, deviceIds: $devices->pluck('id')->all(), reason: $reason.' ('.$room->name.')', origin: ClassroomRules::HUMAN, requestedBy: $user->id, expiresInMinutes: 30));
    }

    /** @param array<string,mixed> $extra */
    private function record(User $user, ClassroomRoom $room, string $action, int $devices, array $extra = []): void
    {
        $this->audit->log('classroom.action.'.$action, 'classroom_room', $room->id, null, ['room' => $room->name, 'devices' => $devices] + $extra, $user->id);
    }
}
