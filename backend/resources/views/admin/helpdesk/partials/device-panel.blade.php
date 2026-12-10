@if (auth()->user()?->hasPermission('helpdesk.view') || auth()->user()?->hasPermission('assets.view'))
    <div class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" data-device-helpdesk-panel>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold text-lg text-slate-900">Asset and open tickets</h3>
            <span class="flex gap-2">
                @if (($dmsAsset ?? null) && auth()->user()->hasPermission('assets.view'))<a class="text-sm text-skyline underline" href="{{ route('admin.assets.register.show', ['assetId' => $dmsAsset->id]) }}">Asset {{ $dmsAsset->asset_tag }}</a>@endif
                @if (auth()->user()->hasPermission('helpdesk.work'))<a class="text-sm text-skyline underline" href="{{ route('admin.helpdesk.create', ['device' => $device->id]) }}">New ticket</a>@endif
            </span>
        </div>
        @if (auth()->user()->hasPermission('helpdesk.view'))
            <ul class="mt-2 space-y-1 text-sm">
                @forelse (($dmsTickets ?? collect()) as $t)
                    <li><a class="text-skyline underline" href="{{ route('admin.helpdesk.show', ['ticketId' => $t->id]) }}">{{ $t->reference() }}</a> <span translate="no">{{ $t->subject }}</span> <span class="text-xs text-slate-600">(<span>{{ \App\Models\Helpdesk\Ticket::statusLabel($t->status) }}</span>, <span>{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$t->priority] ?? $t->priority }}</span>)</span></li>
                @empty
                    <li class="text-slate-500">No open tickets for this device.</li>
                @endforelse
            </ul>
        @endif
    </div>
@endif
