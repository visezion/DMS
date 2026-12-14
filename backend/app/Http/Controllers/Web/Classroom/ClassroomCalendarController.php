<?php

namespace App\Http\Controllers\Web\Classroom;

use App\Http\Controllers\Controller;
use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\User;
use App\Services\Classroom\ClassroomBooking;
use App\Services\Classroom\ClassroomCalendar;
use App\Services\Classroom\ClassroomException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The room calendar: a week of every room (or one room), quick booking of exams and classes, and the iCalendar download. */
class ClassroomCalendarController extends Controller
{
    public function __construct(private readonly ClassroomCalendar $calendar, private readonly ClassroomBooking $booking) {}

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active, 403);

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

    public function index(Request $request): View
    {
        $user = $this->reader($request);
        $tz = $this->calendar->timezone();
        $rooms = ClassroomRoom::query()->where('active', true)->orderBy('name')->get();
        $roomsById = $rooms->keyBy('id');
        $selected = (string) $request->query('room', 'all');
        $selected = $roomsById->has($selected) ? $selected : 'all';

        $weekStart = $this->calendar->weekStart((string) $request->query('week', ''));
        $weekEnd = $weekStart->addDays(7)->startOfDay();
        $items = $this->calendar->occurrences($weekStart, $weekEnd, $selected === 'all' ? null : $selected);
        $items = array_values(array_filter($items, fn ($i) => $roomsById->has($i['room_id'])));
        $layout = $this->calendar->week($weekStart, $items);
        $now = CarbonImmutable::now($tz);

        $profiles = ClassroomProfile::query()->orderBy('name')->get();
        $examProfiles = $profiles->filter(fn ($p) => (bool) $p->exam_mode)->values();
        $otherProfiles = $profiles->reject(fn ($p) => (bool) $p->exam_mode)->values();

        $prefDate = (string) old('date', $request->query('date', ''));
        $prefDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $prefDate) === 1 ? $prefDate : $now->format('Y-m-d');
        $prefStart = (string) old('start', $request->query('start', ''));
        $prefStart = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $prefStart) === 1 ? $prefStart : '';
        $prefEnd = (string) old('end', '');
        if ($prefEnd === '' && $prefStart !== '') {
            $oneHour = CarbonImmutable::createFromFormat('H:i', $prefStart)->addHour()->format('H:i');
            $prefEnd = $oneHour > $prefStart ? $oneHour : '23:59'; // a booking cannot run past midnight
        }
        $kind = (string) old('kind', $request->query('kind', 'exam'));
        $kind = in_array($kind, ClassroomBooking::KINDS, true) ? $kind : 'exam';
        $prefRoom = (string) old('room_id', $request->query('book_room', $selected !== 'all' ? $selected : ''));

        return view('admin.classroom.calendar', [
            'rooms' => $rooms, 'roomsById' => $roomsById, 'selected' => $selected, 'weekStart' => $weekStart, 'layout' => $layout, 'items' => $items,
            'status' => $this->calendar->status($rooms), 'tz' => $tz, 'now' => $now, 'can' => $this->can($user),
            'examProfiles' => $examProfiles, 'otherProfiles' => $otherProfiles, 'form' => ['room' => $prefRoom, 'date' => $prefDate, 'start' => $prefStart, 'end' => $prefEnd, 'kind' => $kind],
            'warnings' => (array) session('calendar_warnings', []), 'conflicts' => (array) session('calendar_conflicts', []),
        ]);
    }

    public function book(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'room_id' => ['required', 'string', 'max:64'], 'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'date_format:H:i'], 'end' => ['required', 'date_format:H:i'],
            'kind' => ['required', 'in:'.implode(',', ClassroomBooking::KINDS)], 'profile_id' => ['nullable', 'string', 'max:64'],
            'title' => ['nullable', 'string', 'max:190'],
        ]);
        try {
            $result = $this->booking->book([
                'room_id' => $data['room_id'], 'date' => $data['date'], 'start' => $data['start'], 'end' => $data['end'], 'kind' => $data['kind'],
                'profile_id' => ($data['profile_id'] ?? null) ?: null, 'title' => $data['title'] ?? null, 'force' => $request->boolean('force'),
            ], $user->id);
        } catch (ClassroomException $e) {
            return back()->withInput()->with('classroom_error', ['code' => $e->errorCode, 'message' => $e->getMessage()])->with('calendar_conflicts', $e->details);
        }

        $redirect = redirect()->route('admin.classroom.calendar', ['week' => $data['date'], 'room' => $data['room_id']]);
        if ($result['warnings'] !== []) {
            $redirect->with('calendar_warnings', $result['warnings']);
        }

        $over = $result['forced_over'] !== [];
        $status = $data['kind'] === 'exam'
            ? ($over ? 'The exam is booked. It overlaps another booking in this room.' : 'The exam is booked.')
            : ($over ? 'The class is booked. It overlaps another booking in this room.' : 'The class is booked.');

        return $redirect->with('status', $status);
    }

    /** One click: the standard exam profile (exam mode, USB and messaging blocked). */
    public function createExamProfile(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $this->booking->createStandardExamProfile($user->id);

        return back()->withInput($request->only(['room_id', 'date', 'start', 'end', 'title']))->with('status', 'The standard exam profile is ready. Edit it under Lab profiles to limit websites.');
    }

    public function ics(Request $request, string $roomId): Response
    {
        $this->reader($request);
        $room = ClassroomRoom::query()->findOrFail($roomId);
        $weekStart = $this->calendar->weekStart((string) $request->query('week', ''));
        $items = $this->calendar->occurrences($weekStart, $weekStart->addDays(7)->startOfDay(), $room->id);
        $body = $this->calendar->ics($items, collect([$room->id => $room]));
        $file = 'room-'.preg_replace('/[^A-Za-z0-9]+/', '-', $room->name).'-'.$weekStart->format('Y-m-d').'.ics';

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.trim($file, '-').'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string,bool> */
    private function can(User $user): array
    {
        return ['manage' => $user->hasPermission('classroom.manage'), 'view' => true];
    }
}
