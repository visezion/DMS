{{--
    Modern view, Security hardening: the "Radar SOC". Included by admin/security-command-center.blade.php, which passes its real data:
    $summary (score, good, warning, info, warning_pressure, checked_at), $ordered (the checklist, open controls first),
    $criticalWarnings and $highWarnings. Blips are the open critical and high controls, placed from a hash of the control's title
    so they stay in the same spot on every load. Each feed line links to the control's own "Open settings" or "How to change it" target.
    Shown only in the modern view (.mu-only); the classic stat row is hidden there because this shows the same numbers, and the
    checklist cards below stay for the full details.
--}}
@php
    $muScore = max(0, min(100, (int) ($summary['score'] ?? 0)));
    $muScoreText = app()->getLocale() === 'tr' ? '%'.$muScore : $muScore.'%';
    $muTone = $criticalWarnings > 0 ? 'danger' : (($summary['warning'] ?? 0) > 0 ? 'warning' : 'success');
    $muTags = ['critical' => 'CRIT', 'high' => 'HIGH', 'medium' => 'MED', 'low' => 'LOW'];

    // Blips: one per open critical or high control. The angle comes from a hash of the title; critical sits on the inner ring, high on the outer.
    $muBlips = [];
    foreach ($ordered as $c) {
        $prio = strtolower((string) ($c['priority'] ?? ''));
        if (($c['status'] ?? '') !== 'warning' || ! in_array($prio, ['critical', 'high'], true)) {
            continue;
        }
        $h = crc32((string) ($c['title'] ?? ''));
        $angle = deg2rad($h % 360);
        $rad = $prio === 'critical' ? 0.40 + (($h >> 9) % 12) / 100 : 0.62 + (($h >> 9) % 22) / 100;
        $muBlips[] = [
            'x' => (int) round(50 + cos($angle) * $rad * 50),
            'y' => (int) round(50 + sin($angle) * $rad * 50),
            'prio' => $prio,
            'title' => (string) $c['title'],
            'url' => (string) $c['action_route'],
        ];
    }
@endphp

<section class="mu-only mu-desk-security" data-mu-desk="security" aria-label="Security radar">
    <div class="mu-security-radar-box">
        <div class="mu-security-radar" data-tone="{{ $muTone }}">
            <svg class="mu-security-grid" viewBox="0 0 200 200" aria-hidden="true" focusable="false">
                <circle cx="100" cy="100" r="98" />
                <circle cx="100" cy="100" r="74" />
                <circle cx="100" cy="100" r="50" />
                <circle cx="100" cy="100" r="26" />
                <path d="M100 2v196M2 100h196M31 31l138 138M169 31 31 169" />
            </svg>
            <div class="mu-security-sweep" aria-hidden="true"></div>
            @foreach ($muBlips as $b)
                <a class="mu-security-blip" data-prio="{{ $b['prio'] }}" href="{{ $b['url'] }}" style="left: {{ $b['x'] }}%; top: {{ $b['y'] }}%; animation-delay: {{ 600 + $loop->index * 140 }}ms" title="{{ $b['title'] }}"><span class="sr-only">{{ $b['title'] }}</span></a>
            @endforeach
            <div class="mu-security-mid">
                <strong translate="no">{{ $muScoreText }}</strong>
                <span>Security score</span>
            </div>
        </div>
        <ul class="mu-security-counts">
            <li data-k="crit"><i></i><b translate="no">{{ $criticalWarnings }}</b> <span>Critical open</span></li>
            <li data-k="high"><i></i><b translate="no">{{ $highWarnings }}</b> <span>High open</span></li>
            <li data-k="good"><i></i><b translate="no">{{ (int) $summary['good'] }}</b> <span>Good</span></li>
            <li data-k="info"><i></i><b translate="no">{{ (int) $summary['info'] }}</b> <span>Info</span></li>
        </ul>
    </div>

    <div class="mu-security-term" role="log" aria-label="Security checklist feed">
        <div class="mu-security-term__bar"><span class="mu-security-term__dots"><i></i><i></i><i></i></span> <span translate="no">dms-soc: security-audit</span></div>
        <div class="mu-security-term__body">
            <p class="mu-security-line mu-security-line--cmd" style="--mu-n: 0"><span translate="no">$ dms security --audit</span></p>
            @foreach ($ordered as $c)
                @php
                    $st = strtolower((string) ($c['status'] ?? 'info'));
                    $pr = strtolower((string) ($c['priority'] ?? 'medium'));
                    $state = $st === 'warning' ? 'OPEN' : ($st === 'good' ? 'OK' : 'INFO');
                @endphp
                <a class="mu-security-line" data-state="{{ $st }}" data-prio="{{ $pr }}" href="{{ $c['action_route'] }}" style="--mu-n: {{ $loop->iteration }}">
                    <span class="mu-security-line__tag">{{ $muTags[$pr] ?? 'MED' }}</span>
                    <span class="mu-security-line__title">{{ $c['title'] }}</span>
                    <span class="mu-security-line__dots" aria-hidden="true"></span>
                    <span class="mu-security-line__state">{{ $state }}</span>
                    <span class="mu-security-line__go">{{ $c['action_label'] }}</span>
                </a>
            @endforeach
            <p class="mu-security-line mu-security-line--end" style="--mu-n: {{ $ordered->count() + 1 }}">
                <span>Checked</span> <span translate="no">{{ $summary['checked_at'] }}</span> <span>·</span> <span>Warning pressure</span> <span translate="no">{{ app()->getLocale() === 'tr' ? str_replace('.', ',', (string) $summary['warning_pressure']) : $summary['warning_pressure'] }}%</span><span class="mu-security-caret" aria-hidden="true"></span>
            </p>
        </div>
    </div>
