{{--
    Modern view, Getting started: "Mission control". The setup steps become waypoints on two glowing routes across a starfield: the main route
    (required steps) and the side routes (optional steps). A waypoint lights up when its step is done, the next one pulses, skipped ones are
    dimmed. Selecting a waypoint opens its glass mission card with the real actions (Go, Skip, Undo skip). A launch ring shows the required
    progress; when everything required is done the page turns into a launch state. Included by admin/getting-started.blade.php, so it reads
    that view's $phases, $steps, $numbers, $summary, $readiness, $next, $status, $canManage, $bannerHidden. No extra queries. Shown only in
    the modern view (.mu-only); there it replaces the classic block (data-gs-classic). All forms post to the same routes as the classic page.
--}}
@php
    $gsPhaseIcon = collect($phases)->mapWithKeys(fn ($p) => [$p['key'] => $p['icon']])->all();
    $gsPhaseTitle = collect($phases)->mapWithKeys(fn ($p) => [$p['key'] => $p['title']])->all();
    $gsState = fn (array $s): string => $s['managed'] ? 'managed' : ($s['done'] ? 'done' : (($next && $next['key'] === $s['key']) ? 'current' : ($s['skipped'] ? 'skipped' : 'todo')));
    $gsRoutes = [
        ['key' => 'main', 'title' => 'Main route', 'text' => 'Required steps, in order. Finish them all to be ready for production.', 'steps' => array_values(array_filter($steps, fn ($s) => ! $s['optional']))],
        ['key' => 'side', 'title' => 'Side routes', 'text' => 'Optional steps that add more to DMS. Skip what you do not need.', 'steps' => array_values(array_filter($steps, fn ($s) => $s['optional']))],
    ];
    $gsLabel = [];
    foreach ($gsRoutes as $gsR) {
        foreach ($gsR['steps'] as $gsI => $gsS) {
            $gsLabel[$gsS['key']] = $gsR['key'] === 'main' ? (string) ($gsI + 1) : chr(65 + $gsI);
        }
    }
    $gsLaunch = in_array($status, ['ready', 'complete'], true);
    $gsFirst = $next['key'] ?? ($steps[0]['key'] ?? null);
    $gsHeadline = $status === 'ready' ? 'Ready for production' : ($status === 'complete' ? 'Every required step is done' : ($status === 'regressed' ? 'Was ready, now needs attention' : 'Not ready for production yet'));
@endphp

