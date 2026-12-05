<x-admin-layout title="Audit" heading="Audit logs">
    <x-ui.page-header title="Audit logs" description="Who did what, append-only" help="An append-only record of who did what. Entries cannot be edited or removed. Filter the list to investigate a change." icon="scroll-text" />

    <x-ui.card title="Audit Events" icon="history" flush>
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
                        <td>{{ $log->actor_user_id }}</td>
                        <td>{{ $log->actor_device_id }}</td>
                        <td class="text-xs">{{ $log->created_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-ui.empty icon="scroll-text" title="No audit events yet" text="Actions taken in the dashboard and by agents will be recorded here." /></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 pb-4">{{ $logs->links() }}</div>
    </x-ui.card>
</x-admin-layout>
