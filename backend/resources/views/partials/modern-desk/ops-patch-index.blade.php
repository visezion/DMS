{{--
    Modern view, Updates > Overview: "The readiness board". A big readiness ring (how many scanned PCs are fully patched) next to the
    verdict, a severity ladder whose bars grow to what is missing, an inset list of what waits for a person, the patch runs in progress
    as live lanes, and the PCs missing critical updates as chips. Included by admin/patch/index.blade.php inside the Updates page, which
    hides its classic hero, counters and cards in this view (data-ops-classic). Reads the view's $overview, $sev, $critical,
    $suggestions, $activeRuns and the hero variables it already computed.
--}}
@php
    $opsScanned = (int) $overview['devices_scanned'];
    $opsTotal = (int) $overview['devices_total'];
    $opsUp = (int) $overview['devices_up_to_date'];
    $opsPct = $opsTotal > 0 ? (int) round($opsUp / $opsTotal * 100) : 0;
    $opsCirc = 2 * M_PI * 78;
    $opsOther = (int) ($sev['moderate'] + $sev['low'] + $sev['unrated']);
    $opsMax = max(1, (int) $sev['critical'], (int) $sev['important'], $opsOther);
    $opsLadder = [
        ['key' => 'critical', 'label' => 'Missing critical', 'n' => (int) $sev['critical'], 'tone' => $sev['critical'] > 0 ? 'bad' : 'off', 'note' => $overview['devices_missing_critical'].($overview['devices_missing_critical'] === 1 ? ' PC affected' : ' PCs affected')],
        ['key' => 'important', 'label' => 'Missing important', 'n' => (int) $sev['important'], 'tone' => $sev['important'] > 0 ? 'warn' : 'off', 'note' => 'Rated important by Microsoft'],
        ['key' => 'other', 'label' => 'Moderate, low or unrated', 'n' => $opsOther, 'tone' => 'run', 'note' => 'Lower priority'],
    ];
    $opsRunTone = ['awaiting_approval' => 'warn', 'scheduled' => 'run', 'running' => 'run', 'needs_attention' => 'bad'];
    $opsVerdict = ['danger' => 'bad', 'warning' => 'warn', 'success' => 'ok', 'neutral' => 'off'][$heroTone] ?? 'off';
@endphp

