<?php

namespace App\Services\Helpdesk;

use App\Models\Helpdesk\Ticket;
use App\Models\User;
use Carbon\CarbonInterface;

/** Ticket reporting, computed from the tickets themselves. No benchmarks or targets are assumed. */
class HelpdeskReports
{
    /**
     * @return array<string,mixed>
     */
    public function summary(int $days = 90, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $since = $now->copy()->subDays($days);
        $all = Ticket::query()->get(['id', 'type', 'priority', 'status', 'assignee_user_id', 'team', 'created_at', 'resolved_at', 'response_breached', 'resolve_breached', 'source']);
        $period = $all->filter(fn (Ticket $t) => $t->created_at->gte($since));

        $resolved = $all->filter(fn (Ticket $t) => $t->resolved_at !== null && $t->resolved_at->gte($since));
        $mttr = fn ($set) => $set->count() === 0 ? null : (int) round($set->avg(fn (Ticket $t) => $t->created_at->diffInMinutes($t->resolved_at)));

        $byTech = [];
        $names = User::query()->whereIn('id', $all->pluck('assignee_user_id')->filter()->unique())->pluck('name', 'id');
        foreach ($all->groupBy(fn (Ticket $t) => $t->assignee_user_id ?? 0) as $uid => $group) {
            $res = $group->filter(fn (Ticket $t) => $t->resolved_at !== null && $t->resolved_at->gte($since));
            $byTech[] = [
                'name' => $uid ? ($names[$uid] ?? 'User '.$uid) : 'Unassigned',
                'unassigned' => ! $uid,
                'open' => $group->whereIn('status', Ticket::ACTIVE)->count(),
                'resolved' => $res->count(),
                'mttr_minutes' => $mttr($res),
                'breached' => $group->where('resolve_breached', true)->count(),
            ];
        }
        usort($byTech, fn ($a, $b) => $b['open'] <=> $a['open']);

        return [
            'days' => $days,
            'open_total' => $all->whereIn('status', Ticket::ACTIVE)->count(),
            'created_in_period' => $period->count(),
            'resolved_in_period' => $resolved->count(),
            'by_status' => $all->countBy('status')->all(),
            'by_priority_open' => $all->whereIn('status', Ticket::ACTIVE)->countBy('priority')->all(),
            'by_type' => $period->countBy('type')->all(),
            'by_source' => $period->countBy('source')->all(),
            'response_breaches' => $period->where('response_breached', true)->count(),
            'resolve_breaches' => $period->where('resolve_breached', true)->count(),
            'mttr_minutes' => $mttr($resolved),
            'mttr_by_priority' => $resolved->groupBy('priority')->map(fn ($g) => $mttr($g))->all(),
            'by_technician' => $byTech,
        ];
    }

    public static function duration(?int $minutes): string
    {
        if ($minutes === null) {
            return 'no data';
        }
        if ($minutes < 60) {
            return $minutes.' min';
        }
        if ($minutes < 2880) {
            return round($minutes / 60, 1).' h';
        }

        return round($minutes / 1440, 1).' days';
    }
}