</section>

<style>
    {{-- The radar shows the score and the counts the classic stat row shows; the checklist cards below stay. --}}
    html[data-ui="modern"] .security-hardening-shell > .ds-stats { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-security {
        display: grid !important; grid-template-columns: minmax(300px, 440px) minmax(0, 1fr); gap: 20px; align-items: stretch; color: #ffe9ec;
        animation: mu-security-in .5s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes mu-security-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-security-radar-box, html[data-ui="modern"] .mu-security-term {
        border-radius: 16px; border: 1px solid rgba(var(--acc), .3); background: linear-gradient(165deg, rgba(26, 10, 14, .78), rgba(8, 6, 10, .88));
        box-shadow: 0 18px 44px rgba(0, 0, 0, .42), inset 0 1px 0 rgba(255, 255, 255, .06); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px);
    }
    html[data-ui="modern"] .mu-security-radar-box { display: grid; gap: 16px; padding: 20px; align-content: start; }

    html[data-ui="modern"] .mu-security-radar {
        --mu-t: 52, 211, 153; position: relative; width: 100%; max-width: 380px; aspect-ratio: 1; margin: 0 auto; border-radius: 50%; overflow: hidden;
        background: radial-gradient(circle, rgba(var(--mu-t), .12), rgba(4, 10, 8, .92) 72%); border: 2px solid rgba(var(--mu-t), .6);
        box-shadow: 0 0 34px rgba(var(--mu-t), .3), inset 0 0 40px rgba(var(--mu-t), .15);
    }
    html[data-ui="modern"] .mu-security-radar[data-tone="danger"] { --mu-t: 251, 113, 133; }
    html[data-ui="modern"] .mu-security-radar[data-tone="warning"] { --mu-t: 251, 191, 36; }
    html[data-ui="modern"] .mu-security-grid { position: absolute; inset: 0; width: 100%; height: 100%; fill: none; stroke: rgba(var(--mu-t), .3); stroke-width: .6; }
    html[data-ui="modern"] .mu-security-sweep {
        position: absolute; inset: 0; border-radius: 50%; pointer-events: none;
        background: conic-gradient(from 0deg, rgba(var(--mu-t), 0) 0deg, rgba(var(--mu-t), 0) 250deg, rgba(var(--mu-t), .34) 358deg, rgba(var(--mu-t), .9) 360deg);
        animation: mu-security-spin 4.5s linear infinite;
    }
    @keyframes mu-security-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-security-mid {
        position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); display: grid; justify-items: center; text-align: center; width: 34%; aspect-ratio: 1; place-content: center;
        border-radius: 50%; background: rgba(4, 8, 8, .82); border: 1px solid rgba(var(--mu-t), .55); box-shadow: 0 0 22px rgba(var(--mu-t), .35);
    }
    html[data-ui="modern"] .mu-security-mid strong { font-family: var(--mu-mono, ui-monospace, monospace); font-size: clamp(1.4rem, 5vw, 2.2rem); line-height: 1; color: #fff; text-shadow: 0 0 16px rgba(var(--mu-t), .9); }
    html[data-ui="modern"] .mu-security-mid span { margin-top: 4px; font-size: 11px; color: rgba(var(--mu-t), 1); letter-spacing: .06em; text-transform: uppercase; }
    html[data-ui="modern"] .mu-security-blip {
        position: absolute; width: 14px; height: 14px; margin: -7px 0 0 -7px; border-radius: 50%; z-index: 2; background: #fb7185;
        box-shadow: 0 0 12px 3px rgba(251, 113, 133, .85); animation: mu-security-blip-in .5s ease both, mu-security-ping 1.8s ease-out infinite 1.2s;
    }
    html[data-ui="modern"] .mu-security-blip[data-prio="high"] { background: #fbbf24; box-shadow: 0 0 12px 3px rgba(251, 191, 36, .8); width: 11px; height: 11px; margin: -5.5px 0 0 -5.5px; }
    html[data-ui="modern"] .mu-security-blip:hover { transform: scale(1.6); }
    @keyframes mu-security-blip-in { from { opacity: 0; transform: scale(0); } to { opacity: 1; transform: none; } }
    @keyframes mu-security-ping { 0% { outline: 0 solid rgba(251, 113, 133, .55); } 100% { outline: 14px solid rgba(251, 113, 133, 0); } }

    html[data-ui="modern"] .mu-security-counts { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 14px; font-size: 13px; color: #f1d6da; }
    html[data-ui="modern"] .mu-security-counts li { display: flex; align-items: center; gap: 8px; font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-security-counts i { width: 9px; height: 9px; border-radius: 50%; flex: none; background: #94a3b8; }
    html[data-ui="modern"] .mu-security-counts [data-k="crit"] i { background: #fb7185; box-shadow: 0 0 8px #fb7185; }
    html[data-ui="modern"] .mu-security-counts [data-k="high"] i { background: #fbbf24; box-shadow: 0 0 8px #fbbf24; }
    html[data-ui="modern"] .mu-security-counts [data-k="good"] i { background: #34d399; box-shadow: 0 0 8px #34d399; }
    html[data-ui="modern"] .mu-security-counts b { color: #fff; font-size: 1.1rem; min-width: 1.4ch; }

    html[data-ui="modern"] .mu-security-term { display: flex; flex-direction: column; min-width: 0; overflow: hidden; font-family: var(--mu-mono, ui-monospace, "Cascadia Mono", Consolas, monospace); }
    html[data-ui="modern"] .mu-security-term__bar { display: flex; align-items: center; gap: 12px; padding: 10px 14px; font-size: 12.5px; color: #c9a8ad; border-bottom: 1px solid rgba(var(--acc), .22); background: rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-security-term__dots { display: inline-flex; gap: 6px; }
    html[data-ui="modern"] .mu-security-term__dots i { width: 10px; height: 10px; border-radius: 50%; background: #fb7185; }
    html[data-ui="modern"] .mu-security-term__dots i:nth-child(2) { background: #fbbf24; }
    html[data-ui="modern"] .mu-security-term__dots i:nth-child(3) { background: #34d399; }
    html[data-ui="modern"] .mu-security-term__body { padding: 14px 8px 16px; display: grid; gap: 2px; align-content: start; max-height: 520px; overflow-y: auto; }
    html[data-ui="modern"] .mu-security-line {
        display: flex; align-items: baseline; gap: 10px; margin: 0; padding: 4px 10px; border-radius: 6px; font-size: 13.5px; color: #ffe0e4; white-space: nowrap; min-width: 0;
        clip-path: inset(0 100% 0 0); animation: mu-security-type .6s steps(36, end) forwards; animation-delay: calc(var(--mu-n) * 110ms + 200ms);
    }
    @keyframes mu-security-type { to { clip-path: inset(0 0 0 0); } }
    html[data-ui="modern"] a.mu-security-line:is(:link, :visited) { color: #ffe0e4 !important; text-decoration: none; transition: background .15s; }
    html[data-ui="modern"] a.mu-security-line:hover { background: rgba(var(--acc), .16); }
    html[data-ui="modern"] .mu-security-line--cmd { color: rgb(var(--acc)); }
    html[data-ui="modern"] .mu-security-line--end { color: #b99da2; font-size: 12.5px; white-space: normal; }
    html[data-ui="modern"] .mu-security-line__tag { flex: none; min-width: 5ch; font-weight: 700; color: #94a3b8; }
    html[data-ui="modern"] .mu-security-line[data-prio="critical"] .mu-security-line__tag { color: #fb7185; }
    html[data-ui="modern"] .mu-security-line[data-prio="high"] .mu-security-line__tag { color: #fbbf24; }
    html[data-ui="modern"] .mu-security-line__title { flex: 0 1 auto; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
    html[data-ui="modern"] .mu-security-line__dots { flex: 1 1 20px; min-width: 12px; align-self: center; height: 0; border-bottom: 1px dotted rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-security-line__state { flex: none; min-width: 5ch; font-weight: 700; }
    html[data-ui="modern"] .mu-security-line[data-state="warning"] .mu-security-line__state { color: #fb7185; animation: mu-security-blink 1.6s steps(2, jump-none) infinite 2s; }
    html[data-ui="modern"] .mu-security-line[data-state="good"] .mu-security-line__state { color: #34d399; }
    html[data-ui="modern"] .mu-security-line[data-state="info"] .mu-security-line__state { color: #93c5fd; }
    @keyframes mu-security-blink { 50% { opacity: .45; } }
    html[data-ui="modern"] .mu-security-line__go { flex: none; font-size: 11.5px; color: #c9a8ad; border: 1px solid rgba(255, 255, 255, .16); border-radius: 99px; padding: 0 9px; }
    html[data-ui="modern"] a.mu-security-line:hover .mu-security-line__go { color: #fff; border-color: rgba(var(--acc), .8); }
    html[data-ui="modern"] .mu-security-caret { display: inline-block; width: 8px; height: 14px; margin-left: 6px; vertical-align: -2px; background: rgb(var(--acc)); animation: mu-security-blink 1s steps(2, jump-none) infinite; }

    @media (max-width: 1000px) {
        html[data-ui="modern"] .mu-only.mu-desk-security { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-security-line { flex-wrap: wrap; white-space: normal; }
        html[data-ui="modern"] .mu-security-line__dots { display: none; }
        html[data-ui="modern"] .mu-security-line__title { flex: 1 1 60%; white-space: normal; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-security, html[data-ui="modern"] .mu-desk-security * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-security-line { clip-path: none; }
    }
</style>
