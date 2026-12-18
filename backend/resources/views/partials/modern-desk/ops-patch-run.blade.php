{{--
    Modern view, Updates > Patch run: "The run pipeline". A ring that fills as PCs finish, the counts of PCs by state, and the totals of
    installed and failed updates. Each PC below shows its own pipeline of steps (the classic card, skinned). The approval, reject, cancel,
    check-again and freeze forms stay in the classic summary and cards. Included by admin/patch/run.blade.php. Reads $run, $devices, $stateText.
--}}
@php
    $opsTot = $devices->count();
    $opsFin = $devices->filter(fn ($d) => in_array($d->state, ['done', 'skipped', 'deferred'], true))->count();
    $opsBad = $devices->filter(fn ($d) => in_array($d->state, ['failed', 'attention'], true))->count();
    $opsInst = (int) $devices->sum(fn ($d) => count($d->installed ?? []));
    $opsFail = (int) $devices->sum(fn ($d) => count($d->failed ?? []));
    $opsFrac = $opsTot > 0 ? $opsFin / $opsTot : 0;
    $opsCirc = 2 * M_PI * 52;
    $opsTone = $opsBad > 0 ? 'bad' : ($opsTot > 0 && $opsFin === $opsTot ? 'ok' : 'run');
@endphp
<section class="mu-only ops-app ops-run" data-mu-desk="ops-patch-run" data-s="{{ $opsTone }}" aria-label="Patch run">
    <div class="ops-run__lens mu-lg">
        <div class="ops-ring" data-s="{{ $opsTone }}" role="img" aria-label="{{ $opsFin }} / {{ $opsTot }}">
            <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="ops-ring__track" cx="60" cy="60" r="52"></circle>
                <circle class="ops-ring__fill" cx="60" cy="60" r="52" stroke-dasharray="{{ number_format($opsCirc, 2, '.', '') }}" style="--c: {{ number_format($opsCirc, 2, '.', '') }}; --o: {{ number_format($opsCirc * (1 - $opsFrac), 2, '.', '') }}"></circle>
            </svg>
            <div class="ops-ring__n"><strong translate="no">{{ $opsFin }}/{{ $opsTot }}</strong><em>PCs</em></div>
        </div>
        <dl class="ops-run__facts">
            <div><dt>Status</dt><dd><span class="ops-pill" data-s="{{ ['completed' => 'ok', 'needs_attention' => 'bad', 'running' => 'run', 'scheduled' => 'run', 'awaiting_approval' => 'warn'][$run->status] ?? 'bare' }}">{{ str_replace('_', ' ', $run->status) }}</span></dd></div>
            <div><dt>Window</dt><dd translate="no">{{ $run->window_start?->format('Y-m-d H:i') }} - {{ $run->window_end?->format($run->window_end?->isSameDay($run->window_start) ? 'H:i' : 'Y-m-d H:i') }}</dd></div>
            <div><dt>Installed</dt><dd translate="no">{{ $opsInst }}</dd></div>
            <div><dt>Failed</dt><dd translate="no" @if ($opsFail > 0 || $opsBad > 0) data-s="bad" @endif>{{ $opsFail }}</dd></div>
        </dl>
    </div>
</section>
<style>
    html[data-ui="modern"] .ops-run__lens { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 26px; align-items: center; padding: 22px 30px; border-radius: var(--lg-r-xl); animation: ops-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-run .ops-ring { width: 140px; height: 140px; }
    html[data-ui="modern"] .ops-ring { position: relative; }
    html[data-ui="modern"] .ops-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .ops-ring__track { fill: none; stroke: var(--lg-control); stroke-width: 9; }
    html[data-ui="modern"] .ops-ring__fill { fill: none; stroke: var(--lg-text); stroke-width: 9; stroke-linecap: round; stroke-dashoffset: var(--o); animation: ops-draw 1.3s var(--lg-spring) backwards .25s; }
    html[data-ui="modern"] .ops-ring[data-s="ok"] .ops-ring__fill { stroke: var(--lg-ok); }
    html[data-ui="modern"] .ops-ring[data-s="bad"] .ops-ring__fill { stroke: var(--lg-bad); }
    html[data-ui="modern"] .ops-ring__n { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; text-align: center; }
    html[data-ui="modern"] .ops-ring__n strong { font-size: 1.7rem; font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-ring__n em { font-style: normal; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    @keyframes ops-draw { from { stroke-dashoffset: var(--c); } }
    html[data-ui="modern"] .ops-run__facts { margin: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 1px; border-radius: var(--lg-r-md); overflow: hidden; background: var(--lg-sep); }
    html[data-ui="modern"] .ops-run__facts > div { display: grid; gap: 4px; padding: 12px 16px; background: rgba(0, 0, 0, .22); min-width: 0; }
    html[data-ui="modern"] .ops-run__facts dt { font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-run__facts dd { margin: 0; font-size: 14.5px; font-weight: 600; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-run__facts dd[data-s="bad"] { color: var(--lg-bad); }
    @media (max-width: 700px) { html[data-ui="modern"] .ops-run__lens { grid-template-columns: minmax(0, 1fr); justify-items: center; padding: 18px; } html[data-ui="modern"] .ops-run__facts { width: 100%; } }
</style>
