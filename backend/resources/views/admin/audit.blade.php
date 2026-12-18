<x-admin-layout title="Audit" heading="Audit logs">
    <x-ui.page-header title="Audit logs" description="Who did what, append-only" help="An append-only record of who did what. Entries cannot be edited or removed. Filter the list to investigate a change." icon="scroll-text" />

    {{-- Modern view: the audit log as a timeline river (the classic filter form is replaced there; the table below stays). --}}
    @include('partials.modern-desk.records')

    <section class="ds-stats">
        <x-ui.stat :label="$filtered ? 'Events matching the filter' : 'Recorded events'" :value="number_format($logs->total())" icon="scroll-text" :tone="$filtered ? 'info' : null" hint="Append-only: entries cannot be edited or removed." />
        <x-ui.stat label="On this page" :value="$logs->count()" icon="list-checks" :hint="$filtered ? 'Filter is on.' : 'Newest first.'" />
    </section>

    <x-ui.card title="Audit Events" icon="history" flush>
        <form method="GET" action="{{ route('admin.audit') }}" class="flex flex-wrap items-end gap-3 px-4 pt-4" data-audit-filter>
            <label class="ds-label">Action contains<input name="action" value="{{ $filters['action'] }}" maxlength="120" class="ds-input mt-1" placeholder="for example policy."></label>
            <label class="ds-label">Done by<select name="user" class="ds-input mt-1"><option value="">Anyone</option>@foreach ($users as $u)<option value="{{ $u->id }}" @selected($filters['user'] === (string) $u->id)>{{ $u->name }}</option>@endforeach</select></label>
            <label class="ds-label">From<input type="date" name="from" value="{{ $filters['from'] }}" class="ds-input mt-1"></label>
            <label class="ds-label">To<input type="date" name="to" value="{{ $filters['to'] }}" class="ds-input mt-1"></label>
            <x-ui.button variant="primary" type="submit" icon="search">Filter</x-ui.button>
            @if ($filtered)<x-ui.button variant="ghost" icon="x" :href="route('admin.audit')">Clear</x-ui.button>@endif
        </form>
        @if (! empty($dateErrors))
            <x-ui.alert tone="warning" class="mx-4 mt-3" data-audit-date-error>
                @foreach ($dateErrors as $dateError)<p>{{ $dateError }}</p>@endforeach
            </x-ui.alert>
        @endif
        <div class="ds-table-wrap" id="audit-table">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Action</th>
                        <th>Entity</th>
                        <th>Actor User</th>
                        <th>Actor Device</th>
                        <th>When</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($logs as $log)
                    <tr class="align-top" id="audit-event-{{ $log->id }}">
                        <td class="font-mono text-xs">{{ $log->id }}</td>
                        <td>{{ $log->action }}</td>
                        <td>
                            <p title="{{ $log->entity_type }}">{{ \App\Support\AuditEntityLabels::label($log->entity_type) }}</p>
                            <p class="font-mono text-xs text-slate-500">{{ $log->entity_id }}</p>
                        </td>
                        <td>@if ($log->actor_user_id)<span translate="no">{{ $userNames[$log->actor_user_id] ?? ('#'.$log->actor_user_id) }}</span>@endif</td>
                        <td>@if ($log->actor_device_id)<span translate="no">{{ $deviceNames[$log->actor_device_id] ?? $log->actor_device_id }}</span>@endif</td>
                        <td class="text-xs">{{ $log->created_at }}</td>
                        <td class="text-xs">
                            @php
                                $beforeJson = \App\Http\Controllers\Web\Audit\AuditController::pretty($log->before);
                                $afterJson = \App\Http\Controllers\Web\Audit\AuditController::pretty($log->after);
                            @endphp
                            <details data-audit-details="{{ $log->id }}">
                                <summary class="cursor-pointer text-sky-700 hover:underline">Show details</summary>
                                <dl class="mt-2 space-y-1 text-slate-700">
                                    <div><dt class="inline font-medium">IP address:</dt> <dd class="inline font-mono" translate="no">{{ $log->ip_address ?: '-' }}</dd></div>
                                    <div><dt class="inline font-medium">Browser or client:</dt> <dd class="inline break-all" translate="no">{{ $log->user_agent ?: '-' }}</dd></div>
                                    <div><dt class="inline font-medium">Request ID:</dt> <dd class="inline font-mono" translate="no">{{ $log->request_id ?: '-' }}</dd></div>
                                </dl>
                                @if ($beforeJson !== null)
                                    <p class="mt-2 font-medium text-slate-700">Before</p>
                                    <pre class="mt-1 max-h-60 overflow-auto rounded border border-slate-200 bg-slate-50 p-2 text-[11px]">{{ $beforeJson }}</pre>
                                @endif
                                @if ($afterJson !== null)
                                    <p class="mt-2 font-medium text-slate-700">After</p>
                                    <pre class="mt-1 max-h-60 overflow-auto rounded border border-slate-200 bg-slate-50 p-2 text-[11px]">{{ $afterJson }}</pre>
                                @endif
                                @if ($beforeJson === null && $afterJson === null)
                                    <p class="mt-2 text-slate-500">This event did not store any changes.</p>
                                @endif
                            </details>
                        </td>
                    </tr>
                @empty
                    @if ($logs->total() > 0)
                        <tr><td colspan="7"><x-ui.empty icon="scroll-text" title="This page is past the end of the list" text="Go back to the first page." /></td></tr>
                    @elseif ($filtered)
                        <tr><td colspan="7"><x-ui.empty icon="scroll-text" title="No audit event matches this filter" text="Change or clear the filter." /></td></tr>
                    @else
                        <tr><td colspan="7"><x-ui.empty icon="scroll-text" title="No audit events yet" text="Actions taken in the dashboard and by agents will be recorded here." /></td></tr>
                    @endif
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 pb-4">{{ $logs->links() }}</div>
    </x-ui.card>
</x-admin-layout>
