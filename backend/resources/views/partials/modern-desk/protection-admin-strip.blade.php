{{--
    Modern view, Workstation Protection admin pages (rooms, policies, schedules, settings, reports, history, engine, storage, readiness):
    the "status strip", one glass lens of numbers that sits above the page's own content. Included with $stats = list of
    ['label' => ..., 'value' => ..., 'tone' => ok|warn|bad|null, 'href' => ?, 'hint' => ?]. Only numbers the page already computed.
    Shown only in the modern view (.mu-only); it adds nothing the classic page lacks, it only gathers the key state in one place.
--}}
@php $muStats = array_values(array_filter($stats ?? [])); @endphp
@if ($muStats !== [])
    <section class="mu-only mu-pa-strip mu-lg" data-mu-desk="protection-admin" aria-label="Key numbers">
        @foreach ($muStats as $i => $stat)
            @php $tag = ! empty($stat['href']) ? 'a' : 'div'; @endphp
            <{{ $tag }} class="mu-pa-cell" @if (! empty($stat['href'])) href="{{ $stat['href'] }}" @endif data-tone="{{ $stat['tone'] ?? '' }}" style="--mu-i: {{ $i }}">
                <span class="mu-pa-cell__label"><i class="mu-pa-dot" aria-hidden="true"></i>{{ $stat['label'] }}</span>
                <b class="mu-pa-cell__value" translate="no">{{ $stat['value'] }}</b>
                @if (! empty($stat['hint']))<small class="mu-pa-cell__hint" @if (preg_match('/^\d[\w.+-]*$/',(string) $stat['hint'])) translate="no" @endif>{{ $stat['hint'] }}</small>@endif
            </{{ $tag }}>
        @endforeach
    </section>

    <style>
        html[data-ui="modern"] [data-x-classic-rp] { display: none !important; }
        html[data-ui="modern"] .protection-shell:has([data-mu-guide]) { display: flex; flex-direction: column; gap: 20px; }
        html[data-ui="modern"] .protection-shell:has([data-mu-guide]) > * { margin: 0 !important; }
        html[data-ui="modern"] .protection-shell:has([data-mu-guide]) > [data-mu-guide] { order: 9; }
        html[data-ui="modern"] .mu-only.mu-pa-strip { display: flex !important; flex-wrap: wrap; padding: 6px; border-radius: var(--lg-r-xl); font-family: var(--lg-font); animation: mu-pa-rise .6s var(--lg-spring) backwards; }
        html[data-ui="modern"] .mu-pa-cell { flex: 1 1 150px; min-width: 0; display: grid; gap: 3px; align-content: start; padding: 14px 20px; border-radius: var(--lg-r-lg); color: var(--lg-text); text-decoration: none; position: relative; transition: background .25s, transform .25s var(--lg-spring); animation: mu-pa-rise .55s var(--lg-spring) backwards; animation-delay: calc(80ms + var(--mu-i, 0) * 70ms); }
        html[data-ui="modern"] .mu-pa-cell + .mu-pa-cell::before { content: ""; position: absolute; left: 0; top: 22%; bottom: 22%; width: 1px; background: var(--lg-sep); }
        html[data-ui="modern"] a.mu-pa-cell:hover { background: rgba(255, 255, 255, .1); }
        html[data-ui="modern"] a.mu-pa-cell:active { transform: scale(.97); }
        html[data-ui="modern"] a.mu-pa-cell:focus-visible { outline: 2px solid var(--lg-text); outline-offset: -2px; }
        html[data-ui="modern"] .mu-pa-cell__label { display: flex; align-items: center; gap: 8px; font-size: 12.5px; font-weight: 600; letter-spacing: .01em; color: var(--lg-text-2); }
        html[data-ui="modern"] .mu-pa-dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .28); }
        html[data-ui="modern"] .mu-pa-cell[data-tone="ok"] .mu-pa-dot { background: var(--lg-ok); }
        html[data-ui="modern"] .mu-pa-cell[data-tone="warn"] .mu-pa-dot { background: var(--lg-warn); }
        html[data-ui="modern"] .mu-pa-cell[data-tone="bad"] .mu-pa-dot { background: var(--lg-bad); }
        html[data-ui="modern"] .mu-pa-cell[data-tone="warn"] .mu-pa-dot, html[data-ui="modern"] .mu-pa-cell[data-tone="bad"] .mu-pa-dot { animation: mu-pa-pulse 2.4s ease-in-out infinite; }
        html[data-ui="modern"] .mu-pa-cell__value { font-size: clamp(1.5rem, 3.2vw, 2.1rem); font-weight: 700; letter-spacing: -.03em; line-height: 1.1; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        html[data-ui="modern"] .mu-pa-cell__hint { font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
        @keyframes mu-pa-rise { from { opacity: 0; transform: translateY(14px) scale(.98); } to { opacity: 1; transform: none; } }
        @keyframes mu-pa-pulse { 50% { box-shadow: 0 0 0 5px rgba(255, 255, 255, .0), 0 0 10px currentColor; opacity: .55; } }
        @media (max-width: 640px) {
            html[data-ui="modern"] .mu-pa-cell { flex-basis: 45%; padding: 12px 14px; }
            html[data-ui="modern"] .mu-pa-cell + .mu-pa-cell::before { display: none; }
        }
        @media (prefers-reduced-motion: reduce) {
            html[data-ui="modern"] .mu-pa-strip, html[data-ui="modern"] .mu-pa-strip * { animation: none !important; transition: none !important; }
        }
    </style>
@endif
