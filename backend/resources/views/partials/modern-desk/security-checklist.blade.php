{{--
    Modern view, Security hardening checklist: "The control list". The controls as three inset grouped lists (Needs action, Info, Good): each row has a
    status dot, the title and description, the priority and the same action link as the classic card. Reads $ordered (the checklist, open controls first),
    $criticalWarnings, $highWarnings. Read-only like the classic page. Modern view only (.mu-only); it hides the classic header, the three note cards and
    the classic checklist (data-gl-classic).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glGroups = [
        'warning' => ['Needs Action', $ordered->filter(fn ($c) => strtolower((string) ($c['status'] ?? '')) === 'warning')],
        'info' => ['Info', $ordered->filter(fn ($c) => ! in_array(strtolower((string) ($c['status'] ?? 'info')), ['warning', 'good'], true))],
        'good' => ['Good', $ordered->filter(fn ($c) => strtolower((string) ($c['status'] ?? '')) === 'good')],
    ];
    $glPrio = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];
@endphp
<section class="mu-only gl-app gl-ctl" data-mu-desk="security-checklist" aria-label="Checklist">
    <div class="gl-head gl-rise" style="--i: 1">
        <div>
            <p class="gl-cap"><x-icon name="list-checks" :size="14" /> <span>Checklist</span></p>
            <h1>Security hardening</h1>
            <p class="gl-sub">A read-only view of runtime controls, environment flags and job health. These checks report status; they do not change settings.</p>
        </div>
        <div class="gl-seg" role="group" aria-label="Show controls">
            <button type="button" data-gl-show="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ $ordered->count() }}</span></button>
            <button type="button" data-gl-show="warning" aria-pressed="false">Needs Action <span class="gl-n" translate="no">{{ $glGroups['warning'][1]->count() }}</span></button>
            <button type="button" data-gl-show="good" aria-pressed="false">Good <span class="gl-n" translate="no">{{ $glGroups['good'][1]->count() }}</span></button>
        </div>
        <a class="gl-btn" href="{{ route('admin.settings') }}"><x-icon name="settings" :size="15" /><span>Open Security Settings</span></a>
    </div>

    @if ($ordered->isEmpty())
        <section class="gl-card mu-lg"><div class="gl-empty"><x-icon name="shield-check" :size="28" /><strong>No security controls were reported.</strong><span>The checks run when this page opens. Reload the page to run them again.</span></div></section>
    @else
        @foreach ($glGroups as $key => [$label, $items])
            @continue($items->isEmpty())
            <section class="gl-card mu-lg gl-rise" style="--i: {{ $loop->iteration + 1 }}" data-gl-group="{{ $key }}" aria-label="{{ $label }}">
                <div class="gl-card__head"><h2>{{ $label }}</h2><span class="gl-pill gl-pill--plain" translate="no">{{ $items->count() }}</span></div>
                <ul class="gl-list">
                    @foreach ($items as $c)
                        @php $pk = strtolower((string) ($c['priority'] ?? 'medium')); @endphp
                        <li class="gl-row gl-row--flat gl-ctl__row" data-gl-control data-gl-prio="{{ $pk }}" style="--i: {{ min($loop->index, 10) }}">
                            <span class="gl-ctl__dot" data-tone="{{ $key === 'warning' ? ($pk === 'critical' ? 'bad' : 'warn') : ($key === 'good' ? 'ok' : '') }}" aria-hidden="true"></span>
                            <div class="gl-row__main">
                                <strong>{{ $c['title'] }}</strong>
                                <small>{{ $c['description'] }}</small>
                            </div>
                            <span class="gl-pill" data-tone="{{ $key === 'warning' ? ($pk === 'critical' ? 'bad' : 'warn') : '' }}">{{ $glPrio[$pk] ?? 'Medium' }}</span>
                            <a class="gl-btn" data-sm href="{{ $c['action_route'] }}"><span>{{ $c['action_label'] }}</span><x-icon name="arrow-right" :size="14" /></a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-ctl .gl-ctl__row { flex-wrap: nowrap; gap: 14px; animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--i, 0) * 45ms); }
    html[data-ui="modern"] .gl-ctl .gl-ctl__dot { flex: none; width: 10px; height: 10px; border-radius: 50%; background: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .gl-ctl .gl-ctl__dot[data-tone="ok"] { background: var(--lg-ok); }
    html[data-ui="modern"] .gl-ctl .gl-ctl__dot[data-tone="warn"] { background: var(--lg-warn); }
    html[data-ui="modern"] .gl-ctl .gl-ctl__dot[data-tone="bad"] { background: var(--lg-bad); animation: gl-pulse 2s ease-in-out infinite; color: var(--lg-bad); }
    html[data-ui="modern"] .gl-ctl .gl-head .gl-seg { align-self: center; }
    @media (max-width: 760px) {
        html[data-ui="modern"] .gl-ctl .gl-ctl__row { flex-wrap: wrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-ctl :is(.gl-ctl__row, .gl-ctl__dot) { animation: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="security-checklist"]');
        if (!root) return;
        var buttons = [].slice.call(root.querySelectorAll('[data-gl-show]'));
        buttons.forEach(function (b) {
            b.addEventListener('click', function () {
                var want = b.getAttribute('data-gl-show');
                buttons.forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                [].forEach.call(root.querySelectorAll('[data-gl-group]'), function (g) { g.hidden = want !== 'all' && g.getAttribute('data-gl-group') !== want; });
            });
        });
    })();
</script>
