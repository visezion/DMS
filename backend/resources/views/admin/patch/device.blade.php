@php
    $scan = $card['scan'];
    $statusText = ['not_scanned' => ['Not scanned yet', 'slate'], 'missing_critical' => ['Missing critical updates', 'rose'], 'missing_updates' => ['Missing updates', 'amber'], 'up_to_date' => ['Up to date', 'emerald']];
    [$statusLabel, $statusTone] = $statusText[$card['status']];
    $history = is_array($scan?->history) ? $scan->history : [];
@endphp
<x-patch.page :title="$device->hostname" description="Update status of this PC" help="Update status of this PC: which updates are missing, installed or failed, and what the next patch run will do.">
    @php
        $heroTone = ['rose' => 'danger', 'amber' => 'warning', 'emerald' => 'success', 'slate' => 'neutral'][$statusTone] ?? 'neutral';
        $badgeTone = ['rose' => 'danger', 'amber' => 'warning', 'emerald' => 'success', 'slate' => 'neutral'][$statusTone] ?? 'neutral';
        $heroIcon = ['rose' => 'shield-alert', 'amber' => 'triangle-alert', 'emerald' => 'shield-check', 'slate' => 'refresh-cw'][$statusTone] ?? 'refresh-cw';
    @endphp
    @include('partials.modern-desk.ops-patch-device')
    <div data-ops-classic>
    <x-ui.hero :tone="$heroTone" data-device-card>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <x-ui.badge :tone="$badgeTone" data-device-status>{{ $statusLabel }}</x-ui.badge>
            @if ($card['protected'])<x-ui.badge tone="info" icon="lock">Protected: updates are installed only inside a patch window</x-ui.badge>@endif
        </div>
        @if ($scan)
            <p class="mt-3 text-sm text-slate-600"><span>Last scan</span> {{ $scan->scanned_at?->diffForHumans() }}. <span>Missing: {{ $scan->missing_critical }} critical, {{ $scan->missing_important }} important, {{ $scan->missing_moderate + $scan->missing_low + $scan->missing_unrated }} other.</span>
                @if ($scan->reboot_required) A restart is waiting. @endif</p>
            @if ($scan->last_install)<p class="mt-1 text-xs text-slate-500">Last install: {{ $scan->last_install['installed'] ?? 0 }} installed, {{ $scan->last_install['failed'] ?? 0 }} failed @if (! empty($scan->last_install['deferred'])), deferred ({{ str_replace('_', ' ', $scan->last_install['deferred']) }})@endif.</p>@endif
        @else
            <p class="mt-3 text-sm text-slate-600">This PC has not reported its updates yet.</p>
        @endif
        @if ($can['run'])
            <form method="post" action="{{ route('admin.patch.devices.scan', ['deviceId' => $device->id]) }}" class="mt-3">@csrf<x-ui.button variant="primary" size="sm" icon="refresh-cw" type="submit">Scan now</x-ui.button></form>
        @endif
    </x-ui.hero>
    </div>

    <x-ui.card title="Missing updates" icon="list-checks" data-device-missing>
        @if (count($card['missing']) === 0)
            <x-ui.empty icon="shield-check" title="Nothing missing" :text="$scan ? 'The last scan found no missing updates.' : 'Scan this PC to find out.'" data-empty-state />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($card['missing'] as $m)
                    <li class="py-2 text-sm"><span class="font-medium text-slate-900">{{ $m['update']->title }}</span>
                        <span class="text-xs text-slate-500">{{ $m['update']->kb }} {{ $m['update']->severity }} - {{ $m['update']->status === 'pending' ? 'waiting for a decision' : $m['update']->status }}@if ($m['row']->state === 'failed'), last install failed: {{ $m['row']->last_error }}@endif</span></li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    @if (! empty($history))
        <x-ui.card title="Recent update history" icon="history" data-device-history>
            <ul class="divide-y divide-slate-100 text-sm">@foreach (array_slice($history, 0, 10) as $h)<li class="py-1">{{ $h['title'] ?? '' }} <span class="text-xs text-slate-500">{{ $h['operation'] ?? '' }} {{ $h['result'] ?? '' }}</span></li>@endforeach</ul>
        </x-ui.card>
    @endif

    @if ($runs->isNotEmpty())
        <x-ui.card title="Patch runs" icon="calendar-clock">
            <ul class="divide-y divide-slate-100 text-sm">@foreach ($runs as $r)<li class="py-1"><a class="underline" href="{{ route('admin.patch.runs.show', ['runId' => $r->run_id]) }}">{{ $r->created_at?->format('Y-m-d H:i') }}</a> {{ str_replace('_', ' ', $r->state) }}</li>@endforeach</ul>
        </x-ui.card>
    @endif
</x-patch.page>
