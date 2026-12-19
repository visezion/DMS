<?php

namespace App\Http\Controllers\Web\Classroom;

use App\Http\Controllers\Controller;
use App\Models\Classroom\ClassroomDeviceState;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRoomDevice;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomRunDevice;
use App\Models\Classroom\ClassroomSession;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Classroom\ClassroomControl;
use App\Services\Classroom\ClassroomException;
use App\Services\Classroom\ClassroomReports;
use App\Services\Classroom\ClassroomRules;
use App\Services\Classroom\ClassroomScheduler;
use App\Services\Classroom\ClassroomSuggestions;
use App\Services\Classroom\ClassroomValidation;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Room pages: the host console, rooms, room profiles, the bookings and the usage report. Users have no access to any of it. */
class ClassroomController extends Controller
{
    public function __construct(private readonly ClassroomControl $control, private readonly ClassroomScheduler $scheduler, private readonly AuditLogger $audit)
    {
    }

    // ---- permissions -----------------------------------------------------------------------------------------------

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active, 403);

        return $user;
    }

    private function viewer(Request $request): User
    {
        $user = $this->user($request);
        abort_unless($user->hasPermission('classroom.view') || $user->hasPermission('classroom.manage') || $user->hasPermission('classroom.teach'), 403);

        return $user;
    }

    private function reader(Request $request): User
    {
        $user = $this->user($request);
        abort_unless($user->hasPermission('classroom.view') || $user->hasPermission('classroom.manage'), 403);

        return $user;
    }

    private function manager(Request $request): User
    {
        $user = $this->user($request);
        abort_unless($user->hasPermission('classroom.manage'), 403);

        return $user;
    }

    // ---- overview --------------------------------------------------------------------------------------------------

    public function index(Request $request, ClassroomSuggestions $suggestions): View
    {
        $user = $this->viewer($request);
        $rooms = ClassroomRoom::query()->where('active', true)->orderBy('name')->get();
        $online = now()->subMinutes((int) config('classroom.online_minutes', 10));
        $deviceIdsByRoom = ClassroomRoomDevice::query()->get()->groupBy('room_id');
        $onlineIds = Device::query()->where('last_seen_at', '>=', $online)->pluck('id')->flip();
        $active = ClassroomRun::query()->where('state', 'active')->get()->keyBy('room_id');
        $next = ClassroomRun::query()->where('state', 'scheduled')->where('starts_at', '>', now())->orderBy('starts_at')->get()->unique('room_id')->keyBy('room_id');
        $lecturer = $this->control->lecturerFor($user);
        $mine = $lecturer ? ClassroomRun::query()->where('lecturer_id', $lecturer->id)->whereIn('state', ['scheduled', 'active'])->where('ends_at', '>', now())->orderBy('starts_at')->limit(10)->get() : collect();

        return view('admin.classroom.index', [
            'rooms' => $rooms, 'deviceIdsByRoom' => $deviceIdsByRoom, 'onlineIds' => $onlineIds, 'active' => $active, 'next' => $next, 'mine' => $mine,
            'roomsById' => $rooms->keyBy('id'), 'can' => $this->can($user), 'control' => $this->control, 'user' => $user, 'orgTz' => $this->orgTimezoneSet(),
            'suggestions' => $suggestions->suggestions(),
        ]);
    }

    // ---- host console -------------------------------------------------------------------------------------------

    public function room(Request $request, string $roomId): View
    {
        $user = $this->viewer($request);
        $room = ClassroomRoom::query()->findOrFail($roomId);
        $controls = $this->control->canControl($user, $room);
        abort_unless($controls || $user->hasPermission('classroom.view'), 403, 'You can open this room while one of your own sessions is running in it.');

        return view('admin.classroom.room', ['room' => $room, 'run' => $this->control->activeRun($room), 'controls' => $controls, 'state' => $this->liveState($room), 'can' => $this->can($user), 'maxLock' => (int) config('classroom.max_lock_minutes', 120)]);
    }

    public function roomState(Request $request, string $roomId): JsonResponse
    {
        $user = $this->viewer($request);
        $room = ClassroomRoom::query()->findOrFail($roomId);
        abort_unless($this->control->canControl($user, $room) || $user->hasPermission('classroom.view'), 403);

        return response()->json($this->liveState($room));
    }

    /** @return array<string,mixed> */
    private function liveState(ClassroomRoom $room): array
    {
        $run = $this->control->activeRun($room);
        $links = ClassroomRoomDevice::query()->where('room_id', $room->id)->get();
        $devices = Device::query()->whereIn('id', $links->pluck('device_id'))->get()->keyBy('id');
        $states = ClassroomDeviceState::query()->whereIn('device_id', $links->pluck('device_id'))->get()->keyBy('device_id');
        $runDevices = $run ? ClassroomRunDevice::query()->where('run_id', $run->id)->get()->keyBy('device_id') : collect();
        $online = now()->subMinutes((int) config('classroom.online_minutes', 10));
        $fresh = now()->subMinutes(max(5, (int) config('classroom.report_interval_minutes', 3) * 3));
        $rows = [];
        foreach ($links->sortBy(fn ($l) => ($l->seat ?? '').($devices[$l->device_id]->hostname ?? '')) as $link) {
            $d = $devices[$link->device_id] ?? null;
            if ($d === null) {
                continue;
            }
            $st = $states[$d->id] ?? null;
            $reported = $st && $st->reported_at && $st->reported_at >= $fresh;
            $rows[] = [
                'id' => $d->id, 'hostname' => $d->hostname, 'seat' => $link->seat,
                'online' => $d->last_seen_at !== null && $d->last_seen_at >= $online,
                'users' => $reported ? array_values(array_map(fn ($u) => $u['user'] ?? '', (array) $st->users)) : [],
                'locked' => $reported ? (bool) $st->locked : false,
                'profile' => $runDevices[$d->id]->apply_state ?? null,
                'profile_error' => $runDevices[$d->id]->error ?? null,
                'reported_at' => $st?->reported_at?->diffForHumans(),
            ];
        }

        return [
            'room' => ['id' => $room->id, 'name' => $room->name],
            'session' => $run ? ['id' => $run->id, 'title' => $run->title, 'ends_at' => $run->ends_at->toIso8601String(), 'exam_mode' => (bool) $run->exam_mode] : null,
            'devices' => $rows,
            'at' => now()->toIso8601String(),
        ];
    }

    public function lock(Request $request, string $roomId): RedirectResponse
    {
        return $this->act($request, $roomId, fn (User $u, ClassroomRoom $r) => $this->control->lock($u, $r, (string) $request->input('message', ''), $this->selected($request)), 'Screen lock sent to %d PC(s).');
    }

    public function unlock(Request $request, string $roomId): RedirectResponse
    {
        return $this->act($request, $roomId, fn (User $u, ClassroomRoom $r) => $this->control->unlock($u, $r, $this->selected($request)), 'Unlock sent to %d PC(s).');
    }

    public function message(Request $request, string $roomId): RedirectResponse
    {
        $request->validate(['message' => ['required', 'string', 'max:500']]);

        return $this->act($request, $roomId, fn (User $u, ClassroomRoom $r) => $this->control->message($u, $r, (string) $request->input('message'), $this->selected($request)), 'Message sent to %d PC(s).');
    }

    public function logoff(Request $request, string $roomId): RedirectResponse
    {
        return $this->act($request, $roomId, fn (User $u, ClassroomRoom $r) => $this->control->logoff($u, $r, $this->selected($request)), 'Sign-out sent to %d PC(s).');
    }

    public function power(Request $request, string $roomId): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:restart,shutdown']]);

        return $this->act($request, $roomId, fn (User $u, ClassroomRoom $r) => $this->control->power($u, $r, $data['action'], $this->selected($request)), ucfirst($data['action']).' sent to %d PC(s).');
    }

    public function endClass(Request $request, string $roomId): RedirectResponse
    {
        return $this->act($request, $roomId, function (User $u, ClassroomRoom $r): int {
            $this->control->endClass($u, $r);

            return 0;
        }, 'The session was ended. Profiles are being taken off and the PCs are being reset.');
    }

    private function act(Request $request, string $roomId, Closure $action, string $okFormat): RedirectResponse
    {
        $user = $this->viewer($request);
        $room = ClassroomRoom::query()->findOrFail($roomId);
        try {
            // PCs that are offline do not do it now: the command waits for them (GUI test: "locked" was claimed for offline PCs).
            $offline = $this->offlineTargets($request, $room);
            $count = (int) $action($user, $room);
            $redirect = back()->with('status', sprintf(str_replace('PC(s)', $count === 1 ? 'PC' : 'PCs', $okFormat), $count));

            return $offline > 0 && $count > 0 ? $redirect->with('classroom_note', $offline) : $redirect;
        } catch (ClassroomException $e) {
            return back()->with('classroom_error', ['code' => $e->errorCode, 'message' => $e->getMessage()]);
        } catch (\App\Exceptions\ProtectionException $e) {
            return back()->with('classroom_error', ['code' => 'protection', 'message' => $e->getMessage()]);
        }
    }

    /** How many of the PCs the buttons act on (the ticked ones, or all of the room) have not been seen recently. */
    private function offlineTargets(Request $request, ClassroomRoom $room): int
    {
        try {
            $targets = $this->control->targets($room, $this->selected($request));
        } catch (ClassroomException) {
            return 0;
        }
        $online = now()->subMinutes((int) config('classroom.online_minutes', 10));

        return $targets->filter(fn (Device $d) => $d->last_seen_at === null || $d->last_seen_at < $online)->count();
    }

    /** @return list<string>|null */
    private function selected(Request $request): ?array
    {
        $ids = $request->input('device_ids');

        return is_array($ids) ? array_values(array_filter(array_map('strval', $ids))) : null;
    }

    // ---- rooms -----------------------------------------------------------------------------------------------------

    public function rooms(Request $request): View
    {
        $user = $this->reader($request);
        $taken = ClassroomRoomDevice::query()->pluck('room_id', 'device_id');

        return view('admin.classroom.rooms', [
            'rooms' => ClassroomRoom::query()->orderBy('name')->get(), 'links' => ClassroomRoomDevice::query()->get()->groupBy('room_id'),
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']), 'taken' => $taken,
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']), 'can' => $this->can($user),
        ]);
    }

    public function saveRoom(Request $request, ?string $roomId = null): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190', function (string $attribute, mixed $value, \Closure $fail) use ($roomId) {
                // Compared in PHP: SQL lower() is ASCII-only on SQLite, so "Lab Ö" and "Lab ö" would slip through. Rooms are few.
                $wanted = mb_strtolower(trim((string) $value));
                $same = ClassroomRoom::query()->when($roomId, fn ($q) => $q->where('id', '!=', $roomId))->pluck('name')
                    ->contains(fn ($name) => mb_strtolower(trim((string) $name)) === $wanted);
                if ($same) {
                    $fail(trans('A room with this name already exists. Pick another name.'));
                }
            }], 'building' => ['nullable', 'string', 'max:190'], 'site' => ['nullable', 'string', 'max:190'],
            'capacity' => ['nullable', 'integer', 'min:0', 'max:5000'], 'notes' => ['nullable', 'string', 'max:2000'],
            'device_group_id' => ['nullable', 'string', 'max:64'], 'device_ids' => ['nullable', 'array'], 'device_ids.*' => ['string', 'max:64'],
        ], [], ['capacity' => trans('validation.labels.room_seats')]);
        $room = $roomId ? ClassroomRoom::query()->findOrFail($roomId) : new ClassroomRoom(['id' => (string) Str::orderedUuid(), 'active' => true]);
        $previousGroup = $room->device_group_id;
        $room->fill(collect($data)->only(['name', 'building', 'site', 'capacity', 'notes'])->all());
        $room->device_group_id = ($data['device_group_id'] ?? null) ?: null;
        $room->save();

        $ids = collect($data['device_ids'] ?? []);
        // Only when the group is chosen or changed: on later saves the ticked PCs decide, otherwise an unticked PC came back.
        if ($room->device_group_id && $room->device_group_id !== $previousGroup) {
            // A protection group is a room: its PCs join the room (a PC is in one room only).
            $ids = $ids->merge(\Illuminate\Support\Facades\DB::table('device_group_memberships')->where('device_group_id', $room->device_group_id)->pluck('device_id'));
        }
        $ids = $ids->unique()->filter(fn ($id) => Device::query()->whereKey($id)->exists())->values();
        ClassroomRoomDevice::query()->where('room_id', $room->id)->whereNotIn('device_id', $ids->all())->delete();
        foreach ($ids as $deviceId) {
            $existing = ClassroomRoomDevice::query()->where('device_id', $deviceId)->first();
            if ($existing && $existing->room_id !== $room->id) {
                continue; // already in another room: leave it there
            }
            $seat = $request->input('seats.'.$deviceId);
            ClassroomRoomDevice::query()->updateOrCreate(['device_id' => $deviceId], ['room_id' => $room->id, 'id' => $existing->id ?? (string) Str::uuid(), 'seat' => is_string($seat) && $seat !== '' ? mb_substr($seat, 0, 40) : ($existing->seat ?? null)]);
        }
        $this->audit->log($roomId ? 'classroom.room.update' : 'classroom.room.create', 'classroom_room', $room->id, null, ['name' => $room->name, 'devices' => $ids->count()], $user->id);

        return back()->with('status', 'Room saved.');
    }

    public function deleteRoom(Request $request, string $roomId): RedirectResponse
    {
        $user = $this->manager($request);
        $room = ClassroomRoom::query()->findOrFail($roomId);
        if (ClassroomSession::query()->where('room_id', $room->id)->where('status', 'active')->exists()) {
            return back()->with('classroom_error', ['code' => 'room_in_use', 'message' => 'Cancel the booked sessions of this room first.']);
        }
        ClassroomRoomDevice::query()->where('room_id', $room->id)->delete();
        $room->delete();
        $this->audit->log('classroom.room.delete', 'classroom_room', $roomId, ['name' => $room->name], null, $user->id);

        return back()->with('status', 'Room deleted.');
    }

    // ---- profiles --------------------------------------------------------------------------------------------------

    public function profiles(Request $request): View
    {
        $user = $this->reader($request);

        return view('admin.classroom.profiles', ['profiles' => ClassroomProfile::query()->orderBy('name')->get(), 'can' => $this->can($user)]);
    }

    public function saveProfile(Request $request, ?string $profileId = null): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'], 'description' => ['nullable', 'string', 'max:2000'],
            'app_mode' => ['required', 'in:'.implode(',', ClassroomRules::APP_MODES)], 'web_mode' => ['required', 'in:'.implode(',', ClassroomRules::WEB_MODES)],
            'end_cleanup' => ['required', 'in:'.implode(',', ClassroomRules::CLEANUPS)], 'enforce_interval_seconds' => ['nullable', 'integer', 'min:2', 'max:60'],
            'allowed_apps' => ['nullable', 'string', 'max:20000'], 'blocked_apps' => ['nullable', 'string', 'max:20000'], 'web_domains' => ['nullable', 'string', 'max:50000'],
        ], [], [
            'web_mode' => trans('validation.labels.profile_websites'), 'app_mode' => trans('validation.labels.profile_programs'),
            'end_cleanup' => trans('validation.labels.profile_when_ends'), 'enforce_interval_seconds' => trans('validation.labels.profile_check_every'),
        ]);
        try {
            $apps = ClassroomValidation::processes((string) ($data['allowed_apps'] ?? ''));
            $blocked = ClassroomValidation::processes((string) ($data['blocked_apps'] ?? ''));
            $domains = ClassroomValidation::domains((string) ($data['web_domains'] ?? ''));
        } catch (ClassroomException $e) {
            return back()->withInput()->with('classroom_error', ['code' => $e->errorCode, 'message' => $e->getMessage()]);
        }
        if ($data['web_mode'] !== 'off' && $domains === []) {
            return back()->withInput()->with('classroom_error', ['code' => 'domains_required', 'message' => 'A website allow or deny list needs at least one domain.']);
        }
        $profile = $profileId ? ClassroomProfile::query()->findOrFail($profileId) : new ClassroomProfile(['id' => (string) Str::orderedUuid()]);
        $profile->fill([
            'name' => $data['name'], 'description' => $data['description'] ?? null, 'app_mode' => $data['app_mode'], 'web_mode' => $data['web_mode'],
            'end_cleanup' => $data['end_cleanup'], 'enforce_interval_seconds' => (int) ($data['enforce_interval_seconds'] ?? 5),
            'allowed_apps' => $apps, 'blocked_apps' => $blocked, 'web_domains' => $domains,
            'usb_block' => $request->boolean('usb_block'), 'exam_mode' => $request->boolean('exam_mode'), 'block_messaging' => $request->boolean('block_messaging'),
        ])->save();
        $this->audit->log($profileId ? 'classroom.profile.update' : 'classroom.profile.create', 'classroom_profile', $profile->id, null, ['name' => $profile->name, 'exam_mode' => $profile->exam_mode], $user->id);

        return back()->with('status', 'Room profile saved.');
    }

    public function deleteProfile(Request $request, string $profileId): RedirectResponse
    {
        $user = $this->manager($request);
        $profile = ClassroomProfile::query()->findOrFail($profileId);
        if (ClassroomSession::query()->where('profile_id', $profile->id)->where('status', 'active')->exists()) {
            return back()->with('classroom_error', ['code' => 'profile_in_use', 'message' => 'This profile is used by booked sessions. Cancel them or change their profile first.']);
        }
        $profile->delete();
        $this->audit->log('classroom.profile.delete', 'classroom_profile', $profileId, ['name' => $profile->name], null, $user->id);

        return back()->with('status', 'Room profile deleted.');
    }

    // ---- bookings -------------------------------------------------------------------------------------------------

    public function timetable(Request $request): View
    {
        $user = $this->reader($request);
        $runs = ClassroomRun::query()->whereIn('state', ['scheduled', 'active'])->where('ends_at', '>', now())->orderBy('starts_at')->limit(60)->get();

        return view('admin.classroom.timetable', [
            'sessions' => ClassroomSession::query()->where('status', 'active')->orderBy('first_starts_at')->get(), 'runs' => $runs,
            'rooms' => ClassroomRoom::query()->orderBy('name')->get()->keyBy('id'), 'profiles' => ClassroomProfile::query()->orderBy('name')->get(),
            'lecturers' => DirectoryUser::query()->where('state', 'active')->orderBy('display_name')->limit(500)->get(),
            'groups' => DirectoryGroup::query()->orderBy('name')->limit(500)->get(), 'can' => $this->can($user), 'tz' => (string) config('app.timezone', 'UTC'), 'orgTz' => $this->orgTimezoneSet(),
        ]);
    }

    public function saveSession(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'], 'course_code' => ['nullable', 'string', 'max:60'], 'room_id' => ['required', 'string', 'max:64'],
            'profile_id' => ['nullable', 'string', 'max:64'], 'lecturer_id' => ['nullable', 'string', 'max:64'], 'student_group_id' => ['nullable', 'string', 'max:64'],
            'starts_at' => ['required', 'date'], 'duration_minutes' => ['required', 'integer', 'min:5', 'max:720'],
            'recurrence' => ['required', 'in:'.implode(',', ClassroomRules::RECURRENCES)], 'recurrence_until' => ['nullable', 'date'],
            'browser_timezone' => ['nullable', 'timezone:all'],
        ], [], [
            'starts_at' => trans('validation.labels.class_starts'), 'duration_minutes' => trans('validation.labels.class_length'),
            'recurrence_until' => trans('validation.labels.class_repeat_until'), 'browser_timezone' => trans('validation.labels.browser_timezone'),
        ]);
        $room = ClassroomRoom::query()->findOrFail($data['room_id']);
        // Typed times are read in the organisation time zone; without one, in the time zone of the admin's browser. Stored in UTC.
        $zone = $this->orgTimezoneSet() ? (string) config('app.timezone', 'UTC') : (($data['browser_timezone'] ?? null) ?: (string) config('app.timezone', 'UTC'));
        $start = CarbonImmutable::parse($data['starts_at'], $zone)->utc();
        if ($data['recurrence'] !== 'none' && empty($data['recurrence_until'])) {
            return back()->withInput()->with('classroom_error', ['code' => 'until_required', 'message' => 'A repeating session needs an end date.']);
        }
        // "Weekly until 1 Dec" for a session starting on 8 Dec was saved and meant nothing (GUI test).
        if ($data['recurrence'] !== 'none' && CarbonImmutable::parse($data['recurrence_until'], $zone)->endOfDay()->utc()->lessThan($start)) {
            return back()->withInput()->with('classroom_error', ['code' => 'until_before_start', 'message' => 'The end date of a repeating session cannot be before its first session.']);
        }
        if ($start->addMinutes((int) $data['duration_minutes'])->lessThanOrEqualTo(now()) && $data['recurrence'] === 'none') {
            return back()->withInput()->with('classroom_error', ['code' => 'in_the_past', 'message' => 'That session is already over.']);
        }
        $session = new ClassroomSession([
            'id' => (string) Str::orderedUuid(), 'title' => $data['title'], 'course_code' => $data['course_code'] ?? null, 'room_id' => $room->id,
            'profile_id' => ($data['profile_id'] ?? null) ?: null, 'lecturer_id' => ($data['lecturer_id'] ?? null) ?: null, 'student_group_id' => ($data['student_group_id'] ?? null) ?: null,
            'first_starts_at' => $start, 'duration_minutes' => (int) $data['duration_minutes'], 'recurrence' => $data['recurrence'],
            'recurrence_until' => ($data['recurrence_until'] ?? null) ?: null, 'status' => 'active', 'created_by' => $user->id,
        ]);
        $clash = $this->clash($session, $zone);
        if ($clash !== null) {
            return back()->withInput()->with('classroom_error', ['code' => 'room_clash', 'message' => 'This room is already booked then: '.$clash]);
        }
        $session->save();
        $this->audit->log('classroom.session.create', 'classroom_session', $session->id, null, ['title' => $session->title, 'room' => $room->name, 'recurrence' => $session->recurrence], $user->id);
        $this->scheduler->materialize(CarbonImmutable::now());

        return back()->with('status', 'Session added to the bookings.');
    }

    /** Looks at the next 12 weeks of occurrences for an overlap with other active sessions in the same room. */
    private function clash(ClassroomSession $new, ?string $zone = null): ?string
    {
        $from = CarbonImmutable::now()->subDay();
        $to = CarbonImmutable::now()->addWeeks(12);
        $mine = $this->scheduler->occurrences($new, $from, $to);
        if ($mine === []) {
            return null;
        }
        foreach (ClassroomSession::query()->where('room_id', $new->room_id)->where('status', 'active')->get() as $other) {
            foreach ($this->scheduler->occurrences($other, $from, $to) as $o) {
                $oEnd = $o->addMinutes((int) $other->duration_minutes);
                foreach ($mine as $m) {
                    if ($m->lessThan($oEnd) && $m->addMinutes((int) $new->duration_minutes)->greaterThan($o)) {
                        return $other->title.' on '.$o->setTimezone($zone ?: (string) config('app.timezone', 'UTC'))->format('D j M H:i');
                    }
                }
            }
        }

        return null;
    }

    public function cancelSession(Request $request, string $sessionId): RedirectResponse
    {
        $user = $this->manager($request);
        $session = ClassroomSession::query()->findOrFail($sessionId);
        $session->forceFill(['status' => 'cancelled'])->save();
        foreach (ClassroomRun::query()->where('session_id', $session->id)->whereIn('state', ['scheduled', 'active'])->get() as $run) {
            $this->scheduler->cancel($run, $user->id);
        }
        $this->audit->log('classroom.session.cancel', 'classroom_session', $session->id, null, ['title' => $session->title], $user->id);

        return back()->with('status', 'The session series was canceled.');
    }

    public function cancelRun(Request $request, string $runId): RedirectResponse
    {
        $user = $this->manager($request);
        $this->scheduler->cancel(ClassroomRun::query()->findOrFail($runId), $user->id);

        return back()->with('status', 'That session was canceled.');
    }

    // ---- usage -----------------------------------------------------------------------------------------------------

    public function usage(Request $request, ClassroomReports $reports): View
    {
        $user = $this->reader($request);
        $days = max(1, min(90, (int) $request->query('days', 14)));
        $runs = $reports->recentRuns(30);

        return view('admin.classroom.usage', [
            'days' => $days, 'occupancy' => $reports->occupancy(CarbonImmutable::now()->subDays($days), CarbonImmutable::now()),
            'runs' => $runs, 'summary' => $reports->runSummary($runs), 'rooms' => ClassroomRoom::query()->get()->keyBy('id'), 'can' => $this->can($user),
            'retention' => (int) config('classroom.attendance_retention_days', 180),
            'tz' => (string) config('app.timezone', 'UTC'), 'orgTz' => $this->orgTimezoneSet(),
        ]);
    }

    /** True when an organisation time zone is configured (setup wizard / Settings); otherwise the browser's zone is used for typed times. */
    private function orgTimezoneSet(): bool
    {
        $zone = app(\App\Services\Settings\SettingsService::class)->get('org.timezone');

        return is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true);
    }

    /** @return array<string,bool> */
    private function can(User $user): array
    {
        return ['manage' => $user->hasPermission('classroom.manage'), 'view' => $user->hasPermission('classroom.view') || $user->hasPermission('classroom.manage'), 'teach' => $user->hasPermission('classroom.teach')];
    }
}
