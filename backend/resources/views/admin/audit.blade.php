<x-admin-layout title="Audit" heading="Audit logs">
    <x-ui.page-header title="Audit logs" description="Who did what, append-only" help="An append-only record of who did what. Entries cannot be edited or removed. Filter the list to investigate a change." icon="scroll-text" />

    <x-ui.card title="Audit Events" icon="history" flush>
        <form method="GET" action="{{ route('admin.audit') }}" class="flex flex-wrap items-end gap-2 px-4 pt-4">
            <label class="text-xs text-slate-600">Action contains<input name="action" value="{{ $filters['action'] }}" maxlength="120" class="mt-1 block rounded-lg border border-slate-300 px-2 py-1.5 text-sm" placeholder="for example policy."></label>
            <label class="text-xs text-slate-600">Done by<select name="user" class="mt-1 block rounded-lg border border-slate-300 px-2 py-1.5 text-sm"><option value="">Anyone</option>@foreach ($users as $u)<option value="{{ $u->id }}" @selected($filters['user'] === (string) $u->id)>{{ $u->name }}</option>@endforeach</select></label>
            <label class="text-xs text-slate-600">From<input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 block rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></label>
            <label class="text-xs text-slate-600">To<input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 block rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></label>
            <button class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm">Filter</button>
            @if ($filtered)<a href="{{ route('admin.audit') }}" class="px-2 py-1.5 text-sm text-sky-700 hover:underline">Clear</a>@endif
        </form>
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Action</th>
                        <th>Entity</th>
                        <th>Actor User</th>
                        <th>Actor Device</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($logs as $log)
                    <tr class="align-top">
                        <td class="font-mono text-xs">{{ $log->id }}</td>
                        <td>{{ $log->action }}</td>
                        <td>
                            <p>{{ $log->entity_type }}</p>
                            <p class="font-mono text-xs text-slate-500">{{ $log->entity_id }}</p>
                        </td>
                        <td>@if ($log->actor_user_id)<span translate="no">{{ $userNames[$log->actor_user_id] ?? ('#'.$log->actor_user_id) }}</span>@endif</td>
                        <td>@if ($log->actor_device_id)<span translate="no">{{ $deviceNames[$log->actor_device_id] ?? $log->actor_device_id }}</span>@endif</td>
                        <td class="text-xs">{{ $log->created_at }}</td>
                    </tr>
                @empty
                    @if ($logs->total() > 0)
                        <tr><td colspan="6"><x-ui.empty icon="scroll-text" title="This page is past the end of the list" text="Go back to the first page." /></td></tr>
                    @elseif ($filtered)
                        <tr><td colspan="6"><x-ui.empty icon="scroll-text" title="No audit event matches this filter" text="Change or clear the filter." /></td></tr>
                    @else
                        <tr><td colspan="6"><x-ui.empty icon="scroll-text" title="No audit events yet" text="Actions taken in the dashboard and by agents will be recorded here." /></td></tr>
                    @endif
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 pb-4">{{ $logs->links() }}</div>
    </x-ui.card>
</x-admin-layout>
