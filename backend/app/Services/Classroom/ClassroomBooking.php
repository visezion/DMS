<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomSession;
use App\Models\MaintenanceSchedule;
use App\Services\AuditLogger;
use App\Services\Protection\Maintenance\MaintenanceRecurrenceCalculator;
use App\Services\Protection\Maintenance\RecurrenceRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Books a room for one session or strict session: a `once` booked session, so ClassroomScheduler turns it into a run that applies the
 * room profile (strict mode included) at the start and reverts it at the end. Refuses double bookings unless told to book anyway.
 */
class ClassroomBooking
{
    public const KINDS = ['exam', 'class'];

    /** Program names a strict profile blocks by default: remote control tools and chat apps. Validated like any typed list. */
    public const EXAM_BLOCKED_APPS = ['AnyDesk', 'TeamViewer', 'Discord', 'WhatsApp', 'Telegram', 'Skype'];

    public function __construct(private readonly ClassroomCalendar $calendar, private readonly ClassroomScheduler $scheduler, private readonly AuditLogger $audit) {}

    /**
     * @param  array{room_id:string,date:string,start:string,end:string,kind?:string,profile_id?:?string,title?:?string,force?:bool}  $data  date and times are in the organization time zone
     * @return array{session:ClassroomSession,forced_over:list<string>,warnings:list<string>}
     *
     * @throws ClassroomException
     */
    public function book(array $data, ?int $userId): array
    {
        $tz = $this->calendar->timezone();
        $room = ClassroomRoom::query()->find($data['room_id']);
        if ($room === null) {
            throw new ClassroomException('room_missing', 'That room does not exist.');
        }
        if (! $room->active) {
            throw new ClassroomException('room_inactive', 'That room is switched off. Switch it on before you book it.');
        }
        $kind = in_array($data['kind'] ?? 'class', self::KINDS, true) ? ($data['kind'] ?? 'class') : 'class';
        try {
            $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['date'].' '.$data['start'], $tz);
            $end = CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['date'].' '.$data['end'], $tz);
        } catch (\Throwable) {
            $start = $end = false;
        }
        // createFromFormat rolls 2026-02-31 over to March: only a date that reads back the same is a real date.
        if (! $start || ! $end || $start->format('Y-m-d H:i') !== $data['date'].' '.$data['start'] || $end->format('Y-m-d H:i') !== $data['date'].' '.$data['end']) {
            throw new ClassroomException('bad_time', 'The date or time is not valid.');
        }
        if ($end->lessThanOrEqualTo($start)) {
            throw new ClassroomException('end_before_start', 'The end time must be after the start time. A booking cannot run past midnight; book two parts instead.');
        }
        $minutes = (int) $start->diffInMinutes($end);
        if ($minutes < 5 || $minutes > 720) {
            throw new ClassroomException('bad_length', 'A booking must be between 5 minutes and 12 hours long.');
        }
        if ($end->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new ClassroomException('in_the_past', 'That time is already over.');
        }

        $profile = ($data['profile_id'] ?? null) ? ClassroomProfile::query()->find($data['profile_id']) : null;
        if (($data['profile_id'] ?? null) && $profile === null) {
            throw new ClassroomException('profile_missing', 'That room profile does not exist.');
        }
        if ($kind === 'exam' && ! ($profile?->exam_mode)) {
            throw new ClassroomException('exam_needs_exam_profile', 'A strict session needs a room profile with strict mode. Pick one, or create the standard strict profile.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = $kind === 'exam' ? 'Strict session' : 'Session';
        }
        // The clash check and the booking happen together under a lock on the room row, so two people booking at once cannot both win.
        [$session, $forced] = DB::transaction(function () use ($room, $start, $end, $minutes, $title, $profile, $data, $userId): array {
            ClassroomRoom::query()->whereKey($room->id)->lockForUpdate()->first();
            $clashes = $this->calendar->conflicts($room->id, $start, $end);
            $forced = [];
            if ($clashes !== []) {
                $forced = array_map(fn ($c) => $this->describe($c), $clashes);
                if (! ($data['force'] ?? false)) {
                    throw new ClassroomException('room_clash', 'This room is already booked then.', $forced);
                }
            }
            $session = ClassroomSession::query()->create([
                'id' => (string) Str::orderedUuid(), 'title' => mb_substr($title, 0, 190), 'room_id' => $room->id, 'profile_id' => $profile?->id,
                'first_starts_at' => $start->utc(), 'duration_minutes' => $minutes, 'recurrence' => 'none', 'status' => 'active', 'created_by' => $userId,
            ]);

            return [$session, $forced];
        });
        $this->audit->log('classroom.session.create', 'classroom_session', $session->id, null, [
            'title' => $session->title, 'room' => $room->name, 'recurrence' => 'none', 'booked_from_calendar' => true, 'exam_mode' => (bool) $profile?->exam_mode, 'booked_anyway_over' => $forced,
        ], $userId);
        $this->scheduler->materialize(CarbonImmutable::now());

        return ['session' => $session, 'forced_over' => $forced, 'warnings' => $this->maintenanceWarnings($room, $start, $end)];
    }

    /** Names the session a booking overlaps, in the organization time zone. */
    public function describe(array $item): string
    {
        $tz = $this->calendar->timezone();

        return $item['title'].' ('.$item['start']->setTimezone($tz)->format('Y-m-d H:i').' - '.$item['end']->setTimezone($tz)->format('H:i').')';
    }

    /**
     * Maintenance windows (maintenance_schedules) that touch a PC of the room while the booking runs. A warning only: maintenance
     * may be rescheduled, the booking is still made.
     *
     * @return list<string>
     */
    public function maintenanceWarnings(ClassroomRoom $room, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $deviceIds = ClassroomRoomDevice::query()->where('room_id', $room->id)->pluck('device_id')->all();
        $groupIds = $deviceIds === [] ? [] : DB::table('device_group_memberships')->whereIn('device_id', $deviceIds)->pluck('device_group_id')->all();
        $calc = new MaintenanceRecurrenceCalculator;
        $tz = $this->calendar->timezone();
        $out = [];
        foreach (MaintenanceSchedule::query()->where('enabled', true)->get() as $schedule) {
            $touches = match ($schedule->target_type) {
                'all' => $deviceIds !== [],
                'device' => in_array($schedule->target_id, $deviceIds, true),
                'group' => in_array($schedule->target_id, $groupIds, true),
                default => false,
            };
            if (! $touches) {
                continue;
            }
            try {
                $rule = RecurrenceRule::fromSchedule($schedule);
                $starts = $calc->between($rule, $start->subMinutes($rule->durationMinutes), $end, 20);
            } catch (\Throwable) {
                continue;
            }
            foreach ($starts as $s) {
                [$ws, $we] = $calc->window($rule, $s);
                if ($ws->lessThan($end) && $we->greaterThan($start)) {
                    $out[] = $schedule->name.' ('.$ws->setTimezone($tz)->format('Y-m-d H:i').' - '.$we->setTimezone($tz)->format('H:i').')';
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The standard strict profile: strict mode, USB storage blocked, messaging blocked, remote-control and chat programs blocked,
     * a clean log off when it ends. Websites are left open because only your organization knows which sites are needed (edit the profile to
     * limit them). Reuses the profile named "Standard strict mode" (or the older "Standard exam") when it exists.
     */
    public function createStandardExamProfile(?int $userId): ClassroomProfile
    {
        $existing = ClassroomProfile::query()->whereIn('name', ['Standard strict mode', 'Standard exam'])->orderByDesc('name')->first();
        if ($existing !== null) {
            return $existing;
        }
        $profile = ClassroomProfile::query()->create([
            'id' => (string) Str::orderedUuid(), 'name' => 'Standard strict mode',
            'description' => 'Created from the room calendar: strict mode, USB storage and messaging blocked, remote control and chat programs blocked. Edit it to limit websites to the sites you need.',
            'app_mode' => 'block', 'blocked_apps' => ClassroomValidation::processes(implode("\n", self::EXAM_BLOCKED_APPS)),
            'web_mode' => 'off', 'web_domains' => [], 'usb_block' => true, 'exam_mode' => true, 'block_messaging' => true,
            'end_cleanup' => 'logoff', 'enforce_interval_seconds' => 5,
        ]);
        $this->audit->log('classroom.profile.create', 'classroom_profile', $profile->id, null, ['name' => $profile->name, 'exam_mode' => true, 'from_calendar' => true], $userId);

        return $profile;
    }
}
