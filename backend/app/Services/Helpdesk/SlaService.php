<?php

namespace App\Services\Helpdesk;

use App\Models\Helpdesk\SlaPolicy;
use App\Models\Helpdesk\Ticket;
use Carbon\CarbonInterface;

/**
 * SLA targets per priority (minutes, calendar time; no business-hours calendar in v1). There are no default targets: a
 * priority without a policy has no due time and can never breach. A breach flag, once set, stays set.
 */
class SlaService
{
    /** @return array<string,array{response_minutes:?int,resolve_minutes:?int}> */
    public function policies(): array
    {
        $rows = SlaPolicy::query()->get()->keyBy('priority');
        $out = [];
        foreach (array_keys(Ticket::PRIORITIES) as $priority) {
            $out[$priority] = [
                'response_minutes' => $rows[$priority]->response_minutes ?? null,
                'resolve_minutes' => $rows[$priority]->resolve_minutes ?? null,
            ];
        }

        return $out;
    }

    /** @param array<string,array{response_minutes?:mixed,resolve_minutes?:mixed}> $input */
    public function save(array $input): void
    {
        foreach (array_keys(Ticket::PRIORITIES) as $priority) {
            $row = $input[$priority] ?? [];
            $clean = fn ($v) => $v === null || $v === '' ? null : max(1, min(525600, (int) $v));
            SlaPolicy::query()->updateOrCreate(['priority' => $priority], [
                'response_minutes' => $clean($row['response_minutes'] ?? null),
                'resolve_minutes' => $clean($row['resolve_minutes'] ?? null),
            ]);
        }
    }

    /** Sets (or recomputes after a priority change) the due times from the ticket's creation time. */
    public function applyTargets(Ticket $ticket): void
    {
        $policy = $this->policies()[$ticket->priority] ?? ['response_minutes' => null, 'resolve_minutes' => null];
        $base = $ticket->created_at ?? now();
        $ticket->response_due_at = $policy['response_minutes'] !== null ? $base->copy()->addMinutes($policy['response_minutes']) : null;
        $ticket->resolve_due_at = $policy['resolve_minutes'] !== null ? $base->copy()->addMinutes($policy['resolve_minutes']) : null;
    }

    /** Updates the breach flags of one ticket (does not save). */
    public function evaluate(Ticket $ticket, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $changed = false;
        if (! $ticket->response_breached && $ticket->response_due_at !== null) {
            // Answered: judged at the answer. Unanswered: judged now while open, or at the time it was resolved.
            $at = $ticket->first_response_at ?? ($ticket->isActive() ? $now : $ticket->resolved_at);
            if ($at !== null && $at->gt($ticket->response_due_at)) {
                $ticket->response_breached = true;
                $changed = true;
            }
        }
        if (! $ticket->resolve_breached && $ticket->resolve_due_at !== null) {
            $at = $ticket->resolved_at ?? (in_array($ticket->status, ['closed', 'cancelled'], true) ? null : $now);
            if ($at !== null && $at->gt($ticket->resolve_due_at)) {
                $ticket->resolve_breached = true;
                $changed = true;
            }
        }

        return $changed;
    }

    /** Marks breaches on every open ticket (scheduler, once a minute). @return int tickets newly flagged */
    public function sweep(): int
    {
        $n = 0;
        foreach (Ticket::query()->withoutGlobalScopes()->whereIn('status', Ticket::ACTIVE)->cursor() as $ticket) {
            if ($this->evaluate($ticket)) {
                $ticket->save();
                $n++;
            }
        }

        return $n;
    }
}
