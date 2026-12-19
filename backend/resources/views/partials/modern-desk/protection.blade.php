{{--
    Modern view, Workstation Protection: the "Vault". Included by admin/protection/overview.blade.php, which passes the real numbers
    ($groupCounts, $groupLinks, $tasks, $total) it already computed for its classic tiles, so both show the same counts and links.
    Shown only in the modern view (.mu-only). The classic count tiles and the task buttons are hidden there because the vault carries the
    same numbers, the same links and the same permission-filtered actions; everything else (the experimental line, approvals,
    needs-attention list, details) stays, restyled as glass.
--}}
@php
    use App\Support\Protection\PlainStatus;

    $muGroups = [
        PlainStatus::GROUP_PROTECTED => ['r' => 190, 'color' => '#34d399', 'dot' => '#34d399'],
        PlainStatus::GROUP_MAINTENANCE => ['r' => 162, 'color' => '#f4f4f5', 'dot' => '#f4f4f5'],
        PlainStatus::GROUP_ATTENTION => ['r' => 134, 'color' => '#fbbf24', 'dot' => '#fbbf24'],
        PlainStatus::GROUP_OFFLINE => ['r' => 106, 'color' => '#71717a', 'dot' => '#a1a1aa'],
    ];
    $muTotal = max(0, (int) $total);
    $muTicks = range(0, 35);
    $muProtectedPct = $muTotal > 0 ? (int) round(((int) ($groupCounts[PlainStatus::GROUP_PROTECTED] ?? 0)) / $muTotal * 100) : null;
    $muNext = $overview['upcoming_schedules'][0] ?? null;
    $muNextAt = $muNext ? \App\Services\Protection\ProtectionTime::parse($muNext['next_run_at']) : null;
    $muEngine = $overview['engine_versions'] ?? [];
    $muActive = $muEngine['active_release'] ?? null;
    $muOutdated = (int) ($muEngine['outdated'] ?? 0);
@endphp

@include('partials.modern-desk.protection-admin-strip', ['stats' => [
    ['label' => 'Confirmed protected', 'value' => $muProtectedPct === null ? '-' : $muProtectedPct.'%', 'tone' => $muProtectedPct === null ? null : ($muProtectedPct >= 90 ? 'ok' : 'warn'), 'href' => $groupLinks[PlainStatus::GROUP_PROTECTED]],
    ['label' => 'Next maintenance window', 'value' => $muNextAt ? $muNextAt->setTimezone(config('app.timezone', 'UTC'))->locale(app()->getLocale())->translatedFormat('j M, H:i') : 'None', 'hint' => $muNext['name'] ?? null, 'href' => $muNext ? route('admin.protection.schedules.show', ['scheduleId' => $muNext['id']]) : route('admin.protection.schedules')],
    ['label' => 'Engine', 'value' => $muActive ? $muActive['version'] : 'None', 'tone' => $muActive ? ($muOutdated > 0 ? 'warn' : 'ok') : 'warn', 'hint' => $muActive && $muOutdated > 0 ? 'Some PCs run another version' : null, 'href' => route('admin.protection.releases')],
    ['label' => 'Approvals waiting', 'value' => number_format((int) $pendingApprovals), 'tone' => $pendingApprovals > 0 ? 'warn' : 'ok', 'href' => route('admin.protection.recovery').'#approvals'],
]])

