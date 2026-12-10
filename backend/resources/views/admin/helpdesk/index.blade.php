<x-helpdesk.page title="Tickets" description="One queue for all requests" help="Incidents, service requests, changes and maintenance in one queue, with SLA due times. Open a ticket to work on it.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="get" class="flex flex-wrap items-end gap-2" data-ticket-filter>
            <label class="text-xs text-slate-600">Search<input class="pr-field" name="q" value="{{ $f['q'] }}" placeholder="TKT-00012, subject, requester" maxlength="100"></label>
            <label class="text-xs text-slate-600">Status
                <select name="status" class="pr-field"><option value="active" @selected($f['status'] === 'active')>Open (new, open, waiting)</option><option value="breached" @selected($f['status'] === 'breached')>SLA breached</option><option value="all" @selected($f['status'] === 'all')>All</option>@foreach (\App\Models\Helpdesk\Ticket::STATUSES as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ \App\Models\Helpdesk\Ticket::statusLabel($k) }}</option>@endforeach</select>
            </label>
            <label class="text-xs text-slate-600">Priority<select name="priority" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected($f['priority'] === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Type<select name="type" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<option value="{{ $k }}" @selected($f['type'] === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Assigned<select name="who" class="pr-field"><option value="">Anyone</option><option value="mine" @selected($f['who'] === 'mine')>Me</option><option value="unassigned" @selected($f['who'] === 'unassigned')>Unassigned</option></select></label>
            <button class="pr-btn pr-btn-secondary" type="submit">Filter</button>
            @if ($can['work'])<a class="pr-btn" href="{{ route('admin.helpdesk.create') }}">New ticket</a>@endif
        </form>
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        @if ($tickets->isEmpty())
            <x-protection.empty title="No tickets match">Tickets are created here, from the request form, and automatically from critical protection, security and patch events.</x-protection.empty>
        @else
            <div class="overflow-x-auto"><table class="pr-table w-full text-sm" data-ticket-table>
                <thead><tr><th>Ticket</th><th>Subject</th><th>Type</th><th>Priority</th><th>Status</th><th>Assigned</th><th>Resolve by</th></tr></thead>
                <tbody>
                @foreach ($tickets as $t)
                    <tr data-ticket-row>
                        <td><a class="font-medium text-skyline underline" href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}">{{ $t->reference() }}</a></td>
                        <td><span translate="no">{{ $t->subject }}</span> @if ($t->occurrences > 1)<span class="text-xs text-slate-500">x{{ $t->occurrences }}</span>@endif</td>
                        <td>{{ \App\Models\Helpdesk\Ticket::TYPES[$t->type] ?? $t->type }}</td>
                        <td><x-protection.badge :tone="match ($t->priority) { 'critical' => 'rose', 'high' => 'orange', 'medium' => 'sky', default => 'slate' }">{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$t->priority] ?? $t->priority }}</x-protection.badge></td>
                        <td>{{ \App\Models\Helpdesk\Ticket::statusLabel($t->status) }}</td>
                        <td>@if (isset($names[$t->assignee_user_id]))<span translate="no">{{ $names[$t->assignee_user_id] }}</span>@elseif ($t->team)<span translate="no">{{ $t->team }}</span>@else<span>Unassigned</span>@endif</td>
                        <td>@if ($t->resolve_due_at)<span translate="no">{{ $t->resolve_due_at->isoFormat('lll') }}</span>@if ($t->resolve_breached) <x-protection.badge tone="rose">Breached</x-protection.badge>@endif @else <span class="text-slate-600">No target</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="mt-3">{{ $tickets->links() }}</div>
        @endif
    </section>
</x-helpdesk.page>
