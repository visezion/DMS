{{--
    Modern view, GPO page, PCs: "The fleet grid". The PCs that reported this GPO as tiles (one per PC): the computer part and the user part each as a lamp
    (Applied in green, Not applied in amber with the reason), the container the link came through, and a link to the PC's own Group Policy page. A search over
    the PC names and a filter (All, Applied, Not applied) sit above. Reads $reports, $deviceNames, $reasonLabels. No extra queries. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glPcs = $reports->groupBy('device_id');
    $glBad = $glPcs->filter(fn ($rows) => $rows->contains(fn ($r) => $r->state !== 'applied'))->count();
@endphp
<section class="mu-only gl-app gl-fleet" data-mu-desk="gpo-tab-pcs" aria-label="PCs that reported this GPO">
    <div class="gl-fl__bar gl-rise" style="--i: 1">
        <label class="gl-search"><span class="sr-only">Search the PCs</span><input type="search" placeholder="Search the PCs" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter the PCs">
            <button type="button" data-gl-filter="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ $glPcs->count() }}</span></button>
            <button type="button" data-gl-filter="applied" aria-pressed="false">Applied <span class="gl-n" translate="no">{{ $glPcs->count() - $glBad }}</span></button>
            <button type="button" data-gl-filter="not_applied" aria-pressed="false">Not applied <span class="gl-n" translate="no">{{ $glBad }}</span></button>
        </div>
    </div>
    <p class="gl-sub gl-rise" style="--i: 1; margin: -6px 6px 0">From the latest Group Policy report of each PC (agent 1.7.9 or newer). Ask a PC for a new report from its page.</p>

    @if ($reports->isEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 2"><div class="gl-empty"><x-icon name="monitor" :size="28" /><strong>No PC has reported this GPO yet</strong><span>Reports arrive daily, or open a PC and choose Collect report.</span></div></section>
    @else
        <div class="gl-fl__grid">
            @foreach ($glPcs as $deviceId => $rows)
                @php $glNot = $rows->contains(fn ($r) => $r->state !== 'applied'); @endphp
                <article class="gl-pc mu-lg gl-rise" style="--i: {{ min($loop->index + 2, 9) }}" data-gl-pc data-gl-state="{{ $glNot ? 'not_applied' : 'applied' }}" data-gl-text="{{ mb_strtolower($deviceNames[$deviceId] ?? $deviceId) }}">
                    <a class="gl-pc__name" href="{{ route('admin.gpo.device', $deviceId) }}"><x-icon name="monitor" :size="18" /><span translate="no">{{ $deviceNames[$deviceId] ?? $deviceId }}</span></a>
                    <ul class="gl-pc__parts">
                        @foreach ($rows as $r)
                            <li data-gpo-pc-state-modern="{{ $r->state }}">
                                <span class="gl-pill" data-tone="{{ $r->state === 'applied' ? 'ok' : 'warn' }}">{{ $r->scope === 'user' ? 'User' : 'Computer' }}</span>
                                <div>
                                    <strong>{{ $r->state === 'applied' ? 'Applied' : 'Not applied' }}</strong>
                                    @if ($r->state !== 'applied')<small>{{ $reasonLabels[$r->reason] ?? $r->reason }}</small>@endif
                                    @if ($r->link_som)<code class="gl-wrap" translate="no">{{ $r->link_som }}</code>@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </article>
            @endforeach
        </div>
        <div class="gl-card mu-lg gl-empty" data-gl-none hidden><x-icon name="search" :size="26" /><strong>No computer matches</strong></div>
    @endif
</section>

<script>
(function () {
    var root = document.querySelector('[data-mu-desk="gpo-tab-pcs"]');
    if (!root) { return; }
    var input = root.querySelector('[data-gl-find]');
    var items = Array.prototype.slice.call(root.querySelectorAll('[data-gl-pc]'));
    var none = root.querySelector('[data-gl-none]');
    var kind = 'all';
    function run() {
        var q = input.value.trim().toLowerCase(), n = 0;
        items.forEach(function (el) { var ok = (q === '' || el.getAttribute('data-gl-text').indexOf(q) !== -1) && (kind === 'all' || el.getAttribute('data-gl-state') === kind); el.hidden = !ok; if (ok) { n++; } });
        if (none) { none.hidden = n > 0 || items.length === 0; }
    }
    input.addEventListener('input', run);
    root.querySelectorAll('[data-gl-filter]').forEach(function (b) {
        b.addEventListener('click', function () { kind = b.getAttribute('data-gl-filter'); root.querySelectorAll('[data-gl-filter]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); }); run(); });
    });
})();
</script>

<style>
    html[data-ui="modern"] .gl-fleet .gl-fl__bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; }
    html[data-ui="modern"] .gl-fleet .gl-fl__bar .gl-search { flex: 1 1 240px; max-width: 380px; }
    html[data-ui="modern"] .gl-fl__grid { display: grid; gap: 14px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr)); }
    html[data-ui="modern"] .gl-pc { display: grid; gap: 12px; padding: 16px 18px; border-radius: var(--lg-r-xl); align-content: start; min-width: 0; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .gl-pc:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .gl-pc[hidden] { display: none !important; }
    html[data-ui="modern"] .gl-pc__name { display: inline-flex; align-items: center; gap: 9px; color: #fff !important; font-size: 1.05rem; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-pc__name:hover span { text-decoration: underline; }
    html[data-ui="modern"] .gl-pc__parts { display: grid; gap: 10px; }
    html[data-ui="modern"] .gl-pc__parts li { display: flex; gap: 12px; align-items: flex-start; padding: 10px 12px; border-radius: 14px; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .gl-pc__parts li > div { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .gl-pc__parts strong { color: #fff; font-size: 13.5px; }
    html[data-ui="modern"] .gl-pc__parts small { color: var(--lg-text-2); font-size: 12px; }
    html[data-ui="modern"] .gl-pc__parts code { color: var(--lg-text-3); font-size: 11.5px; }
</style>