<section class="mu-only mu-desk-protection" data-mu-desk="protection" aria-label="Protection vault">
    <div class="mu-protection-stage mu-lg">
        <div class="mu-protection-vault">
            <div class="mu-protection-shimmer" aria-hidden="true"></div>
            <svg class="mu-protection-svg" viewBox="0 0 440 440" role="group" aria-label="Computers by protection state">
                <defs>
                    <radialGradient id="mu-protection-door" cx="50%" cy="40%" r="65%">
                        <stop offset="0" stop-color="rgba(255, 255, 255, .16)" />
                        <stop offset="1" stop-color="rgba(20, 20, 26, .6)" />
                    </radialGradient>
                </defs>
                <circle class="mu-protection-halo" cx="220" cy="220" r="214" />
                @foreach ($muGroups as $group => $ring)
                    @php $count = (int) ($groupCounts[$group] ?? 0); $share = $muTotal > 0 ? round($count / $muTotal * 100, 2) : 0; @endphp
                    <circle class="mu-protection-track" cx="220" cy="220" r="{{ $ring['r'] }}" />
                    <a href="{{ $groupLinks[$group] }}" data-mu-ring="{{ $group }}" aria-label="{{ PlainStatus::GROUP_LABELS[$group] }}: {{ $count }}">
                        <circle class="mu-protection-arc" cx="220" cy="220" r="{{ $ring['r'] }}" pathLength="100" stroke-dasharray="{{ $share }} 100" style="stroke: {{ $ring['color'] }}; animation-delay: {{ 200 + $loop->index * 160 }}ms" />
                    </a>
                @endforeach
                <g class="mu-protection-dial" aria-hidden="true">
                    <circle cx="220" cy="220" r="92" class="mu-protection-dial__edge" />
                    @foreach ($muTicks as $t)
                        <line x1="220" y1="132" x2="220" y2="{{ $t % 3 === 0 ? 144 : 138 }}" transform="rotate({{ $t * 10 }} 220 220)" />
                    @endforeach
                </g>
                <circle class="mu-protection-door" cx="220" cy="220" r="84" fill="url(#mu-protection-door)" />
            </svg>
            <div class="mu-protection-core">
                <x-icon name="shield-check" :size="28" />
                <strong translate="no">{{ number_format($muTotal) }}</strong>
                <span>{{ \Illuminate\Support\Str::plural('computer', $muTotal) }}</span>
            </div>
        </div>

        <div class="mu-protection-panel">
            <h2>Protection vault</h2>
            <p class="mu-protection-sub">Select a ring or a count to see which computers.</p>
            <ul class="mu-protection-legend">
                @foreach ($muGroups as $group => $ring)
                    @php $count = (int) ($groupCounts[$group] ?? 0); $pct = $muTotal > 0 ? round($count / $muTotal * 100) : 0; @endphp
                    <li style="--mu-dot: {{ $ring['dot'] }}; --mu-pct: {{ $pct }}%; --mu-i: {{ $loop->index }}">
                        <a href="{{ $groupLinks[$group] }}" data-count-group="{{ $group }}">
                            <span class="mu-protection-swatch"></span>
                            <span class="mu-protection-legend__text"><strong>{{ PlainStatus::GROUP_LABELS[$group] }}</strong><small>{{ PlainStatus::GROUP_HINTS[$group] }}</small><i class="mu-protection-share" aria-hidden="true"></i></span>
                            <b translate="no">{{ number_format($count) }}</b>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    @if ($tasks !== [])
        <nav class="mu-protection-controls" aria-label="What do you want to do?">
            @foreach ($tasks as $i => $task)
                <a href="{{ $task['href'] }}" class="mu-protection-control mu-lg" style="--mu-i: {{ $i }}">
                    <span class="mu-protection-control__disc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $task['icon'] !!}</svg></span>
                    <span class="mu-protection-control__text"><strong>{{ $task['label'] }}</strong><small>{{ $task['hint'] }}</small></span>
                </a>
            @endforeach
        </nav>
    @endif
</section>

