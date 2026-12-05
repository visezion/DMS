<?php

namespace App\Services\Protection\Queries;

use App\Models\Device;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionEventRecorder;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\ProtectionTime;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paginated protection event feed (engine events and server-generated transitions).
 *
 * Filters: device_id, group_id, type (csv/list), severity (csv/list), source (engine|server),
 * from / to (ISO timestamps, inclusive), search (message text), order (desc|asc by occurred_at).
 */
class ProtectionEventQuery
{
    /**
     * @param  array<string,mixed>  $filters
     */
    public function builder(array $filters = []): Builder
    {
        $query = ProtectionEvent::query();

        if (! empty($filters['device_id'])) {
            $query->where('device_id', (string) $filters['device_id']);
        }
        if (! empty($filters['group_id'])) {
            $groupId = (string) $filters['group_id'];
            $query->whereIn('device_id', fn ($q) => $q->from('device_group_memberships')->select('device_id')->where('device_group_id', $groupId));
        }
        if (! empty($filters['type'])) {
            $types = is_array($filters['type']) ? $filters['type'] : explode(',', (string) $filters['type']);
            $query->whereIn('type', array_values(array_filter(array_map('trim', $types))));
        }
        if (! empty($filters['severity'])) {
            $severities = is_array($filters['severity']) ? $filters['severity'] : explode(',', (string) $filters['severity']);
            $query->whereIn('severity', array_values(array_intersect(array_map('trim', $severities), ProtectionStatus::SEVERITIES)));
        }
        if (! empty($filters['source']) && in_array($filters['source'], ['engine', 'server'], true)) {
            $query->where('source', (string) $filters['source']);
        }
        if (! empty($filters['from']) && ($from = ProtectionTime::parse($filters['from'])) !== null) {
            $query->where('occurred_at', '>=', $from);
        }
        if (! empty($filters['to']) && ($to = ProtectionTime::parse($filters['to'])) !== null) {
            $query->where('occurred_at', '<=', $to);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $like = Like::contains((string) $filters['search']);
            $query->where(function ($q) use ($like): void {
                $q->whereRaw("LOWER(message) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(type) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        return $query;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function paginate(array $filters = [], int $perPage = 50, ?int $page = null): LengthAwarePaginator
    {
        $perPage = max(1, min(200, $perPage));
        $direction = ($filters['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $paginator = $this->builder($filters)->orderBy('occurred_at', $direction)->orderBy('id', $direction)->paginate($perPage, ['*'], 'page', $page);

        $hostnames = Device::query()->whereIn('id', $paginator->getCollection()->pluck('device_id')->unique()->all())->pluck('hostname', 'id');
        $paginator->setCollection($paginator->getCollection()->map(fn (ProtectionEvent $e) => ProtectionPresenter::event($e, $hostnames[$e->device_id] ?? null)));

        return $paginator;
    }

    /**
     * Distinct event types seen so far plus the known server types, for filter drop-downs.
     *
     * @return list<string>
     */
    public function types(): array
    {
        $seen = ProtectionEvent::query()->select('type')->distinct()->pluck('type')->all();

        return collect($seen)->merge(ProtectionEventRecorder::serverTypes())->unique()->sort()->values()->all();
    }

    /**
     * Event counts per day and severity (for charts): the last $days days ending on the day of $until (default: today).
     *
     * @return list<array{date:string,info:int,warning:int,critical:int}>
     */
    public function dailyTrend(int $days = 14, ?\Carbon\CarbonInterface $until = null): array
    {
        $days = max(1, min(365, $days));
        $last = $until !== null ? ProtectionTime::toApp($until) : ProtectionTime::now();
        $from = $last->subDays($days - 1)->startOfDay();

        $rows = ProtectionEvent::query()
            ->where('occurred_at', '>=', $from)
            ->when($until !== null, fn ($q) => $q->where('occurred_at', '<=', $last->endOfDay()))
            ->get(['occurred_at', 'severity']);

        $buckets = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->addDays($i)->format('Y-m-d');
            $buckets[$date] = ['date' => $date, 'info' => 0, 'warning' => 0, 'critical' => 0];
        }
        foreach ($rows as $row) {
            $date = $row->occurred_at?->format('Y-m-d');
            if ($date !== null && isset($buckets[$date]) && isset($buckets[$date][$row->severity])) {
                $buckets[$date][$row->severity]++;
            }
        }

        return array_values($buckets);
    }
}
