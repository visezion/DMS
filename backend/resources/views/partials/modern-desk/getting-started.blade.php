{{--
    Modern view, Getting started: "Mission control" as a transit map. Black-and-white; only small status marks keep a meaning color.
    The top bar shows the required progress as one big number and a tick strip (one tick per required step), what is still missing and a
    "Next up" shortcut. Below, a split view: on the left the transit map (one line through the parts of the setup; required steps are stations on
    the main route, optional steps branch off as side routes; the line is lit up to the first required step that is not done), on the right a
    sticky step panel with the real actions (Go, Skip, Undo skip, Check again) and Previous/Next. Included by admin/getting-started.blade.php, so
    it reads that view's $phases, $steps, $numbers, $summary, $readiness, $next, $status, $canManage, $bannerHidden. No extra queries. Shown only in
    the modern view (.mu-only); there it replaces the classic block (data-gs-classic). All forms post to the same routes as the classic page.
--}}
@php
    $gsPhaseIcon = collect($phases)->mapWithKeys(fn ($p) => [$p['key'] => $p['icon']])->all();
    $gsPhaseTitle = collect($phases)->mapWithKeys(fn ($p) => [$p['key'] => $p['title']])->all();
    $gsState = fn (array $s): string => $s['managed'] ? 'managed' : ($s['done'] ? 'done' : (($next && $next['key'] === $s['key']) ? 'current' : ($s['skipped'] ? 'skipped' : 'todo')));
    $gsStateText = fn (array $s): string => $s['managed'] ? 'Done by the server operator' : ($s['done'] ? 'Done' : ($s['skipped'] ? 'Skipped' : ($s['optional'] ? 'Not set up' : 'To do')));
    $gsLabel = [];
    $gsMainN = 0;
    $gsSideN = 0;
    foreach ($steps as $gsS) {
        $gsLabel[$gsS['key']] = $gsS['optional'] ? chr(65 + ($gsSideN++ % 26)) : (string) (++$gsMainN);
    }
    $gsRequired = array_values(array_filter($steps, fn ($s) => ! $s['optional']));
    // The line is lit from the start up to the first required step that is not done (or done by the operator).
    $gsLitUntil = null;
    foreach ($gsRequired as $gsS) {
        if (! ($gsS['done'] || $gsS['managed'])) { $gsLitUntil = $gsS['key']; break; }
    }
    $gsLaunch = in_array($status, ['ready', 'complete'], true);
    $gsFirst = $next['key'] ?? ($steps[0]['key'] ?? null);
    $gsHeadline = $status === 'ready' ? 'Ready for production' : ($status === 'complete' ? 'Every required step is done' : ($status === 'regressed' ? 'Was ready, now needs attention' : 'Not ready for production yet'));
    $gsOrder = array_values(array_map(fn ($s) => $s['key'], $steps));
@endphp