<style>
    html[data-ui="modern"] .protection-shell section[aria-label="How many computers are in each state"],
    html[data-ui="modern"] .protection-shell section[aria-labelledby="tasks-heading"] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-protection { display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 16px; margin-bottom: 4px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-protection-stage {
        display: grid; grid-template-columns: minmax(280px, 440px) minmax(0, 1fr); gap: 34px; align-items: center; padding: 30px 36px; border-radius: var(--lg-r-xl);
        animation: mu-protection-in .7s var(--lg-spring) backwards;
    }
    @keyframes mu-protection-in { from { opacity: 0; transform: translateY(18px) scale(.97); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-vault { position: relative; width: 100%; max-width: 440px; aspect-ratio: 1; margin: 0 auto; }
    html[data-ui="modern"] .mu-protection-svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; animation: mu-protection-door-in 1s var(--lg-spring) backwards; }
    @keyframes mu-protection-door-in { from { opacity: 0; transform: rotate(-40deg) scale(.84); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-halo { fill: none; stroke: rgba(255, 255, 255, .22); stroke-width: 1; stroke-dasharray: 3 7; transform-origin: 220px 220px; animation: mu-protection-spin 90s linear infinite; }
    html[data-ui="modern"] .mu-protection-track { fill: none; stroke: rgba(255, 255, 255, .08); stroke-width: 16; }
    html[data-ui="modern"] .mu-protection-svg a { cursor: pointer; outline: none; }
    html[data-ui="modern"] .mu-protection-arc { fill: none; stroke-width: 16; stroke-linecap: round; transform: rotate(-90deg); transform-origin: 220px 220px; transition: stroke-width .25s var(--lg-spring); animation: mu-protection-arc-in 1.3s var(--lg-spring) both; }
    @keyframes mu-protection-arc-in { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-protection-svg a:hover .mu-protection-arc, html[data-ui="modern"] .mu-protection-svg a:focus-visible .mu-protection-arc { stroke-width: 21; }
    html[data-ui="modern"] .mu-protection-dial { transform-origin: 220px 220px; animation: mu-protection-spin 80s linear infinite; }
    html[data-ui="modern"] .mu-protection-dial line { stroke: rgba(255, 255, 255, .5); stroke-width: 2; stroke-linecap: round; }
    html[data-ui="modern"] .mu-protection-dial__edge { fill: none; stroke: rgba(255, 255, 255, .24); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-protection-door { stroke: rgba(255, 255, 255, .4); stroke-width: 1.5; }
    @keyframes mu-protection-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-protection-shimmer {
        position: absolute; inset: 2%; border-radius: 50%; pointer-events: none; mix-blend-mode: screen; opacity: .22;
        background: conic-gradient(from 0deg, transparent 0 62%, rgba(255, 255, 255, .16) 88%, rgba(255, 255, 255, .3) 99%, transparent 100%);
        -webkit-mask: radial-gradient(circle, transparent 36%, #000 38%, #000 100%); mask: radial-gradient(circle, transparent 36%, #000 38%, #000 100%);
        animation: mu-protection-spin 8s linear infinite;
    }
    html[data-ui="modern"] .mu-protection-core { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; pointer-events: none; text-align: center; }
    html[data-ui="modern"] .mu-protection-core .ds-icon { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-protection-core strong { font-size: clamp(2.2rem, 6vw, 3.2rem); font-weight: 700; line-height: 1.05; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-protection-core span { font-size: 12px; font-weight: 600; color: var(--lg-text-3); letter-spacing: .1em; text-transform: uppercase; }

    html[data-ui="modern"] .mu-protection-panel h2 { margin: 0; font-size: clamp(1.6rem, 3vw, 2.2rem); font-weight: 700; letter-spacing: -.035em; }
    html[data-ui="modern"] .mu-protection-sub { margin: 6px 0 18px; font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-protection-legend { list-style: none; margin: 0; padding: 4px; display: grid; border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .18); }
    html[data-ui="modern"] .mu-protection-legend li { animation: mu-protection-row-in .55s var(--lg-spring) backwards; animation-delay: calc(350ms + var(--mu-i, 0) * 90ms); }
    html[data-ui="modern"] .mu-protection-legend li + li { box-shadow: 0 -1px 0 var(--lg-sep); }
    @keyframes mu-protection-row-in { from { opacity: 0; transform: translateX(16px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-legend a:is(:link, :visited) { display: flex; align-items: center; gap: 14px; padding: 12px 16px; border-radius: var(--lg-r-md); color: var(--lg-text); text-decoration: none; transition: background .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-protection-legend a:hover { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .mu-protection-legend a:active { transform: scale(.98); }
    html[data-ui="modern"] .mu-protection-legend a:focus-visible { outline: 2px solid var(--lg-text); outline-offset: -2px; }
    html[data-ui="modern"] .mu-protection-swatch { flex: none; width: 12px; height: 12px; border-radius: 50%; background: var(--mu-dot); }
    html[data-ui="modern"] .mu-protection-legend__text { display: grid; gap: 1px; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"] .mu-protection-legend__text strong { font-size: 15px; font-weight: 600; }
    html[data-ui="modern"] .mu-protection-legend__text small { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-protection-share { display: block; height: 3px; margin-top: 6px; border-radius: 3px; background: linear-gradient(90deg, var(--mu-dot) var(--mu-pct), rgba(255, 255, 255, .1) var(--mu-pct)); transform-origin: left; animation: mu-protection-share-in 1s var(--lg-spring) .5s both; }
    @keyframes mu-protection-share-in { from { transform: scaleX(0); } }
    html[data-ui="modern"] .mu-protection-legend b { font-size: 1.8rem; font-weight: 700; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .mu-protection-controls { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 12px; }
    html[data-ui="modern"] .mu-protection-control:is(:link, :visited) {
        display: flex; align-items: center; gap: 14px; padding: 14px 18px; border-radius: 999px; text-decoration: none; color: var(--lg-text) !important;
        animation: mu-protection-control-in .6s var(--lg-spring) backwards; animation-delay: calc(450ms + var(--mu-i, 0) * 80ms); transition: transform .3s var(--lg-spring);
    }
    @keyframes mu-protection-control-in { from { opacity: 0; transform: translateY(24px) scale(.94); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-protection-control:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-protection-control:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-protection-control:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] .mu-protection-control__disc { flex: none; display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-protection-control__disc svg { width: 22px; height: 22px; }
    html[data-ui="modern"] .mu-protection-control__text { display: grid; gap: 1px; min-width: 0; }
    html[data-ui="modern"] .mu-protection-control__text strong { font-size: 14.5px; font-weight: 600; }
    html[data-ui="modern"] .mu-protection-control__text small { font-size: 12.5px; line-height: 1.3; color: var(--lg-text-2); }

    @media (max-width: 900px) {
        html[data-ui="modern"] .mu-protection-stage { grid-template-columns: minmax(0, 1fr); padding: 20px 14px; gap: 18px; overflow: hidden; }
        html[data-ui="modern"] .mu-protection-vault { max-width: 340px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-protection, html[data-ui="modern"] .mu-desk-protection * { animation: none !important; transition: none !important; }
    }
</style>
