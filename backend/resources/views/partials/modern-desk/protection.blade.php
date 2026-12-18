{{--
    Modern view, Workstation Protection: the "Vault". Included by admin/protection/overview.blade.php, which passes the real numbers
    ($groupCounts, $groupLinks, $tasks, $total) it already computed for its classic tiles, so both show the same counts and links.
    Shown only in the modern view (.mu-only). The classic count tiles and the task buttons are hidden there because the vault carries the
    same numbers, the same links and the same permission-filtered actions; everything else (the experimental line, approvals,
    needs-attention list, details) stays.
--}}
@php
    use App\Support\Protection\PlainStatus;

    $muGroups = [
        PlainStatus::GROUP_PROTECTED => ['r' => 190, 'color' => 'rgba(255,255,255,.95)', 'dot' => '#34d399'],
        PlainStatus::GROUP_MAINTENANCE => ['r' => 162, 'color' => 'rgba(255,255,255,.7)', 'dot' => '#38bdf8'],
        PlainStatus::GROUP_ATTENTION => ['r' => 134, 'color' => 'rgba(255,255,255,.5)', 'dot' => '#fbbf24'],
        PlainStatus::GROUP_OFFLINE => ['r' => 106, 'color' => 'rgba(255,255,255,.3)', 'dot' => '#94a3b8'],
    ];
    $muTotal = max(0, (int) $total);
    $muTaskCount = count($tasks);
    $muTicks = range(0, 35);
@endphp

