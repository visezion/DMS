{{--
    Modern view, Protection > Rooms and groups: the "Room tiles". Included by admin/protection/groups.blade.php with its $groups (one page of
    summaries), $can and $search. Each room is a glass tile with a gauge ring (the share of confirmed protected computers, the ring is cut
    in the state colors), the count per state in words, and the same two links as the classic card. Shown only in the modern view
    (.mu-only); the classic cards are hidden there because every fact of a card is on its tile.
--}}
@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $muTone = [
        'protected' => ['#34d399', 0], 'maintenance' => ['#f4f4f5', 1], 'pending_restart' => ['#fbbf24', 2], 'unprotected' => ['#f59e0b', 2],
        'error' => ['#fb7185', 3], 'unsupported' => ['#a1a1aa', 4], 'offline' => ['#71717a', 5], 'unknown' => ['#52525b', 6],
    ];
    $muOrder = collect(ProtectionStatus::DISPLAY_STATUSES)->sortBy(fn ($k) => $muTone[$k][1] ?? 9)->values()->all();
@endphp

<section class="mu-only mu-pg" data-mu-desk="protection-groups" aria-label="Room tiles">
    @forelse ($groups as $group)
        @php
            $count = (int) $group['device_count'];
            $byStatus = (array) ($group['by_status'] ?? []);
            $attention = (int) (($byStatus['unprotected'] ?? 0) + ($byStatus['pending_restart'] ?? 0) + ($byStatus['error'] ?? 0));
            $cursor = 0.0;
            $stops = [];
            foreach ($muOrder as $key) {
                $n = (int) ($byStatus[$key] ?? 0);
                if ($n === 0 || $count === 0) { continue; }
                $end = $cursor + $n / $count * 360;
                $stops[] = ($muTone[$key][0] ?? '#52525b').' '.round($cursor, 2).'deg '.round($end, 2).'deg';
                $cursor = $end;
            }
            $ring = $stops === [] ? 'rgba(255,255,255,.12)' : 'conic-gradient('.implode(', ', $stops).')';
            $percent = $group['protected_percent'];
        @endphp
        <article class="mu-pg-tile mu-lg" data-mu-group-row="{{ $group['group_id'] ?? 'ungrouped' }}" data-attention="{{ $attention > 0 ? 1 : 0 }}" style="--mu-i: {{ $loop->index }}">
            <div class="mu-pg-gauge" role="img" aria-label="{{ $group['name'] }}: {{ \App\Support\Admin\UiText::t('status of '.$count.' devices') }}">
                <i class="mu-pg-ring" style="background: {{ $ring }}"></i>
                <span class="mu-pg-gauge__text"><b translate="no">{{ $percent === null ? '-' : (int) round($percent).'%' }}</b><small>protected</small></span>
            </div>
            <div class="mu-pg-body">
                <h3>
                    @if ($group['group_id'])<a href="{{ route('admin.protection.groups.show', ['groupId' => $group['group_id']]) }}">{{ $group['name'] }}</a>@else{{ $group['name'] }}@endif
                </h3>
                @if ($group['description'])<p class="mu-pg-desc">{{ $group['description'] }}</p>@endif
                <p class="mu-pg-count"><b translate="no">{{ number_format($count) }}</b> <span>{{ \Illuminate\Support\Str::plural('computer', $count) }}</span>@if ($attention > 0) <em class="mu-pg-flag"><i aria-hidden="true"></i><span>Needs attention</span></em>@endif</p>
                @if ($count > 0)
                    <ul class="mu-pg-legend">
                        @foreach ($muOrder as $key)
                            @if (($byStatus[$key] ?? 0) > 0)
                                <li><i style="background: {{ $muTone[$key][0] ?? '#52525b' }}" aria-hidden="true"></i><span>{{ ProtectionFormat::statusLabel($key) }}</span> <b translate="no">{{ number_format((int) $byStatus[$key]) }}</b></li>
                            @endif
                        @endforeach
                    </ul>
                @else
                    <p class="mu-pg-desc">{{ $group['group_id'] ? 'This group has no devices.' : 'Every device belongs to at least one group.' }}</p>
                @endif
                <div class="mu-pg-actions">
                    @if ($group['group_id'])
                        <a href="{{ route('admin.protection.groups.show', ['groupId' => $group['group_id']]) }}" class="mu-pg-btn mu-pg-btn--primary">Members and actions</a>
                        <a href="{{ route('admin.protection.devices', ['group_id' => $group['group_id']]) }}" class="mu-pg-btn">Open as device list</a>
                    @elseif ($can['groups_read'])
                        <a href="{{ route('admin.groups') }}" class="mu-pg-btn">Manage groups</a>
                    @endif
                </div>
            </div>
        </article>
    @empty
        <div class="mu-pg-empty mu-lg">
            <x-icon name="monitor" :size="30" />
            <p><strong>{{ $search !== '' ? 'No group matches that search' : 'There are no device groups yet' }}</strong></p>
            @if ($can['groups_read'])<p>Create groups on the <a href="{{ route('admin.groups') }}">Groups page</a> and add devices to them.</p>@endif
        </div>
    @endforelse