<section class="mu-only mu-desk-gs" data-mu-desk="getting-started" data-gs-status="{{ $status }}" data-gs-launch="{{ $gsLaunch ? 1 : 0 }}" aria-label="Getting started">

    {{-- Top bar --}}
    <div class="gs-top">
        <span class="gs-top__sheen" aria-hidden="true"></span>
        <div class="gs-big" data-gs-ring style="--p: {{ (int) $summary['percent'] }}">
            <strong translate="no"><span data-gs-count="{{ (int) $summary['percent'] }}">{{ (int) $summary['percent'] }}</span><sup>%</sup></strong>
            <span>Required</span>
        </div>

        <div class="gs-top__text">
            <p class="gs-eyebrow"><x-icon name="rocket" :size="14" /> <span>Mission control</span></p>
            <h2>{{ $gsHeadline }}</h2>
            <p class="gs-top__counts"><span>{{ $summary['required_done'] }} of {{ $summary['required_total'] }} required steps done</span> &middot; <span>{{ $summary['optional_done'] }} of {{ $summary['optional_total'] }} optional steps set up</span></p>
            <ol class="gs-ticks" aria-hidden="true">
                @foreach ($gsRequired as $gsS)
                    <li data-state="{{ $gsState($gsS) }}" style="--k: {{ $loop->index }}"></li>
                @endforeach
            </ol>
            @if ($readiness['missing'] !== [])
                <div class="gs-missing">
                    <p class="gs-missing__cap"><span class="gs-dot gs-dot--warn" aria-hidden="true"></span> <span>Still needed for production:</span></p>
                    <ul class="gs-chips" data-gs-missing>
                        @foreach ($readiness['missing'] as $missing)
                            <li><button type="button" class="gs-chip" data-gs-jump="{{ $missing['key'] }}"><span>{{ $missing['title'] }}</span>@if ($missing['skipped'])<span class="gs-chip__note">(skipped)</span>@endif<x-icon name="arrow-right" :size="13" /></button></li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="gs-allgo"><span class="gs-dot gs-dot--ok" aria-hidden="true"></span> <span>All systems go. Every required step is done.</span></p>
            @endif
        </div>

        @if ($next)
            <div class="gs-next">
                <p class="gs-next__cap">Next up</p>
                <p class="gs-next__title"><span class="gs-next__n" translate="no">{{ $gsLabel[$next['key']] ?? '' }}</span> <span>{{ $next['title'] }}</span></p>
                <div class="gs-next__btns">
                    @if ($next['can_open'] ?? false)
                        <a class="gs-go" data-primary="1" href="{{ $next['url'] }}"><span>{{ $next['action'] }}</span> <x-icon name="arrow-right" :size="16" /></a>
                    @endif
                    <button type="button" class="gs-ghost" data-gs-jump="{{ $next['key'] }}"><x-icon name="info" :size="15" /> <span>Show the step</span></button>
                </div>
            </div>
        @endif
    </div>

    @if ($gsLaunch)
        <div class="gs-launch" data-gs-launch-banner>
            <span class="gs-launch__spark" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></span>
            <x-icon name="party-popper" :size="22" />
            <div>
                <strong>Launch complete</strong>
                <span>Come back here any time: the list below always shows the real state, for example when a certificate expires or backups stop.</span>
            </div>
        </div>
    @endif

    <div class="gs-split">
        {{-- The transit map --}}
        <nav class="gs-map" aria-label="Steps" data-gs-stage>
            <div class="gs-legend">
                <span class="gs-legend__item"><i class="gs-legend__main" aria-hidden="true"></i> <strong>Main route</strong> <span>Required steps, in order. Finish them all to be ready for production.</span></span>
                <span class="gs-legend__item"><i class="gs-legend__side" aria-hidden="true"></i> <strong>Side routes</strong> <span>Optional steps that add more to DMS. Skip what you do not need.</span></span>
            </div>
            @php $gsLit = true; $gsRow = 0; @endphp
            @foreach ($phases as $phaseIndex => $phase)
                @php
                    $pt = count($phase['steps']);
                    $pd = count(array_filter($phase['steps'], fn ($s) => $s['done'] || $s['managed']));
                @endphp
                <div class="gs-part" data-lit="{{ $gsLit ? 1 : 0 }}" data-full="{{ $pd === $pt ? 1 : 0 }}" style="--r: {{ $gsRow++ }}">
                    <span class="gs-part__icon"><x-icon :name="$phase['icon']" :size="15" /></span>
                    <span class="gs-part__name"><small>Part {{ $phaseIndex + 1 }}</small> <span>{{ $phase['title'] }}</span></span>
                    <span class="gs-part__n" translate="no">{{ $pd }}/{{ $pt }}</span>
                </div>
                <ol class="gs-stations">
                    @foreach ($phase['steps'] as $s)
                        @php
                            $st = $gsState($s);
                            if ($gsLitUntil !== null && $s['key'] === $gsLitUntil) { $gsLit = false; }
                        @endphp
                        <li class="gs-st" data-state="{{ $st }}" data-kind="{{ $s['optional'] ? 'side' : 'main' }}" data-lit="{{ ($gsLit || ($gsLitUntil === null)) ? 1 : 0 }}" style="--r: {{ $gsRow++ }}">
                            <button type="button" class="gs-st__btn" data-gs-pick="{{ $s['key'] }}" aria-controls="gs-card-{{ $s['key'] }}" aria-pressed="{{ $s['key'] === $gsFirst ? 'true' : 'false' }}">
                                <span class="gs-node">
                                    @if ($st === 'done')<x-icon name="check" :size="16" />
                                    @elseif ($st === 'skipped')<x-icon name="skip-forward" :size="14" />
                                    @elseif ($st === 'managed')<x-icon name="shield-check" :size="14" />
                                    @else<span translate="no">{{ $gsLabel[$s['key']] }}</span>@endif
                                </span>
                                <span class="gs-st__text">
                                    <span class="gs-st__title">{{ $s['title'] }}</span>
                                    <span class="gs-st__state"><span class="gs-dot" data-state="{{ $st }}" data-optional="{{ $s['optional'] ? 1 : 0 }}" aria-hidden="true"></span> <span>{{ $gsStateText($s) }}</span>@if ($st === 'current') <span class="gs-here">You are here</span>@endif</span>
                                </span>
                                <x-icon name="chevron-right" :size="16" class="gs-st__go" />
                            </button>
                        </li>
                    @endforeach
                </ol>
            @endforeach
            <p class="gs-hint"><x-icon name="target" :size="14" /> <span>Select a waypoint to open its mission card.</span></p>
        </nav>

        {{-- The step panel --}}
        <div class="gs-detail" data-gs-cards>
            @foreach ($steps as $s)
                @php
                    $st = $gsState($s);
                    $gsPos = array_search($s['key'], $gsOrder, true);
                    $gsPrev = $gsPos > 0 ? $gsOrder[$gsPos - 1] : null;
                    $gsNext = $gsPos < count($gsOrder) - 1 ? $gsOrder[$gsPos + 1] : null;
                @endphp
                <article class="gs-card" id="gs-card-{{ $s['key'] }}" data-gs-card="{{ $s['key'] }}" data-state="{{ $st }}" @if ($s['key'] !== $gsFirst) hidden @endif>
                    <div class="gs-card__head">
                        <span class="gs-card__orb"><x-icon :name="$gsPhaseIcon[$s['phase']] ?? 'target'" :size="20" /></span>
                        <div class="min-w-0">
                            <p class="gs-card__where"><span translate="no">{{ $gsLabel[$s['key']] }}</span> &middot; <span>{{ $gsPhaseTitle[$s['phase']] ?? '' }}</span></p>
                            <h3>{{ $s['title'] }}</h3>
                        </div>
                    </div>
                    <div class="gs-card__pills">
                        <span class="gs-pill" data-state="{{ $st }}"><span class="gs-dot" data-state="{{ $st }}" data-optional="{{ $s['optional'] ? 1 : 0 }}" aria-hidden="true"></span> <span>{{ $gsStateText($s) }}</span></span>
                        @if ($s['optional'])<span class="gs-pill gs-pill--soft"><x-icon name="circle-dashed" :size="13" /> <span>Optional</span></span>@endif
                    </div>

                    <p class="gs-card__now"><x-icon name="info" :size="14" /> <span>Now:</span> <span>{{ $s['detail'] }}</span>@if ($s['value']) <span translate="no">{{ $s['value'] }}</span>@endif @if ($s['when'])<span>{{ $s['when'] }}</span>@endif</p>

                    @unless ($s['done'] || $s['managed'])
                        <div class="gs-card__grid">
                            <div><h4><span class="gs-card__num" aria-hidden="true">1</span> <span>Why it matters</span></h4><p>{{ $s['why'] }}</p></div>
                            <div><h4><span class="gs-card__num" aria-hidden="true">2</span> <span>How to do it</span></h4><p>{{ $s['how'] }}</p></div>
                        </div>
                    @endunless

                    @unless ($s['managed'])
                        <div class="gs-card__actions">
                            @if ($s['can_open'])
                                <a class="gs-go" data-primary="{{ $st === 'current' ? 1 : 0 }}" href="{{ $s['url'] }}"><span>{{ $s['action'] }}</span> <x-icon name="arrow-right" :size="16" /></a>
                            @else
                                <span class="gs-ask"><span>Ask an administrator who can open</span> <strong>{{ $s['page'] }}</strong>.</span>
                            @endif
                            @if ($canManage && ! $s['done'])
                                @if ($s['skipped'])
                                    <form method="POST" action="{{ route('admin.getting-started.unskip', ['step' => $s['key']]) }}">@csrf<button type="submit" class="gs-ghost"><x-icon name="rotate-ccw" :size="15" /> <span>Undo skip</span></button></form>
                                @else
                                    <form method="POST" action="{{ route('admin.getting-started.skip', ['step' => $s['key']]) }}">@csrf<button type="submit" class="gs-ghost">@if ($st === 'current')<x-icon name="skip-forward" :size="15" /> <span>Skip this step</span>@else<span>Skip</span>@endif</button></form>
                                @endif
                            @endif
                            @if ($st === 'current')
                                <a class="gs-ghost" href="{{ route('admin.getting-started') }}"><x-icon name="rotate-ccw" :size="15" /> <span>Check again</span></a>
                            @endif
                        </div>
                    @endunless

                    <footer class="gs-card__nav">
                        @if ($gsPrev)<button type="button" class="gs-step" data-gs-jump="{{ $gsPrev }}"><x-icon name="arrow-left" :size="14" /> <span>Previous step</span></button>@else<span></span>@endif
                        <span class="gs-card__pos" translate="no">{{ $gsPos + 1 }} / {{ count($gsOrder) }}</span>
                        @if ($gsNext)<button type="button" class="gs-step" data-gs-jump="{{ $gsNext }}"><span>Next step</span> <x-icon name="arrow-right" :size="14" /></button>@else<span></span>@endif
                    </footer>
                </article>
            @endforeach
        </div>
    </div>

    <div class="gs-bottom">
        <div class="gs-ready" data-gs-production>
            @if ($canManage)
                <form method="POST" action="{{ route('admin.getting-started.production') }}" class="gs-ready__form">
                    @csrf
                    <input type="hidden" name="ready" value="0">
                    <input id="gs-ready-modern" class="gs-key" type="checkbox" name="ready" value="1" @checked($readiness['confirmed'] !== null) @disabled($readiness['confirmed'] === null && $readiness['missing'] !== []) onchange="this.form.submit()">
                    <label for="gs-ready-modern">
                        <span class="gs-ready__title"><x-icon name="shield-check" :size="16" /><span>This system is ready for production</span></span>
                        <span class="gs-ready__text">
                            @if ($readiness['confirmed'] === null && $readiness['missing'] !== [])
                                You can tick this when every required step is done.
                            @elseif ($readiness['confirmed'] === null)
                                Every required step is done. Tick this to confirm that you checked the setup and it is ready.
                            @else
                                <span>Confirmed by</span> <span translate="no">{{ $readiness['confirmed']['by'] }}, {{ \Illuminate\Support\Carbon::parse($readiness['confirmed']['at'])->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span>
                                @if ($status === 'regressed') <strong class="gs-ready__bad">A required step is no longer done. Fix it, or untick this box.</strong>@endif
                            @endif
                        </span>
                    </label>
                    <noscript><button type="submit" class="gs-ghost">Save</button></noscript>
                </form>
            @else
                <p class="gs-ready__text"><strong>Ready for production:</strong> {{ $readiness['confirmed'] !== null ? 'yes' : 'not confirmed yet' }}. <span>An administrator who manages settings confirms it.</span></p>
            @endif
        </div>

        <div class="gs-leave">
            <div>
                <h3>Skip setup for now</h3>
                <p>You can use DMS before every step is done. This page stays in the menu under Overview, and the list always shows the real state.</p>
            </div>
            <div class="gs-leave__btns">
                @if ($bannerHidden)
                    <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="0"><button type="submit" class="gs-ghost"><x-icon name="eye" :size="15" /> <span>Show the setup banner on Overview again</span></button></form>
                @else
                    <form method="POST" action="{{ route('admin.getting-started.banner') }}">@csrf<input type="hidden" name="hidden" value="1"><input type="hidden" name="from" value="dashboard"><button type="submit" class="gs-ghost"><span>Skip setup for now and go to Overview</span></button></form>
                @endif
                <a class="gs-ghost" href="{{ route('admin.docs').'#setup-path' }}"><x-icon name="circle-help" :size="15" /> <span>Read the setup guide</span></a>
            </div>
        </div>
    </div>
</section>

<style>
    {{-- The mission replaces the classic header, hero cards and step lists. --}}
    html[data-ui="modern"] [data-gs-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-gs { position: relative; display: grid !important; gap: 18px; margin-bottom: 16px; color: #f4f4f5; isolation: isolate;
        --gs-ok: #34d399; --gs-warn: #fbbf24; --gs-bad: #fb7185; --gs-line: 3px; --gs-x: 22px; }
    html[data-ui="modern"] .mu-desk-gs :is(h2, h3, h4, p, ul, ol) { margin: 0; }
    html[data-ui="modern"] .mu-desk-gs :is(h2, h3, h4) { color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-gs a:is(:link, :visited) { text-decoration: none; }
    html[data-ui="modern"] .mu-desk-gs :is(.gs-top, .gs-map, .gs-card, .gs-ready, .gs-leave) {
        border-radius: 26px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3);
        background: linear-gradient(160deg, rgba(10, 10, 12, calc(.5 + var(--mu-frost, 0) * .3)), rgba(0, 0, 0, calc(.6 + var(--mu-frost, 0) * .3)));
        -webkit-backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 20px 50px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .12);
    }
    @keyframes gs-rise { from { opacity: 0; transform: translateY(16px); } }

    {{-- Status dots: the only color on the page --}}
    html[data-ui="modern"] .gs-dot { display: inline-block; flex: none; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .35); vertical-align: middle; }
    html[data-ui="modern"] .gs-dot:is([data-state="done"], [data-state="managed"], .gs-dot--ok) { background: var(--gs-ok); box-shadow: 0 0 0 3px rgba(52, 211, 153, .16); }
    html[data-ui="modern"] .gs-dot:is([data-state="current"], [data-state="todo"][data-optional="0"], .gs-dot--warn) { background: var(--gs-warn); box-shadow: 0 0 0 3px rgba(251, 191, 36, .16); }
    html[data-ui="modern"] .gs-dot[data-state="skipped"] { background: transparent; border: 1px dashed rgba(255, 255, 255, .55); }

    {{-- Top bar: a big number, the headline, a tick per required step, the next step --}}
    html[data-ui="modern"] .gs-top { position: relative; overflow: hidden; display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(240px, 320px); gap: 20px 30px; align-items: center; padding: 24px 28px; animation: gs-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .gs-top__sheen { position: absolute; inset: 0; pointer-events: none; background: linear-gradient(105deg, transparent 35%, rgba(255, 255, 255, .07) 50%, transparent 65%); transform: translateX(-100%); animation: gs-sheen 9s ease-in-out infinite 1.5s; }
    @keyframes gs-sheen { 0%, 60% { transform: translateX(-100%); } 100% { transform: translateX(100%); } }
    html[data-ui="modern"] .gs-big { display: grid; justify-items: center; gap: 2px; min-width: 150px; padding-right: 26px; border-right: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .gs-big strong { display: flex; align-items: flex-start; font-size: clamp(3.6rem, 7vw, 5.6rem); line-height: .9; font-weight: 200; letter-spacing: -.06em; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gs-big sup { font-size: .32em; font-weight: 500; letter-spacing: 0; line-height: 1; margin: .32em 0 0 4px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .gs-big > span { font-size: 11px; letter-spacing: .2em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-top__text { display: grid; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .gs-eyebrow { display: inline-flex; align-items: center; gap: 7px; font-size: 11.5px; letter-spacing: .18em; text-transform: uppercase; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .gs-top h2 { font-size: clamp(1.6rem, 2.6vw, 2.3rem); line-height: 1.08; }
    html[data-ui="modern"] .mu-desk-gs[data-gs-status="regressed"] .gs-top h2::before { content: ""; display: inline-block; width: 10px; height: 10px; margin-right: 10px; border-radius: 50%; vertical-align: middle; background: var(--gs-bad); box-shadow: 0 0 0 4px rgba(251, 113, 133, .2); }
    html[data-ui="modern"] .gs-top__counts { font-size: 14px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .gs-ticks { list-style: none; padding: 0; display: flex; gap: 5px; margin-top: 4px; }
    html[data-ui="modern"] .gs-ticks li { flex: 1 1 0; max-width: 64px; height: 8px; border-radius: 4px; background: rgba(255, 255, 255, .12); transform-origin: left; animation: gs-tick .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.3s + var(--k, 0) * 60ms); }
    @keyframes gs-tick { from { transform: scaleX(0); } }
    html[data-ui="modern"] .gs-ticks li:is([data-state="done"], [data-state="managed"]) { background: #f4f4f5; box-shadow: 0 0 10px rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .gs-ticks li[data-state="current"] { background: rgba(255, 255, 255, .12); box-shadow: inset 0 0 0 1.5px #fff; animation: gs-tick .5s cubic-bezier(.2, .8, .2, 1) backwards calc(.3s + var(--k, 0) * 60ms), gs-blink 1.6s ease-in-out infinite 1.2s; }
    @keyframes gs-blink { 50% { box-shadow: inset 0 0 0 1.5px rgba(255, 255, 255, .35); } }
    html[data-ui="modern"] .gs-ticks li[data-state="skipped"] { background: repeating-linear-gradient(135deg, rgba(255, 255, 255, .35) 0 3px, transparent 3px 6px); }
    html[data-ui="modern"] .gs-missing { display: grid; gap: 7px; margin-top: 6px; }
    html[data-ui="modern"] .gs-missing__cap, html[data-ui="modern"] .gs-allgo { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #fff; }
    html[data-ui="modern"] .gs-chips { list-style: none; padding: 0; display: flex; flex-wrap: wrap; gap: 7px; }
    html[data-ui="modern"] .gs-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 99px; font-size: 12.5px; color: #fff; cursor: pointer; border: 1px solid rgba(255, 255, 255, .26); background: rgba(255, 255, 255, .06); transition: background .2s, transform .2s, gap .2s; }
    html[data-ui="modern"] .gs-chip:hover { background: rgba(255, 255, 255, .16); transform: translateY(-1px); gap: 9px; }
    html[data-ui="modern"] .gs-chip__note { opacity: .6; }
    html[data-ui="modern"] .gs-next { display: grid; gap: 10px; align-content: center; padding: 18px; border-radius: 20px; border: 1px solid rgba(255, 255, 255, .2); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .gs-next__cap { font-size: 11px; letter-spacing: .18em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-next__title { display: flex; align-items: center; gap: 10px; font-size: 1.15rem; font-weight: 700; color: #fff; line-height: 1.2; }
    html[data-ui="modern"] .gs-next__n { display: grid; place-items: center; flex: none; width: 30px; height: 30px; border-radius: 50%; font-size: 14px; color: #0b0b0f; background: #f4f4f5; }
    html[data-ui="modern"] .gs-next__btns { display: flex; flex-wrap: wrap; gap: 8px; }

    {{-- Launch banner --}}
    html[data-ui="modern"] .gs-launch { position: relative; display: flex; align-items: center; gap: 14px; padding: 16px 22px; border-radius: 22px; overflow: hidden; color: #fff;
        border: 1px solid rgba(255, 255, 255, .45); background: linear-gradient(120deg, rgba(255, 255, 255, .16), rgba(10, 10, 12, .6) 60%); box-shadow: 0 0 40px rgba(255, 255, 255, .1); animation: gs-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    html[data-ui="modern"] .gs-launch > div { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .gs-launch strong { font-size: 1.15rem; }
    html[data-ui="modern"] .gs-launch span { font-size: 13.5px; color: rgba(255, 255, 255, .82); }
    html[data-ui="modern"] .gs-launch__spark { position: absolute; inset: 0; pointer-events: none; }
    html[data-ui="modern"] .gs-launch__spark i { position: absolute; bottom: -8px; left: calc(8% + var(--n, 0) * 11%); width: 4px; height: 4px; border-radius: 50%; background: #fff; box-shadow: 0 0 8px #fff; opacity: 0; animation: gs-spark 3.2s ease-out infinite; animation-delay: calc(var(--n, 0) * .35s); }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(1) { --n: 0; } html[data-ui="modern"] .gs-launch__spark i:nth-child(2) { --n: 1; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(3) { --n: 2; } html[data-ui="modern"] .gs-launch__spark i:nth-child(4) { --n: 3; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(5) { --n: 4; } html[data-ui="modern"] .gs-launch__spark i:nth-child(6) { --n: 5; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(7) { --n: 6; } html[data-ui="modern"] .gs-launch__spark i:nth-child(8) { --n: 7; }
    @keyframes gs-spark { 0% { opacity: 0; transform: translateY(0) scale(.6); } 15% { opacity: 1; } 100% { opacity: 0; transform: translateY(-70px) scale(1.4); } }

    {{-- Split: map and panel --}}
    html[data-ui="modern"] .gs-split { display: grid; grid-template-columns: minmax(300px, 5fr) minmax(0, 7fr); gap: 18px; align-items: start; }

    {{-- The transit map: one line; stations on it; optional steps branch off to the right --}}
    html[data-ui="modern"] .gs-map { position: relative; display: grid; padding: 18px 16px 18px 18px; animation: gs-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .1s;
        background-image: radial-gradient(rgba(255, 255, 255, .06) 1px, transparent 1.2px), linear-gradient(160deg, rgba(10, 10, 12, calc(.5 + var(--mu-frost, 0) * .3)), rgba(0, 0, 0, calc(.6 + var(--mu-frost, 0) * .3)));
        background-size: 18px 18px, auto; }
    html[data-ui="modern"] .gs-legend { display: grid; gap: 6px; padding: 0 4px 14px; margin-bottom: 6px; border-bottom: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .gs-legend__item { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; font-size: 12px; color: rgba(255, 255, 255, .58); }
    html[data-ui="modern"] .gs-legend__item strong { font-size: 12.5px; color: #fff; }
    html[data-ui="modern"] .gs-legend__main { display: inline-block; width: 26px; height: 4px; border-radius: 2px; background: #f4f4f5; }
    html[data-ui="modern"] .gs-legend__side { display: inline-block; width: 26px; height: 0; border-top: 2px dashed rgba(255, 255, 255, .6); }

    html[data-ui="modern"] .gs-part, html[data-ui="modern"] .gs-st { position: relative; animation: gs-in .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.2s + var(--r, 0) * 40ms); }
    @keyframes gs-in { from { opacity: 0; transform: translateX(-10px); } }
    {{-- The line segment of each row, drawn at x = --gs-x --}}
    html[data-ui="modern"] :is(.gs-part, .gs-st)::before { content: ""; position: absolute; left: calc(var(--gs-x) - var(--gs-line) / 2); top: 0; bottom: 0; width: var(--gs-line); background: rgba(255, 255, 255, .3); transform-origin: top; animation: gs-draw .45s ease-out backwards; animation-delay: calc(.25s + var(--r, 0) * 40ms); }
    html[data-ui="modern"] :is(.gs-part, .gs-st)[data-lit="1"]::before { background: #f4f4f5; box-shadow: 0 0 10px rgba(255, 255, 255, .35); }
    @keyframes gs-draw { from { transform: scaleY(0); } }
    html[data-ui="modern"] .gs-map > .gs-part:first-of-type::before { top: 50%; }
    html[data-ui="modern"] .gs-map > .gs-stations:last-of-type > .gs-st:last-child::before { bottom: 50%; }

    html[data-ui="modern"] .gs-part { display: grid; grid-template-columns: calc(var(--gs-x) * 2) minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 14px 4px 8px 0; }
    html[data-ui="modern"] .gs-part__icon { position: relative; z-index: 1; display: grid; place-items: center; justify-self: center; width: 30px; height: 30px; border-radius: 9px; color: #fff; background: #18181b; border: 1px solid rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .gs-part[data-full="1"] .gs-part__icon { color: #0b0b0f; background: #f4f4f5; border-color: #fff; }
    html[data-ui="modern"] .gs-part__name { font-size: 13px; font-weight: 700; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .gs-part__name small { margin-right: 4px; font-size: 10.5px; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .gs-part__n { padding: 1px 9px; border-radius: 99px; font-size: 11.5px; color: rgba(255, 255, 255, .75); border: 1px solid rgba(255, 255, 255, .18); font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .gs-stations { list-style: none; padding: 0; display: grid; }
    html[data-ui="modern"] .gs-st__btn { position: relative; display: grid; grid-template-columns: calc(var(--gs-x) * 2) minmax(0, 1fr) auto; align-items: center; gap: 10px; width: 100%; min-height: 54px; padding: 6px 10px 6px 0; border: 0; border-radius: 16px;
        background: none; color: #fff; text-align: left; font: inherit; cursor: pointer; transition: background .2s; }
    html[data-ui="modern"] .gs-st[data-kind="side"] .gs-st__btn { grid-template-columns: calc(var(--gs-x) * 2 + 26px) minmax(0, 1fr) auto; }
    html[data-ui="modern"] .gs-st__btn:hover { background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .gs-st__btn[aria-pressed="true"] { background: rgba(255, 255, 255, .1); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .gs-st__btn:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    {{-- A side station: a dashed branch from the main line to its own node --}}
    html[data-ui="modern"] .gs-st[data-kind="side"]::after { content: ""; position: absolute; left: calc(var(--gs-x) - 1px); top: 4px; width: 30px; height: calc(50% - 4px); border-left: 2px dashed rgba(255, 255, 255, .5); border-bottom: 2px dashed rgba(255, 255, 255, .5); border-bottom-left-radius: 14px; pointer-events: none; }
    html[data-ui="modern"] .gs-node { position: relative; z-index: 1; display: grid; place-items: center; justify-self: center; width: 34px; height: 34px; border-radius: 50%; font-size: 13px; font-weight: 700; color: #fff;
        border: 2px solid rgba(255, 255, 255, .55); background: #111113; transition: transform .3s cubic-bezier(.3, 1.4, .5, 1); }
    html[data-ui="modern"] .gs-st[data-kind="side"] .gs-node { justify-self: end; width: 28px; height: 28px; font-size: 11.5px; border-style: dashed; border-width: 1.5px; }
    html[data-ui="modern"] .gs-st:is([data-state="done"]) .gs-node { color: #0b0b0f; background: #f4f4f5; border: 2px solid #fff; box-shadow: 0 0 14px rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .gs-st[data-state="current"] .gs-node { color: #0b0b0f; background: #fff; border-color: #fff; box-shadow: 0 0 0 5px rgba(255, 255, 255, .16), 0 0 22px rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .gs-st[data-state="current"] .gs-node::after { content: ""; position: absolute; inset: -7px; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .7); animation: gs-ping 2s ease-out infinite; }
    @keyframes gs-ping { from { transform: scale(.8); opacity: 1; } to { transform: scale(1.6); opacity: 0; } }
    html[data-ui="modern"] .gs-st[data-state="skipped"] .gs-node { opacity: .55; border-style: dashed; }
    html[data-ui="modern"] .gs-st[data-state="managed"] .gs-node { opacity: .75; }
    html[data-ui="modern"] .gs-st__btn:hover .gs-node, html[data-ui="modern"] .gs-st__btn[aria-pressed="true"] .gs-node { transform: scale(1.12); }
    html[data-ui="modern"] .gs-st__text { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .gs-st__title { font-size: 14.5px; font-weight: 600; line-height: 1.25; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gs-st[data-state="skipped"] .gs-st__title { color: rgba(255, 255, 255, .5); text-decoration: line-through; text-decoration-color: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .gs-st__state { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 12px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-here { padding: 0 8px; border-radius: 99px; font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #0b0b0f; background: #fff; }
    html[data-ui="modern"] .gs-st__go { opacity: 0; transform: translateX(-4px); transition: opacity .2s, transform .2s; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .gs-st__btn:is(:hover, [aria-pressed="true"]) .gs-st__go { opacity: 1; transform: none; }
    html[data-ui="modern"] .gs-hint { display: flex; align-items: center; gap: 8px; padding: 14px 4px 0; font-size: 12px; color: rgba(255, 255, 255, .5); }

    {{-- The step panel --}}
    html[data-ui="modern"] .gs-detail { position: sticky; top: 72px; min-width: 0; }
    html[data-ui="modern"] .gs-card { display: grid; gap: 16px; padding: 24px 28px; animation: gs-card .4s cubic-bezier(.2, .9, .3, 1.05); }
    html[data-ui="modern"] .gs-card[hidden] { display: none; }
    @keyframes gs-card { from { opacity: 0; transform: translateX(18px); } }
    html[data-ui="modern"] .gs-card[data-state="current"] { border-color: rgba(255, 255, 255, .45); box-shadow: 0 20px 50px rgba(0, 0, 0, .34), 0 0 0 1px rgba(255, 255, 255, .1), 0 0 40px rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .gs-card__head { display: flex; align-items: center; gap: 14px; }
    html[data-ui="modern"] .gs-card__orb { display: grid; place-items: center; flex: none; width: 52px; height: 52px; border-radius: 16px; color: #0b0b0f; background: #f4f4f5; box-shadow: 0 8px 22px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .gs-card__where { font-size: 11px; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .gs-card h3 { font-size: clamp(1.4rem, 2.2vw, 1.9rem); line-height: 1.12; }
    html[data-ui="modern"] .gs-card__pills { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .gs-pill { display: inline-flex; align-items: center; gap: 7px; padding: 4px 13px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: #fff; border: 1px solid rgba(255, 255, 255, .24); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .gs-pill--soft { font-weight: 500; color: rgba(255, 255, 255, .8); border-style: dashed; }
    html[data-ui="modern"] .gs-card__now { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 12px 14px; border-radius: 14px; font-size: 14px; color: rgba(255, 255, 255, .86); background: rgba(255, 255, 255, .05); border-left: 3px solid rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-card__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .gs-card__grid > div { display: grid; gap: 6px; align-content: start; padding: 16px; border-radius: 16px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .gs-card__grid h4 { display: flex; align-items: center; gap: 8px; font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .gs-card__num { display: grid; place-items: center; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; letter-spacing: 0; color: #0b0b0f; background: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .gs-card__grid p { font-size: 14px; line-height: 1.55; color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] .gs-card__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .gs-card__actions form { margin: 0; }
    html[data-ui="modern"] .gs-ask { font-size: 14px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .gs-card__nav { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 10px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .gs-card__nav > :last-child { justify-self: end; }
    html[data-ui="modern"] .gs-card__pos { font-size: 12px; color: rgba(255, 255, 255, .5); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gs-step { display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border: 0; border-radius: 10px; font: inherit; font-size: 13px; color: rgba(255, 255, 255, .8); background: none; cursor: pointer; transition: background .2s, color .2s; }
    html[data-ui="modern"] .gs-step:hover { background: rgba(255, 255, 255, .08); color: #fff; }
    html[data-ui="modern"] .gs-step:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    html[data-ui="modern"] .gs-go { display: inline-flex; align-items: center; gap: 8px; padding: 10px 22px; border-radius: 99px; font-size: 14.5px; font-weight: 700; color: #fff !important; border: 1px solid rgba(255, 255, 255, .4); background: rgba(255, 255, 255, .12); transition: gap .2s, transform .2s, background .2s; }
    html[data-ui="modern"] .gs-go[data-primary="1"] { color: #0b0b0f !important; border-color: #fff; background: linear-gradient(180deg, #ffffff, #d4d4d8); box-shadow: 0 8px 26px rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .gs-go:hover { gap: 13px; transform: translateY(-2px); }
    html[data-ui="modern"] .gs-ghost { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font: inherit; font-size: 13.5px; color: #fff !important; cursor: pointer; border: 1px solid rgba(255, 255, 255, .22); background: rgba(255, 255, 255, .05); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .gs-ghost:hover { background: rgba(255, 255, 255, .14); transform: translateY(-1px); }

    {{-- Bottom: production sign-off as a key switch, and leaving --}}
    html[data-ui="modern"] .gs-bottom { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 18px; }
    html[data-ui="modern"] :is(.gs-ready, .gs-leave) { padding: 18px 22px; border-radius: 22px; }
    html[data-ui="modern"] .gs-ready__form { display: flex; align-items: flex-start; gap: 16px; margin: 0; }
    html[data-ui="modern"] .gs-key { -webkit-appearance: none; appearance: none; position: relative; flex: none; width: 52px; height: 30px; margin: 2px 0 0; border-radius: 99px; cursor: pointer; border: 1px solid rgba(255, 255, 255, .35); background: rgba(255, 255, 255, .1); transition: background .25s, border-color .25s; }
    html[data-ui="modern"] .gs-key::after { content: ""; position: absolute; top: 3px; left: 3px; width: 22px; height: 22px; border-radius: 50%; background: rgba(255, 255, 255, .8); box-shadow: 0 2px 6px rgba(0, 0, 0, .4); transition: transform .25s cubic-bezier(.3, 1.4, .5, 1), background .25s; }
    html[data-ui="modern"] .gs-key:checked { background: #f4f4f5; border-color: #fff; }
    html[data-ui="modern"] .gs-key:checked::after { transform: translateX(22px); background: #0b0b0f; }
    html[data-ui="modern"] .gs-key:disabled { cursor: not-allowed; opacity: .4; }
    html[data-ui="modern"] .gs-key:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"] .gs-ready__form label { display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .gs-ready__title { display: flex; align-items: center; gap: 7px; font-weight: 700; color: #fff; }
    html[data-ui="modern"] .gs-ready__text { font-size: 13.5px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .gs-ready__bad { display: block; color: #fecdd3; }
    html[data-ui="modern"] .gs-leave { display: grid; gap: 12px; align-content: space-between; }
    html[data-ui="modern"] .gs-leave h3 { font-size: 1.05rem; margin-bottom: 3px; }
    html[data-ui="modern"] .gs-leave p { font-size: 13.5px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .gs-leave__btns { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .gs-leave__btns form { margin: 0; }

    @media (max-width: 1180px) {
        html[data-ui="modern"] .gs-top { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .gs-next { grid-column: 1 / -1; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; }
    }
    @media (max-width: 900px) {
        html[data-ui="modern"] .gs-split { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gs-detail { position: static; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .gs-top { grid-template-columns: minmax(0, 1fr); padding: 18px; }
        html[data-ui="modern"] .gs-big { justify-items: start; padding: 0 0 14px; border-right: 0; border-bottom: 1px solid rgba(255, 255, 255, .14); }
        html[data-ui="modern"] .gs-next { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gs-card { padding: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-gs, html[data-ui="modern"] .mu-desk-gs *, html[data-ui="modern"] .mu-desk-gs *::before, html[data-ui="modern"] .mu-desk-gs *::after { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="getting-started"]');
        if (!root) { return; }
        var picks = Array.prototype.slice.call(root.querySelectorAll('[data-gs-pick]'));
        var cards = Array.prototype.slice.call(root.querySelectorAll('[data-gs-card]'));
        var calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        function select(key, scroll) {
            picks.forEach(function (p) { p.setAttribute('aria-pressed', p.getAttribute('data-gs-pick') === key ? 'true' : 'false'); });
            cards.forEach(function (c) { c.hidden = c.getAttribute('data-gs-card') !== key; });
            if (scroll) {
                var card = root.querySelector('[data-gs-card="' + key + '"]');
                if (card && card.scrollIntoView) { card.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'nearest' }); }
            }
        }
        picks.forEach(function (p, i) {
            p.addEventListener('click', function () { select(p.getAttribute('data-gs-pick'), true); });
            p.addEventListener('keydown', function (e) {
                var to = (e.key === 'ArrowDown' || e.key === 'ArrowRight') ? i + 1 : ((e.key === 'ArrowUp' || e.key === 'ArrowLeft') ? i - 1 : null);
                if (to !== null && picks[to]) { e.preventDefault(); picks[to].focus(); select(picks[to].getAttribute('data-gs-pick'), false); }
            });
        });
        root.querySelectorAll('[data-gs-jump]').forEach(function (b) {
            b.addEventListener('click', function () {
                var key = b.getAttribute('data-gs-jump');
                select(key, true);
                var pick = root.querySelector('[data-gs-pick="' + key + '"]');
                if (pick && b.closest('.gs-card__nav')) { pick.focus({ preventScroll: true }); }
            });
        });
        // Skip and Undo skip reload the page: open the same card again afterwards (kept for that one reload only).
        root.querySelectorAll('[data-gs-card] form').forEach(function (f) {
            f.addEventListener('submit', function () { try { sessionStorage.setItem('dms.gs.pick', f.closest('[data-gs-card]').getAttribute('data-gs-card')); } catch (e) {} });
        });
        try {
            var keep = sessionStorage.getItem('dms.gs.pick');
            sessionStorage.removeItem('dms.gs.pick');
            if (keep && root.querySelector('[data-gs-card="' + keep.replace(/[^a-z0-9_-]/gi, '') + '"]')) { select(keep, true); }
        } catch (e) {}
        // The big number counts up.
        var n = root.querySelector('[data-gs-count]');
        if (n && !calm) {
            var target = parseInt(n.getAttribute('data-gs-count'), 10) || 0, t0 = null;
            n.textContent = '0';
            var tick = function (t) {
                if (t0 === null) { t0 = t; }
                var k = Math.min((t - t0 - 200) / 1400, 1);
                n.textContent = String(Math.round(target * (1 - Math.pow(1 - Math.max(k, 0), 3))));
                if (k < 1) { requestAnimationFrame(tick); }
            };
            requestAnimationFrame(tick);
        }
    })();
</script>
