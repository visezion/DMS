{{--
    Modern view, GPO page, History: "The ledger". The changes made to this GPO from DMS as a ledger: a strip with the totals (changes, done, failed), then one
    row per change with the verb large, the result as a pill, who and when, and the details (names before and after, backup note, duration, the error)
    underneath. A result filter sits above. Reads $history and $actors (set by the page). Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glLabels = ['create' => 'Created', 'delete' => 'Deleted', 'rename' => 'Renamed', 'status' => 'Status changed', 'link' => 'Linked', 'link_options' => 'Link changed', 'link_order' => 'Link order changed', 'unlink' => 'Unlinked', 'inheritance' => 'Inheritance changed', 'settings' => 'Settings changed', 'ou_create' => 'OU created', 'ou_delete' => 'OU deleted', 'ou_rename' => 'OU renamed', 'ou_move' => 'OU moved', 'computer_move' => 'Computer moved', 'computer_delete' => 'Computer account deleted'];
    $glDone = $history->where('status', 'succeeded')->count();
    $glFail = $history->where('status', 'failed')->count();
@endphp
<section class="mu-only gl-app gl-ledger" data-mu-desk="gpo-tab-history" aria-label="Changes made to this GPO">
    <div class="gl-lg__top gl-rise" style="--i: 1">
        <ul class="gl-lg__sum mu-lg">
            <li><b translate="no">{{ $history->count() }}</b><span>Changes made from DMS</span></li>
            <li><b translate="no">{{ $glDone }}</b><span>Done</span></li>
            <li @if ($glFail > 0) data-tone="bad" @endif><b translate="no">{{ $glFail }}</b><span>Failed</span></li>
        </ul>
        <div class="gl-seg" role="group" aria-label="Filter by result">
            <button type="button" data-gl-filter="all" aria-pressed="true">All</button>
            <button type="button" data-gl-filter="succeeded" aria-pressed="false">Done</button>
            <button type="button" data-gl-filter="failed" aria-pressed="false">Failed</button>
            <button type="button" data-gl-filter="running" aria-pressed="false">Running</button>
        </div>
    </div>
    <p class="gl-sub gl-rise" style="--i: 1; margin: -6px 6px 0">Every change, with who made it and the result. Changes made in GPMC are not listed here.</p>

    @if ($history->isEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 2"><div class="gl-empty"><x-icon name="history" :size="28" /><strong>No changes yet</strong><span>Changes made from DMS appear here.</span></div></section>
    @else
        <ol class="gl-lg__rows mu-lg gl-rise" style="--i: 2" data-gl-ledger>
            @foreach ($history as $c)
                @php $glSt = $c->status === 'succeeded' ? 'succeeded' : ($c->status === 'failed' ? 'failed' : 'running'); @endphp
                <li class="gl-lg__row" data-gl-st="{{ $glSt }}" data-gpo-change-modern="{{ $c->status }}">
                    <time class="gl-lg__when" translate="no"><b>{{ $c->created_at?->format('H:i:s') }}</b><small>{{ $c->created_at?->format('Y-m-d') }}</small></time>
                    <div class="gl-lg__main">
                        <p class="gl-lg__verb">{{ $glLabels[$c->action] ?? $c->action }}</p>
                        <p class="gl-lg__meta">
                            <span>{{ $actors[$c->actor_user_id] ?? '-' }}</span>
                            @if ($c->action === 'settings' && is_array($c->after))<span>{{ $c->after['loaded'] ?? 0 }} set, {{ $c->after['removed'] ?? 0 }} removed</span>
                            @elseif (isset($c->before['name'], $c->after['name']))<span translate="no">{{ $c->before['name'] }} → {{ $c->after['name'] }}</span>
                            @elseif ($c->action === 'computer_move' && isset($c->before['from']))<span>from <code>{{ $c->before['from'] }}</code></span>
                            @elseif (in_array($c->action, ['ou_rename', 'ou_move'], true) && isset($c->before['dn']))<span>from <code>{{ $c->before['dn'] }}</code></span>@endif
                            @if ($c->container_dn)<code class="gl-wrap">{{ $c->container_dn }}</code>@endif
                            @if ($c->backup_path)<span>Backup kept on the DMS server.</span>@endif
                            @if ($c->duration_ms)<span translate="no">{{ $c->duration_ms }} ms</span>@endif
                        </p>
                        @if ($c->error)<p class="gl-lg__err">{{ $c->error }}</p>@endif
                    </div>
                    <span class="gl-pill" data-tone="{{ $glSt === 'succeeded' ? 'ok' : ($glSt === 'failed' ? 'bad' : 'warn') }}">{{ $glSt === 'succeeded' ? 'Done' : ($glSt === 'failed' ? 'Failed' : 'Running') }}</span>
                </li>
            @endforeach
        </ol>
    @endif
</section>

<script>
(function () {
    var root = document.querySelector('[data-mu-desk="gpo-tab-history"]');
    if (!root) { return; }
    var rows = Array.prototype.slice.call(root.querySelectorAll('[data-gl-st]'));
    root.querySelectorAll('[data-gl-filter]').forEach(function (b) {
        b.addEventListener('click', function () {
            var k = b.getAttribute('data-gl-filter');
            root.querySelectorAll('[data-gl-filter]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
            rows.forEach(function (r) { r.hidden = !(k === 'all' || r.getAttribute('data-gl-st') === k); });
        });
    });
})();
</script>

<style>
    html[data-ui="modern"] .gl-lg__top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 18px; }
    html[data-ui="modern"] .gl-lg__sum { display: flex; border-radius: var(--lg-r-lg); overflow: hidden; }
    html[data-ui="modern"] .gl-lg__sum li { display: grid; gap: 0; padding: 10px 22px; border-right: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-lg__sum li:last-child { border-right: 0; }
    html[data-ui="modern"] .gl-lg__sum b { font-size: 1.5rem; letter-spacing: -.03em; color: #fff; font-variant-numeric: tabular-nums; line-height: 1.2; }
    html[data-ui="modern"] .gl-lg__sum li[data-tone="bad"] b { color: var(--lg-bad); }
    html[data-ui="modern"] .gl-lg__sum span { font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-lg__rows { display: grid; border-radius: var(--lg-r-xl); overflow: hidden; }
    html[data-ui="modern"] .gl-lg__row { display: flex; align-items: flex-start; gap: 14px 20px; padding: 16px 20px; flex-wrap: wrap; }
    html[data-ui="modern"] .gl-lg__row[hidden] { display: none; }
    html[data-ui="modern"] .gl-lg__row + .gl-lg__row { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-lg__when { display: grid; flex: 0 0 96px; }
    html[data-ui="modern"] .gl-lg__when b { color: #fff; font-size: 14px; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-lg__when small { color: var(--lg-text-3); font-size: 11.5px; }
    html[data-ui="modern"] .gl-lg__main { flex: 1 1 260px; min-width: 0; display: grid; gap: 4px; }
    html[data-ui="modern"] .gl-lg__verb { color: #fff; font-size: 1.05rem; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .gl-lg__meta { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-lg__err { font-size: 12.5px; color: var(--lg-bad); overflow-wrap: anywhere; }
    @media (max-width: 640px) { html[data-ui="modern"] .gl-lg__sum li { padding: 10px 14px; } html[data-ui="modern"] .gl-lg__when { flex-basis: 100%; grid-auto-flow: column; justify-content: start; gap: 10px; align-items: baseline; } }
</style>