</section>

<style>
    html[data-ui="modern"] [data-x-classic-groups] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-pg { display: grid !important; grid-template-columns: repeat(auto-fill, minmax(min(100%, 410px), 1fr)); gap: 16px; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-pg-tile { display: grid; grid-template-columns: 116px minmax(0, 1fr); gap: 18px; padding: 20px; border-radius: var(--lg-r-xl); animation: mu-pg-rise .6s var(--lg-spring) backwards; animation-delay: calc(60ms + min(var(--mu-i, 0), 12) * 60ms); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-pg-tile:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-pg-gauge { position: relative; width: 116px; height: 116px; align-self: start; display: grid; place-items: center; }
    html[data-ui="modern"] .mu-pg-ring { position: absolute; inset: 0; border-radius: 50%; -webkit-mask: radial-gradient(farthest-side, transparent 68%, #000 70%); mask: radial-gradient(farthest-side, transparent 68%, #000 70%); animation: mu-pg-draw 1.1s var(--lg-spring) backwards; animation-delay: calc(200ms + min(var(--mu-i, 0), 12) * 60ms); }
    html[data-ui="modern"] .mu-pg-gauge::before { content: ""; position: absolute; inset: 0; border-radius: 50%; border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pg-gauge__text { display: grid; justify-items: center; line-height: 1.1; }
    html[data-ui="modern"] .mu-pg-gauge__text b { font-size: 1.45rem; font-weight: 700; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pg-gauge__text small { font-size: 11px; color: var(--lg-text-3); letter-spacing: .04em; text-transform: uppercase; }
    html[data-ui="modern"] .mu-pg-body { min-width: 0; display: grid; gap: 8px; align-content: start; }
    html[data-ui="modern"] .mu-pg-body h3 { margin: 0; font-size: 1.3rem; font-weight: 700; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pg-body h3 a { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-pg-body h3 a:hover { text-decoration: underline; text-underline-offset: 4px; }
    html[data-ui="modern"] .mu-pg-desc { margin: 0; font-size: 13.5px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pg-count { margin: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pg-count b { color: var(--lg-text); font-size: 1.05rem; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pg-flag { display: inline-flex; align-items: center; gap: 6px; margin-left: 4px; padding: 2px 10px; border-radius: 999px; font-style: normal; font-size: 12px; font-weight: 600; color: var(--lg-warn); background: rgba(251, 191, 36, .14); }
    html[data-ui="modern"] .mu-pg-flag i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-warn); animation: mu-pg-pulse 2.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-pg-legend { list-style: none; margin: 0; padding: 0; display: grid; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-pg-legend li { display: flex; align-items: center; gap: 10px; padding: 7px 12px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pg-legend li + li { border-top: 1px solid var(--lg-sep); margin-left: 12px; padding-left: 0; }
    html[data-ui="modern"] .mu-pg-legend i { flex: none; width: 9px; height: 9px; border-radius: 50%; }
    html[data-ui="modern"] .mu-pg-legend span { flex: 1 1 auto; min-width: 0; }
    html[data-ui="modern"] .mu-pg-legend b { color: var(--lg-text); font-variant-numeric: tabular-nums; margin-right: 12px; }
    html[data-ui="modern"] .mu-pg-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
    html[data-ui="modern"] .mu-pg-btn:is(:link, :visited) { display: inline-flex; align-items: center; min-height: 36px; padding: 0 16px; border-radius: 999px; font-size: 13.5px; font-weight: 600; text-decoration: none; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .25s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-pg-btn:is(:link, :visited).mu-pg-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] .mu-pg-btn:hover { transform: scale(1.03); }
    html[data-ui="modern"] .mu-pg-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pg-btn:focus-visible, html[data-ui="modern"] .mu-pg-body h3 a:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .mu-pg-empty { grid-column: 1 / -1; display: grid; justify-items: center; gap: 6px; padding: 38px 20px; text-align: center; border-radius: var(--lg-r-xl); color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pg-empty a { color: var(--lg-text); }
    @keyframes mu-pg-rise { from { opacity: 0; transform: translateY(18px) scale(.97); } to { opacity: 1; transform: none; } }
    @keyframes mu-pg-draw { from { opacity: 0; transform: rotate(-120deg) scale(.8); } to { opacity: 1; transform: none; } }
    @keyframes mu-pg-pulse { 50% { opacity: .4; } }
    @media (max-width: 520px) {
        html[data-ui="modern"] .mu-pg-tile { grid-template-columns: minmax(0, 1fr); justify-items: start; padding: 16px; }
        html[data-ui="modern"] .mu-pg-gauge { width: 96px; height: 96px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-pg, html[data-ui="modern"] .mu-pg * { animation: none !important; transition: none !important; }
    }
</style>
