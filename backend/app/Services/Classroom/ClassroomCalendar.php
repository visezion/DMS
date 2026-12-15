<?php

namespace App\Services\Classroom;

use App\Models\Classroom\ClassroomProfile;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Classroom\ClassroomRun;
use App\Models\Classroom\ClassroomSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The room calendar: sessions (once / daily / weekly) expanded into the occurrences of a week, laid out for the week grid,
 * the "Now / Free until" status per room and the iCalendar export. Reads only: the bookings machinery (ClassroomScheduler)
 * stays the single place that decides when a session starts and ends. Weeks run Monday to Sunday in the organization time zone.
 *
 * An occurrence is an array: session_id, room_id, title, course_code, profile_id, profile_name, strict session (bool), start and end
 * (UTC CarbonImmutable), running (bool), run_id (?string).
 */
class ClassroomCalendar
{
    /** Default visible hours of the grid; the grid grows when a session starts earlier or ends later. */
    public const DEFAULT_FIRST_HOUR = 8;

    public const DEFAULT_LAST_HOUR = 20;

    public function __construct(private readonly ClassroomScheduler $scheduler) {}

    public function timezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /** Monday 00:00 (organization time zone) of the week that contains $date (a Y-m-d string); the current week when empty or invalid. */
    public function weekStart(?string $date = null): CarbonImmutable
    {
        $day = null;
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            try {
                $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone()) ?: null;
            } catch (\Throwable) {
                $day = null;
            }
        }
        $day ??= CarbonImmutable::now($this->timezone());

        return $day->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /**
     * Occurrences that overlap [$from, $to), oldest first. Occurrences of one session that were cancelled or missed are left out.
     *
     * @param  ?string  $roomId  limit to one room (null: every room)
     * @return list<array<string,mixed>>
     */
    public function occurrences(CarbonInterface $from, CarbonInterface $to, ?string $roomId = null): array
    {
        $from = CarbonImmutable::instance($from)->utc();
        $to = CarbonImmutable::instance($to)->utc();
        $sessions = ClassroomSession::query()->where('status', 'active')->when($roomId, fn ($q) => $q->where('room_id', $roomId))->get();
        if ($sessions->isEmpty()) {
            return [];
        }
        $profiles = ClassroomProfile::query()->whereIn('id', $sessions->pluck('profile_id')->filter()->unique()->all())->get()->keyBy('id');
        $runs = [];
        foreach (ClassroomRun::query()->whereIn('session_id', $sessions->pluck('id')->all())->where('starts_at', '>=', $from->subDays(2))->where('starts_at', '<=', $to)->get() as $run) {
            $runs[$run->session_id.'|'.$run->starts_at->getTimestamp()] = $run;
        }
        $now = CarbonImmutable::now();
        $out = [];
        foreach ($sessions as $session) {
            foreach ($this->scheduler->occurrences($session, $from, $to) as $start) {
                $end = $start->addMinutes((int) $session->duration_minutes);
                if ($end->lessThanOrEqualTo($from) || $start->greaterThanOrEqualTo($to)) {
                    continue;
                }
                $run = $runs[$session->id.'|'.$start->getTimestamp()] ?? null;
                if ($run !== null && $run->state === 'cancelled') {
                    continue;
                }
                $profile = $session->profile_id ? ($profiles[$session->profile_id] ?? null) : null;
                $running = $run !== null ? $run->state === 'active' : ($start->lessThanOrEqualTo($now) && $end->greaterThan($now));
                $out[] = [
                    'session_id' => $session->id, 'room_id' => $session->room_id, 'title' => (string) $session->title, 'course_code' => $session->course_code,
                    'profile_id' => $session->profile_id, 'profile_name' => $profile?->name, 'exam' => (bool) $profile?->exam_mode,
                    'start' => $start, 'end' => $end, 'running' => $running, 'run_id' => $run?->id, 'recurrence' => (string) $session->recurrence,
                ];
            }
        }
        usort($out, fn ($a, $b) => [$a['start']->getTimestamp(), $a['title']] <=> [$b['start']->getTimestamp(), $b['title']]);

        return $out;
    }

    /**
     * The week as seven days. Each day holds segments (an occurrence clipped to that day, so a session that runs past midnight
     * shows on both days) with their minute positions and lane (side by side when sessions overlap), plus the grid hours.
     *
     * @param  list<array<string,mixed>>  $items
     * @return array{days:list<array<string,mixed>>,first_hour:int,last_hour:int}
     */
    public function week(CarbonImmutable $weekStart, array $items): array
    {
        $tz = $this->timezone();
        $days = [];
        $minMinute = self::DEFAULT_FIRST_HOUR * 60;
        $maxMinute = self::DEFAULT_LAST_HOUR * 60;
        for ($d = 0; $d < 7; $d++) {
            $dayStart = $weekStart->addDays($d)->startOfDay();
            $dayEnd = $dayStart->addDay()->startOfDay();
            $segments = [];
            foreach ($items as $item) {
                if ($item['end']->lessThanOrEqualTo($dayStart) || $item['start']->greaterThanOrEqualTo($dayEnd)) {
                    continue;
                }
                $segStart = $item['start']->lessThan($dayStart) ? $dayStart : $item['start']->setTimezone($tz);
                $from = $this->minuteOfDay($segStart);
                $to = $item['end']->greaterThanOrEqualTo($dayEnd) ? 1440 : $this->minuteOfDay($item['end']->setTimezone($tz));
                $segments[] = $item + ['from' => $from, 'to' => max($to, $from + 1), 'continues_from_before' => $item['start']->lessThan($dayStart), 'continues_after' => $item['end']->greaterThan($dayEnd)];
                $minMinute = min($minMinute, intdiv($from, 60) * 60);
                $maxMinute = max($maxMinute, (int) (ceil($to / 60) * 60));
            }
            $days[] = ['date' => $dayStart, 'segments' => $this->lanes($segments)];
        }

        return ['days' => $days, 'first_hour' => intdiv($minMinute, 60), 'last_hour' => intdiv($maxMinute, 60)];
    }

    /**
     * Gives overlapping segments of one day a lane and the lane count of their cluster.
     *
     * @param  list<array<string,mixed>>  $segments
     * @return list<array<string,mixed>>
     */
    private function lanes(array $segments): array
    {
        usort($segments, fn ($a, $b) => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);
        $out = [];
        $cluster = [];
        $clusterEnd = -1;
        $flush = function () use (&$cluster, &$out): void {
            $laneEnds = [];
            foreach ($cluster as $i => $seg) {
                $placed = false;
                foreach ($laneEnds as $lane => $end) {
                    if ($end <= $seg['from']) {
                        $laneEnds[$lane] = $seg['to'];
                        $cluster[$i]['lane'] = $lane;
                        $placed = true;
                        break;
                    }
                }
                if (! $placed) {
                    $cluster[$i]['lane'] = count($laneEnds);
                    $laneEnds[] = $seg['to'];
                }
            }
            foreach ($cluster as $seg) {
                $out[] = $seg + ['lanes' => max(1, count($laneEnds))];
            }
            $cluster = [];
        };
        foreach ($segments as $seg) {
            if ($cluster !== [] && $seg['from'] >= $clusterEnd) {
                $flush();
                $clusterEnd = -1;
            }
            $cluster[] = $seg;
            $clusterEnd = max($clusterEnd, $seg['to']);
        }
        $flush();

        return $out;
    }

    private function minuteOfDay(CarbonInterface $local): int
    {
        return (int) $local->format('G') * 60 + (int) $local->format('i');
    }

    /**
     * What each room does right now: the running session (or none) and when the room is free until / busy again.
     *
     * @param  Collection<int,ClassroomRoom>  $rooms
     * @return array<string,array{now:?array<string,mixed>,next:?array<string,mixed>}>
     */
    public function status(Collection $rooms, ?CarbonInterface $at = null): array
    {
        $at = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $items = $this->occurrences($at->subDay(), $at->addDays(14));
        $out = [];
        foreach ($rooms as $room) {
            $mine = array_values(array_filter($items, fn ($i) => $i['room_id'] === $room->id && $i['end']->greaterThan($at)));
            $current = null;
            $next = null;
            foreach ($mine as $i) {
                if ($i['start']->lessThanOrEqualTo($at) && ($current === null || $i['end']->greaterThan($current['end']))) {
                    $current = $i;
                } elseif ($i['start']->greaterThan($at) && $next === null) {
                    $next = $i;
                }
            }
            // Back-to-back sessions: the room is busy until the chain ends.
            if ($current !== null) {
                foreach ($mine as $i) {
                    if ($i['start']->lessThanOrEqualTo($current['end']) && $i['end']->greaterThan($current['end'])) {
                        $current['end'] = $i['end'];
                    }
                }
                $next = null;
                foreach ($mine as $i) {
                    if ($i['start']->greaterThanOrEqualTo($current['end'])) {
                        $next = $i;
                        break;
                    }
                }
            }
            $out[$room->id] = ['now' => $current, 'next' => $next];
        }

        return $out;
    }

    /**
     * Other sessions of the room that overlap [$start, $end). Cancelled occurrences do not count.
     *
     * @return list<array<string,mixed>>
     */
    public function conflicts(string $roomId, CarbonInterface $start, CarbonInterface $end, ?string $exceptSessionId = null): array
    {
        return array_values(array_filter(
            $this->occurrences($start, $end, $roomId),
            fn ($i) => $i['session_id'] !== $exceptSessionId,
        ));
    }

    // ---- iCalendar -------------------------------------------------------------------------------------------------

    /**
     * An iCalendar (RFC 5545) file with the sessions of the week. Times are UTC; lines end in CRLF and are folded at 75 octets.
     *
     * @param  list<array<string,mixed>>  $items
     * @param  Collection<string,ClassroomRoom>  $roomsById
     */
    public function ics(array $items, Collection $roomsById, ?CarbonInterface $stamp = null): string
    {
        $stamp = CarbonImmutable::instance($stamp ?? CarbonImmutable::now())->utc();
        $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'dms');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//DMS//Room calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        foreach ($items as $i) {
            $room = $roomsById[$i['room_id']] ?? null;
            $description = array_filter([
                $i['course_code'] ? 'Code: '.$i['course_code'] : null,
                $i['profile_name'] ? 'Room profile: '.$i['profile_name'] : null,
                $i['exam'] ? 'Strict mode' : null,
            ]);
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.$i['session_id'].'-'.$i['start']->format('Ymd\THis\Z').'@'.$host;
            $lines[] = 'DTSTAMP:'.$stamp->format('Ymd\THis\Z');
            $lines[] = 'DTSTART:'.$i['start']->utc()->format('Ymd\THis\Z');
            $lines[] = 'DTEND:'.$i['end']->utc()->format('Ymd\THis\Z');
            $lines[] = 'SUMMARY:'.self::escape(($i['exam'] ? 'STRICT: ' : '').$i['title']);
            if ($room !== null) {
                $lines[] = 'LOCATION:'.self::escape($room->name);
            }
            if ($description !== []) {
                $lines[] = 'DESCRIPTION:'.self::escape(implode("\n", $description));
            }
            if ($i['exam']) {
                $lines[] = 'CATEGORIES:STRICT';
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    /** Escapes a TEXT value (RFC 5545 section 3.3.11): backslash, semicolon, comma and newlines. */
    public static function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Drop control characters other than the newline that becomes \n.
        $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $text);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $text);
    }

    /** Folds a content line at 75 octets without splitting a UTF-8 character. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $parts = [];
        $current = '';
        $limit = 75;
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $parts[] = $current;
                $current = '';
                $limit = 74; // continuation lines start with one space
            }
            $current .= $char;
        }
        $parts[] = $current;

        return implode("\r\n ", $parts);
    }
}
