{{--
    Modern view, Updates > Rings: "Concentric rollout rings". The pilot ring sits in the middle and every later ring wraps around it, so a
    rollout reads from the inside out; each arc fills to the share of PCs the ring covers and the legend lists its rule (approval, waiting
    days, paused). Every ring on the legend jumps to and opens its own settings card below, which is the classic ring form itself (same
    routes, fields and Delete confirmation). Included by admin/patch/rings.blade.php. Reads $rings, $ringDevices, $can.
--}}
@php
    $opsRings = $rings->sortBy('sort_order')->values();
    $opsMaxPcs = max(1, (int) collect($ringDevices)->max());
    $opsTotalPcs = (int) collect($ringDevices)->sum();
    $opsKinds = ['pilot' => 'Pilot', 'broad' => 'Broad', 'late' => 'Late'];
    $opsCount = $opsRings->count();
    $opsOpenKey = old('_ring_key');
    $opsStep = $opsCount > 1 ? min(40, (135 - 55) / ($opsCount - 1)) : 0;
    $opsStroke = $opsCount > 1 ? max(6, min(22, $opsStep - 6)) : 22;
@endphp

<section class="mu-only ops-app ops-rings" data-mu-desk="ops-rings" data-open-key="{{ $opsOpenKey }}" aria-label="Rings">
    <div class="ops-rings__stage mu-lg">
        <div class="ops-orbit" role="img" aria-label="{{ \App\Support\Admin\UiText::t('Rings') }}">
            <svg viewBox="0 0 300 300" aria-hidden="true" focusable="false">
                @foreach ($opsRings as $i => $ring)
                    @php
                        $r = 55 + $i * $opsStep;
                        $c = 2 * M_PI * $r;
                        $share = ($ringDevices[$ring->id] ?? 0) / $opsMaxPcs;
                        $paused = (bool) $ring->pause_updates;
                    @endphp
                    <circle class="ops-orbit__track" cx="150" cy="150" r="{{ $r }}" style="stroke-width: {{ $opsStroke }}"></circle>
                    <circle class="ops-orbit__arc {{ $paused ? 'is-paused' : '' }}" cx="150" cy="150" r="{{ $r }}" stroke-dasharray="{{ number_format($c, 2, '.', '') }}" style="stroke-width: {{ $opsStroke }}; --c: {{ number_format($c, 2, '.', '') }}; --o: {{ number_format($c * (1 - ($share > 0 ? max(.06, $share) : 0)), 2, '.', '') }}; --i: {{ $i }}; opacity: {{ number_format(max(.45, 1 - $i * .16), 2, '.', '') }}"></circle>
                @endforeach
            </svg>
            <div class="ops-orbit__core"><strong translate="no">{{ number_format($opsTotalPcs) }}</strong><span>{{ $opsTotalPcs === 1 ? 'PC' : 'PCs' }}</span></div>
        </div>
        <div class="ops-rings__side">
            <p class="ops-title__eyebrow">Roll updates out in steps</p>
            <h3>{{ $opsCount === 0 ? 'No rings yet' : 'Pilot first, then everyone' }}</h3>
            <ol class="ops-legend">
                @forelse ($opsRings as $i => $ring)
                    <li style="--i: {{ $i }}">
                        <button type="button" data-ops-ring-go="{{ $ring->id }}">
                            <span class="ops-legend__n" translate="no">{{ $i + 1 }}</span>
                            <span class="ops-legend__main"><strong translate="no">{{ $ring->name }}</strong>
                                <small>{{ $opsKinds[$ring->kind] ?? $ring->kind }} - <span translate="no">{{ $ringDevices[$ring->id] ?? 0 }}</span> {{ ($ringDevices[$ring->id] ?? 0) === 1 ? 'PC' : 'PCs' }}</small></span>
                            <span class="ops-legend__tags">
                                <span class="ops-pill" data-s="{{ $ring->requires_approval ? 'warn' : 'bad' }}">{{ $ring->requires_approval ? 'needs approval' : 'installs everything not declined' }}</span>
                                @if ($ring->pause_updates)<span class="ops-pill" data-s="bad">Pause Windows updates (up to 35 days)</span>@endif
                            </span>
                        </button>
                    </li>
                @empty
                    <li class="ops-legend__none">Add a ring to start rolling updates out in steps.</li>
                @endforelse
            </ol>
            @if ($can['approve'])
                <div class="ops-actions"><button type="button" class="ops-btn ops-btn--primary" data-ops-ring-go="new"><x-icon name="plus" :size="16" /> <span>Add a ring</span></button></div>
            @endif
        </div>
    </div>
</section>

<script>
    (function () {
        var app = document.querySelector('[data-mu-desk="ops-rings"]');
        if (!app) return;
        function card(key) { return key === 'new' ? document.querySelector('[data-new-ring]') : document.querySelector('[data-ring-row][data-ring-id="' + key + '"]'); }
        function open(key, scroll) {
            var el = card(key); if (!el) return;
            el.classList.add('is-open');
            if (scroll) el.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        }
        document.addEventListener('click', function (e) {
            var go = e.target.closest('[data-ops-ring-go]');
            if (go) { open(go.getAttribute('data-ops-ring-go'), true); return; }
            var head = e.target.closest('[data-ring-row] [data-ring-head], [data-new-ring] > .ds-card__header');
            if (head && !e.target.closest('a, button, form')) head.closest('[data-ring-row], [data-new-ring]').classList.toggle('is-open');
            var tog = e.target.closest('[data-ops-ring-toggle]');
            if (tog) tog.closest('[data-ring-row], [data-new-ring]').classList.toggle('is-open');
        });
        var key = app.getAttribute('data-open-key');
        if (key) open(key, false);
    })();