<section class="mu-only mu-desk-protection" data-mu-desk="protection" aria-label="Protection vault">
    <div class="mu-protection-stage">
        {{-- The vault: one ring per state, the arc length is that state's share of the enrolled computers. --}}
        <div class="mu-protection-vault">
            <div class="mu-protection-shimmer" aria-hidden="true"></div>
            <svg class="mu-protection-svg" viewBox="0 0 440 440" role="group" aria-label="Computers by protection state">
                <defs>
                    <radialGradient id="mu-protection-door" cx="50%" cy="40%" r="65%">
                        <stop offset="0" stop-color="rgba(255, 255, 255, .14)" />
                        <stop offset="1" stop-color="rgba(20, 24, 32, .55)" />
                    </radialGradient>
                </defs>
                <circle class="mu-protection-halo" cx="220" cy="220" r="214" />
                @foreach ($muGroups as $group => $ring)
                    @php $count = (int) ($groupCounts[$group] ?? 0); $share = $muTotal > 0 ? round($count / $muTotal * 100, 2) : 0; @endphp
                    <circle class="mu-protection-track" cx="220" cy="220" r="{{ $ring['r'] }}" />
                    <a href="{{ $groupLinks[$group] }}" data-mu-ring="{{ $group }}">
                        <circle class="mu-protection-arc" cx="220" cy="220" r="{{ $ring['r'] }}" pathLength="100" stroke-dasharray="{{ $share }} 100" style="stroke: {{ $ring['color'] }}; color: {{ $ring['color'] }}; animation-delay: {{ 200 + $loop->index * 160 }}ms" />
                    </a>
                @endforeach
                <g class="mu-protection-dial" aria-hidden="true">
                    <circle cx="220" cy="220" r="92" class="mu-protection-dial__edge" />
                    @foreach ($muTicks as $t)
                        <line x1="220" y1="132" x2="220" y2="{{ $t % 3 === 0 ? 144 : 138 }}" transform="rotate({{ $t * 10 }} 220 220)" />
                    @endforeach
                </g>
                <circle class="mu-protection-door" cx="220" cy="220" r="84" fill="url(#mu-protection-door)" />
                <g class="mu-protection-spokes" aria-hidden="true">
                    <path d="M220 150v22M220 268v22M150 220h22M268 220h22" />
                </g>
            </svg>
            <div class="mu-protection-core">
                <x-icon name="shield-check" :size="30" />
                <strong translate="no">{{ number_format($muTotal) }}</strong>
                <span>{{ \Illuminate\Support\Str::plural('computer', $muTotal) }}</span>
            </div>
        </div>

        {{-- The same four numbers and links as the classic boxes. --}}
        <div class="mu-protection-panel">
            <h2><x-icon name="lock" :size="20" /> <span>Protection vault</span></h2>
            <p class="mu-protection-sub">Select a ring or a count to see which computers.</p>
            <ul class="mu-protection-legend">
                @foreach ($muGroups as $group => $ring)
                    @php $count = (int) ($groupCounts[$group] ?? 0); @endphp
                    <li style="--mu-c: {{ $ring['color'] }}; --mu-dot: {{ $ring['dot'] }}">
                        <a href="{{ $groupLinks[$group] }}" data-count-group="{{ $group }}">
                            <span class="mu-protection-swatch"></span>
                            <span class="mu-protection-legend__text"><strong>{{ PlainStatus::GROUP_LABELS[$group] }}</strong><small>{{ PlainStatus::GROUP_HINTS[$group] }}</small></span>
                            <b translate="no">{{ number_format($count) }}</b>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    @if ($tasks !== [])
        {{-- The classic "What do you want to do?" buttons, as round controls on an arc below the vault. --}}
        <nav class="mu-protection-controls" aria-label="What do you want to do?">
            @foreach ($tasks as $i => $task)
                @php $t = $muTaskCount > 1 ? ($i / ($muTaskCount - 1)) * 2 - 1 : 0; @endphp
                <a href="{{ $task['href'] }}" class="mu-protection-control" style="--mu-dy: {{ round($t * $t * 26, 1) }}px; --mu-i: {{ $i }}">
                    <span class="mu-protection-control__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $task['icon'] !!}</svg></span>
                    <span class="mu-protection-control__label">{{ $task['label'] }}</span>
                    <small>{{ $task['hint'] }}</small>
                </a>
            @endforeach
        </nav>
    @endif
</section>

<style>
    {{-- The vault replaces the classic count boxes and task buttons (same numbers, same links, same permissions). --}}
    html[data-ui="modern"] .protection-shell section[aria-label="How many computers are in each state"],
    html[data-ui="modern"] .protection-shell section[aria-labelledby="tasks-heading"] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-protection {
        display: grid !important; gap: 18px; margin-bottom: 8px; color: #f1f3f6; --mu-line: rgba(255, 255, 255, .4);
        animation: mu-protection-in .6s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes mu-protection-in { from { opacity: 0; transform: scale(.96); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-stage {
        display: grid; grid-template-columns: minmax(300px, 460px) minmax(0, 1fr); gap: 28px; align-items: center; justify-content: center;
        padding: 26px 30px; border-radius: 22px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .38);
        background: rgba(34, 38, 48, .42);
        box-shadow: 0 20px 50px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .18);
        -webkit-backdrop-filter: blur(22px) saturate(1.2); backdrop-filter: blur(22px) saturate(1.2);
    }
    html[data-ui="modern"] .mu-protection-vault { position: relative; width: 100%; max-width: 460px; aspect-ratio: 1; margin: 0 auto; }
    html[data-ui="modern"] .mu-protection-svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; animation: mu-protection-door-in 1s cubic-bezier(.2, .8, .2, 1) both; }
    @keyframes mu-protection-door-in { from { opacity: 0; transform: rotate(-40deg) scale(.82); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-halo { fill: none; stroke: rgba(255, 255, 255, .28); stroke-width: 1; stroke-dasharray: 3 7; transform-origin: 220px 220px; animation: mu-protection-spin 90s linear infinite; }
    html[data-ui="modern"] .mu-protection-track { fill: none; stroke: rgba(255, 255, 255, .07); stroke-width: 16; }
    html[data-ui="modern"] .mu-protection-svg a { cursor: pointer; }
    html[data-ui="modern"] .mu-protection-arc {
        fill: none; stroke-width: 16; transform: rotate(-90deg); transform-origin: 220px 220px; transition: stroke-width .2s, filter .2s;
        animation: mu-protection-arc-in 1.3s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes mu-protection-arc-in { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-protection-svg a:hover .mu-protection-arc { stroke-width: 21; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .5)); }
    html[data-ui="modern"] .mu-protection-dial { transform-origin: 220px 220px; animation: mu-protection-spin 70s linear infinite; }
    html[data-ui="modern"] .mu-protection-dial line { stroke: rgba(255, 255, 255, .6); stroke-width: 2; stroke-linecap: round; }
    html[data-ui="modern"] .mu-protection-dial__edge { fill: none; stroke: rgba(255, 255, 255, .3); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-protection-door { stroke: rgba(255, 255, 255, .45); stroke-width: 2; filter: drop-shadow(0 0 10px rgba(255, 255, 255, .18)); animation: mu-protection-breathe 4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-protection-spokes { transform-origin: 220px 220px; animation: mu-protection-spin 40s linear infinite reverse; }
    html[data-ui="modern"] .mu-protection-spokes path { stroke: rgba(255, 255, 255, .3); stroke-width: 3; stroke-linecap: round; fill: none; }
    @keyframes mu-protection-spin { to { transform: rotate(360deg); } }
    @keyframes mu-protection-breathe { 50% { filter: drop-shadow(0 0 18px rgba(255, 255, 255, .3)); } }
    html[data-ui="modern"] .mu-protection-shimmer {
        position: absolute; inset: 2%; border-radius: 50%; pointer-events: none; mix-blend-mode: screen; opacity: .3;
        background: conic-gradient(from 0deg, transparent 0 62%, rgba(255, 255, 255, 0) 62%, rgba(255, 255, 255, .2) 88%, rgba(255, 255, 255, .35) 99%, transparent 100%);
        -webkit-mask: radial-gradient(circle, transparent 36%, #000 38%, #000 100%); mask: radial-gradient(circle, transparent 36%, #000 38%, #000 100%);
        animation: mu-protection-spin 7s linear infinite;
    }
    html[data-ui="modern"] .mu-protection-core { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 0; pointer-events: none; text-align: center; }
    html[data-ui="modern"] .mu-protection-core .ds-icon { color: #fff; }
    html[data-ui="modern"] .mu-protection-core strong { font-size: clamp(2rem, 6vw, 2.9rem); line-height: 1.05; color: #fff; font-variant-numeric: tabular-nums; text-shadow: 0 1px 6px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .mu-protection-core span { font-size: 13px; color: rgba(255, 255, 255, .7); letter-spacing: .08em; text-transform: uppercase; }

    html[data-ui="modern"] .mu-protection-panel h2 { display: flex; align-items: center; gap: 10px; margin: 0; font-size: 1.5rem; font-weight: 650; color: #fff; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-protection-panel h2 .ds-icon { color: #fff; }
    html[data-ui="modern"] .mu-protection-sub { margin: 6px 0 18px; font-size: 14px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-protection-legend { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-protection-legend li { animation: mu-protection-row-in .5s cubic-bezier(.2, .8, .2, 1) both; }
    html[data-ui="modern"] .mu-protection-legend li:nth-child(1) { animation-delay: .35s; }
    html[data-ui="modern"] .mu-protection-legend li:nth-child(2) { animation-delay: .45s; }
    html[data-ui="modern"] .mu-protection-legend li:nth-child(3) { animation-delay: .55s; }
    html[data-ui="modern"] .mu-protection-legend li:nth-child(4) { animation-delay: .65s; }
    @keyframes mu-protection-row-in { from { opacity: 0; transform: translateX(16px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-legend a:is(:link, :visited) {
        display: flex; align-items: center; gap: 14px; padding: 12px 16px; border-radius: 14px; color: #f4f6f9 !important; text-decoration: none;
        border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3); background: rgba(255, 255, 255, .07);
        transition: transform .2s, background .2s, box-shadow .2s, border-color .2s;
    }
    html[data-ui="modern"] .mu-protection-legend a:hover { transform: translateX(4px); background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .34); }
    html[data-ui="modern"] .mu-protection-swatch { flex: none; width: 12px; height: 12px; border-radius: 50%; background: var(--mu-dot, var(--mu-c)); }
    html[data-ui="modern"] .mu-protection-legend__text { display: grid; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"] .mu-protection-legend__text strong { font-size: 15px; color: #fff; }
    html[data-ui="modern"] .mu-protection-legend__text small { font-size: 12.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .mu-protection-legend b { font-size: 1.7rem; font-weight: 700; color: #fff; font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .mu-protection-controls { display: flex; flex-wrap: wrap; justify-content: center; align-items: flex-start; gap: 18px 30px; padding: 4px 10px 26px; }
    html[data-ui="modern"] .mu-protection-control:is(:link, :visited) {
        display: grid; justify-items: center; gap: 6px; width: 150px; text-align: center; text-decoration: none; color: #f4f6f9 !important;
        transform: translateY(var(--mu-dy, 0)); animation: mu-protection-control-in .6s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(500ms + var(--mu-i, 0) * 110ms);
    }
    @keyframes mu-protection-control-in { from { opacity: 0; transform: translateY(40px) scale(.7); } to { opacity: 1; transform: translateY(var(--mu-dy, 0)); } }
    html[data-ui="modern"] .mu-protection-control__disc {
        display: grid; place-items: center; width: 70px; height: 70px; border-radius: 50%; color: #fff;
        background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .5);
        -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
        box-shadow: 0 6px 18px rgba(0, 0, 0, .25), inset 0 1px 0 rgba(255, 255, 255, .3); transition: transform .2s, box-shadow .2s, color .2s, background .2s;
    }
    html[data-ui="modern"] .mu-protection-control__disc svg { width: 30px; height: 30px; }
    html[data-ui="modern"] a.mu-protection-control:hover .mu-protection-control__disc { transform: scale(1.12) rotate(-6deg); color: #fff; background: rgba(255, 255, 255, .2); box-shadow: 0 8px 22px rgba(0, 0, 0, .3), 0 0 16px rgba(255, 255, 255, .2), inset 0 1px 0 rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-protection-control__label { font-size: 14px; font-weight: 650; color: #fff; }
    html[data-ui="modern"] .mu-protection-control small { font-size: 12px; line-height: 1.3; color: rgba(255, 255, 255, .68); }

    @media (max-width: 900px) {
        html[data-ui="modern"] .mu-protection-stage { grid-template-columns: minmax(0, 1fr); padding: 18px 14px; gap: 18px; }
        html[data-ui="modern"] .mu-protection-controls { gap: 16px 12px; }
        html[data-ui="modern"] .mu-protection-control:is(:link, :visited) { --mu-dy: 0px; width: 130px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-protection, html[data-ui="modern"] .mu-desk-protection * { animation: none !important; transition: none !important; }
    }
</style>
