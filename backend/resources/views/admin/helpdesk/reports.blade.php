@php $dur = fn ($m) => \App\Services\Helpdesk\HelpdeskReports::duration($m); @endphp
<x-helpdesk.page title="Helpdesk reports" description="Ticket counts and SLA results" help="Computed from the tickets themselves. Times are calendar time; nothing is compared with outside benchmarks.">
    <form method="get" class="flex flex-wrap items-end gap-2"><label class="text-xs text-slate-600">Period<select name="days" class="pr-field">@foreach ([7, 30, 90, 180, 365] as $d)<option value="{{ $d }}" @selected($days === $d)>Last {{ $d }} days</option>@endforeach</select></label><x-ui.button type="submit" icon="search">Show</x-ui.button></form>
    {{-- Modern view only: the scorecard (partials/modern-desk/helpdesk-reports); it hides the classic tiles, lists and technician table. --}}
    @include('partials.modern-desk.helpdesk-reports')
    <section class="ds-stats" data-helpdesk-report data-reports-classic>
        <x-ui.stat label="Open now" :value="$r['open_total']" icon="inbox" />
        <x-ui.stat label="Created in period" :value="$r['created_in_period']" icon="ticket" />
        <x-ui.stat label="Resolved in period" :value="$r['resolved_in_period']" icon="circle-check" />
        <x-ui.stat label="Mean time to resolve" :value="$dur($r['mttr_minutes'])" hint="created to resolved" icon="clock" />
        <x-ui.stat label="Response SLA breached" :value="$r['response_breaches']" icon="siren" :tone="$r['response_breaches'] > 0 ? 'warning' : null" />
        <x-ui.stat label="Resolution SLA breached" :value="$r['resolve_breaches']" icon="siren" :tone="$r['resolve_breaches'] > 0 ? 'warning' : null" />
    </section>
    <section class="grid gap-4 lg:grid-cols-3" data-reports-classic>
        <x-ui.card title="By status (all time)" icon="layers"><ul class="ds-list text-sm">@foreach (\App\Models\Helpdesk\Ticket::STATUSES as $k => $l)<li>{{ \App\Models\Helpdesk\Ticket::statusLabel($k) }}: <span class="font-semibold" translate="no">{{ $r['by_status'][$k] ?? 0 }}</span></li>@endforeach</ul></x-ui.card>
        <x-ui.card title="Open by priority" icon="flag"><ul class="ds-list text-sm">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<li>{{ $l }}: <span class="font-semibold" translate="no">{{ $r['by_priority_open'][$k] ?? 0 }}</span> <span class="text-xs text-slate-500">(mean time to resolve {{ $dur($r['mttr_by_priority'][$k] ?? null) }})</span></li>@endforeach</ul></x-ui.card>
        <x-ui.card title="Created in period by type" icon="tags"><ul class="ds-list text-sm">@foreach (\App\Models\Helpdesk\Ticket::TYPES as $k => $l)<li>{{ $l }}: <span class="font-semibold" translate="no">{{ $r['by_type'][$k] ?? 0 }}</span></li>@endforeach</ul><p class="mt-2 text-xs text-slate-500"><span>By source:</span> @forelse ($r['by_source'] as $s => $n){{ \App\Models\Helpdesk\Ticket::sourceLabel($s) }} {{ $n }}@if (! $loop->last), @endif @empty<span>None yet</span>@endforelse</p></x-ui.card>
    </section>
    <x-ui.card title="By technician" icon="users" flush data-technician-report data-reports-classic>
        <div class="ds-table-wrap"><table class="ds-table"><thead><tr><th>Technician</th><th>Open tickets</th><th>Resolved in period</th><th>Mean time to resolve</th><th>Resolution SLA breached (all time)</th></tr></thead><tbody>
            @forelse ($r['by_technician'] as $t)<tr>@if (! empty($t['unassigned']))<td>Unassigned</td>@else<td translate="no">{{ $t['name'] }}</td>@endif<td>{{ $t['open'] }}</td><td>{{ $t['resolved'] }}</td><td>{{ $dur($t['mttr_minutes']) }}</td><td>{{ $t['breached'] }}</td></tr>@empty<tr><td colspan="5" class="text-slate-500">No tickets yet.</td></tr>@endforelse
        </tbody></table></div>
    </x-ui.card>
</x-helpdesk.page>