</script>

<style>
    html[data-ui="modern"] .ops-rings__stage { display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 30px; align-items: center; padding: 28px 34px; border-radius: var(--lg-r-xl); animation: ops-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-orbit { position: relative; width: 320px; height: 320px; max-width: 100%; }
    html[data-ui="modern"] .ops-orbit svg { width: 100%; height: 100%; transform: rotate(-90deg); overflow: visible; }
    html[data-ui="modern"] .ops-orbit__track { fill: none; stroke: var(--lg-control); stroke-width: 18; }
    html[data-ui="modern"] .ops-orbit__arc { fill: none; stroke: var(--lg-text); stroke-width: 18; stroke-linecap: round; stroke-dashoffset: var(--o); animation: ops-orbit-draw 1.4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 160ms + .25s); }
    html[data-ui="modern"] .ops-orbit__arc.is-paused { stroke: var(--lg-warn); }
    @keyframes ops-orbit-draw { from { stroke-dashoffset: var(--c); } }
    html[data-ui="modern"] .ops-orbit__core { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; text-align: center; }
    html[data-ui="modern"] .ops-orbit__core strong { font-size: 2.6rem; font-weight: 800; letter-spacing: -.05em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-orbit__core span { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-rings__side { display: grid; gap: 12px; min-width: 0; justify-items: start; }
    html[data-ui="modern"] .ops-rings__side h3 { margin: 0; font-size: clamp(1.6rem, 2.8vw, 2.4rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.06; }
    html[data-ui="modern"] .ops-legend { list-style: none; margin: 4px 0 0; padding: 0; display: grid; width: 100%; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .ops-legend li { animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 70ms + .3s); }
    html[data-ui="modern"] .ops-legend li + li { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .ops-legend button { display: grid; grid-template-columns: 34px minmax(0, 1fr) auto; align-items: center; gap: 4px 14px; width: 100%; padding: 13px 18px; border: 0; background: transparent; font: inherit; text-align: left; color: var(--lg-text); cursor: pointer; transition: background .2s; }
    html[data-ui="modern"] .ops-legend button:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .ops-legend button:focus-visible { outline: 2px solid var(--lg-text); outline-offset: -2px; }
    html[data-ui="modern"] .ops-legend__n { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; font-weight: 800; font-size: 13px; color: var(--lg-on-light); background: var(--lg-control-on); }
    html[data-ui="modern"] .ops-legend__main { display: grid; min-width: 0; }
    html[data-ui="modern"] .ops-legend__main strong { font-size: 1.02rem; letter-spacing: -.015em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-legend__main small { font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-legend__tags { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
    html[data-ui="modern"] .ops-legend__none { padding: 18px; color: var(--lg-text-2); }

    {{-- The ring cards (the classic forms) fold: the header row stays, the settings open on demand. --}}
    html[data-ui="modern"] [data-ring-row] { transition: box-shadow .3s; scroll-margin-top: 90px; }
    html[data-ui="modern"] [data-ring-row] [data-ring-head], html[data-ui="modern"] [data-new-ring] > .ds-card__header { cursor: pointer; }
    html[data-ui="modern"] [data-ring-row]:not(.is-open) .ds-card__body > :not([data-ring-head]) { display: none; }
    html[data-ui="modern"] [data-new-ring]:not(.is-open) > .ds-card__body { display: none; }
    html[data-ui="modern"] [data-ring-row].is-open, html[data-ui="modern"] [data-new-ring].is-open { box-shadow: 0 0 0 2px rgba(245, 245, 247, .35) !important; }
    html[data-ui="modern"] [data-ring-row] [data-ring-head]::after { content: ""; width: 9px; height: 9px; border-right: 2px solid var(--lg-text-3); border-bottom: 2px solid var(--lg-text-3); transform: rotate(45deg); transition: transform .35s var(--lg-spring); margin-left: 4px; flex: none; }
    html[data-ui="modern"] [data-ring-row].is-open [data-ring-head]::after { transform: rotate(225deg); }
    html[data-ui="modern"] [data-ring-row] [data-ring-head] { align-items: center; }
    html[data-ui="modern"] [data-ring-form] fieldset { border-color: var(--lg-sep) !important; border-radius: var(--lg-r-md) !important; background: rgba(0, 0, 0, .18); }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ring-form] :is(.text-slate-600, .text-slate-700, .text-slate-500) { color: var(--lg-text) !important; font-weight: 500; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page [data-ring-form] :is(input, select):is(.pr-field.pr-field.pr-field):not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="range"]):not([type="color"]):not([type="file"]) { background: rgba(20, 20, 26, .55) !important; background-color: rgba(20, 20, 26, .55) !important; border: 1px solid var(--lg-border) !important; color: var(--lg-text) !important; }
    @media (max-width: 860px) {
        html[data-ui="modern"] .ops-rings__stage { grid-template-columns: minmax(0, 1fr); justify-items: center; padding: 22px 16px; }
        html[data-ui="modern"] .ops-orbit { width: 260px; height: 260px; }
        html[data-ui="modern"] .ops-legend button { grid-template-columns: 30px minmax(0, 1fr); }
        html[data-ui="modern"] .ops-legend__tags { grid-column: 2; justify-content: flex-start; }
    }
</style>
