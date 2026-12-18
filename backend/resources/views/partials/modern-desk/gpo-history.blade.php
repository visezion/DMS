{{--
    Modern view, Group Policy history: "The journal". Changes made from DMS as a day-by-day timeline (a rail with a status dot per entry, the
    sentence "what happened to which GPO or container", who did it, the result and the details), with a filter for the result (All, Done, Failed,
    Running) and a search over the page. Reads $changes (paginated, the classic pager stays below) and $actors. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    $glLabels = ['create' => 'Created', 'delete' => 'Deleted', 'rename' => 'Renamed', 'status' => 'Status changed', 'link' => 'Linked', 'link_options' => 'Link changed', 'link_order' => 'Link order changed', 'unlink' => 'Unlinked', 'inheritance' => 'Inheritance changed', 'settings' => 'Settings changed', 'ou_create' => 'OU created', 'ou_delete' => 'OU deleted', 'ou_rename' => 'OU renamed', 'ou_move' => 'OU moved', 'computer_move' => 'Computer moved', 'computer_delete' => 'Computer account deleted'];
    $glDays = collect($changes->items())->groupBy(fn ($c) => $c->created_at?->format('Y-m-d') ?? '-');
    $glCount = fn (string $st) => collect($changes->items())->where('status', $st)->count();
    $glRunning = collect($changes->items())->filter(fn ($c) => ! in_array($c->status, ['succeeded', 'failed'], true))->count();
@endphp
<section class="mu-only gl-app gl-journal" data-mu-desk="gpo-history" aria-label="Changes made from DMS">
    <div class="gl-journal__bar gl-rise" style="--i: 1">
        <label class="gl-search"><span class="sr-only">Search the changes</span><input type="search" placeholder="Search the changes" data-gl-find autocomplete="off"></label>
        <div class="gl-seg" role="group" aria-label="Filter by result">
            <button type="button" data-gl-filter="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ count($changes->items()) }}</span></button>
            <button type="button" data-gl-filter="succeeded" aria-pressed="false">Done <span class="gl-n" translate="no">{{ $glCount('succeeded') }}</span></button>
            <button type="button" data-gl-filter="failed" aria-pressed="false">Failed <span class="gl-n" translate="no">{{ $glCount('failed') }}</span></button>
            <button type="button" data-gl-filter="running" aria-pressed="false">Running <span class="gl-n" translate="no">{{ $glRunning }}</span></button>
        </div>
    </div>
    <p class="gl-sub gl-rise" style="--i: 1; margin: -6px 6px 0">Every change, with who made it and the result. Changes made in GPMC are not listed here.</p>

    @if ($changes->isEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 2"><div class="gl-empty"><x-icon name="history" :size="28" /><strong>No changes yet</strong><span>Changes made from DMS appear here.</span></div></section>
    @else
        <div class="gl-journal__days" data-gl-history>
            @foreach ($glDays as $day => $rows)
                <section class="gl-day gl-rise" style="--i: {{ min($loop->index + 2, 8) }}" data-gl-day>
                    <h2 class="gl-day__h" translate="no">{{ $day }}</h2>
                    <ol class="gl-day__list mu-lg">
                        @foreach ($rows as $c)
                            @php $glSt = $c->status === 'succeeded' ? 'succeeded' : ($c->status === 'failed' ? 'failed' : 'running'); @endphp
                            <li class="gl-ev" data-gpo-change="{{ $c->status }}" data-gl-st="{{ $glSt }}" data-gl-text="{{ strtolower(($glLabels[$c->action] ?? $c->action).' '.($c->gpo_name ?? '').' '.($c->container_dn ?? '').' '.($actors[$c->actor_user_id] ?? '')) }}">
                                <time class="gl-ev__t" translate="no">{{ $c->created_at?->format('H:i:s') }}</time>
                                <span class="gl-ev__dot" data-tone="{{ $glSt === 'succeeded' ? 'ok' : ($glSt === 'failed' ? 'bad' : 'warn') }}"></span>
                                <div class="gl-ev__body">
                                    <p class="gl-ev__what"><strong>{{ $glLabels[$c->action] ?? $c->action }}</strong>
                                        @if ($c->gpo_guid)<a href="{{ route('admin.gpo.show', trim($c->gpo_guid, '{}')) }}"><u>{{ $c->gpo_name ?? $c->gpo_guid }}</u></a>@elseif ($c->gpo_name)<span>{{ $c->gpo_name }}</span>@endif
                                        <span class="gl-pill" data-tone="{{ $glSt === 'succeeded' ? 'ok' : ($glSt === 'failed' ? 'bad' : 'warn') }}">{{ $glSt === 'succeeded' ? 'Done' : ($glSt === 'failed' ? 'Failed' : 'Running') }}</span>
                                    </p>
                                    @if ($c->container_dn)<code class="gl-ev__dn">{{ $c->container_dn }}</code>@endif
                                    <p class="gl-ev__meta">
                                        <span>{{ $actors[$c->actor_user_id] ?? '-' }}</span>
                                        @if ($c->action === 'settings' && is_array($c->after))<span>{{ $c->after['loaded'] ?? 0 }} set, {{ $c->after['removed'] ?? 0 }} removed</span>
                                        @elseif (isset($c->before['name'], $c->after['name']))<span>{{ $c->before['name'] }} → {{ $c->after['name'] }}</span>
                                        @elseif ($c->action === 'computer_move' && isset($c->before['from']))<span>from <code>{{ $c->before['from'] }}</code></span>
                                        @elseif (in_array($c->action, ['ou_rename', 'ou_move'], true) && isset($c->before['dn']))<span>from <code>{{ $c->before['dn'] }}</code></span>@endif
                                        @if ($c->backup_path)<span>Backup kept on the DMS server.</span>@endif
                                        @if ($c->duration_ms)<span translate="no">{{ $c->duration_ms }} ms</span>@endif
                                    </p>
                                    @if ($c->error)<p class="gl-ev__err">{{ $c->error }}</p>@endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endforeach
        </div>
        <p class="gl-empty gl-card mu-lg" data-gl-none hidden><strong>No change matches</strong></p>
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-journal .gl-journal__bar { display: flex; flex-wrap: wrap; gap: 10px 12px; align-items: center; }
    html[data-ui="modern"] .gl-journal .gl-journal__bar .gl-search { flex: 1 1 240px; }
    html[data-ui="modern"] .gl-journal .gl-journal__days { display: grid; gap: 18px; }
    html[data-ui="modern"] .gl-journal .gl-day__h { font-size: .82rem; font-weight: 600; letter-spacing: .14em; color: var(--lg-text-2) !important; margin: 0 0 8px 8px; font-family: ui-monospace, "SF Mono", Consolas, monospace !important; }
    html[data-ui="modern"] .gl-journal .gl-day__list { display: grid; padding: 8px 6px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .gl-journal .gl-ev { position: relative; display: grid; grid-template-columns: 76px 14px minmax(0, 1fr); gap: 0 14px; padding: 12px 14px; border-radius: var(--lg-r-md); transition: background .2s; }
    html[data-ui="modern"] .gl-journal .gl-ev:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .gl-journal .gl-ev::before { content: ""; position: absolute; left: calc(14px + 76px + 14px + 6px); top: 28px; bottom: -14px; width: 2px; background: var(--lg-sep); }
    html[data-ui="modern"] .gl-journal .gl-ev:last-child::before { display: none; }
    html[data-ui="modern"] .gl-journal .gl-ev__t { font: 500 12px ui-monospace, "SF Mono", Consolas, monospace; color: var(--lg-text-3); padding-top: 3px; }
    html[data-ui="modern"] .gl-journal .gl-ev__dot { position: relative; z-index: 1; width: 12px; height: 12px; margin-top: 4px; border-radius: 50%; background: rgba(255, 255, 255, .55); box-shadow: 0 0 0 4px rgba(12, 12, 16, .55); }
    html[data-ui="modern"] .gl-journal .gl-ev__dot[data-tone="ok"] { background: var(--lg-ok); }
    html[data-ui="modern"] .gl-journal .gl-ev__dot[data-tone="bad"] { background: var(--lg-bad); }
    html[data-ui="modern"] .gl-journal .gl-ev__dot[data-tone="warn"] { background: var(--lg-warn); animation: gl-blink 1.6s ease-in-out infinite; }
    @keyframes gl-blink { 50% { opacity: .35; } }
    html[data-ui="modern"] .gl-journal .gl-ev__body { display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"] .gl-journal .gl-ev__what { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; font-size: 14.5px; color: #fff; }
    html[data-ui="modern"] .gl-journal .gl-ev__what strong { font-weight: 650; }
    html[data-ui="modern"] .gl-journal .gl-ev__dn { font-size: 11.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-journal .gl-ev__meta { display: flex; flex-wrap: wrap; gap: 2px 14px; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-journal .gl-ev__meta code { font-size: 11.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-journal .gl-ev__err { font-size: 12.5px; color: var(--lg-bad); overflow-wrap: anywhere; }
    @media (max-width: 640px) {
        html[data-ui="modern"] .gl-journal .gl-ev { grid-template-columns: 14px minmax(0, 1fr); padding: 12px 8px; }
        html[data-ui="modern"] .gl-journal .gl-ev__t { grid-column: 2; grid-row: 1; padding: 0; }
        html[data-ui="modern"] .gl-journal .gl-ev__dot { grid-column: 1; grid-row: 1 / span 2; }
        html[data-ui="modern"] .gl-journal .gl-ev__body { grid-column: 2; }
        html[data-ui="modern"] .gl-journal .gl-ev::before { left: 14px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-journal .gl-ev__dot { animation: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="gpo-history"]');
        if (!root) return;
        var find = root.querySelector('[data-gl-find]');
        var items = [].slice.call(root.querySelectorAll('.gl-ev'));
        var days = [].slice.call(root.querySelectorAll('[data-gl-day]'));
        var none = root.querySelector('[data-gl-none]');
        var mode = 'all';
        function apply() {
            var q = find ? find.value.trim().toLowerCase() : '';
            var shown = 0;
            items.forEach(function (li) {
                var ok = (mode === 'all' || li.getAttribute('data-gl-st') === mode) && (q === '' || li.getAttribute('data-gl-text').indexOf(q) !== -1);
                li.hidden = !ok;
                if (ok) shown++;
            });
            days.forEach(function (d) { d.hidden = !d.querySelector('.gl-ev:not([hidden])'); });
            if (none) none.hidden = shown !== 0;
        }
        if (find) find.addEventListener('input', apply);
        [].forEach.call(root.querySelectorAll('[data-gl-filter]'), function (b) {
            b.addEventListener('click', function () {
                mode = b.getAttribute('data-gl-filter');
                [].forEach.call(root.querySelectorAll('[data-gl-filter]'), function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                apply();
            });
        });
    })();
</script>
