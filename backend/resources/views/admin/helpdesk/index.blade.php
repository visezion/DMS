@php
    $T = \App\Models\Helpdesk\Ticket::class;
    $openCount = $T::query()->whereIn('status', $T::ACTIVE)->count();
    $breachedCount = $T::query()->whereIn('status', $T::ACTIVE)->where(fn ($w) => $w->where('resolve_breached', true)->orWhere('response_breached', true))->count();
    $unassignedCount = $T::query()->whereIn('status', $T::ACTIVE)->whereNull('assignee_user_id')->count();
    $mineCount = $T::query()->whereIn('status', $T::ACTIVE)->where('assignee_user_id', auth()->id())->count();
    $priorityTone = ['critical' => 'danger', 'high' => 'warning', 'medium' => 'info', 'low' => 'neutral'];
    $statusTone = ['new' => 'info', 'open' => 'info', 'pending' => 'warning', 'resolved' => 'success', 'closed' => 'neutral', 'cancelled' => 'neutral'];
@endphp
<x-helpdesk.page title="Tickets" description="One queue for all requests" help="Incidents, service requests, changes and maintenance in one queue, with SLA due times. Open a ticket to work on it.">
    {{-- Modern view: the queue as an Inbox mail app (the classic stats, filter form, table and pages stay below it). --}}
    @include('partials.modern-desk.people')
    <section class="ds-stats" data-helpdesk-summary>
        <x-ui.stat label="Open tickets" :value="$openCount" icon="inbox" :href="route('admin.helpdesk.index')" />
        <x-ui.stat label="SLA breached" :value="$breachedCount" icon="siren" :tone="$breachedCount > 0 ? 'danger' : null" :href="route('admin.helpdesk.index', ['status' => 'breached'])" />
        <x-ui.stat label="Unassigned" :value="$unassignedCount" icon="user-x" :tone="$unassignedCount > 0 ? 'warning' : null" :href="route('admin.helpdesk.index', ['who' => 'unassigned'])" />
        <x-ui.stat label="Assigned to me" :value="$mineCount" icon="user-check" :href="route('admin.helpdesk.index', ['who' => 'mine'])" />
    </section>
    <x-ui.card title="Queue" icon="list-checks" flush>
        <x-slot:actions>
            @if ($can['work'])<x-ui.button variant="primary" icon="plus" :href="route('admin.helpdesk.create')">New ticket</x-ui.button>@endif
        </x-slot:actions>
        <form method="get" class="flex flex-wrap items-end gap-3 border-b p-4" style="border-color: var(--ds-border)" data-ticket-filter>
            <label class="text-xs text-slate-600">Search<input class="pr-field" name="q" value="{{ $f['q'] }}" placeholder="TKT-00012, subject, requester" maxlength="100"></label>
            <label class="text-xs text-slate-600">Status
                <select name="status" class="pr-field"><option value="active" @selected($f['status'] === 'active')>Open (new, open, waiting)</option><option value="breached" @selected($f['status'] === 'breached')>SLA breached</option><option value="all" @selected($f['status'] === 'all')>All</option>@foreach (\App\Models\Helpdesk\Ticket::STATUSES as $k => $l)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ \App\Models\Helpdesk\Ticket::statusLabel($k) }}</option>@endforeach</select>
            </label>
            <label class="text-xs text-slate-600">Priority<select name="priority" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected($f['priority'] === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Type<select name="type" class="pr-field"><option value="">Any</option>@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<option value="{{ $k }}" @selected($f['type'] === $k)>{{ $l }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">Assigned<select name="who" class="pr-field"><option value="">Anyone</option><option value="mine" @selected($f['who'] === 'mine')>Me</option><option value="unassigned" @selected($f['who'] === 'unassigned')>Unassigned</option></select></label>
            <x-ui.button type="submit" icon="search">Filter</x-ui.button>
        </form>
        @if ($tickets->isEmpty())
            <x-ui.empty icon="inbox" title="No tickets match">
                <span>Tickets are created here, from the request form, and automatically from critical protection, security and patch events.</span>
                @if ($can['work'])<x-ui.button variant="primary" icon="plus" :href="route('admin.helpdesk.create')">New ticket</x-ui.button>@endif
            </x-ui.empty>
        @else
            <div class="ds-table-wrap"><table class="ds-table" data-ticket-table>
                <thead><tr><th>Ticket</th><th>Subject</th><th>Type</th><th>Priority</th><th>Status</th><th>Assigned</th><th>Resolve by</th></tr></thead>
                <tbody>
                @foreach ($tickets as $t)
                    <tr data-ticket-row>
                        <td><a class="font-medium underline" href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}">{{ $t->reference() }}</a></td>
                        <td><span translate="no">{{ $t->subject }}</span> @if ($t->occurrences > 1)<span class="text-xs text-slate-500">x{{ $t->occurrences }}</span>@endif</td>
                        <td>{{ \App\Models\Helpdesk\Ticket::TYPES[$t->type] ?? $t->type }}</td>
                        <td><x-ui.badge :tone="$priorityTone[$t->priority] ?? 'neutral'" :label="\App\Models\Helpdesk\Ticket::PRIORITIES[$t->priority] ?? $t->priority" /></td>
                        <td><x-ui.badge :tone="$statusTone[$t->status] ?? 'neutral'" :label="\App\Models\Helpdesk\Ticket::statusLabel($t->status)" /></td>
                        <td>@if (isset($names[$t->assignee_user_id]))<span translate="no">{{ $names[$t->assignee_user_id] }}</span>@elseif ($t->team)<span translate="no">{{ $t->team }}</span>@else<span>Unassigned</span>@endif</td>
                        <td>@if ($t->resolve_due_at)<span translate="no">{{ $t->resolve_due_at->isoFormat('lll') }}</span>@if ($t->resolve_breached) <x-ui.badge tone="danger" label="Breached" />@endif @else <span class="text-slate-600">No target</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="p-4">{{ $tickets->links() }}</div>
        @endif
    </x-ui.card>
</x-helpdesk.page>
