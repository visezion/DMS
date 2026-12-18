{{--
    Modern view, Health check: "The Vital-Signs Monitor". A bedside monitor on the desk: a heartbeat line scrolls across the top and its rhythm
    follows the overall result of the last run (steady = passed, irregular = warning, erratic = failed, sweeping = running, flat = never run).
    Every check is a channel with its own trace, value and colored state; a channel opens to show its detail. Included by admin/health/index.blade.php,
    so it reads that view's $last, $runs, $devices, $testDeviceId, $testDevice and $deployed. The Run now and Test PC forms post to the same routes
    as the classic page (admin.health-check.run / admin.health-check.settings) with the same field name (test_device_id). Check text is shown as the
    classic page shows it and always escaped. Shown only in the modern view (.mu-only); there it replaces the classic block (data-health-classic).
--}}
@php
    $hmUser = auth()->user();
    $hmShown = fn ($run) => \App\Services\Health\HealthCheckVisibility::visibleResults((array) ($run->results ?? []), $hmUser);
    $hmOverall = fn ($run) => $run->status === 'running' ? 'running' : \App\Services\Health\HealthCheckRunner::overall($hmShown($run));
    $hmTrigger = ['manual' => 'Manual', 'upgrade' => 'After an upgrade', 'daily' => 'Daily'];
    $hmStatusLabel = ['passed' => 'Passed', 'warning' => 'Warning', 'failed' => 'Failed', 'running' => 'Running'];
    $hmCheckLabel = ['pass' => 'Pass', 'warn' => 'Warning', 'fail' => 'Failed', 'skip' => 'Skipped'];
    $hmRhythm = ['passed' => 'Steady rhythm', 'warning' => 'Irregular rhythm', 'failed' => 'Alarm rhythm', 'running' => 'Measuring', 'idle' => 'No signal'];

    // A trace as an SVG path across $w by $h units. $kind: steady, irregular, erratic, sweep, flat. $seed shifts the phase so channels differ.
    $hmTrace = function (string $kind, float $w, float $h, int $seed = 0): string {
        $m = $h / 2;
        $a = $h * 0.42;
        $pts = [[0.0, $m]];
        $f = fn (float $v) => round($v, 1);
        if ($kind === 'flat') {
            return 'M0,'.$f($m).' L'.$f($w).','.$f($m);
        }
        if ($kind === 'sweep') {
            for ($x = 0.0; $x <= $w; $x += 4) {
                $pts[] = [$x, $m + sin(($x / $w) * 6.2832 * 6 + $seed) * $a * 0.45];
            }
        } elseif ($kind === 'erratic') {
            for ($x = 0.0; $x <= $w; $x += 5) {
                $env = 0.35 + 0.65 * abs(sin(($x / $w) * 9 + $seed));
                $pts[] = [$x, $m + (sin($x * 1.7 + $seed) * 0.6 + sin($x * 0.53 + 1.3 * $seed) * 0.5) * $a * $env];
            }
        } else {
            $beat = [[0, 0], [.1, 0], [.15, -.14], [.2, 0], [.3, 0], [.33, .12], [.365, -.95], [.4, .32], [.44, 0], [.58, 0], [.65, -.24], [.72, 0], [1, 0]];
            $periods = $kind === 'irregular' ? [0.82, 1.22, 0.9, 1.1, 1.0, 0.7, 1.3] : [1.0];
            $base = $w / max(2.0, round($w / 118.0));
            $x0 = 0.0;
            $i = $seed;
            while ($x0 < $w - 1) {
                $p = $base * $periods[$i % count($periods)];
                $amp = $kind === 'irregular' ? (0.55 + 0.45 * (($i % 3) / 2)) : 1.0;
                foreach ($beat as [$bx, $by]) {
                    $pts[] = [min($w, $x0 + $bx * $p), $m + $by * $a * $amp];
                }
                $x0 += $p;
                $i++;
            }
        }
        $pts[] = [$w, $m];
        $d = '';
        foreach ($pts as $n => [$x, $y]) {
            $d .= ($n === 0 ? 'M' : ' L').$f($x).','.$f(max(1, min($h - 1, $y)));
        }

        return $d;
    };

    $hmRows = $last === null ? [] : array_values($hmShown($last));
    $hmState = $last === null ? 'idle' : $hmOverall($last);
    $hmKind = ['passed' => 'steady', 'warning' => 'irregular', 'failed' => 'erratic', 'running' => 'sweep', 'idle' => 'flat'][$hmState] ?? 'flat';
    $hmPass = count(array_filter($hmRows, fn ($r) => ($r['status'] ?? '') === 'pass'));
    $hmWarn = count(array_filter($hmRows, fn ($r) => ($r['status'] ?? '') === 'warn'));
    $hmFail = count(array_filter($hmRows, fn ($r) => ($r['status'] ?? '') === 'fail'));
    $hmTotal = count($hmRows);
    $hmChannelKind = ['pass' => 'steady', 'warn' => 'irregular', 'fail' => 'erratic', 'skip' => 'flat'];
    $hmRuns = $runs->take(20)->reverse()->values();