<section class="mu-only ops-app ops-pov" data-mu-desk="ops-patch-index" aria-label="Updates">
    <div class="ops-pov__hero mu-lg" data-ops-hero data-s="{{ $opsVerdict }}">
        <div class="ops-gauge" data-s="{{ $opsVerdict }}" role="img" aria-label="{{ $opsUp }} / {{ $opsTotal }}">
            <svg viewBox="0 0 180 180" aria-hidden="true" focusable="false">
                <circle class="ops-gauge__track" cx="90" cy="90" r="78"></circle>
                <circle class="ops-gauge__fill" cx="90" cy="90" r="78" stroke-dasharray="{{ number_format($opsCirc, 2, '.', '') }}" style="--c: {{ number_format($opsCirc, 2, '.', '') }}; --o: {{ number_format($opsCirc * (1 - ($opsTotal > 0 ? $opsUp / $opsTotal : 0)), 2, '.', '') }}"></circle>
            </svg>
            <div class="ops-gauge__n"><strong translate="no">{{ app()->getLocale() === 'tr' ? '%'.$opsPct : $opsPct.'%' }}</strong><span>Up to date</span><em translate="no">{{ $opsScanned }} / {{ $opsTotal }}</em></div>
        </div>
        <div class="ops-pov__verdict">
            <p class="ops-title__eyebrow">Windows updates across PCs</p>
            <h3>{{ $heroTitle }}</h3>
            <p class="ops-pov__text">{{ $heroText }}</p>
            <div class="ops-actions">
                <a class="ops-btn ops-btn--primary" href="{{ route('admin.patch.updates') }}"><x-icon name="list-checks" :size="16" /> <span>Review updates</span></a>
                <a class="ops-btn" href="{{ route('admin.patch.runs') }}"><x-icon name="calendar-clock" :size="16" /> <span>Patch runs</span></a>
                <a class="ops-btn" href="{{ route('admin.patch.rings') }}"><x-icon name="layers" :size="16" /> <span>Rings</span></a>
            </div>
        </div>
    </div>

    <div class="ops-ladder mu-lg" aria-label="{{ \App\Support\Admin\UiText::t('Counts') }}">
        @foreach ($opsLadder as $row)
            <div class="ops-ladder__row" data-s="{{ $row['tone'] }}" style="--i: {{ $loop->index }}; --w: {{ number_format($row['n'] / $opsMax * 100, 1, '.', '') }}%">
                <div class="ops-ladder__label"><strong>{{ $row['label'] }}</strong><span>{{ $row['note'] }}</span></div>
                <div class="ops-ladder__bar"><i></i></div>
                <strong class="ops-ladder__n" translate="no">{{ number_format($row['n']) }}</strong>
            </div>
        @endforeach
        <div class="ops-ladder__row" data-s="ok" style="--i: 3; --w: {{ $opsTotal > 0 ? number_format($opsUp / $opsTotal * 100, 1, '.', '') : 0 }}%">
            <div class="ops-ladder__label"><strong>Up to date</strong><span>{{ $opsScanned.' of '.$opsTotal.' PCs scanned' }}</span></div>
            <div class="ops-ladder__bar"><i></i></div>
            <strong class="ops-ladder__n" translate="no">{{ number_format($opsUp) }}</strong>
        </div>
    </div>

    <div class="ops-pov__cols">
        <div class="ops-pov__col">
            @php
                $opsNotes = [];
                if ($overview['pending_approval'] > 0) { $opsNotes[] = ['warn', 'list-checks', ($overview['pending_approval'] === 1 ? '1 update waits for your decision.' : $overview['pending_approval'].' updates wait for your decision.'), route('admin.patch.updates')]; }
                if ($overview['devices_not_scanned'] > 0) { $opsNotes[] = ['off', 'refresh-cw', $overview['devices_not_scanned'].($overview['devices_not_scanned'] === 1 ? ' PC has not been scanned yet and is not counted as up to date.' : ' PCs have not been scanned yet and are not counted as up to date.'), null]; }
                if ($overview['devices_stale'] > 0) { $opsNotes[] = ['warn', 'clock', $overview['devices_stale'].' scan(s) are older than 7 days.', null]; }
                if ($overview['devices_reboot_required'] > 0) { $opsNotes[] = ['warn', 'power', ($overview['devices_reboot_required'] === 1 ? $overview['devices_reboot_required'].' PC is waiting for a restart.' : $overview['devices_reboot_required'].' PCs are waiting for a restart.'), null]; }
            @endphp
            <h3 class="ops-h">Waiting for a person</h3>
            <ul class="ops-inset mu-lg">
                @forelse ($opsNotes as [$tone, $icon, $text, $href])
                    <li data-s="{{ $tone }}">
                        <x-icon :name="$icon" :size="18" />
                        @if ($href)<a href="{{ $href }}">{{ $text }}</a>@else<span>{{ $text }}</span>@endif
                    </li>
                @empty
                    <li data-s="ok"><x-icon name="shield-check" :size="18" /><span>Nothing is missing right now.</span></li>
                @endforelse
            </ul>

            @if (count($suggestions) > 0)
                <h3 class="ops-h">Worth a look</h3>
                <p class="ops-h__sub">Suggestions only. Nothing is approved or run until a person does it.</p>
                <ul class="ops-inset mu-lg" data-ops-suggestions>
                    @foreach ($suggestions as $s)<li data-s="bare"><x-icon name="sparkles" :size="18" /><span>@if (isset($s['label']))<span translate="no">{{ $s['label'] }}</span> <span>{{ $s['devices'] === 1 ? 'is rated critical and missing on '.$s['devices'].' PC.' : 'is rated critical and missing on '.$s['devices'].' PCs.' }}</span> <span>Suggestion: approve it for the pilot ring first.</span>@else{{ $s['text'] }}@endif</span></li>@endforeach
                </ul>
            @endif
        </div>

        <div class="ops-pov__col">
            <h3 class="ops-h">Patch runs in progress</h3>
            @if (count($activeRuns) > 0)
                <ul class="ops-lanes">
                    @foreach ($activeRuns as $run)
                        <li class="mu-lg" data-s="{{ $opsRunTone[$run->status] ?? 'off' }}" style="--i: {{ $loop->index }}">
                            <span class="ops-lane__bar" aria-hidden="true"></span>
                            <a href="{{ route('admin.patch.runs.show', ['runId' => $run->id]) }}" translate="no">{{ $run->name }}</a>
                            <span class="ops-pill" data-s="{{ $opsRunTone[$run->status] ?? 'off' }}">{{ str_replace('_', ' ', $run->status) }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="ops-quiet mu-lg"><x-icon name="calendar-clock" :size="18" /> <span>No patch run is in progress.</span></p>
            @endif

            <h3 class="ops-h">PCs missing critical updates</h3>
            @if (count($critical) === 0)
                <p class="ops-quiet mu-lg" data-s="ok"><x-icon name="shield-check" :size="18" /> <span>No scanned PC is missing a critical update</span></p>
            @else
                <div class="ops-chips">
                    @foreach ($critical as $row)
                        <a class="ops-chip" data-s="bad" style="--i: {{ min($loop->index, 20) }}" href="{{ route('admin.patch.devices.show', ['deviceId' => $row['device_id']]) }}">
                            <span class="ops-chip__dot" aria-hidden="true"></span><span translate="no">{{ $row['hostname'] }}</span>
                            <small>{{ $row['missing_critical'] }} critical</small>
                            @if ($row['frozen_session'])<x-icon name="lock" :size="13" />@endif
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] .ops-pov__hero { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 28px; align-items: center; padding: 28px 34px; border-radius: var(--lg-r-xl); animation: ops-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-gauge { position: relative; width: 200px; height: 200px; }
    html[data-ui="modern"] .ops-gauge svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .ops-gauge__track { fill: none; stroke: var(--lg-control); stroke-width: 12; }
    html[data-ui="modern"] .ops-gauge__fill { fill: none; stroke: var(--lg-text); stroke-width: 12; stroke-linecap: round; stroke-dashoffset: var(--o); animation: ops-gauge-draw 1.4s var(--lg-spring) backwards .3s; }
    html[data-ui="modern"] .ops-gauge[data-s="ok"] .ops-gauge__fill { stroke: var(--lg-ok); }
    html[data-ui="modern"] .ops-gauge[data-s="warn"] .ops-gauge__fill { stroke: var(--lg-warn); }
    html[data-ui="modern"] .ops-gauge[data-s="bad"] .ops-gauge__fill { stroke: var(--lg-bad); }
    @keyframes ops-gauge-draw { from { stroke-dashoffset: var(--c); } }
    html[data-ui="modern"] .ops-gauge__n { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 2px; text-align: center; }
    html[data-ui="modern"] .ops-gauge__n strong { font-size: 3.1rem; font-weight: 800; letter-spacing: -.05em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-gauge__n span { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-gauge__n em { font-style: normal; font-size: 13px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-pov__verdict { display: grid; gap: 8px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .ops-pov__verdict h3 { margin: 0; font-size: clamp(1.7rem, 3vw, 2.6rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.06; }
    html[data-ui="modern"] .ops-pov__hero[data-s="bad"] .ops-pov__verdict h3 { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-pov__hero[data-s="ok"] .ops-pov__verdict h3 { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-pov__text { margin: 0 0 6px; font-size: 15px; color: var(--lg-text-2); max-width: 56ch; }

    html[data-ui="modern"] .ops-ladder { display: grid; gap: 4px; padding: 14px 26px; border-radius: var(--lg-r-xl); animation: ops-rise .6s var(--lg-spring) backwards .1s; }
    html[data-ui="modern"] .ops-ladder__row { display: grid; grid-template-columns: minmax(150px, 280px) minmax(0, 1fr) 70px; align-items: center; gap: 18px; padding: 12px 0; }
    html[data-ui="modern"] .ops-ladder__row + .ops-ladder__row { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .ops-ladder__label { display: grid; gap: 1px; min-width: 0; }
    html[data-ui="modern"] .ops-ladder__label strong { font-size: 15px; font-weight: 650; letter-spacing: -.01em; }
    html[data-ui="modern"] .ops-ladder__label span { font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-ladder__bar { height: 12px; border-radius: 99px; background: var(--lg-control); overflow: hidden; }
    html[data-ui="modern"] .ops-ladder__bar i { display: block; height: 100%; width: var(--w); min-width: 4px; border-radius: inherit; background: var(--lg-text); transform-origin: left; animation: ops-grow-x 1.1s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 110ms + .35s); }
    html[data-ui="modern"] .ops-ladder__row[data-s="bad"] .ops-ladder__bar i { background: var(--lg-bad); }
    html[data-ui="modern"] .ops-ladder__row[data-s="warn"] .ops-ladder__bar i { background: var(--lg-warn); }
    html[data-ui="modern"] .ops-ladder__row[data-s="ok"] .ops-ladder__bar i { background: var(--lg-ok); }
    html[data-ui="modern"] .ops-ladder__row[data-s="off"] .ops-ladder__bar i { background: var(--lg-text-3); opacity: .5; }
    html[data-ui="modern"] .ops-ladder__n { text-align: right; font-size: 1.5rem; font-weight: 800; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    @keyframes ops-grow-x { from { transform: scaleX(0); } }

    html[data-ui="modern"] .ops-pov__cols { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 22px; align-items: start; }
    html[data-ui="modern"] .ops-pov__col { display: grid; gap: 12px; min-width: 0; }
    html[data-ui="modern"] .ops-h { margin: 8px 0 0; font-size: 1.2rem; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .ops-h__sub { margin: -8px 0 0; font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-inset { list-style: none; margin: 0; padding: 4px 0; border-radius: var(--lg-r-lg); animation: ops-rise .6s var(--lg-spring) backwards .2s; }
    html[data-ui="modern"] .ops-inset li { display: flex; align-items: flex-start; gap: 12px; margin: 0 0 0 18px; padding: 13px 18px 13px 0; font-size: 14.5px; color: var(--lg-text); }
    html[data-ui="modern"] .ops-inset li + li { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .ops-inset li svg { flex: none; margin-top: 2px; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-inset li[data-s="warn"] svg { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-inset li[data-s="ok"] svg { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-inset a { color: var(--lg-text) !important; text-decoration: underline; text-underline-offset: 3px; }
    html[data-ui="modern"] .ops-lanes { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
    html[data-ui="modern"] .ops-lanes li { position: relative; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 14px; padding: 16px 20px 16px 26px; border-radius: var(--lg-r-lg); overflow: hidden; animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms + .2s); }
    html[data-ui="modern"] .ops-lanes a { font-weight: 650; font-size: 1.02rem; letter-spacing: -.015em; color: var(--lg-text) !important; text-decoration: none; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-lanes a:hover { text-decoration: underline; }
    html[data-ui="modern"] .ops-lane__bar { position: absolute; left: 0; top: 0; bottom: 0; width: 6px; background: var(--lg-text-3); }
    html[data-ui="modern"] .ops-lanes li[data-s="run"] .ops-lane__bar { background: linear-gradient(var(--lg-text), rgba(245, 245, 247, .25), var(--lg-text)); background-size: 100% 200%; animation: ops-lane 1.6s linear infinite; }
    html[data-ui="modern"] .ops-lanes li[data-s="warn"] .ops-lane__bar { background: var(--lg-warn); }
    html[data-ui="modern"] .ops-lanes li[data-s="bad"] .ops-lane__bar { background: var(--lg-bad); }
    @keyframes ops-lane { to { background-position: 0 -200%; } }
    html[data-ui="modern"] .ops-quiet { display: flex; align-items: center; gap: 10px; margin: 0; padding: 16px 20px; border-radius: var(--lg-r-lg); font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-quiet[data-s="ok"] svg { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .ops-pov .ops-chip { display: inline-flex; align-items: center; gap: 8px; max-width: 100%; padding: 8px 15px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); font-size: 13.5px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; transition: transform .3s var(--lg-spring), background .2s; animation: ops-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms + .2s); }
    html[data-ui="modern"] .ops-pov .ops-chip:hover { background: rgba(255, 255, 255, .22); transform: translateY(-2px); }
    html[data-ui="modern"] .ops-pov .ops-chip small { font-size: 12px; color: var(--lg-bad); font-weight: 650; }
    html[data-ui="modern"] .ops-pov .ops-chip__dot { width: 9px; height: 9px; border-radius: 50%; background: var(--lg-bad); flex: none; }
    @media (max-width: 900px) {
        html[data-ui="modern"] .ops-pov__hero { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 24px 18px; }
        html[data-ui="modern"] .ops-pov__verdict { justify-items: center; }
        html[data-ui="modern"] .ops-pov__cols { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .ops-ladder__row { grid-template-columns: minmax(0, 1fr) 56px; }
        html[data-ui="modern"] .ops-ladder__bar { grid-column: 1 / -1; grid-row: 2; }
        html[data-ui="modern"] .ops-ladder { padding: 10px 18px; }
    }
</style>
