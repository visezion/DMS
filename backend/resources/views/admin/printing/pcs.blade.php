@php
    $labels = ['idle' => 'Waiting', 'queued' => 'Sent to the PC', 'applied' => 'Done', 'partial' => 'Partly done', 'failed' => 'Failed', 'refused' => 'Refused'];
    $hints = [
        'idle' => 'These PCs have printers to get and wait for their turn. DMS sends them within a few minutes when they are online.',
        'queued' => 'The printers were sent. The PC applies them when it next checks in.',
        'applied' => 'These PCs have every printer meant for them.',
        'partial' => 'Some printers were added and some were not. The reason is shown per printer.',
        'failed' => 'Nothing could be applied on these PCs. DMS tries again by itself; the reason is shown per printer.',
        'refused' => 'DMS does not send printers to these PCs. The reason is shown per PC.',
    ];
@endphp
<x-printing.page title="PCs by printer sync status" description="Which PCs are behind each number">
    <x-ui.card icon="monitor" data-printing-pcs="{{ $status }}">
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Sync status">
            @foreach ($labels as $key => $label)
                <a href="{{ route('admin.printing.pcs', ['status' => $key]) }}" class="rounded-full border px-4 py-2 {{ $key === $status ? 'border-sky-500 bg-sky-50 font-semibold text-sky-900' : 'border-slate-200 text-slate-700 hover:bg-slate-50' }}" @if ($key === $status) aria-current="page" @endif><span>{{ $label }}</span> <span>({{ $counts[$key] ?? 0 }})</span></a>
            @endforeach
        </nav>
        <x-ui.alert tone="{{ in_array($status, ['failed', 'partial', 'refused'], true) ? 'warning' : 'info' }}" class="mt-3"><p>{{ $hints[$status] }}</p></x-ui.alert>
        @if ($rows === [])
            <x-ui.empty class="mt-3" icon="circle-check" title="No PC has this status."><x-ui.button size="sm" :href="route('admin.printing.index')">Back to Printing</x-ui.button></x-ui.empty>
        @else
            <div class="ds-table-wrap mt-3"><table class="ds-table">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">PC</th><th class="py-2 pr-3">Last answer</th><th class="py-2 pr-3">What to know</th></tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    <tr class="border-t border-slate-100 align-top" data-state="{{ in_array($status, ['failed'], true) ? 'bad' : (in_array($status, ['partial', 'refused'], true) ? 'warn' : ($status === 'applied' ? 'on' : 'off')) }}">
                        <td class="py-2 pr-3" data-cell="name"><a class="font-medium underline" href="{{ route('admin.devices.show', ['deviceId' => $r['device_id']]) }}" translate="no">{{ $r['hostname'] !== '' ? $r['hostname'] : $r['device_id'] }}</a></td>
                        <td class="py-2 pr-3 whitespace-nowrap">@if ($r['last_result_at'])<span translate="no">{{ \Illuminate\Support\Carbon::parse($r['last_result_at'])->format('Y-m-d H:i') }}</span>@else<span>Never</span>@endif</td>
                        <td class="py-2 pr-3" data-cell="more">
                            @if ($r['reason'])<p>{{ $r['reason'] }}@if ($r['agent_old']) <a class="underline" href="{{ route('admin.agent') }}">Update the agent</a>@endif</p>@endif
                            @foreach ($r['problems'] as $p)
                                <p class="text-xs text-slate-700"><span translate="no">{{ $p['printer'] }}</span><span>:</span> <span>{{ \App\Services\Printing\PrintStatusText::status($p['status']) }}</span>@if ($p['message'])@php $msg = \App\Services\Printing\PrintStatusText::message($p['message']); @endphp<span>.</span> <span>{{ $msg }}</span>@endif</p>
                            @endforeach
                            @if (! $r['reason'] && $r['problems'] === [])<span class="text-slate-500">Open the PC for details.</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @if ($total > count($rows))
                <p class="mt-2 text-xs text-slate-500">Only the first {{ count($rows) }} of {{ $total }} PCs are listed.</p>
            @endif
        @endif
        <p class="mt-4 text-sm"><a class="underline" href="{{ route('admin.printing.index') }}">Back to Printing</a></p>
    </x-ui.card>
</x-printing.page>
