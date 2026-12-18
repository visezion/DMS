{{--
    Modern view, Workstation Protection > Batch: the "Delivery receipt". The classic summary card is hidden (same action, requester, time,
    device count, reason and per-status counts are in the receipt); the approval card, the command list, the Cancel forms and the
    approve / reject forms stay as they are, re-skinned as glass.
    Uses the page's $action, $requestedBy, $createdAt, $total, $reason, $byStatus, $order.
--}}
@php
    use App\Support\Protection\ProtectionFormat;

    $pdBatchTone = ['succeeded' => 'ok', 'failed' => 'bad', 'rejected' => 'bad', 'expired' => 'bad', 'cancelled' => 'off', 'pending_approval' => 'warn', 'queued' => 'warn', 'sent' => 'warn', 'acked' => 'maint', 'running' => 'maint'];
    $pdDone = (int) ($byStatus['succeeded'] ?? 0);
    $pdPercent = $total > 0 ? round($pdDone / $total * 100) : 0;
    $pdProblem = (int) ($byStatus['failed'] ?? 0) + (int) ($byStatus['rejected'] ?? 0) + (int) ($byStatus['expired'] ?? 0);
@endphp
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-batch" data-mu-pd="batch" aria-label="{{ ProtectionFormat::actionLabel($action) }}">
    <div class="mu-pd-hero mu-lg">
        <div class="mu-pd-row" style="margin-bottom: 18px">
            <a href="{{ route('admin.protection.devices') }}" class="mu-pd-btn"><x-icon name="arrow-left" :size="16" /> Protected Devices</a>
        </div>
        <div class="pb-receipt">
            <div class="pb-main">
                <p class="mu-pd-eyebrow">Batch</p>
                <h2 class="mu-pd-title">{{ ProtectionFormat::actionLabel($action) }}</h2>
                <p class="mu-pd-sub">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('device', $total) }} · {{ $requestedBy ?? 'System' }} · {{ ProtectionFormat::ago($createdAt) }}</p>
                @if ($reason)<p class="pb-reason">"{{ $reason }}"</p>@endif
            </div>
            <div class="pb-ring" data-state="{{ $pdProblem > 0 ? 'bad' : ($pdPercent >= 100 ? 'ok' : 'maint') }}" role="img" aria-label="{{ $pdPercent }}%">
                <svg viewBox="0 0 120 120" class="pb-ring-svg"><circle class="pb-track" cx="60" cy="60" r="52" /><circle class="pb-arc" cx="60" cy="60" r="52" pathLength="100" style="stroke-dasharray: {{ $pdPercent }} 100" /></svg>
                <b translate="no">{{ $pdPercent }}%</b><span>{{ ProtectionFormat::commandStatusLabel('succeeded') }}</span>
            </div>
        </div>
        <div class="pb-bar" role="group" aria-label="Commands">
            @foreach ($order as $status)
                @if (($byStatus[$status] ?? 0) > 0)
                    <span data-state="{{ $pdBatchTone[$status] ?? 'na' }}" data-pd-status="{{ $status }}" style="flex-grow: {{ $byStatus[$status] }}; --i: {{ $loop->index }}"><i class="mu-pd-dot"></i><em>{{ ProtectionFormat::commandStatusLabel($status) }}</em><b translate="no">{{ number_format($byStatus[$status]) }}</b></span>
                @endif
            @endforeach
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] .pb-receipt { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 22px; }
    html[data-ui="modern"] .pb-main { min-width: 0; flex: 1 1 320px; }
    html[data-ui="modern"] .pb-reason { margin: 12px 0 0; padding: 10px 14px; max-width: 60ch; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .25); border: 1px solid var(--lg-sep); font-style: italic; color: var(--lg-text-2); font-size: 14px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .pb-ring { position: relative; width: 132px; height: 132px; display: grid; place-content: center; justify-items: center; flex: none; }
    html[data-ui="modern"] .pb-ring-svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .pb-track { fill: none; stroke: rgba(255, 255, 255, .12); stroke-width: 7; }
    html[data-ui="modern"] .pb-arc { fill: none; stroke: var(--pd-c); stroke-width: 7; stroke-linecap: round; animation: pb-fill 1.2s var(--lg-spring) both .2s; filter: drop-shadow(0 0 5px color-mix(in srgb, var(--pd-c) 55%, transparent)); }
    html[data-ui="modern"] .pb-ring b { font-size: 1.9rem; font-weight: 750; letter-spacing: -.04em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .pb-ring span { margin-top: 4px; font-size: 11px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .pb-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 20px; }
    html[data-ui="modern"] .pb-bar > span { flex: 1 1 auto; min-width: 120px; display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 999px; background: color-mix(in srgb, var(--pd-c) 18%, rgba(0, 0, 0, .25)); border: 1px solid color-mix(in srgb, var(--pd-c) 50%, transparent); font-size: 13px; animation: mu-pd-rise .5s var(--lg-spring) both; animation-delay: calc(var(--i, 0) * 60ms + 200ms); }
    html[data-ui="modern"] .pb-bar em { font-style: normal; font-weight: 600; }
    html[data-ui="modern"] .pb-bar b { margin-left: auto; font-variant-numeric: tabular-nums; }
    @keyframes pb-fill { from { stroke-dasharray: 0 100; } }
</style>
