@php
    $actionLabels = ['create' => 'Created', 'delete' => 'Deleted', 'rename' => 'Renamed', 'status' => 'Status changed', 'link' => 'Linked', 'link_options' => 'Link changed', 'link_order' => 'Link order changed', 'unlink' => 'Unlinked', 'inheritance' => 'Inheritance changed', 'settings' => 'Settings changed', 'ou_create' => 'OU created', 'ou_delete' => 'OU deleted', 'ou_rename' => 'OU renamed', 'ou_move' => 'OU moved', 'computer_move' => 'Computer moved', 'computer_delete' => 'Computer account deleted'];
@endphp
<x-ui.card title="Changes made from DMS" description="Every change, with who made it and the result. Changes made in GPMC are not listed here." flush>
    @if ($changes->isEmpty())
        <x-ui.empty icon="history" title="No changes yet" text="Changes made from DMS appear here." />
    @else
        <div class="ds-table-wrap"><table class="ds-table" data-gpo-history>
            <thead><tr><th>When</th><th>What</th><th>GPO / container</th><th>By</th><th>Result</th><th>Details</th></tr></thead>
            <tbody>
            @foreach ($changes as $c)
                <tr data-gpo-change="{{ $c->status }}">
                    <td class="whitespace-nowrap">{{ $c->created_at?->format('Y-m-d H:i:s') }}</td>
                    <td>{{ $actionLabels[$c->action] ?? $c->action }}</td>
                    <td>
                        @if ($c->gpo_guid)<a class="underline" href="{{ route('admin.gpo.show', trim($c->gpo_guid, '{}')) }}">{{ $c->gpo_name ?? $c->gpo_guid }}</a>@else{{ $c->gpo_name }}@endif
                        @if ($c->container_dn)<div class="text-xs text-slate-500"><code>{{ $c->container_dn }}</code></div>@endif
                    </td>
                    <td>{{ $actors[$c->actor_user_id] ?? '-' }}</td>
                    <td>@if ($c->status === 'succeeded')<x-ui.badge tone="success" label="Done" />@elseif ($c->status === 'failed')<x-ui.badge tone="danger" label="Failed" />@else<x-ui.badge tone="info" label="Running" />@endif
                        @if ($c->error)<p class="text-xs text-red-700">{{ $c->error }}</p>@endif</td>
                    <td class="text-xs">
                        @if ($c->action === 'settings' && is_array($c->after))
                            {{ $c->after['loaded'] ?? 0 }} set, {{ $c->after['removed'] ?? 0 }} removed
                        @elseif (isset($c->before['name'], $c->after['name']))
                            {{ $c->before['name'] }} → {{ $c->after['name'] }}
                        @elseif ($c->action === 'computer_move' && isset($c->before['from']))
                            from <code>{{ $c->before['from'] }}</code>
                        @elseif (in_array($c->action, ['ou_rename', 'ou_move'], true) && isset($c->before['dn']))
                            from <code>{{ $c->before['dn'] }}</code>
                        @endif
                        @if ($c->backup_path)<div>Backup kept on the DMS server.</div>@endif
                        @if ($c->duration_ms)<div class="text-slate-500">{{ $c->duration_ms }} ms</div>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</x-ui.card>
