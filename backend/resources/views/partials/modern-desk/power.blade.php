{{--
    Modern view, Power schedules: "The day dial". A 24 hour clock face (midnight at the top) with one ring per schedule: the ring glows
    from the wake-up to the shutdown, a hand turns with the time, and the weekday chips redraw the dial for any day of the week. Pick a ring
    or a schedule in the list to read its details; Open and Edit lead to the classic pages. Included by admin/power/index.blade.php, so it
    reads that view's $schedules, $ordered, $reach, $next, $lastRuns, $covered, $soonest, $now, $displayZone, $overlaps, $energy,
    $settings and $can (all tenant-scoped by the controller); it reads nothing else. Shown only in the modern view (.mu-only); there it
    replaces the classic header, energy block, number cards, table and overlap warning (data-power-classic).
--}}
@php
    $muDayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $muTimes = \App\Services\Power\PowerScheduleTimes::class;
    $muPlan = \App\Services\Power\PowerDayPlan::class;
    $muToday = (int) $now->setTimezone($displayZone)->dayOfWeekIso;
    $muNowMin = $muPlan::nowMinute($now, $displayZone);
    $muRingMax = 8;
    $muList = $ordered->values();
    $muEnabled = $schedules->where('enabled', true)->count();
    $muSelected = $soonest['schedule']->id ?? ($muList->first()->id ?? null);

    // Point on the dial: midnight at the top, clockwise.
    $muPt = fn (float $r, float $min): array => [round(200 + $r * sin($min / 1440 * 2 * M_PI), 2), round(200 - $r * cos($min / 1440 * 2 * M_PI), 2)];
    $muArc2 = function (float $r, int $a, int $b) use ($muPt): string {
        [$x1, $y1] = $muPt($r, $a);
        [$x2, $y2] = $muPt($r, $b);

        return 'M'.$x1.' '.$y1.' A'.$r.' '.$r.' 0 0 1 '.$x2.' '.$y2;
    };
    $muArcFull = function (float $r, int $a, int $b) use ($muPt, $muArc2): string {
        if ($b - $a >= 1440) {
            return $muArc2($r, $a, $a + 720).' '.$muArc2($r, $a + 720, $a + 1440);
        }
        [$x1, $y1] = $muPt($r, $a);
        [$x2, $y2] = $muPt($r, $b);

        return 'M'.$x1.' '.$y1.' A'.$r.' '.$r.' 0 '.(($b - $a) > 720 ? 1 : 0).' 1 '.$x2.' '.$y2;
    };
    // Time zone gap between the schedule and the dial (the organization's zone), in minutes.
    $muShiftOf = fn ($s): int => (int) (\Carbon\CarbonImmutable::now($muTimes::zone($s))->utcOffset() - \Carbon\CarbonImmutable::now($displayZone)->utcOffset());
    // Stretches on the dial for one weekday: a schedule keeps its PCs on from the wake-up to the shutdown; an overnight one spills into the next day.
    $muSegments = function ($s, int $day, int $shift): array {
        $days = $s->dayList();
        $w = $s->wake_at ? (preg_match('/^(\d{1,2}):(\d{2})/', $s->wake_at, $m1) ? ((int) $m1[1]) * 60 + (int) $m1[2] : null) : null;
        $o = $s->shutdown_at ? (preg_match('/^(\d{1,2}):(\d{2})/', $s->shutdown_at, $m2) ? ((int) $m2[1]) * 60 + (int) $m2[2] : null) : null;
        $prev = $day === 1 ? 7 : $day - 1;
        $raw = [];
        if ($w !== null && $o !== null) {
            if ($w < $o && in_array($day, $days, true)) {
                $raw[] = [$w, $o];
            } elseif ($o < $w) {
                if (in_array($day, $days, true)) {
                    $raw[] = [$w, 1440];
                }
                if (in_array($prev, $days, true)) {
                    $raw[] = [0, $o];
                }
            }
        } elseif ($w !== null && in_array($day, $days, true)) {
            $raw[] = [$w, 1440];
        } elseif ($o !== null && in_array($day, $days, true)) {
            $raw[] = [0, $o];
        }
        $out = [];
        foreach ($raw as [$a, $b]) {
            $a -= $shift;
            $b -= $shift;
            if ($b <= 0) {
                $a += 1440;
                $b += 1440;
            } elseif ($a >= 1440) {
                $a -= 1440;
                $b -= 1440;
            }
            if ($a < 0) {
                $out[] = [$a + 1440, 1440];
                $out[] = [0, $b];
            } elseif ($b > 1440) {
                $out[] = [$a, 1440];
                $out[] = [0, $b - 1440];
            } else {
                $out[] = [$a, $b];
            }
        }

        return $out;
    };
    $muMark = function (?string $t, int $shift): ?string {
        if (! $t || ! preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) {
            return null;
        }
        $min = (((int) $m[1]) * 60 + (int) $m[2] - $shift) % 1440;
        $min = $min < 0 ? $min + 1440 : $min;
        return $min.'';
    };
    $muDayHasWork = [];
    foreach ($schedules->where('enabled', true) as $muS) {
        foreach ($muDayNames as $muD => $muL) {
            if ($muSegments($muS, $muD, 0) !== []) {
                $muDayHasWork[$muD] = true;
            }
        }
    }
@endphp

