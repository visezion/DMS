{{--
    Modern view, Updates > a PC: "The patch card". The PC's verdict in large type, three severity pips that fill when updates are missing,
    when it was last scanned, the restart and protection marks, and the Scan now button (same form as the classic hero, which is hidden in
    this view). The missing updates, history and runs lists below keep their markup. Included by admin/patch/device.blade.php.
    Reads $device, $card, $scan, $statusLabel, $statusTone, $can.
--}}
@php
    $opsTone = ['rose' => 'bad', 'amber' => 'warn', 'emerald' => 'ok', 'slate' => 'off'][$statusTone] ?? 'off';
    $opsPips = [
        ['Missing critical', (int) ($scan?->missing_critical ?? 0), 'bad'],
        ['Missing important', (int) ($scan?->missing_important ?? 0), 'warn'],
        ['Moderate, low or unrated', (int) (($scan?->missing_moderate ?? 0) + ($scan?->missing_low ?? 0) + ($scan?->missing_unrated ?? 0)), 'run'],
    ];
@endphp
<section class="mu-only ops-app ops-dev" data-mu-desk="ops-patch-device" data-s="{{ $opsTone }}" aria-label="Updates">
    <div class="ops-dev__card mu-lg">
        <div class="ops-dev__verdict">
            <p class="ops-title__eyebrow">Update status of this PC</p>
            <h3 data-s="{{ $opsTone }}">{{ $statusLabel }}</h3>
            <p class="ops-dev__line">
                @if ($scan)
                    <span><span>Last scan</span> {{ $scan->scanned_at?->diffForHumans() }}.</span>
                    @if ($scan->reboot_required)<span class="ops-pill" data-s="warn">A restart is waiting.</span>@endif
                @else
                    <span>This PC has not reported its updates yet.</span>
                @endif
                @if ($card['protected'])<span class="ops-pill" data-s="bare">Protected: updates are installed only inside a patch window</span>@endif
            </p>
            @if ($can['run'])
                <form method="post" action="{{ route('admin.patch.devices.scan', ['deviceId' => $device->id]) }}" class="ops-actions">@csrf<button type="submit" class="ops-btn ops-btn--primary"><x-icon name="refresh-cw" :size="16" /> <span>Scan now</span></button></form>
            @endif
        </div>
        <ul class="ops-dev__pips">
            @foreach ($opsPips as $i => [$label, $n, $tone])
                <li data-s="{{ $n > 0 ? $tone : 'off' }}" style="--i: {{ $i }}"><strong translate="no">{{ $n }}</strong><span>{{ $label }}</span></li>
            @endforeach
        </ul>
    </div>
</section>
<style>
    html[data-ui="modern"] .ops-dev__card { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 26px; align-items: center; padding: 26px 32px; border-radius: var(--lg-r-xl); animation: ops-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-dev__verdict { display: grid; gap: 8px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .ops-dev__verdict h3 { margin: 0; font-size: clamp(1.8rem, 3.2vw, 2.8rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.05; }
    html[data-ui="modern"] .ops-dev__verdict h3[data-s="bad"] { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-dev__verdict h3[data-s="warn"] { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-dev__verdict h3[data-s="ok"] { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-dev__line { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-dev__pips { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .ops-dev__pips li { display: grid; gap: 4px; align-content: center; padding: 16px 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); border-bottom: 4px solid var(--lg-text-3); animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms + .25s); }
    html[data-ui="modern"] .ops-dev__pips li[data-s="bad"] { border-bottom-color: var(--lg-bad); }
    html[data-ui="modern"] .ops-dev__pips li[data-s="warn"] { border-bottom-color: var(--lg-warn); }
    html[data-ui="modern"] .ops-dev__pips li[data-s="run"] { border-bottom-color: var(--lg-text); }
    html[data-ui="modern"] .ops-dev__pips strong { font-size: 2.3rem; font-weight: 800; letter-spacing: -.04em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-dev__pips li[data-s="bad"] strong { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-dev__pips li[data-s="warn"] strong { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-dev__pips span { font-size: 11.5px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    @media (max-width: 860px) { html[data-ui="modern"] .ops-dev__card { grid-template-columns: minmax(0, 1fr); padding: 20px 16px; } }
</style>