<section class="mu-only mu-desk-gs" data-mu-desk="getting-started" data-gs-status="{{ $status }}" data-gs-launch="{{ $gsLaunch ? 1 : 0 }}" aria-label="Getting started">
    <div class="gs-stars" aria-hidden="true"></div>

    <header class="gs-head">
        <div class="gs-ring" data-gs-ring style="--p: {{ (int) $summary['percent'] }}">
            <svg viewBox="0 0 120 120" focusable="false" aria-hidden="true">
                <circle class="gs-ring__track" cx="60" cy="60" r="52" pathLength="100" />
                <circle class="gs-ring__fill" cx="60" cy="60" r="52" pathLength="100" />
            </svg>
            <div class="gs-ring__inner">
                <strong translate="no"><span data-gs-count="{{ (int) $summary['percent'] }}">{{ (int) $summary['percent'] }}</span>%</strong>
                <span>Required</span>
            </div>
            <span class="gs-ring__rocket" aria-hidden="true"><x-icon :name="$gsLaunch ? 'party-popper' : 'rocket'" :size="22" /></span>
        </div>

        <div class="gs-head__text">
            <p class="gs-eyebrow"><x-icon name="rocket" :size="14" /> <span>Mission control</span></p>
            <h2>{{ $gsHeadline }}</h2>
            <p class="gs-head__counts"><span>{{ $summary['required_done'] }} of {{ $summary['required_total'] }} required steps done</span> &middot; <span>{{ $summary['optional_done'] }} of {{ $summary['optional_total'] }} optional steps set up</span></p>
            @if ($readiness['missing'] !== [])
                <p class="gs-head__missing">Still needed for production:</p>
                <ul class="gs-chips" data-gs-missing>
                    @foreach ($readiness['missing'] as $missing)
                        <li><button type="button" class="gs-chip" data-gs-jump="{{ $missing['key'] }}"><x-icon name="arrow-right" :size="13" /><span>{{ $missing['title'] }}</span>@if ($missing['skipped'])<span class="gs-chip__note">(skipped)</span>@endif</button></li>
                    @endforeach
                </ul>
            @else
                <p class="gs-head__missing gs-head__missing--ok">All systems go. Every required step is done.</p>
            @endif
        </div>

        <ul class="gs-parts" aria-label="Parts">
            @foreach ($phases as $phaseIndex => $phase)
                @php $pt = count($phase['steps']); $pd = count(array_filter($phase['steps'], fn ($s) => $s['done'] || $s['managed'])); @endphp
                <li data-full="{{ $pd === $pt ? 1 : 0 }}" style="--q: {{ $pt > 0 ? round($pd * 100 / $pt) : 0 }}">
                    <span class="gs-parts__icon"><x-icon :name="$phase['icon']" :size="16" /></span>
                    <span class="gs-parts__name"><small>Part {{ $phaseIndex + 1 }}</small> {{ $phase['title'] }}</span>
                    <span class="gs-parts__n" translate="no">{{ $pd }}/{{ $pt }}</span>
                    <span class="gs-parts__bar" aria-hidden="true"><i></i></span>
                </li>
            @endforeach
        </ul>
    </header>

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

    <div class="gs-stage" data-gs-stage>
        <p class="gs-hint"><x-icon name="target" :size="14" /> <span>Select a waypoint to open its mission card.</span></p>
        @foreach ($gsRoutes as $route)
            @if ($route['steps'] !== [])
                <div class="gs-route" data-gs-route="{{ $route['key'] }}">
                    <div class="gs-route__label"><h3>{{ $route['title'] }}</h3><p>{{ $route['text'] }}</p></div>
                    <ol class="gs-lane">
                        @foreach ($route['steps'] as $s)
                            @php $st = $gsState($s); @endphp
                            <li class="gs-node" data-state="{{ $st }}" style="--k: {{ $loop->index }}">
                                <button type="button" class="gs-planet" data-gs-pick="{{ $s['key'] }}" aria-controls="gs-card-{{ $s['key'] }}" aria-pressed="{{ $s['key'] === $gsFirst ? 'true' : 'false' }}">
                                    <span class="gs-planet__orb">
                                        @if ($st === 'done')<x-icon name="check" :size="22" />
                                        @elseif ($st === 'skipped')<x-icon name="skip-forward" :size="20" />
                                        @elseif ($st === 'managed')<x-icon name="shield-check" :size="20" />
                                        @else<span translate="no">{{ $gsLabel[$s['key']] }}</span>@endif
                                    </span>
                                    <span class="gs-planet__name">{{ $s['title'] }}</span>
                                    @if ($st === 'current')<span class="gs-planet__flag">You are here</span>@endif
                                </button>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif
        @endforeach
    </div>

    <div class="gs-cards" data-gs-cards>
        @foreach ($steps as $s)
            @php
                $st = $gsState($s);
                $stLabel = $s['managed'] ? 'Done by the server operator' : ($s['done'] ? 'Done' : ($s['skipped'] ? 'Skipped' : ($s['optional'] ? 'Not set up' : 'To do')));
            @endphp
            <article class="gs-card" id="gs-card-{{ $s['key'] }}" data-gs-card="{{ $s['key'] }}" data-state="{{ $st }}" @if ($s['key'] !== $gsFirst) hidden @endif>
                <header class="gs-card__head">
                    <span class="gs-card__orb"><x-icon :name="$gsPhaseIcon[$s['phase']] ?? 'target'" :size="20" /></span>
                    <div class="min-w-0">
                        <p class="gs-card__where"><span translate="no">{{ $gsLabel[$s['key']] }}</span> &middot; <span>{{ $gsPhaseTitle[$s['phase']] ?? '' }}</span></p>
                        <h3>{{ $s['title'] }}</h3>
                    </div>
                    <span class="gs-pill" data-state="{{ $st }}">{{ $stLabel }}</span>
                    @if ($s['optional'])<span class="gs-pill gs-pill--soft"><x-icon name="circle-dashed" :size="13" /> <span>Optional</span></span>@endif
                </header>

                <p class="gs-card__now"><x-icon name="info" :size="14" /> <span>Now:</span> <span>{{ $s['detail'] }}</span>@if ($s['value']) <span translate="no">{{ $s['value'] }}</span>@endif @if ($s['when'])<span>{{ $s['when'] }}</span>@endif</p>

                @unless ($s['done'] || $s['managed'])
                    <div class="gs-card__grid">
                        <div><h4>Why it matters</h4><p>{{ $s['why'] }}</p></div>
                        <div><h4>How to do it</h4><p>{{ $s['how'] }}</p></div>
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
            </article>
        @endforeach
    </div>

    <div class="gs-bottom">
        <div class="gs-ready" data-gs-production>
            @if ($canManage)
                <form method="POST" action="{{ route('admin.getting-started.production') }}" class="gs-ready__form">
                    @csrf
                    <input type="hidden" name="ready" value="0">
                    <input id="gs-ready-modern" type="checkbox" name="ready" value="1" @checked($readiness['confirmed'] !== null) @disabled($readiness['confirmed'] === null && $readiness['missing'] !== []) onchange="this.form.submit()">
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

    html[data-ui="modern"] .mu-only.mu-desk-gs { position: relative; display: grid !important; gap: 20px; margin-bottom: 16px; color: #f1f3f6; --gs-accent: #5eead4; isolation: isolate; }
    html[data-ui="modern"] .mu-desk-gs[data-gs-status="regressed"] { --gs-accent: #fb7185; }
    html[data-ui="modern"] .mu-desk-gs[data-gs-status="not_ready"] { --gs-accent: #5eead4; }
    html[data-ui="modern"] .mu-desk-gs :is(h2, h3, h4, p, ul, ol) { margin: 0; }
    html[data-ui="modern"] .mu-desk-gs :is(h2, h3, h4) { color: #fff; letter-spacing: -.02em; text-shadow: 0 1px 10px rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-desk-gs a:is(:link, :visited) { text-decoration: none; }

    {{-- Stars drift slowly behind everything --}}
    html[data-ui="modern"] .gs-stars { position: absolute; inset: -20px -10px; z-index: -1; pointer-events: none; opacity: .85;
        background-image: radial-gradient(1.5px 1.5px at 12% 18%, #fff, transparent), radial-gradient(1px 1px at 28% 72%, #cfe, transparent), radial-gradient(1.5px 1.5px at 47% 34%, #fff, transparent),
            radial-gradient(1px 1px at 63% 81%, #fff, transparent), radial-gradient(2px 2px at 78% 22%, #bff, transparent), radial-gradient(1px 1px at 91% 58%, #fff, transparent),
            radial-gradient(1px 1px at 6% 52%, #fff, transparent), radial-gradient(1.5px 1.5px at 38% 8%, #cfe, transparent), radial-gradient(1px 1px at 85% 90%, #fff, transparent);
        background-size: 520px 420px; animation: gs-drift 120s linear infinite, gs-twinkle 5s ease-in-out infinite alternate; }
    @keyframes gs-drift { to { background-position: -520px 420px; } }
    @keyframes gs-twinkle { from { opacity: .45; } to { opacity: .95; } }

    {{-- Head: launch ring, headline, parts --}}
    html[data-ui="modern"] .gs-head { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(250px, 340px); gap: 22px 28px; align-items: center; padding: 22px 26px; border-radius: 28px;
        border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .34);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 18px 44px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .14); animation: gs-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes gs-rise { from { opacity: 0; transform: translateY(16px); } }
    html[data-ui="modern"] .gs-ring { position: relative; width: 168px; height: 168px; }
    html[data-ui="modern"] .gs-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); overflow: visible; }
    html[data-ui="modern"] .gs-ring__track { fill: none; stroke: rgba(255, 255, 255, .12); stroke-width: 7; }
    html[data-ui="modern"] .gs-ring__fill { fill: none; stroke: var(--gs-accent); stroke-width: 7; stroke-linecap: round; stroke-dasharray: var(--p) 100; filter: drop-shadow(0 0 7px var(--gs-accent));
        animation: gs-fill 1.8s cubic-bezier(.25, .9, .25, 1) backwards .3s; }
    @keyframes gs-fill { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .gs-ring__inner { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; gap: 2px; }
    html[data-ui="modern"] .gs-ring__inner strong { font-size: 2.5rem; line-height: 1; color: #fff; font-variant-numeric: tabular-nums; text-shadow: 0 2px 14px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] .gs-ring__inner > span { font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .gs-ring__rocket { position: absolute; left: 50%; top: -4px; width: 34px; height: 34px; margin-left: -17px; display: grid; place-items: center; border-radius: 50%;
        color: #04251f; background: var(--gs-accent); box-shadow: 0 0 18px var(--gs-accent); transform-origin: 17px 88px; transform: rotate(calc(var(--p) * 3.6deg)); animation: gs-orbit 1.8s cubic-bezier(.25, .9, .25, 1) backwards .3s; }
    html[data-ui="modern"] .gs-ring__rocket svg { transform: rotate(calc(var(--p) * -3.6deg)); }
    @keyframes gs-orbit { from { transform: rotate(0deg); } }
    html[data-ui="modern"] .gs-eyebrow { display: inline-flex; align-items: center; gap: 7px; font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--gs-accent); }
    html[data-ui="modern"] .gs-head h2 { font-size: clamp(1.7rem, 2.8vw, 2.5rem); line-height: 1.08; margin: 4px 0 8px; }
    html[data-ui="modern"] .gs-head__counts { font-size: 14.5px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .gs-head__missing { margin-top: 12px; font-size: 13px; font-weight: 600; color: #fde68a; }
    html[data-ui="modern"] .gs-head__missing--ok { color: #99f6e4; }
    html[data-ui="modern"] .gs-chips { list-style: none; padding: 0; display: flex; flex-wrap: wrap; gap: 7px; margin-top: 8px; }
    html[data-ui="modern"] .gs-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 99px; font-size: 12.5px; color: #fde68a; cursor: pointer; border: 1px solid rgba(251, 191, 36, .45); background: rgba(251, 191, 36, .1); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .gs-chip:hover { background: rgba(251, 191, 36, .22); transform: translateY(-1px); }
    html[data-ui="modern"] .gs-chip__note { opacity: .7; }
    html[data-ui="modern"] .gs-parts { list-style: none; padding: 0; display: grid; gap: 10px; }
    html[data-ui="modern"] .gs-parts li { position: relative; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 2px 10px; align-items: center; }
    html[data-ui="modern"] .gs-parts__icon { grid-row: 1 / 3; display: grid; place-items: center; width: 32px; height: 32px; border-radius: 10px; color: rgba(255, 255, 255, .85); background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .gs-parts li[data-full="1"] .gs-parts__icon { color: #04251f; background: #5eead4; border-color: #5eead4; box-shadow: 0 0 12px rgba(94, 234, 212, .6); }
    html[data-ui="modern"] .gs-parts__name { font-size: 13px; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .gs-parts__name small { color: rgba(255, 255, 255, .55); margin-right: 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; }
    html[data-ui="modern"] .gs-parts__n { font-size: 12px; color: rgba(255, 255, 255, .7); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gs-parts__bar { grid-column: 2 / 4; height: 4px; border-radius: 4px; background: rgba(255, 255, 255, .12); overflow: hidden; }
    html[data-ui="modern"] .gs-parts__bar i { display: block; height: 100%; width: calc(var(--q) * 1%); border-radius: 4px; background: #5eead4; box-shadow: 0 0 8px rgba(94, 234, 212, .7); animation: gs-bar 1.4s cubic-bezier(.25, .9, .25, 1) backwards .5s; }
    @keyframes gs-bar { from { width: 0; } }

    {{-- Launch banner --}}
    html[data-ui="modern"] .gs-launch { position: relative; display: flex; align-items: center; gap: 14px; padding: 16px 22px; border-radius: 22px; overflow: hidden; color: #ecfeff;
        border: 1px solid rgba(94, 234, 212, .55); background: linear-gradient(120deg, rgba(20, 184, 166, .32), rgba(8, 8, 12, .6) 60%); box-shadow: 0 0 40px rgba(94, 234, 212, .25); animation: gs-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    html[data-ui="modern"] .gs-launch > div { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .gs-launch strong { font-size: 1.15rem; color: #fff; }
    html[data-ui="modern"] .gs-launch span { font-size: 13.5px; color: rgba(255, 255, 255, .82); }
    html[data-ui="modern"] .gs-launch__spark { position: absolute; inset: 0; pointer-events: none; }
    html[data-ui="modern"] .gs-launch__spark i { position: absolute; bottom: -8px; left: calc(8% + var(--n, 0) * 11%); width: 5px; height: 5px; border-radius: 50%; background: #fde68a; box-shadow: 0 0 8px #fde68a; opacity: 0; animation: gs-spark 3.2s ease-out infinite; animation-delay: calc(var(--n, 0) * .35s); }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(1) { --n: 0; } html[data-ui="modern"] .gs-launch__spark i:nth-child(2) { --n: 1; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(3) { --n: 2; } html[data-ui="modern"] .gs-launch__spark i:nth-child(4) { --n: 3; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(5) { --n: 4; } html[data-ui="modern"] .gs-launch__spark i:nth-child(6) { --n: 5; }
    html[data-ui="modern"] .gs-launch__spark i:nth-child(7) { --n: 6; } html[data-ui="modern"] .gs-launch__spark i:nth-child(8) { --n: 7; }
    @keyframes gs-spark { 0% { opacity: 0; transform: translateY(0) scale(.6); } 15% { opacity: 1; } 100% { opacity: 0; transform: translateY(-70px) scale(1.4); } }
    html[data-ui="modern"] .mu-desk-gs[data-gs-launch="1"] .gs-ring__fill { stroke: #5eead4; animation: gs-fill 1.8s cubic-bezier(.25, .9, .25, 1) backwards .3s, gs-glow 3s ease-in-out infinite 2s; }
    @keyframes gs-glow { 50% { filter: drop-shadow(0 0 16px #5eead4); } }

    {{-- Stage: two routes of waypoints --}}
    html[data-ui="modern"] .gs-stage { display: grid; gap: 6px; padding: 18px 22px 24px; border-radius: 28px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 18px 44px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .12);
        animation: gs-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .1s; }
    html[data-ui="modern"] .gs-hint { display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-route { display: grid; gap: 4px; padding-top: 10px; }
    html[data-ui="modern"] .gs-route + .gs-route { margin-top: 10px; border-top: 1px dashed rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .gs-route__label { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 14px; }
    html[data-ui="modern"] .gs-route__label h3 { font-size: 1.05rem; }
    html[data-ui="modern"] .gs-route__label p { font-size: 12.5px; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .gs-route[data-gs-route="side"] .gs-route__label h3 { color: #c4b5fd; }
    html[data-ui="modern"] .gs-lane { list-style: none; padding: 0 0 22px; display: grid; grid-template-columns: repeat(auto-fill, minmax(116px, 1fr)); row-gap: 14px; }
    html[data-ui="modern"] .gs-node { position: relative; display: flex; justify-content: center; padding-top: 8px; animation: gs-pop .55s cubic-bezier(.3, 1.4, .5, 1) backwards; animation-delay: calc(.3s + var(--k, 0) * 70ms); }
    html[data-ui="modern"] .gs-node:nth-child(even) { transform: translateY(20px); }
    @keyframes gs-pop { from { opacity: 0; scale: .5; } }
    html[data-ui="modern"] .gs-node::before { content: ""; position: absolute; left: 0; right: 0; top: 41px; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .gs-node:first-child::before { left: 50%; }
    html[data-ui="modern"] .gs-node:last-child::before { right: 50%; }
    html[data-ui="modern"] .gs-node[data-state="done"]::before { background: linear-gradient(90deg, #5eead4, #5eead4); box-shadow: 0 0 10px rgba(94, 234, 212, .7); }
    html[data-ui="modern"] .gs-node[data-state="current"]::before { background: linear-gradient(90deg, #5eead4, rgba(255, 255, 255, .14) 70%); }
    html[data-ui="modern"] .gs-node[data-state="skipped"]::before { background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .28) 0 6px, transparent 6px 12px); }
    html[data-ui="modern"] .gs-planet { position: relative; z-index: 1; display: grid; justify-items: center; gap: 8px; width: 100%; padding: 0 4px; background: none; border: 0; color: #fff; cursor: pointer; font: inherit; }
    html[data-ui="modern"] .gs-planet__orb { position: relative; display: grid; place-items: center; width: 68px; height: 68px; margin-top: -2px; border-radius: 50%; font-size: 1.15rem; font-weight: 700; color: rgba(255, 255, 255, .9);
        border: 1px solid rgba(255, 255, 255, .3); background: radial-gradient(circle at 32% 28%, rgba(255, 255, 255, .28), rgba(60, 70, 100, .5) 60%, rgba(10, 12, 22, .85));
        box-shadow: inset -6px -8px 14px rgba(0, 0, 0, .45), 0 6px 18px rgba(0, 0, 0, .4); transition: transform .3s cubic-bezier(.3, 1.4, .5, 1), box-shadow .3s; }
    html[data-ui="modern"] .gs-node[data-state="done"] .gs-planet__orb { color: #04251f; border-color: #99f6e4; background: radial-gradient(circle at 32% 28%, #ccfbf1, #2dd4bf 55%, #0f766e); box-shadow: inset -6px -8px 14px rgba(0, 60, 50, .5), 0 0 24px rgba(94, 234, 212, .65); }
    html[data-ui="modern"] .gs-node[data-state="current"] .gs-planet__orb { color: #fff; border-color: #fff; background: radial-gradient(circle at 32% 28%, #fff, #5eead4 45%, #0d9488); color: #04251f; box-shadow: 0 0 30px rgba(94, 234, 212, .9); animation: gs-pulse 2s ease-in-out infinite; }
    html[data-ui="modern"] .gs-node[data-state="current"] .gs-planet__orb::after { content: ""; position: absolute; inset: -8px; border-radius: 50%; border: 2px solid rgba(94, 234, 212, .7); animation: gs-ping 2s ease-out infinite; }
    @keyframes gs-pulse { 50% { transform: scale(1.1); } }
    @keyframes gs-ping { from { transform: scale(.85); opacity: 1; } to { transform: scale(1.5); opacity: 0; } }
    html[data-ui="modern"] .gs-node[data-state="skipped"] .gs-planet__orb { opacity: .55; border-style: dashed; filter: grayscale(.6); }
    html[data-ui="modern"] .gs-node[data-state="managed"] .gs-planet__orb { opacity: .7; }
    html[data-ui="modern"] .gs-route[data-gs-route="side"] .gs-node[data-state="todo"] .gs-planet__orb { border-color: rgba(196, 181, 253, .55); background: radial-gradient(circle at 32% 28%, rgba(221, 214, 254, .3), rgba(76, 29, 149, .45) 60%, rgba(10, 12, 22, .85)); }
    html[data-ui="modern"] .gs-planet:hover .gs-planet__orb, html[data-ui="modern"] .gs-planet:focus-visible .gs-planet__orb { transform: scale(1.12); }
    html[data-ui="modern"] .gs-planet:focus-visible { outline: 2px solid #fff; outline-offset: 4px; border-radius: 16px; }
    html[data-ui="modern"] .gs-planet[aria-pressed="true"] .gs-planet__orb { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"] .gs-planet[aria-pressed="true"] .gs-planet__name { transform: translateY(5px); }
    html[data-ui="modern"] .gs-planet__name { font-size: 12.5px; line-height: 1.25; text-align: center; color: rgba(255, 255, 255, .88); text-shadow: 0 1px 8px rgba(0, 0, 0, .7); overflow-wrap: anywhere; }
    html[data-ui="modern"] .gs-node[data-state="skipped"] .gs-planet__name { color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .gs-planet__flag { position: absolute; top: -12px; padding: 1px 9px; border-radius: 99px; font-size: 10.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #04251f; background: #5eead4; box-shadow: 0 0 12px rgba(94, 234, 212, .8); white-space: nowrap; }

    {{-- Mission card --}}
    html[data-ui="modern"] .gs-card { display: grid; gap: 14px; padding: 22px 26px; border-radius: 26px; border: 1px solid rgba(255, 255, 255, .18); border-top-color: rgba(255, 255, 255, .38);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.5 + var(--mu-frost, 0) * .26)), rgba(0, 0, 0, calc(.6 + var(--mu-frost, 0) * .26)));
        -webkit-backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px)); box-shadow: 0 22px 54px rgba(0, 0, 0, .36), inset 0 1px 0 rgba(255, 255, 255, .16);
        animation: gs-card .45s cubic-bezier(.2, .9, .3, 1.1); }
    html[data-ui="modern"] .gs-card[hidden] { display: none; }
    @keyframes gs-card { from { opacity: 0; transform: translateY(14px) scale(.98); } }
    html[data-ui="modern"] .gs-card[data-state="current"] { border-color: rgba(94, 234, 212, .5); box-shadow: 0 22px 54px rgba(0, 0, 0, .36), 0 0 36px rgba(94, 234, 212, .2); }
    html[data-ui="modern"] .gs-card__head { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
    html[data-ui="modern"] .gs-card__head > div { flex: 1 1 220px; }
    html[data-ui="modern"] .gs-card__orb { display: grid; place-items: center; width: 44px; height: 44px; border-radius: 14px; color: #5eead4; background: rgba(94, 234, 212, .12); border: 1px solid rgba(94, 234, 212, .35); }
    html[data-ui="modern"] .gs-card__where { font-size: 11.5px; letter-spacing: .1em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .gs-card h3 { font-size: 1.5rem; line-height: 1.15; }
    html[data-ui="modern"] .gs-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 13px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: #fff; border: 1px solid rgba(255, 255, 255, .25); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .gs-pill[data-state="done"] { color: #99f6e4; border-color: rgba(94, 234, 212, .5); background: rgba(94, 234, 212, .14); }
    html[data-ui="modern"] .gs-pill[data-state="current"], html[data-ui="modern"] .gs-pill[data-state="todo"] { color: #fde68a; border-color: rgba(251, 191, 36, .5); background: rgba(251, 191, 36, .12); }
    html[data-ui="modern"] .gs-pill[data-state="skipped"], html[data-ui="modern"] .gs-pill[data-state="managed"] { color: #cbd5e1; }
    html[data-ui="modern"] .gs-pill--soft { color: #ddd6fe; border-color: rgba(196, 181, 253, .4); background: rgba(196, 181, 253, .1); font-weight: 500; }
    html[data-ui="modern"] .gs-card__now { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 14px; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .gs-card__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .gs-card__grid > div { padding: 14px 16px; border-radius: 16px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .gs-card__grid h4 { margin-bottom: 4px; font-size: 11.5px; letter-spacing: .1em; text-transform: uppercase; color: #5eead4; }
    html[data-ui="modern"] .gs-card__grid p { font-size: 14px; line-height: 1.5; color: rgba(255, 255, 255, .88); }
    html[data-ui="modern"] .gs-card__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .gs-card__actions form { margin: 0; }
    html[data-ui="modern"] .gs-ask { font-size: 14px; color: rgba(255, 255, 255, .8); }

    html[data-ui="modern"] .gs-go { display: inline-flex; align-items: center; gap: 8px; padding: 10px 22px; border-radius: 99px; font-size: 14.5px; font-weight: 700; color: #fff !important; border: 1px solid rgba(255, 255, 255, .4); background: rgba(255, 255, 255, .16); transition: gap .2s, transform .2s, background .2s; }
    html[data-ui="modern"] .gs-go[data-primary="1"] { color: #04251f !important; border-color: #99f6e4; background: linear-gradient(135deg, #99f6e4, #2dd4bf); box-shadow: 0 0 26px rgba(94, 234, 212, .55); animation: gs-glowbtn 2.4s ease-in-out infinite; }
    @keyframes gs-glowbtn { 50% { box-shadow: 0 0 42px rgba(94, 234, 212, .85); } }
    html[data-ui="modern"] .gs-go:hover { gap: 13px; transform: translateY(-2px); }
    html[data-ui="modern"] .gs-ghost { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font-size: 13.5px; color: #fff !important; cursor: pointer; border: 1px solid rgba(255, 255, 255, .22); background: rgba(255, 255, 255, .06); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .gs-ghost:hover { background: rgba(255, 255, 255, .16); transform: translateY(-1px); }

    {{-- Bottom: production sign-off and leaving --}}
    html[data-ui="modern"] .gs-bottom { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 18px; }
    html[data-ui="modern"] :is(.gs-ready, .gs-leave) { padding: 18px 22px; border-radius: 22px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); }
    html[data-ui="modern"] .gs-ready__form { display: flex; align-items: flex-start; gap: 14px; margin: 0; }
    html[data-ui="modern"] .gs-ready__form input[type="checkbox"] { flex: none; width: 22px; height: 22px; margin-top: 2px; accent-color: #2dd4bf; cursor: pointer; }
    html[data-ui="modern"] .gs-ready__form input[type="checkbox"]:disabled { cursor: not-allowed; opacity: .5; }
    html[data-ui="modern"] .gs-ready__form label { display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .gs-ready__title { display: flex; align-items: center; gap: 7px; font-weight: 700; color: #fff; }
    html[data-ui="modern"] .gs-ready__text { font-size: 13.5px; color: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .gs-ready__bad { display: block; color: #fecdd3; }
    html[data-ui="modern"] .gs-leave { display: grid; gap: 12px; align-content: space-between; }
    html[data-ui="modern"] .gs-leave h3 { font-size: 1.05rem; margin-bottom: 3px; }
    html[data-ui="modern"] .gs-leave p { font-size: 13.5px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .gs-leave__btns { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .gs-leave__btns form { margin: 0; }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .gs-head { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .gs-parts { grid-column: 1 / -1; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .gs-head { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 18px; }
        html[data-ui="modern"] .gs-head__text .gs-chips { justify-content: center; }
        html[data-ui="modern"] .gs-parts { width: 100%; text-align: left; }
        html[data-ui="modern"] .gs-lane { grid-template-columns: repeat(auto-fill, minmax(92px, 1fr)); }
        html[data-ui="modern"] .gs-planet__orb { width: 58px; height: 58px; }
        html[data-ui="modern"] .gs-node::before { top: 36px; }
        html[data-ui="modern"] .gs-stage, html[data-ui="modern"] .gs-card { padding-left: 16px; padding-right: 16px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-gs, html[data-ui="modern"] .mu-desk-gs * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .gs-ring__rocket { transform: rotate(calc(var(--p) * 3.6deg)); }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="getting-started"]');
        if (!root) { return; }
        var picks = Array.prototype.slice.call(root.querySelectorAll('[data-gs-pick]'));
        var cards = Array.prototype.slice.call(root.querySelectorAll('[data-gs-card]'));
        function select(key, scroll) {
            picks.forEach(function (p) { p.setAttribute('aria-pressed', p.getAttribute('data-gs-pick') === key ? 'true' : 'false'); });
            cards.forEach(function (c) { c.hidden = c.getAttribute('data-gs-card') !== key; });
            if (scroll) {
                var card = root.querySelector('[data-gs-card="' + key + '"]');
                if (card && card.scrollIntoView) { card.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest' }); }
            }
        }
        picks.forEach(function (p, i) {
            p.addEventListener('click', function () { select(p.getAttribute('data-gs-pick'), true); });
            p.addEventListener('keydown', function (e) {
                var to = e.key === 'ArrowRight' ? i + 1 : (e.key === 'ArrowLeft' ? i - 1 : null);
                if (to !== null && picks[to]) { e.preventDefault(); picks[to].focus(); select(picks[to].getAttribute('data-gs-pick'), false); }
            });
        });
        root.querySelectorAll('[data-gs-jump]').forEach(function (b) {
            b.addEventListener('click', function () { select(b.getAttribute('data-gs-jump'), true); });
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
        // The percent counts up while the ring fills.
        var n = root.querySelector('[data-gs-count]');
        if (n && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            var target = parseInt(n.getAttribute('data-gs-count'), 10) || 0, t0 = null;
            n.textContent = '0';
            var tick = function (t) {
                if (t0 === null) { t0 = t; }
                var k = Math.min((t - t0 - 300) / 1800, 1);
                n.textContent = String(Math.round(target * (1 - Math.pow(1 - Math.max(k, 0), 3))));
                if (k < 1) { requestAnimationFrame(tick); }
            };
            requestAnimationFrame(tick);
        }
    })();
</script>