<section class="mu-only mu-desk-power" data-mu-desk="power" aria-label="Power schedules">
    <header class="mu-pw-head">
        <div class="mu-pw-head__title">
            <h2>Power schedules</h2>
            <p>Every schedule is a ring on a 24 hour dial: the ring glows while its PCs are kept on, and the hand shows the time now.</p>
        </div>
        @if ($can['manage'])
            <a class="mu-pw-cta" href="{{ route('admin.power.create') }}"><x-icon name="plus" :size="16" /> <span>New power schedule</span></a>
        @endif
        <ul class="mu-pw-chips">
            <li><x-icon name="calendar-days" :size="15" /> <strong translate="no">{{ $schedules->count() }}</strong> <span>Power schedules</span></li>
            <li data-on="{{ $muEnabled > 0 ? 1 : 0 }}"><span class="mu-pw-dot" aria-hidden="true"></span> <strong translate="no">{{ $muEnabled }}</strong> <span>Turned on</span></li>
            <li><x-icon name="monitor" :size="15" /> <strong translate="no">{{ $covered }}</strong> <span>PCs in schedules</span></li>
            @if ($soonest)
                @php
                    $muLeft = $muPlan::timeLeft($now, $soonest['at']);
                    $muSz = $muTimes::zone($soonest['schedule']);
                    $muAt = $soonest['at']->setTimezone($muSz);
                @endphp
                <li class="mu-pw-chips__next" data-power-next><x-icon name="clock" :size="15" /> <span>{{ $soonest['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $muDayNames[(int) $muAt->dayOfWeekIso] }}</span> <strong translate="no">{{ $muAt->format('H:i') }}</strong> <span>Time left:</span> <strong translate="no">{{ $muLeft['hours'] }}</strong><span>h</span> <strong translate="no">{{ $muLeft['minutes'] }}</strong><span>min</span></li>
            @endif
            <li><x-icon name="leaf" :size="15" /> <strong translate="no">{{ number_format($energy['kwh'], 1) }}</strong> <span translate="no">kWh</span> <span>saved in 30 days</span></li>
            <li class="mu-pw-pop-wrap">
                <details class="mu-pw-pop" data-mu-pw-pop>
                    <summary><x-icon name="zap" :size="15" /> <span>Energy and settings</span></summary>
                    <div class="mu-pw-pop__box">
                        <p class="mu-pw-pop__note">An estimate, not a measurement: the PC hours that were off after a confirmed shutdown, times your watts per PC.</p>
                        <p class="mu-pw-pop__facts"><strong translate="no">{{ $energy['shutdowns'] }}</strong> <span>confirmed shutdowns</span>, <strong translate="no">{{ $energy['pc_hours'] }}</strong> <span>PC hours off.</span>@if ($energy['cost'] !== null) <strong translate="no">&asymp; {{ number_format($energy['cost'], 2) }} {{ $energy['currency'] }}</strong>@endif</p>
                        @if ($can['manage'])
                            <form method="post" action="{{ route('admin.power.settings') }}" data-power-settings>
                                @csrf
                                <label><span>Watts per PC</span><input type="number" name="watts_per_pc" min="1" max="2000" value="{{ old('watts_per_pc', $settings['watts']) }}"></label>
                                @error('watts_per_pc')<span class="mu-pw-err">{{ $message }}</span>@enderror
                                <label><span>Price per kWh (optional)</span><input type="number" step="0.0001" min="0" name="price_per_kwh" value="{{ old('price_per_kwh', $settings['price']) }}"></label>
                                @error('price_per_kwh')<span class="mu-pw-err">{{ $message }}</span>@enderror
                                <label><span>Currency label (optional)</span><input type="text" name="currency" maxlength="12" value="{{ old('currency', $settings['currency']) }}"></label>
                                @error('currency')<span class="mu-pw-err">{{ $message }}</span>@enderror
                                <button type="submit" class="mu-pw-save"><x-icon name="save" :size="15" /> <span>Save</span></button>
                            </form>
                        @endif
                    </div>
                </details>
            </li>
            @if ($overlaps !== [])
                <li class="mu-pw-pop-wrap" data-power-overlaps>
                    <details class="mu-pw-pop mu-pw-pop--warn" data-mu-pw-pop>
                        <summary><x-icon name="triangle-alert" :size="15" /> <span>Some PCs are in more than one power schedule</span></summary>
                        <div class="mu-pw-pop__box">
                            <p class="mu-pw-pop__note">Each schedule acts at its own time. A PC in two schedules is woken and shut down by both, so check that the times do not fight each other.</p>
                            <ul class="mu-pw-pop__list">
                                @foreach ($overlaps as $muDeviceId => $muNames)
                                    <li><span translate="no">{{ $overlapNames[$muDeviceId] ?? $muDeviceId }}</span>: <span translate="no">{{ implode(', ', $muNames) }}</span></li>
                                @endforeach
                            </ul>
                        </div>
                    </details>
                </li>
            @endif
        </ul>
    </header>

    @if ($schedules->isEmpty())
        <div class="mu-pw-stage mu-pw-stage--empty" data-no-schedules>
            <div class="mu-pw-dialbox">
                <svg class="mu-pw-dial" viewBox="-14 -14 428 428" aria-hidden="true" focusable="false">
                    @for ($muI = 0; $muI < 5; $muI++)
                        <circle class="mu-pw-track" cx="200" cy="200" r="{{ 178 - $muI * 17 }}" />
                    @endfor
                    <path class="mu-pw-band" d="{{ $muArcFull(192, 360, 1080) }}" />
                    <g class="mu-pw-hand" data-mu-pw-hand style="transform: rotate({{ round($muNowMin / 1440 * 360, 2) }}deg)"><line x1="200" y1="128" x2="200" y2="14" /><circle cx="200" cy="14" r="5" /></g>
                    @foreach ([0 => '00', 360 => '06', 720 => '12', 1080 => '18'] as $muM => $muLab)
                        @php [$muTx, $muTy] = $muPt(207, $muM); @endphp
                        <text class="mu-pw-hour" x="{{ $muTx }}" y="{{ $muTy + 4 }}" text-anchor="middle" translate="no">{{ $muLab }}</text>
                    @endforeach
                </svg>
                <div class="mu-pw-center"><strong class="mu-pw-clock" data-mu-pw-clock translate="no">{{ sprintf('%02d:%02d', intdiv($muNowMin, 60), $muNowMin % 60) }}</strong><span>Now</span></div>
            </div>
            <div class="mu-pw-empty">
                <h3>No power schedules yet.</h3>
                <p>Pick a group, the weekdays, a wake time and a shutdown time. Nothing happens until you save it with your password.</p>
                <ol>
                    <li><x-icon name="monitor" :size="16" /> <span>Choose the PCs</span></li>
                    <li><x-icon name="clock" :size="16" /> <span>Set the times</span></li>
                    <li><x-icon name="shield-check" :size="16" /> <span>Save with your password</span></li>
                </ol>
                @if ($can['manage'])
                    <a class="mu-pw-cta" href="{{ route('admin.power.create') }}"><x-icon name="plus" :size="16" /> <span>New power schedule</span></a>
                @endif
            </div>
        </div>
    @else
        <div class="mu-pw-stage" data-mu-pw data-today="{{ $muToday }}">
            <div class="mu-pw-dialbox">
                <svg class="mu-pw-dial" viewBox="-14 -14 428 428" focusable="false" role="img" aria-label="{{ \App\Support\Admin\UiText::t('Power schedules') }}">
                    <path class="mu-pw-band" d="{{ $muArcFull(192, 360, 1080) }}" />
                    @for ($muH = 0; $muH < 24; $muH++)
                        @php [$muX1, $muY1] = $muPt(186, $muH * 60); [$muX2, $muY2] = $muPt($muH % 6 === 0 ? 180 : 183, $muH * 60); @endphp
                        <line class="mu-pw-tick" x1="{{ $muX1 }}" y1="{{ $muY1 }}" x2="{{ $muX2 }}" y2="{{ $muY2 }}" />
                    @endfor
                    @foreach ([0 => '00', 360 => '06', 720 => '12', 1080 => '18'] as $muM => $muLab)
                        @php [$muTx, $muTy] = $muPt(207, $muM); @endphp
                        <text class="mu-pw-hour" x="{{ $muTx }}" y="{{ $muTy + 4 }}" text-anchor="middle" translate="no">{{ $muLab }}</text>
                    @endforeach
                    @foreach ($muList->take($muRingMax) as $muK => $muS)
                        @php
                            $muR = 168 - $muK * 17;
                            $muShift = $muShiftOf($muS);
                        @endphp
                        <g class="mu-pw-ring" data-mu-pw-ring="{{ $muS->id }}" data-on="{{ $muS->enabled ? 1 : 0 }}" data-next="{{ ($soonest['schedule']->id ?? null) === $muS->id ? 1 : 0 }}" style="--i: {{ $muK }}">
                            <circle class="mu-pw-track" cx="200" cy="200" r="{{ $muR }}" />
                            @php
                                $muAttrs = [];
                                foreach ($muDayNames as $muD => $muL) {
                                    $muSeg = $muSegments($muS, $muD, $muShift);
                                    $muAttrs['d'.$muD] = implode(' ', array_map(fn ($sg) => $muArcFull($muR, $sg[0], $sg[1]), $muSeg));
                                    $muIn = in_array($muD, $muS->dayList(), true);
                                    $muWm = $muIn ? $muMark($muS->wake_at, $muShift) : null;
                                    $muOm = $muIn ? $muMark($muS->shutdown_at, $muShift) : null;
                                    $muAttrs['w'.$muD] = $muWm === null ? '' : implode(',', $muPt($muR, (float) $muWm));
                                    $muAttrs['o'.$muD] = $muOm === null ? '' : implode(',', $muPt($muR, (float) $muOm));
                                }
                            @endphp
                            <path class="mu-pw-arc" pathLength="100" d="{{ $muAttrs['d'.$muToday] }}" @foreach ($muAttrs as $muAk => $muAv) data-{{ $muAk }}="{{ $muAv }}" @endforeach />
                            <circle class="mu-pw-wake" r="4.4" cx="{{ $muAttrs['w'.$muToday] !== '' ? explode(',', $muAttrs['w'.$muToday])[0] : 200 }}" cy="{{ $muAttrs['w'.$muToday] !== '' ? explode(',', $muAttrs['w'.$muToday])[1] : 200 }}" @if ($muAttrs['w'.$muToday] === '') hidden @endif />
                            <circle class="mu-pw-off" r="4.4" cx="{{ $muAttrs['o'.$muToday] !== '' ? explode(',', $muAttrs['o'.$muToday])[0] : 200 }}" cy="{{ $muAttrs['o'.$muToday] !== '' ? explode(',', $muAttrs['o'.$muToday])[1] : 200 }}" @if ($muAttrs['o'.$muToday] === '') hidden @endif />
                            <circle class="mu-pw-hit" cx="200" cy="200" r="{{ $muR }}" />
                        </g>
                    @endforeach
                    <g class="mu-pw-hand" data-mu-pw-hand style="transform: rotate({{ round($muNowMin / 1440 * 360, 2) }}deg)"><line x1="200" y1="128" x2="200" y2="14" /><circle cx="200" cy="14" r="5" /></g>
                </svg>
                <div class="mu-pw-center"><strong class="mu-pw-clock" data-mu-pw-clock translate="no">{{ sprintf('%02d:%02d', intdiv($muNowMin, 60), $muNowMin % 60) }}</strong><span>Now</span></div>
                <div class="mu-pw-days" role="group" aria-label="{{ \App\Support\Admin\UiText::t('Show the dial for') }}">
                    @foreach ($muDayNames as $muD => $muL)
                        <button type="button" data-mu-pw-day="{{ $muD }}" aria-pressed="{{ $muD === $muToday ? 'true' : 'false' }}" data-has="{{ isset($muDayHasWork[$muD]) ? 1 : 0 }}" style="--i: {{ $muD }}"><span>{{ $muL }}</span><i aria-hidden="true"></i></button>
                    @endforeach
                </div>
                <ul class="mu-pw-legend">
                    <li><span class="mu-pw-key mu-pw-key--wake" aria-hidden="true"></span> <span>Wake</span></li>
                    <li><span class="mu-pw-key mu-pw-key--off" aria-hidden="true"></span> <span>Shut down</span></li>
                    <li><span class="mu-pw-key mu-pw-key--paused" aria-hidden="true"></span> <span>Turned off</span></li>
                </ul>
            </div>

            <div class="mu-pw-side">
                <ul class="mu-pw-list" aria-label="{{ \App\Support\Admin\UiText::t('Power schedules') }}">
                    @foreach ($muList as $muK => $muS)
                        @php $muSelf = $muS->id === $muSelected; @endphp
                        <li style="--i: {{ $muK }}">
                            <button type="button" class="mu-pw-pick" data-mu-pw-pick="{{ $muS->id }}" data-on="{{ $muS->enabled ? 1 : 0 }}" data-ring="{{ $muK < $muRingMax ? 1 : 0 }}" aria-pressed="{{ $muSelf ? 'true' : 'false' }}">
                                <span class="mu-pw-dot" data-on="{{ $muS->enabled ? 1 : 0 }}" aria-hidden="true"></span>
                                <span class="mu-pw-pick__name" translate="no">{{ $muS->name }}</span>
                                <span class="mu-pw-pick__times" translate="no">{{ $muS->wake_at ?: '--:--' }} &rarr; {{ $muS->shutdown_at ?: '--:--' }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
                @if ($muList->count() > $muRingMax)
                    <p class="mu-pw-more">Only the first eight schedules are drawn on the dial; pick the others from the list.</p>
                @endif

                @foreach ($muList as $muS)
                    @php
                        $muN = $next[$muS->id] ?? null;
                        $muLr = $lastRuns[$muS->id] ?? [];
                        $muZ = $muTimes::zone($muS);
                        $muDays = $muS->dayList();
                    @endphp
                    <article class="mu-pw-card" data-mu-pw-card="{{ $muS->id }}" data-schedule="{{ $muS->id }}" @if ($muS->id !== $muSelected) hidden @endif>
                        <div class="mu-pw-card__head">
                            <a class="mu-pw-card__name" href="{{ route('admin.power.show', ['scheduleId' => $muS->id]) }}" translate="no">{{ $muS->name }}</a>
                            <span class="mu-pw-state" data-on="{{ $muS->enabled ? 1 : 0 }}"><span class="mu-pw-dot" data-on="{{ $muS->enabled ? 1 : 0 }}" aria-hidden="true"></span> <span>{{ $muS->enabled ? 'Turned on' : 'Turned off' }}</span></span>
                        </div>
                        <div class="mu-pw-times">
                            <div><x-icon name="sun" :size="18" /><span>Wake</span><strong translate="no">{{ $muS->wake_at ?: '-' }}</strong></div>
                            <div><x-icon name="moon" :size="18" /><span>Shut down</span><strong translate="no">{{ $muS->shutdown_at ?: '-' }}</strong></div>
                            <div><x-icon name="monitor" :size="18" /><span>PCs</span><strong translate="no">{{ $reach[$muS->id] ?? 0 }}</strong></div>
                        </div>
                        <ul class="mu-pw-week" aria-label="{{ \App\Support\Admin\UiText::t('Days') }}">
                            @foreach ($muDayNames as $muD => $muL)
                                <li data-on="{{ in_array($muD, $muDays, true) ? 1 : 0 }}"><span>{{ $muL }}</span></li>
                            @endforeach
                        </ul>
                        @if ($muZ !== $displayZone)<p class="mu-pw-zone" translate="no">{{ $muZ }}</p>@endif
                        @unless ($muS->skip_if_signed_in)
                            <p class="mu-pw-warn"><x-icon name="triangle-alert" :size="14" /> <span>Shuts down even when someone is signed in.</span></p>
                        @endunless
                        <p class="mu-pw-next">
                            <x-icon name="calendar-days" :size="15" />
                            @if ($muN)
                                @php $muNAt = $muN['at']->setTimezone($muZ); @endphp
                                <span class="mu-pw-lbl">Next action</span>
                                <span>{{ $muN['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $muDayNames[(int) $muNAt->dayOfWeekIso] }}</span> <strong translate="no">{{ $muNAt->format('Y-m-d H:i') }}</strong>
                            @else
                                <span>{{ $muS->enabled ? 'Nothing planned in the next two weeks.' : 'Turned off' }}</span>
                            @endif
                        </p>
                        <div class="mu-pw-last" data-power-last>
                            <p class="mu-pw-last__title">Last results</p>
                            @foreach (['wake' => 'Wake:', 'shutdown' => 'Shutdown:'] as $muA => $muLabel)
                                <p>
                                    @if (isset($muLr[$muA]))
                                        @php $muR2 = $muLr[$muA]; $muSkipped = $muR2->skipped_signed_in + $muR2->skipped_busy; $muRelay = $muR2->outcomeCount('kept_on_relay'); @endphp
                                        <span class="mu-pw-nowrap"><strong>{{ $muLabel }}</strong> <span translate="no">{{ $muR2->scheduled_for->setTimezone($muZ)->format('m-d H:i') }}</span>, <span translate="no">{{ $muR2->sent }}</span> <span>sent</span></span>
                                        @if ($muR2->already_on > 0)<span class="mu-pw-nowrap"><span translate="no">{{ $muR2->already_on }}</span> <span>already on</span></span>@endif
                                        @if ($muSkipped > 0)<span class="mu-pw-nowrap"><span translate="no">{{ $muSkipped }}</span> <span>skipped</span></span>@endif
                                        @if ($muR2->failed > 0)<span class="mu-pw-nowrap mu-pw-bad"><span translate="no">{{ $muR2->failed }}</span> <span>failed</span></span>@endif
                                        @if ($muRelay > 0)<span class="mu-pw-nowrap" data-run-relay><span translate="no">{{ $muRelay }}</span> <span>kept on as wake relay</span></span>@endif
                                    @else
                                        <strong>{{ $muLabel }}</strong> <span class="mu-pw-dim">Nothing has run yet</span>
                                    @endif
                                </p>
                            @endforeach
                        </div>
                        <div class="mu-pw-card__foot">
                            <a class="mu-pw-open" href="{{ route('admin.power.show', ['scheduleId' => $muS->id]) }}"><x-icon name="eye" :size="15" /> <span>Open</span> <x-icon name="arrow-right" :size="15" /></a>
                            @if ($can['manage'])<a class="mu-pw-edit" href="{{ route('admin.power.edit', ['scheduleId' => $muS->id]) }}"><x-icon name="pencil" :size="15" /> <span>Edit</span></a>@endif
                        </div>
                    </article>
                @endforeach
            </div>
        </div>
    @endif
</section>

<style>
    {{-- The dial replaces the classic header, energy block, number cards, table and overlap warning. --}}
    html[data-ui="modern"] [data-power-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-power { display: grid !important; gap: 22px; margin-bottom: 16px; color: #f1f3f6; }
    html[data-ui="modern"] .mu-desk-power h2, html[data-ui="modern"] .mu-desk-power h3 { margin: 0; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-power a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-power button { font-family: inherit; }

    {{-- Head: title, Create, one line of glass chips --}}
    html[data-ui="modern"] .mu-pw-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 14px 20px; align-items: end; padding: 6px 4px 0; animation: mu-pw-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-pw-head__title h2 { font-size: clamp(2rem, 3.2vw, 2.9rem); font-weight: 700; line-height: 1.05; }
    html[data-ui="modern"] .mu-pw-head__title p { margin: 8px 0 0; max-width: 62ch; font-size: 14.5px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-pw-chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pw-chips > li { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-pw-chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pw-chips > li.mu-pw-pop-wrap { padding: 0; position: relative; }
    html[data-ui="modern"] .mu-pw-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; display: inline-block; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] :is(.mu-pw-chips li[data-on="1"], .mu-pw-pick, .mu-pw-state) .mu-pw-dot[data-on="1"], html[data-ui="modern"] .mu-pw-chips li[data-on="1"] > .mu-pw-dot { background: #34d399; box-shadow: 0 0 10px rgba(52, 211, 153, .8); animation: mu-pw-beat 2.4s ease-in-out infinite; }
    @keyframes mu-pw-beat { 50% { box-shadow: 0 0 2px rgba(52, 211, 153, .4); } }
    html[data-ui="modern"] .mu-pw-cta { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 99px; font-size: 14px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .18); border: 1px solid rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .65); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 10px 26px rgba(0, 0, 0, .25); transition: transform .2s cubic-bezier(.3, 1.4, .5, 1), background .2s; }
    html[data-ui="modern"] .mu-pw-cta:hover { transform: translateY(-2px) scale(1.03); background: rgba(255, 255, 255, .28); }

    {{-- Popovers in the chip line: energy settings and overlap warning --}}
    html[data-ui="modern"] .mu-pw-pop { position: relative; }
    html[data-ui="modern"] .mu-pw-pop > summary { list-style: none; display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 99px; cursor: pointer; color: rgba(255, 255, 255, .9); }
    html[data-ui="modern"] .mu-pw-pop > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-pw-pop > summary:hover, html[data-ui="modern"] .mu-pw-pop[open] > summary { background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-pw-pop--warn > summary { color: #fbbf24; }
    html[data-ui="modern"] .mu-pw-pop__box { position: absolute; z-index: 40; top: calc(100% + 8px); left: 0; width: min(380px, 86vw); display: grid; gap: 10px; padding: 16px; border-radius: 18px; border: 1px solid rgba(255, 255, 255, .22); background: var(--mu-solid); -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px); box-shadow: 0 18px 40px rgba(0, 0, 0, .45); animation: mu-pw-menu .2s ease; }
    @keyframes mu-pw-menu { from { opacity: 0; transform: translateY(-6px) scale(.97); } }
    html[data-ui="modern"] .mu-pw-pop__note, html[data-ui="modern"] .mu-pw-pop__facts { margin: 0; font-size: 12.5px; line-height: 1.5; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-pw-pop__facts strong { color: #fff; }
    html[data-ui="modern"] .mu-pw-pop__list { margin: 0; padding-left: 18px; font-size: 13px; }
    html[data-ui="modern"] .mu-pw-pop form { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-pw-pop label { display: grid; gap: 4px; font-size: 12.5px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-pw-pop input { height: 38px; padding: 0 12px; border-radius: 12px; font-size: 14px; color: #fff; border: 1px solid rgba(255, 255, 255, .22); background: rgba(255, 255, 255, .08); outline: none; }
    html[data-ui="modern"] .mu-pw-pop input:focus { border-color: rgba(255, 255, 255, .55); background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-pw-err { font-size: 12px; color: #fb7185; }
    html[data-ui="modern"] .mu-pw-save { justify-self: start; display: inline-flex; align-items: center; gap: 7px; padding: 8px 18px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: #fff; cursor: pointer; background: rgba(255, 255, 255, .18); border: 1px solid rgba(255, 255, 255, .34); }
    html[data-ui="modern"] .mu-pw-save:hover { background: rgba(255, 255, 255, .28); }

    {{-- Stage: the dial on the left, the details on the right --}}
    html[data-ui="modern"] .mu-pw-stage { display: grid; grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr); gap: 22px; align-items: start; }
    html[data-ui="modern"] .mu-pw-dialbox { position: relative; display: grid; justify-items: center; gap: 14px; padding: 22px 22px 18px; border-radius: 30px; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .34); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 18px 44px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .14); animation: mu-pw-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .1s; }
    html[data-ui="modern"] .mu-pw-dial { display: block; width: min(100%, 500px); height: auto; aspect-ratio: 1; overflow: visible; }
    html[data-ui="modern"] .mu-pw-band { fill: none; stroke: rgba(255, 255, 255, .55); stroke-width: 3; stroke-linecap: round; }
    html[data-ui="modern"] .mu-pw-tick { stroke: rgba(255, 255, 255, .4); stroke-width: 1.2; stroke-linecap: round; }
    html[data-ui="modern"] .mu-pw-hour { fill: rgba(255, 255, 255, .75); font-size: 12px; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pw-track { fill: none; stroke: rgba(255, 255, 255, .09); stroke-width: 11; }
    html[data-ui="modern"] .mu-pw-ring { cursor: pointer; opacity: 0; animation: mu-pw-fade .6s ease forwards; animation-delay: calc(.25s + var(--i, 0) * 90ms); }
    @keyframes mu-pw-fade { to { opacity: 1; } }
    html[data-ui="modern"] .mu-pw-hit { fill: none; stroke: transparent; stroke-width: 15; pointer-events: stroke; }
    html[data-ui="modern"] .mu-pw-arc { fill: none; stroke: rgba(255, 255, 255, .5); stroke-width: 11; stroke-linecap: round; stroke-dasharray: 100; stroke-dashoffset: 0; transition: stroke .25s, filter .25s; }
    html[data-ui="modern"] .mu-pw-ring[data-on="0"] .mu-pw-arc { stroke: rgba(255, 255, 255, .28); stroke-width: 3; stroke-dasharray: 2 3; }
    html[data-ui="modern"] .mu-pw-ring.is-drawing .mu-pw-arc { animation: mu-pw-draw .9s cubic-bezier(.5, 0, .2, 1) backwards; }
    @keyframes mu-pw-draw { from { stroke-dashoffset: 100; } }
    html[data-ui="modern"] .mu-pw-ring:hover .mu-pw-arc, html[data-ui="modern"] .mu-pw-ring.is-hot .mu-pw-arc { stroke: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .mu-pw-ring.is-picked .mu-pw-arc { stroke: #fff; filter: drop-shadow(0 0 7px rgba(255, 255, 255, .85)); }
    html[data-ui="modern"] .mu-pw-ring.is-picked[data-on="0"] .mu-pw-arc { stroke: rgba(255, 255, 255, .7); filter: none; }
    html[data-ui="modern"] .mu-pw-ring[data-next="1"] .mu-pw-arc { animation: mu-pw-glow 3.2s ease-in-out infinite; }
    @keyframes mu-pw-glow { 50% { filter: drop-shadow(0 0 9px rgba(255, 255, 255, .9)); } }
    html[data-ui="modern"] .mu-pw-wake { fill: #fff; stroke: #fff; stroke-width: 1.4; pointer-events: none; }
    html[data-ui="modern"] .mu-pw-off { fill: rgba(20, 24, 36, .85); stroke: #fff; stroke-width: 2; pointer-events: none; }
    html[data-ui="modern"] .mu-pw-ring[data-on="0"] :is(.mu-pw-wake, .mu-pw-off) { opacity: .45; }
    html[data-ui="modern"] .mu-pw-wake[hidden], html[data-ui="modern"] .mu-pw-off[hidden] { display: none; }
    html[data-ui="modern"] .mu-pw-hand { transform-box: view-box; transform-origin: 200px 200px; transition: transform 1s linear; pointer-events: none; }
    html[data-ui="modern"] .mu-pw-hand line { stroke: rgba(255, 255, 255, .95); stroke-width: 1.6; stroke-linecap: round; filter: drop-shadow(0 0 4px rgba(255, 255, 255, .8)); }
    html[data-ui="modern"] .mu-pw-hand circle { fill: #fff; transform-box: fill-box; transform-origin: center; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .95)); animation: mu-pw-pulse 2.2s ease-in-out infinite; }
    @keyframes mu-pw-pulse { 50% { transform: scale(1.5); } }
    html[data-ui="modern"] .mu-pw-center { position: absolute; top: 22px; left: 22px; right: 22px; aspect-ratio: 1; max-width: 500px; margin: 0 auto; display: grid; place-content: center; justify-items: center; gap: 2px; pointer-events: none; }
    html[data-ui="modern"] .mu-pw-dialbox { --pad: 22px; }
    html[data-ui="modern"] .mu-pw-clock { font-size: clamp(1.5rem, 3.4vw, 2.5rem); font-weight: 700; color: #fff; font-variant-numeric: tabular-nums; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-pw-center span { font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }

    html[data-ui="modern"] .mu-pw-days { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px; padding: 4px; border-radius: 99px; border: 1px solid rgba(255, 255, 255, .14); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .mu-pw-days button { position: relative; padding: 6px 14px 10px; border-radius: 99px; font-size: 13px; color: rgba(255, 255, 255, .75); background: transparent; border: 0; cursor: pointer; transition: background .2s, color .2s, transform .2s; animation: mu-pw-rise .5s ease backwards; animation-delay: calc(.5s + var(--i, 0) * 40ms); }
    html[data-ui="modern"] .mu-pw-days button:hover { color: #fff; background: rgba(255, 255, 255, .08); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-pw-days button[aria-pressed="true"] { color: #fff; background: rgba(255, 255, 255, .2); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-pw-days i { position: absolute; left: 50%; bottom: 4px; width: 4px; height: 4px; margin-left: -2px; border-radius: 50%; background: rgba(255, 255, 255, .0); }
    html[data-ui="modern"] .mu-pw-days button[data-has="1"] i { background: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-pw-legend { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; justify-content: center; gap: 6px 16px; font-size: 12.5px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-pw-legend li { display: inline-flex; align-items: center; gap: 7px; }
    html[data-ui="modern"] .mu-pw-key { display: inline-block; width: 10px; height: 10px; border-radius: 50%; border: 2px solid #fff; background: #fff; }
    html[data-ui="modern"] .mu-pw-key--off { background: rgba(20, 24, 36, .85); }
    html[data-ui="modern"] .mu-pw-key--paused { width: 16px; height: 0; border-radius: 0; border-width: 0 0 2px; border-color: rgba(255, 255, 255, .55); border-style: dashed; background: transparent; }

    {{-- Side: the list of schedules and the details of the picked one --}}
    html[data-ui="modern"] .mu-pw-side { display: grid; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .mu-pw-list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pw-list li { animation: mu-pw-rise .55s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.3s + var(--i, 0) * 70ms); }
    html[data-ui="modern"] .mu-pw-pick { display: inline-flex; align-items: center; gap: 9px; max-width: 100%; padding: 8px 15px; border-radius: 99px; font-size: 13.5px; color: rgba(255, 255, 255, .86); cursor: pointer; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .3); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); transition: transform .25s cubic-bezier(.3, 1.4, .5, 1), background .2s, border-color .2s; }
    html[data-ui="modern"] .mu-pw-pick:hover { transform: translateY(-3px); border-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-pw-pick[aria-pressed="true"] { color: #fff; background: rgba(255, 255, 255, .22); border-color: rgba(255, 255, 255, .55); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-pw-pick[data-on="0"] .mu-pw-pick__name { opacity: .7; }
    html[data-ui="modern"] .mu-pw-pick__name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-pw-pick__times { font-size: 12px; color: rgba(255, 255, 255, .62); font-family: var(--mu-mono); white-space: nowrap; }
    html[data-ui="modern"] .mu-pw-more { margin: 0; font-size: 12.5px; color: rgba(255, 255, 255, .6); }

    html[data-ui="modern"] .mu-pw-card { display: grid; gap: 14px; padding: 20px 22px; border-radius: 26px; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .34); background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 18px 44px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .14); animation: mu-pw-rise .5s cubic-bezier(.2, .8, .2, 1) backwards; transition: transform .3s cubic-bezier(.3, 1.3, .5, 1), box-shadow .3s; }
    html[data-ui="modern"] .mu-pw-card[hidden] { display: none; }
    html[data-ui="modern"] .mu-pw-card:hover { transform: translateY(-3px); box-shadow: 0 26px 56px rgba(0, 0, 0, .34), inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-pw-card__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 14px; }
    html[data-ui="modern"] .mu-pw-card__name { font-size: 1.45rem; font-weight: 700; color: #fff !important; line-height: 1.2; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pw-card__name:hover { text-decoration: underline; text-underline-offset: 4px; text-decoration-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-pw-state { display: inline-flex; align-items: center; gap: 7px; padding: 3px 12px; border-radius: 99px; font-size: 12.5px; border: 1px solid rgba(255, 255, 255, .2); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-pw-times { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .mu-pw-times > div { display: grid; gap: 2px; justify-items: start; padding: 12px 14px; border-radius: 18px; border: 1px solid rgba(255, 255, 255, .13); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-pw-times span { font-size: 12px; color: rgba(255, 255, 255, .65); }
    html[data-ui="modern"] .mu-pw-times strong { font-size: 1.55rem; line-height: 1.1; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pw-week { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-pw-week li { padding: 3px 11px; border-radius: 99px; font-size: 12.5px; color: rgba(255, 255, 255, .45); border: 1px dashed rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-pw-week li[data-on="1"] { color: #fff; border-style: solid; border-color: rgba(255, 255, 255, .45); background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-pw-zone { margin: 0; font-size: 12px; color: rgba(255, 255, 255, .6); font-family: var(--mu-mono); }
    html[data-ui="modern"] .mu-pw-warn { display: flex; align-items: flex-start; gap: 7px; margin: 0; font-size: 12.5px; color: #fbbf24; }
    html[data-ui="modern"] .mu-pw-warn svg { flex: none; margin-top: 2px; }
    html[data-ui="modern"] .mu-pw-next { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 6px; margin: 0; font-size: 13.5px; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-pw-next strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pw-last { display: grid; gap: 4px; padding: 10px 14px; border-radius: 16px; border: 1px solid rgba(255, 255, 255, .1); background: rgba(255, 255, 255, .04); font-size: 12.5px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-pw-last p { margin: 0; display: flex; flex-wrap: wrap; gap: 2px 12px; }
    html[data-ui="modern"] .mu-pw-last .mu-pw-last__title { font-size: 11.5px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-pw-nowrap { white-space: nowrap; }
    html[data-ui="modern"] .mu-pw-bad { color: #fb7185; }
    html[data-ui="modern"] .mu-pw-dim { color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-pw-card__foot { display: flex; flex-wrap: wrap; gap: 10px; }
    html[data-ui="modern"] .mu-pw-open, html[data-ui="modern"] .mu-pw-edit { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .3); border-top-color: rgba(255, 255, 255, .55); transition: gap .25s, background .2s, transform .2s; }
    html[data-ui="modern"] .mu-pw-open:hover, html[data-ui="modern"] .mu-pw-edit:hover { gap: 11px; background: rgba(255, 255, 255, .26); transform: translateY(-1px); }

    {{-- Empty --}}
    html[data-ui="modern"] .mu-pw-stage--empty { align-items: center; }
    html[data-ui="modern"] .mu-pw-empty { display: grid; gap: 12px; justify-items: start; padding: 24px; border-radius: 26px; border: 1px solid rgba(255, 255, 255, .15); background: var(--mu-panel-fill); animation: mu-pw-rise .7s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    html[data-ui="modern"] .mu-pw-empty p { margin: 0; font-size: 14px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-pw-empty ol { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pw-empty li { display: inline-flex; align-items: center; gap: 7px; padding: 5px 13px; border-radius: 99px; font-size: 13px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .06); }

    @keyframes mu-pw-rise { from { opacity: 0; transform: translateY(16px); } }

    {{-- Liquid glass: the surfaces, capsules and type use the shared tokens (partials/modern-ui). --}}
    html[data-ui="modern"] .mu-desk-power { font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-power :is(h2, h3) { letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-pw-head__title h2 { font-weight: 800; letter-spacing: -.035em; }
    html[data-ui="modern"] :is(.mu-pw-dialbox, .mu-pw-card, .mu-pw-empty, .mu-pw-pop__box) { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] :is(.mu-pw-dialbox, .mu-pw-card, .mu-pw-empty)::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-pw-dialbox { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] :is(.mu-pw-card, .mu-pw-empty) { border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .mu-pw-pop__box { border-radius: var(--lg-r-md); }
    html[data-ui="modern"] :is(.mu-pw-chips > li, .mu-pw-pick, .mu-pw-state) { background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border-color: var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .mu-pw-cta { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; box-shadow: 0 10px 26px rgba(0, 0, 0, .28); transition: transform .35s var(--lg-spring), box-shadow .2s; }
    html[data-ui="modern"] .mu-pw-cta:hover { background: #fff; }
    html[data-ui="modern"] :is(.mu-pw-cta, .mu-pw-pick, .mu-pw-open, .mu-pw-edit, .mu-pw-save, .mu-pw-days button):active { transform: scale(.97); }
    html[data-ui="modern"] :is(.mu-pw-open, .mu-pw-edit, .mu-pw-save) { background: var(--lg-control); border-color: var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-pw-open { background: var(--lg-control-on); color: var(--lg-on-light) !important; border-color: transparent; }
    html[data-ui="modern"] .mu-pw-open:hover { background: #fff; }
    html[data-ui="modern"] .mu-pw-days { background: var(--lg-control); border-color: var(--lg-border); }
    html[data-ui="modern"] .mu-pw-days button[aria-pressed="true"] { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .mu-pw-days button[aria-pressed="true"] i { background: var(--lg-on-light); }
    html[data-ui="modern"] .mu-pw-times > div { border-radius: var(--lg-r-md); border-color: var(--lg-sep); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-pw-times strong { font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .mu-pw-week li[data-on="1"] { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; font-weight: 600; }
    html[data-ui="modern"] .mu-pw-last { border-radius: var(--lg-r-md); border-color: var(--lg-sep); }
    html[data-ui="modern"] .mu-pw-pop__box input { border-radius: var(--lg-r-sm); }
    html[data-ui="modern"] .mu-pw-bad { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-pw-warn { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pw-lbl::after { content: ":"; }
    html[data-ui="modern"] .mu-desk-power :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-pw-stage { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-pw-head { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-pw-dialbox { padding: 14px 10px; }
        html[data-ui="modern"] .mu-pw-center { top: 14px; left: 10px; right: 10px; }
        html[data-ui="modern"] .mu-pw-times > div { padding: 10px; }
        html[data-ui="modern"] .mu-pw-times strong { font-size: 1.2rem; }
        html[data-ui="modern"] .mu-pw-days button { padding: 6px 9px 10px; }
        html[data-ui="modern"] .mu-pw-pop__box { position: static; width: auto; margin-top: 6px; }
        html[data-ui="modern"] .mu-pw-chips > li.mu-pw-pop-wrap { display: block; border-radius: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-power, html[data-ui="modern"] .mu-desk-power * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-pw-ring { opacity: 1; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-pw]');
        var hand = document.querySelector('[data-mu-pw-hand]');
        var clock = document.querySelector('[data-mu-pw-clock]');
        var base = {{ $muNowMin }} * 60, born = Date.now();
        function tick() {
            var s = (base + Math.floor((Date.now() - born) / 1000)) % 86400;
            if (hand) { hand.style.transform = 'rotate(' + (s / 86400 * 360).toFixed(2) + 'deg)'; }
            if (clock) {
                var m = Math.floor(s / 60);
                clock.textContent = ('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + (m % 60)).slice(-2);
            }
        }
        tick();
        setInterval(tick, 5000);
        // One popover open at a time; a click elsewhere or Escape closes them.
        document.addEventListener('click', function (e) { document.querySelectorAll('[data-mu-pw-pop][open]').forEach(function (m) { if (!m.contains(e.target)) { m.removeAttribute('open'); } }); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { document.querySelectorAll('[data-mu-pw-pop][open]').forEach(function (m) { m.removeAttribute('open'); }); } });
        if (!root) { return; }
        var rings = root.querySelectorAll('[data-mu-pw-ring]'), picks = root.querySelectorAll('[data-mu-pw-pick]'),
            cards = root.querySelectorAll('[data-mu-pw-card]'), days = root.querySelectorAll('[data-mu-pw-day]');
        var day = parseInt(root.getAttribute('data-today'), 10) || 1, current = '{{ $muSelected }}';
        function place(el, val) {
            if (!val) { el.setAttribute('hidden', ''); return; }
            var p = val.split(',');
            el.setAttribute('cx', p[0]); el.setAttribute('cy', p[1]); el.removeAttribute('hidden');
        }
        function drawDay() {
            rings.forEach(function (g) {
                var arc = g.querySelector('.mu-pw-arc');
                arc.setAttribute('d', arc.getAttribute('data-d' + day) || '');
                place(g.querySelector('.mu-pw-wake'), arc.getAttribute('data-w' + day));
                place(g.querySelector('.mu-pw-off'), arc.getAttribute('data-o' + day));
                g.classList.remove('is-drawing'); void g.getBoundingClientRect(); g.classList.add('is-drawing');
            });
            days.forEach(function (b) { b.setAttribute('aria-pressed', parseInt(b.getAttribute('data-mu-pw-day'), 10) === day ? 'true' : 'false'); });
        }
        function pick(id) {
            current = id;
            cards.forEach(function (c) { c.hidden = c.getAttribute('data-mu-pw-card') !== id; });
            picks.forEach(function (p) { p.setAttribute('aria-pressed', p.getAttribute('data-mu-pw-pick') === id ? 'true' : 'false'); });
            rings.forEach(function (g) { g.classList.toggle('is-picked', g.getAttribute('data-mu-pw-ring') === id); });
        }
        rings.forEach(function (g) {
            g.addEventListener('click', function () { pick(g.getAttribute('data-mu-pw-ring')); });
        });
        picks.forEach(function (p) {
            var id = p.getAttribute('data-mu-pw-pick');
            p.addEventListener('click', function () { pick(id); });
            function hot(on) { rings.forEach(function (g) { if (g.getAttribute('data-mu-pw-ring') === id) { g.classList.toggle('is-hot', on); } }); }
            p.addEventListener('mouseenter', function () { hot(true); });
            p.addEventListener('mouseleave', function () { hot(false); });
            p.addEventListener('focus', function () { hot(true); });
            p.addEventListener('blur', function () { hot(false); });
        });
        days.forEach(function (b) { b.addEventListener('click', function () { day = parseInt(b.getAttribute('data-mu-pw-day'), 10); drawDay(); }); });
        pick(current);
    })();
</script>
