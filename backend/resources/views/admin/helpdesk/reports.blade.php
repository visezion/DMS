@php $dur = fn ($m) => \App\Services\Helpdesk\HelpdeskReports::duration($m); @endphp
<x-helpdesk.page title="Helpdesk reports" description="Ticket counts and SLA results" help="Computed from the tickets themselves. Times are calendar time; nothing is compared with outside benchmarks.">
    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="get" class="flex items-end gap-2"><label class="text-xs text-slate-600">Period<select name="days" class="pr-field">@foreach ([7, 30, 90, 180, 365] as $d)<option value="{{ $d }}" @selected($days === $d)>Last {{ $d }} days</option>@endforeach</select></label><button class="pr-btn pr-btn-secondary" type="submit">Show</button></form>
    </section>
    <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-helpdesk-report>
        <x-protection.metric label="Open now" :value="$r['open_total']" />
        <x-protection.metric label="Created in period" :value="$r['created_in_period']" />
        <x-protection.metric label="Resolved in period" :value="$r['resolved_in_period']" />
        <x-protection.metric label="Mean time to resolve" :value="$dur($r['mttr_minutes'])" hint="created to resolved" />
        <x-protection.metric label="Response SLA breached" :value="$r['response_breaches']" tone="amber" />
        <x-protection.metric label="Resolution SLA breached" :value="$r['resolve_breaches']" tone="amber" />
    </section>
    <section class="grid gap-4 lg:grid-cols-3">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h3 class="font-semibold text-slate-900">By status (all time)</h3><ul class="mt-2 text-sm">@foreach (\App\Models\Helpdesk\Ticket::STATUSES as $k => $l)<li>{{ \App\Models\Helpdesk\Ticket::statusLabel($k) }}: {{ $r['by_status'][$k] ?? 0 }}</li>@endforeach</ul></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h3 class="font-semibold text-slate-900">Open by priority</h3><ul class="mt-2 text-sm">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<li>{{ $l }}: {{ $r['by_priority_open'][$k] ?? 0 }} <span class="text-xs text-slate-500">(mean time to resolve {{ $dur($r['mttr_by_priority'][$k] ?? null) }})</span></li>@endforeach</ul></div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h3 class="font-semibold text-slate-900">Created in period by type</h3><ul class="mt-2 text-sm">@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<li>{{ $l }}: {{ $r['by_type'][$k] ?? 0 }}</li>@endforeach</ul><p class="mt-2 text-xs text-slate-500"><span>By source:</span> @forelse ($r['by_source'] as $s => $n){{ \App\Models\Helpdesk\Ticket::sourceLabel($s) }} {{ $n }}@if (! $loop->last), @endif @empty<span>None yet</span>@endforelse</p></div>
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-technician-report>
        <h3 class="font-semibold text-slate-900">By technician</h3>
        <div class="mt-2 overflow-x-auto"><table class="pr-table w-full text-sm"><thead><tr><th>Technician</th><th>Open tickets</th><th>Resolved in period</th><th>Mean time to resolve</th><th>Resolution SLA breached (all time)</th></tr></thead><tbody>
            @forelse ($r['by_technician'] as $t)<tr>@if (! empty($t['unassigned']))<td>Unassigned</td>@else<td translate="no">{{ $t['name'] }}</td>@endif<td>{{ $t['open'] }}</td><td>{{ $t['resolved'] }}</td><td>{{ $dur($t['mttr_minutes']) }}</td><td>{{ $t['breached'] }}</td></tr>@empty<tr><td colspan="5" class="text-slate-500">No tickets yet.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</x-helpdesk.page>