@endphp

<section class="mu-only mu-desk-health" data-mu-desk="health-check" aria-label="Health check">
    <div class="hm" data-hm data-state="{{ $hmState }}">
        @if ($errors->any())
            <div class="hm-alert" role="alert"><ul>@foreach ($errors->all() as $hmError)<li>{{ $hmError }}</li>@endforeach</ul></div>
        @endif

        <div class="hm-grid">
            {{-- THE MONITOR --}}
            <div class="hm-screen">
                <div class="hm-bar">
                    <div class="hm-bar__title">
                        <span class="hm-lamp" aria-hidden="true"></span>
                        <div>
                            <h2>Health check</h2>
                            <p>Self-test of the server and a test PC</p>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.health-check.run') }}" class="hm-run">@csrf
                        <button type="submit" class="hm-run__btn" data-hm-run><svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15l12-7.5z"/></svg> <span>Run now</span></button>
                    </form>
                </div>

                <div class="hm-trace" aria-hidden="true">
                    <div class="hm-trace__belt">
                        @for ($hmCopy = 0; $hmCopy < 2; $hmCopy++)
                            <svg viewBox="0 0 1200 120" preserveAspectRatio="none"><path class="hm-trace__glow" d="{{ $hmTrace($hmKind, 1200, 120, 1) }}"/><path class="hm-trace__line" d="{{ $hmTrace($hmKind, 1200, 120, 1) }}"/></svg>
                        @endfor
                    </div>
                    <span class="hm-trace__cursor"></span>
                </div>

                <div class="hm-vitals" data-hm-last data-last-status="{{ $hmState }}">
                    <div class="hm-vital hm-vital--main">
                        <span class="hm-vital__label">Checks passing</span>
                        <strong class="hm-vital__num" translate="no">{{ $last === null ? '--' : $hmPass }}<small>{{ $last === null ? '' : '/'.$hmTotal }}</small></strong>
                        <span class="hm-vital__state"><i aria-hidden="true"></i> <span>{{ $hmRhythm[$hmState] }}</span></span>
                    </div>
                    <div class="hm-vital hm-vital--pass"><span class="hm-vital__label">Pass</span><strong translate="no">{{ $last === null ? '--' : $hmPass }}</strong></div>
                    <div class="hm-vital hm-vital--warn"><span class="hm-vital__label">Warning</span><strong translate="no">{{ $last === null ? '--' : $hmWarn }}</strong></div>
                    <div class="hm-vital hm-vital--fail"><span class="hm-vital__label">Failed</span><strong translate="no">{{ $last === null ? '--' : $hmFail }}</strong></div>
                    <div class="hm-vital hm-vital--meta">
                        @if ($last === null)
                            <span class="hm-vital__label">Last result</span>
                            <span class="hm-vital__text">No health check has run yet</span>
                        @else
                            <span class="hm-vital__label">{{ $hmStatusLabel[$hmState] ?? $hmState }}</span>
                            <span class="hm-vital__text"><span>{{ $hmTrigger[$last->trigger] ?? $last->trigger }}</span></span>
                            <span class="hm-vital__time" translate="no">{{ $last->started_at?->toDateTimeString() }}</span>
                        @endif
                    </div>
                </div>

                @if ($last === null)
                    <div class="hm-empty">
                        <p>No health check has run yet</p>
                        <span>Click Run now. DMS also runs it by itself after every upgrade and once a day.</span>
                    </div>
                @else
                    @if ($hmState === 'running')
                        <p class="hm-waiting" data-hm-waiting>Waiting for the test PC to answer. This page refreshes by itself.</p>
                    @endif
                    <ol class="hm-channels" data-hm-channels>
                        @foreach ($hmRows as $hmRow)
                            @php
                                $hmPending = ! empty($hmRow['pending']);
                                $hmKey = $hmPending ? 'pending' : ($hmRow['status'] ?? 'skip');
                                $hmChKind = $hmPending ? 'sweep' : ($hmChannelKind[$hmRow['status'] ?? 'skip'] ?? 'flat');
                            @endphp
                            <li class="hm-ch" data-hm-check="{{ $hmRow['key'] }}" data-hm-status="{{ $hmKey }}" style="--i: {{ $loop->index }}">
                                <details>
                                    <summary>
                                        <span class="hm-ch__no" translate="no">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                        <span class="hm-ch__name">{{ $hmRow['label'] }}</span>
                                        <span class="hm-ch__trace" aria-hidden="true"><span class="hm-ch__belt">@for ($hmCopy = 0; $hmCopy < 2; $hmCopy++)<svg viewBox="0 0 300 40" preserveAspectRatio="none"><path d="{{ $hmTrace($hmChKind, 300, 40, $loop->index + 2) }}"/></svg>@endfor</span></span>
                                        <span class="hm-ch__value" translate="no">{{ ! empty($hmRow['value']) ? $hmRow['value'] : '--' }}</span>
                                        <span class="hm-ch__pill"><i aria-hidden="true"></i><span>{{ $hmPending ? 'Waiting' : ($hmCheckLabel[$hmRow['status'] ?? 'skip'] ?? $hmRow['status']) }}</span></span>
                                        <svg class="hm-ch__chev" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
                                    </summary>
                                    <div class="hm-ch__detail">{{ $hmRow['detail'] }}@if (! empty($hmRow['value'])) <b translate="no">{{ $hmRow['value'] }}</b>@endif</div>
                                </details>
                            </li>
                        @endforeach
                    </ol>
                    @if ($last->diagnosis_id && $testDevice)
                        <p class="hm-link"><a href="{{ route('admin.devices.show', ['deviceId' => $testDevice->id]) }}#diagnose">Open the test PC and read its diagnosis</a></p>
                    @endif
                @endif
            </div>

            {{-- THE PROBE AND THE RECORDER --}}
            <aside class="hm-side">
                <section class="hm-card hm-probe">
                    <h3><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg> <span>Test PC</span></h3>
                    <p class="hm-card__text">The health check asks this PC to diagnose itself and reads the result. It changes nothing on the PC.</p>
                    <form method="POST" action="{{ route('admin.health-check.settings') }}" class="hm-probe__form" data-hm-settings>@csrf
                        <label>
                            <span>Choose the test PC</span>
                            <select name="test_device_id">
                                <option value="">No test PC (server checks only)</option>
                                @foreach ($devices as $hmDevice)
                                    <option value="{{ $hmDevice->id }}" @selected($testDeviceId === (string) $hmDevice->id) translate="no">{{ $hmDevice->hostname }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit" class="hm-btn">Save</button>
                    </form>
                    @if ($testDeviceId !== null && $testDevice === null)
                        <p class="hm-warnline" data-hm-device-missing>The chosen test PC no longer exists. Choose another one.</p>
                    @endif
                    <p class="hm-version"><span>Deployed version:</span> <b translate="no">{{ $deployed }}</b></p>
                </section>

                <section class="hm-card hm-recorder">
                    <h3><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg> <span>History</span></h3>
                    <p class="hm-card__text">The last 20 runs</p>
                    @if ($runs->isEmpty())
                        <p class="hm-none">No runs yet</p>
                    @else
                        <div class="hm-strip" aria-hidden="true">
                            @foreach ($hmRuns as $hmRun)
                                <span class="hm-strip__bar" data-hm-st="{{ $hmOverall($hmRun) }}" style="--h: {{ 30 + ((count($hmShown($hmRun)) * 7) % 60) }}%"></span>
                            @endforeach
                        </div>
                        <ol class="hm-runs" data-hm-history>
                            @foreach ($runs as $hmRun)
                                @php $hmSt = $hmOverall($hmRun); $hmRowsOfRun = $hmShown($hmRun); $hmBad = count(array_filter($hmRowsOfRun, fn ($r) => $r['status'] === 'fail')); $hmWarnN = count(array_filter($hmRowsOfRun, fn ($r) => $r['status'] === 'warn')); @endphp
                                <li data-hm-run="{{ $hmRun->id }}" data-hm-st="{{ $hmSt }}">
                                    <i aria-hidden="true"></i>
                                    <div>
                                        <p><b translate="no">{{ $hmRun->started_at?->toDateTimeString() }}</b></p>
                                        <span><span>{{ $hmTrigger[$hmRun->trigger] ?? $hmRun->trigger }}</span> &middot; <span translate="no">{{ count($hmRowsOfRun) }}</span> <span>checks</span>@if ($hmBad > 0), <span translate="no">{{ $hmBad }}</span> <span>failed</span>@endif @if ($hmWarnN > 0), <span translate="no">{{ $hmWarnN }}</span> <span>with a warning</span>@endif</span>
                                    </div>
                                    <em>{{ $hmStatusLabel[$hmSt] ?? $hmSt }}</em>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            </aside>
        </div>
    </div>
</section>

<style>
    {{-- The monitor replaces the classic header, alert, test PC card, last result and history. --}}
    html[data-ui="modern"] [data-health-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-health {
        display: block !important; margin-bottom: 18px; color: rgba(255, 255, 255, .94); container-type: inline-size; container-name: hmdesk;
        --hm-pass: #5eead4; --hm-warn: #fbbf24; --hm-fail: #fb7185; --hm-run: #7dd3fc; --hm-idle: #8aa0bf; --hm-c: var(--hm-idle);
        --hm-glass: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        --hm-blur: blur(calc(2px + var(--mu-frost, 0) * 24px));
        text-shadow: 0 1px 2px rgba(0, 0, 0, .55);
    }
    html[data-ui="modern"] .mu-desk-health :where(h2, h3, p, ol, ul) { margin: 0; padding: 0; list-style: none; }
    html[data-ui="modern"] .mu-desk-health button, html[data-ui="modern"] .mu-desk-health select { font-family: inherit; }
    html[data-ui="modern"] .hm[data-state="passed"] { --hm-c: var(--hm-pass); }
    html[data-ui="modern"] .hm[data-state="warning"] { --hm-c: var(--hm-warn); }
    html[data-ui="modern"] .hm[data-state="failed"] { --hm-c: var(--hm-fail); }
    html[data-ui="modern"] .hm[data-state="running"] { --hm-c: var(--hm-run); }

    html[data-ui="modern"] .hm { max-width: 1280px; margin: 6px auto 0; animation: hm-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes hm-rise { from { opacity: 0; transform: translateY(18px); } }
    html[data-ui="modern"] .hm-alert { margin-bottom: 12px; padding: 10px 14px; border-radius: 12px; background: rgba(251, 113, 133, .16); border: 1px solid rgba(251, 113, 133, .5); font-size: 13px; }
    html[data-ui="modern"] .hm-alert li { list-style: disc; margin-left: 16px; }
    html[data-ui="modern"] .hm-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
    @container hmdesk (min-width: 980px) { html[data-ui="modern"] .hm-grid { grid-template-columns: minmax(0, 1fr) 340px; } }

    {{-- The screen --}}
    html[data-ui="modern"] .hm-screen {
        position: relative; overflow: hidden; border-radius: 20px; padding: 16px 18px 18px;
        background: radial-gradient(120% 80% at 50% 0%, color-mix(in srgb, var(--hm-c) 12%, transparent), transparent 60%), var(--hm-glass);
        -webkit-backdrop-filter: var(--hm-blur); backdrop-filter: var(--hm-blur);
        border: 1px solid color-mix(in srgb, var(--hm-c) 38%, rgba(255, 255, 255, .12));
        box-shadow: 0 24px 60px rgba(0, 0, 0, .45), 0 0 40px color-mix(in srgb, var(--hm-c) 14%, transparent), inset 0 1px 0 rgba(255, 255, 255, .16);
    }
    html[data-ui="modern"] .hm-screen::before {
        content: ""; position: absolute; inset: 0; pointer-events: none; opacity: .5;
        background: repeating-linear-gradient(0deg, rgba(255, 255, 255, .025) 0 1px, transparent 1px 3px);
    }
    html[data-ui="modern"] .hm-bar { position: relative; background: none !important; border: 0 !important; box-shadow: none !important; padding: 0; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .hm-bar__title { display: flex; align-items: center; gap: 12px; }
    html[data-ui="modern"] .hm-bar h2 { font-size: 20px; font-weight: 700; letter-spacing: .01em; }
    html[data-ui="modern"] .hm-bar p { font-size: 12.5px; color: rgba(255, 255, 255, .68); }
    html[data-ui="modern"] .hm-lamp { width: 12px; height: 12px; border-radius: 50%; background: var(--hm-c); box-shadow: 0 0 0 4px color-mix(in srgb, var(--hm-c) 22%, transparent), 0 0 16px var(--hm-c); animation: hm-lamp 1.6s ease-in-out infinite; }
    @keyframes hm-lamp { 50% { opacity: .45; transform: scale(.85); } }
    html[data-ui="modern"] .hm[data-state="failed"] .hm-lamp { animation-duration: .6s; }
    html[data-ui="modern"] .hm[data-state="idle"] .hm-lamp { animation: none; box-shadow: none; }
    html[data-ui="modern"] .hm-run { margin: 0; }
    html[data-ui="modern"] .hm-run__btn {
        display: inline-flex; align-items: center; gap: 8px; padding: 9px 18px; border-radius: 999px; cursor: pointer; font-weight: 700; font-size: 13.5px; color: #04201c;
        background: linear-gradient(180deg, #99f6e4, #2dd4bf); border: 1px solid rgba(255, 255, 255, .5); text-shadow: none;
        box-shadow: 0 0 0 0 rgba(94, 234, 212, .5), 0 8px 20px rgba(0, 0, 0, .35); animation: hm-ping 2.4s ease-out infinite; transition: transform .15s;
    }
    html[data-ui="modern"] .hm-run__btn:hover { transform: translateY(-1px) scale(1.03); }
    @keyframes hm-ping { 70%, 100% { box-shadow: 0 0 0 12px rgba(94, 234, 212, 0), 0 8px 20px rgba(0, 0, 0, .35); } }

    {{-- The heartbeat --}}
    html[data-ui="modern"] .hm-trace {
        position: relative; height: 118px; margin: 14px -6px 6px; overflow: hidden; border-radius: 12px;
        background: linear-gradient(rgba(255, 255, 255, .05) 1px, transparent 1px) 0 0 / 100% 24px, linear-gradient(90deg, rgba(255, 255, 255, .05) 1px, transparent 1px) 0 0 / 36px 100%, rgba(0, 0, 0, .28);
        border: 1px solid rgba(255, 255, 255, .08); box-shadow: inset 0 0 30px rgba(0, 0, 0, .4);
        -webkit-mask-image: linear-gradient(90deg, transparent, #000 6%, #000 94%, transparent); mask-image: linear-gradient(90deg, transparent, #000 6%, #000 94%, transparent);
    }
    html[data-ui="modern"] .hm-trace__belt { position: absolute; inset: 0; width: 200%; display: flex; animation: hm-scroll 9s linear infinite; }
    html[data-ui="modern"] .hm[data-state="failed"] .hm-trace__belt { animation-duration: 5s; }
    html[data-ui="modern"] .hm[data-state="warning"] .hm-trace__belt { animation-duration: 7s; }
    html[data-ui="modern"] .hm[data-state="running"] .hm-trace__belt { animation-duration: 3.5s; }
    html[data-ui="modern"] .hm[data-state="idle"] .hm-trace__belt { animation-duration: 24s; }
    @keyframes hm-scroll { to { transform: translateX(-50%); } }
    html[data-ui="modern"] .hm-trace svg { width: 50%; height: 100%; flex: none; overflow: visible; }
    html[data-ui="modern"] .hm-trace path { fill: none; stroke-linejoin: round; stroke-linecap: round; vector-effect: non-scaling-stroke; }
    html[data-ui="modern"] .hm-trace__line { stroke: var(--hm-c); stroke-width: 2.4; filter: drop-shadow(0 0 4px var(--hm-c)); }
    html[data-ui="modern"] .hm-trace__glow { stroke: var(--hm-c); stroke-width: 8; opacity: .18; }
    html[data-ui="modern"] .hm[data-state="idle"] .hm-trace__line { stroke-dasharray: 2 7; opacity: .7; }
    html[data-ui="modern"] .hm[data-state="idle"] .hm-trace__cursor { display: none; }
    html[data-ui="modern"] .hm-trace__cursor { position: absolute; top: 0; bottom: 0; right: 14%; width: 38px; background: linear-gradient(90deg, transparent, color-mix(in srgb, var(--hm-c) 30%, transparent)); border-right: 2px solid var(--hm-c); box-shadow: 8px 0 22px var(--hm-c); }

    {{-- The vitals --}}
    html[data-ui="modern"] .hm-vitals { position: relative; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin: 12px 0 14px; }
    @container hmdesk (min-width: 700px) { html[data-ui="modern"] .hm-vitals { grid-template-columns: 1.7fr repeat(3, minmax(0, .8fr)) 1.3fr; } }
    html[data-ui="modern"] .hm-vital { display: flex; flex-direction: column; gap: 3px; padding: 10px 12px; border-radius: 12px; background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .09); min-width: 0; }
    html[data-ui="modern"] .hm-vital--main { grid-column: 1 / -1; background: color-mix(in srgb, var(--hm-c) 10%, rgba(0, 0, 0, .25)); border-color: color-mix(in srgb, var(--hm-c) 40%, transparent); }
    @container hmdesk (min-width: 700px) { html[data-ui="modern"] .hm-vital--main { grid-column: auto; } }
    html[data-ui="modern"] .hm-vital--meta { grid-column: 1 / -1; }
    @container hmdesk (min-width: 700px) { html[data-ui="modern"] .hm-vital--meta { grid-column: auto; } }
    html[data-ui="modern"] .hm-vital__label { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .hm-vital strong, html[data-ui="modern"] .hm-vital__num { font: 700 28px/1.05 ui-monospace, "Cascadia Mono", Consolas, monospace; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .hm-vital__num { font-size: 40px; color: var(--hm-c); text-shadow: 0 0 18px color-mix(in srgb, var(--hm-c) 60%, transparent); }
    html[data-ui="modern"] .hm-vital__num small { font-size: 18px; color: rgba(255, 255, 255, .55); text-shadow: none; }
    html[data-ui="modern"] .hm-vital--pass strong { color: var(--hm-pass); }
    html[data-ui="modern"] .hm-vital--warn strong { color: var(--hm-warn); }
    html[data-ui="modern"] .hm-vital--fail strong { color: var(--hm-fail); }
    html[data-ui="modern"] .hm-vital__state { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 600; color: var(--hm-c); }
    html[data-ui="modern"] .hm-vital__state i { width: 8px; height: 8px; border-radius: 50%; background: var(--hm-c); box-shadow: 0 0 10px var(--hm-c); }
    html[data-ui="modern"] .hm-vital__text { font-size: 13.5px; font-weight: 600; }
    html[data-ui="modern"] .hm-vital__time { font: 12px ui-monospace, Consolas, monospace; color: rgba(255, 255, 255, .7); }

    html[data-ui="modern"] .hm-waiting { position: relative; margin-bottom: 10px; padding: 8px 12px; border-radius: 10px; font-size: 13px; background: rgba(125, 211, 252, .12); border: 1px solid rgba(125, 211, 252, .4); }
    html[data-ui="modern"] .hm-empty { position: relative; padding: 26px 10px 14px; text-align: center; }
    html[data-ui="modern"] .hm-empty p { font-size: 17px; font-weight: 700; }
    html[data-ui="modern"] .hm-empty span { display: block; margin-top: 6px; font-size: 13px; color: rgba(255, 255, 255, .7); }

    {{-- The channels --}}
    html[data-ui="modern"] .hm-channels { position: relative; display: grid; gap: 8px; }
    html[data-ui="modern"] .hm-ch { --c: var(--hm-idle); border-radius: 12px; background: rgba(255, 255, 255, .045); border: 1px solid rgba(255, 255, 255, .08); border-left: 3px solid var(--c); animation: hm-chin .5s ease backwards; animation-delay: calc(var(--i) * 45ms); transition: background .2s, border-color .2s; }
    @keyframes hm-chin { from { opacity: 0; transform: translateX(-14px); } }
    html[data-ui="modern"] .hm-ch[data-hm-status="pass"] { --c: var(--hm-pass); }
    html[data-ui="modern"] .hm-ch[data-hm-status="warn"] { --c: var(--hm-warn); background: rgba(251, 191, 36, .07); }
    html[data-ui="modern"] .hm-ch[data-hm-status="fail"] { --c: var(--hm-fail); background: rgba(251, 113, 133, .09); }
    html[data-ui="modern"] .hm-ch[data-hm-status="pending"] { --c: var(--hm-run); }
    html[data-ui="modern"] .hm-ch:hover, html[data-ui="modern"] .hm-ch:has(details[open]) { background: color-mix(in srgb, var(--c) 12%, rgba(255, 255, 255, .04)); border-color: color-mix(in srgb, var(--c) 45%, transparent); }
    html[data-ui="modern"] .hm-ch summary { display: grid; grid-template-columns: 26px minmax(0, 1.5fr) minmax(70px, 1fr) minmax(0, .9fr) auto 16px; align-items: center; gap: 12px; padding: 10px 12px; cursor: pointer; list-style: none; }
    html[data-ui="modern"] .hm-ch summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .hm-ch__no { font: 11px ui-monospace, Consolas, monospace; color: color-mix(in srgb, var(--c) 80%, #fff); opacity: .9; }
    html[data-ui="modern"] .hm-ch__name { font-size: 14px; font-weight: 600; min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .hm-ch__trace { position: relative; display: block; height: 30px; overflow: hidden; border-radius: 6px; -webkit-mask-image: linear-gradient(90deg, transparent, #000 15%, #000 85%, transparent); mask-image: linear-gradient(90deg, transparent, #000 15%, #000 85%, transparent); }
    html[data-ui="modern"] .hm-ch__belt { position: absolute; inset: 0; width: 200%; display: flex; animation: hm-scroll 5s linear infinite; }
    html[data-ui="modern"] .hm-ch[data-hm-status="fail"] .hm-ch__belt { animation-duration: 3s; }
    html[data-ui="modern"] .hm-ch[data-hm-status="skip"] .hm-ch__belt { animation: none; }
    html[data-ui="modern"] .hm-ch__trace svg { width: 50%; height: 100%; flex: none; }
    html[data-ui="modern"] .hm-ch__trace path { fill: none; stroke: var(--c); stroke-width: 1.8; stroke-linejoin: round; vector-effect: non-scaling-stroke; filter: drop-shadow(0 0 3px var(--c)); }
    html[data-ui="modern"] .hm-ch[data-hm-status="skip"] .hm-ch__trace path { stroke-dasharray: 2 5; opacity: .6; }
    html[data-ui="modern"] .hm-ch__value { font: 600 13px ui-monospace, "Cascadia Mono", Consolas, monospace; text-align: right; color: rgba(255, 255, 255, .92); overflow-wrap: anywhere; }
    html[data-ui="modern"] .hm-ch__pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; color: var(--c); background: color-mix(in srgb, var(--c) 16%, rgba(0, 0, 0, .3)); border: 1px solid color-mix(in srgb, var(--c) 50%, transparent); white-space: nowrap; }
    html[data-ui="modern"] .hm-ch__pill i { width: 7px; height: 7px; border-radius: 50%; background: var(--c); box-shadow: 0 0 8px var(--c); }
    html[data-ui="modern"] .hm-ch[data-hm-status="fail"] .hm-ch__pill i { animation: hm-lamp .7s ease-in-out infinite; }
    html[data-ui="modern"] .hm-ch__chev { color: rgba(255, 255, 255, .55); transition: transform .2s; }
    html[data-ui="modern"] .hm-ch details[open] .hm-ch__chev { transform: rotate(180deg); }
    html[data-ui="modern"] .hm-ch__detail { margin: 0 12px 12px 50px; padding: 10px 12px; border-radius: 10px; font-size: 13px; line-height: 1.5; color: rgba(255, 255, 255, .86); background: rgba(0, 0, 0, .3); border: 1px solid rgba(255, 255, 255, .07); overflow-wrap: anywhere; }
    html[data-ui="modern"] .hm-ch__detail b { font: 600 12.5px ui-monospace, Consolas, monospace; color: color-mix(in srgb, var(--c) 70%, #fff); }
    @container hmdesk (max-width: 640px) {
        html[data-ui="modern"] .hm-ch summary { grid-template-columns: 22px minmax(0, 1fr) auto 16px; row-gap: 6px; }
        html[data-ui="modern"] .hm-ch__trace { grid-column: 2 / 4; grid-row: 2; }
        html[data-ui="modern"] .hm-ch__value { grid-column: 2; grid-row: 3; text-align: left; }
        html[data-ui="modern"] .hm-ch__pill { grid-column: 3; grid-row: 1; }
        html[data-ui="modern"] .hm-ch__chev { grid-column: 4; grid-row: 1; }
        html[data-ui="modern"] .hm-ch__detail { margin-left: 12px; }
    }
    html[data-ui="modern"] .hm-link { position: relative; margin-top: 12px; font-size: 13px; }
    html[data-ui="modern"] .hm-link a { color: var(--hm-pass); text-decoration: underline; text-underline-offset: 3px; }

    {{-- The probe and the recorder --}}
    html[data-ui="modern"] .hm-side { display: grid; gap: 16px; }
    html[data-ui="modern"] .hm-card { padding: 14px 16px 16px; border-radius: 18px; background: var(--hm-glass); -webkit-backdrop-filter: var(--hm-blur); backdrop-filter: var(--hm-blur); border: 1px solid rgba(255, 255, 255, .13); box-shadow: 0 14px 36px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .hm-card h3 { display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700; color: var(--hm-pass); }
    html[data-ui="modern"] .hm-card__text { margin-top: 6px; font-size: 12.5px; line-height: 1.45; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .hm-probe__form { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; margin-top: 12px; }
    html[data-ui="modern"] .hm-probe__form label { flex: 1 1 180px; display: grid; gap: 5px; font-size: 12px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .hm-probe__form select { width: 100%; padding: 8px 10px; border-radius: 10px; font-size: 13px; color: #fff; background: rgba(0, 0, 0, .4); border: 1px solid rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .hm-probe__form select option { color: #111; }
    html[data-ui="modern"] .hm-btn { padding: 8px 16px; border-radius: 999px; font-size: 13px; font-weight: 700; cursor: pointer; color: #fff; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .hm-btn:hover { background: rgba(94, 234, 212, .22); border-color: var(--hm-pass); }
    html[data-ui="modern"] .hm-warnline { margin-top: 10px; font-size: 12.5px; color: var(--hm-warn); }
    html[data-ui="modern"] .hm-version { margin-top: 12px; padding-top: 10px; border-top: 1px dashed rgba(255, 255, 255, .15); font-size: 12px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .hm-version b { font: 600 12.5px ui-monospace, Consolas, monospace; color: #fff; }
    html[data-ui="modern"] .hm-none { margin-top: 10px; font-size: 13px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .hm-strip { display: flex; align-items: flex-end; gap: 4px; height: 46px; margin: 12px 0 10px; padding: 0 2px 4px; border-bottom: 1px solid rgba(255, 255, 255, .15); }
    html[data-ui="modern"] .hm-strip__bar { flex: 1; height: var(--h); border-radius: 3px 3px 0 0; background: var(--hm-idle); transform-origin: bottom; animation: hm-grow .6s ease backwards; }
    @keyframes hm-grow { from { transform: scaleY(0); } }
    html[data-ui="modern"] .hm-strip__bar[data-hm-st="passed"] { background: linear-gradient(var(--hm-pass), rgba(94, 234, 212, .35)); }
    html[data-ui="modern"] .hm-strip__bar[data-hm-st="warning"] { background: linear-gradient(var(--hm-warn), rgba(251, 191, 36, .35)); }
    html[data-ui="modern"] .hm-strip__bar[data-hm-st="failed"] { background: linear-gradient(var(--hm-fail), rgba(251, 113, 133, .35)); }
    html[data-ui="modern"] .hm-strip__bar[data-hm-st="running"] { background: linear-gradient(var(--hm-run), rgba(125, 211, 252, .35)); }
    html[data-ui="modern"] .hm-runs { display: grid; gap: 2px; max-height: 330px; overflow: auto; }
    html[data-ui="modern"] .hm-runs li { --c: var(--hm-idle); display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 7px 4px; border-bottom: 1px solid rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .hm-runs li[data-hm-st="passed"] { --c: var(--hm-pass); }
    html[data-ui="modern"] .hm-runs li[data-hm-st="warning"] { --c: var(--hm-warn); }
    html[data-ui="modern"] .hm-runs li[data-hm-st="failed"] { --c: var(--hm-fail); }
    html[data-ui="modern"] .hm-runs li[data-hm-st="running"] { --c: var(--hm-run); }
    html[data-ui="modern"] .hm-runs i { width: 8px; height: 8px; border-radius: 50%; background: var(--c); box-shadow: 0 0 8px var(--c); }
    html[data-ui="modern"] .hm-runs b { font: 600 12px ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .hm-runs span { font-size: 11.5px; color: rgba(255, 255, 255, .66); }
    html[data-ui="modern"] .hm-runs em { font-style: normal; font-size: 11.5px; font-weight: 700; color: var(--c); }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-health *, html[data-ui="modern"] .mu-desk-health *::before { animation: none !important; transition: none !important; }
    }
</style>
