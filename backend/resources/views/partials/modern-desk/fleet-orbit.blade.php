{{--
    Modern view, Groups: the Fleet orbit (once the Orbit view of the Command Center page). DMS in the middle, one sector per
    device group, every PC a dot on the rings of its group, lit while it is online. Select a PC or a group to see it in the
    Selected panel; Find a PC dims the others. Included by partials/modern-desk/groups, so it reads $fleetOrbit (FleetOrbit::layout
    of App\Services\Dashboard\FleetDots: the first 400 PCs, null without devices.read) and $fleetOrbitTotal from
    GroupController::groups. Read-only; it reads its states again every minute.
--}}
@if (($fleetOrbit ?? null) !== null)
@php
    $ov = $fleetOrbit;
    $foGrey = ['#fafafa', '#c4c4cc', '#8b8b94', '#e4e4e7', '#a1a1aa', '#d4d4d8', '#71717a', '#f4f4f5', '#b4b4bc', '#9a9aa3'];
    foreach ($ov['groups'] as $foI => $foG) { if (($foG['kind'] ?? '') === 'group') { $ov['groups'][$foI]['color'] = $foGrey[$foI % count($foGrey)]; } }
    $foBrand = (string) (\App\Support\Branding::get()['name'] ?? 'DMS');
    $ovCounts = ['on' => 0, 'off' => 0, 'pending' => 0, 'quarantined' => 0];
    foreach ($ov['devices'] as $d) { $ovCounts[$d['state']] = ($ovCounts[$d['state']] ?? 0) + 1; }
    $ovStates = [['on', 'Online', 'var(--cc-ok)'], ['off', 'Offline', 'var(--cc-idle)'], ['pending', 'Waiting to enroll', 'var(--cc-warn)'], ['quarantined', 'Quarantined', 'var(--cc-bad)']];
    $ovSeen = function (?string $iso): string {
        if ($iso === null || $iso === '') { return ''; }
        $at = \Illuminate\Support\Carbon::parse($iso)->setTimezone(config('app.timezone'))->locale(app()->getLocale());

        return $at->isToday() ? $at->isoFormat('HH:mm') : $at->isoFormat('MMM D, HH:mm');
    };
    $ovGroupName = fn (array $g): string => $g['kind'] === 'group' ? (string) $g['name'] : ($g['kind'] === 'other' ? 'Other groups' : 'No group');
    $ovRings = [];
    for ($r = \App\Services\Dashboard\FleetOrbit::FIRST_RING; $r <= $ov['labelRadius'] - 30; $r += \App\Services\Dashboard\FleetOrbit::RING_STEP) { $ovRings[] = $r; }
    $ovCx = \App\Services\Dashboard\FleetOrbit::CX;
    $ovCy = \App\Services\Dashboard\FleetOrbit::CY;
    $ovHub = collect($ov['groups'])->keyBy('key');
@endphp
<div class="mu-fleetorbit" id="fleet-orbit" data-mu-fleet-orbit>
    <div class="cc-orbitview">
        <section class="cc-panel cc-glass cc-ov-stage" aria-labelledby="cc-ov-h">
            <div class="cc-ov-head">
                <div>
                    <h2 class="cc-h" id="cc-ov-h"><x-icon name="circle-dashed" :size="18" /> <span>Fleet orbit</span></h2>
                    <p class="cc-sub">Every PC around DMS, grouped by device group. Select a PC or a group to see it here.</p>
                </div>
                <div class="cc-ov-tools">
                    <label class="cc-ov-find"><x-icon name="search" :size="16" /><span class="cc-sr">Find a PC</span><input type="search" placeholder="Find a PC…" maxlength="60" autocomplete="off" data-cc-ov-find /><span class="cc-ov-nomatch" role="status" aria-live="polite" data-cc-ov-nomatch hidden>No PC matches</span></label>
                    <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span>
                </div>
            </div>
            @if ($ov['devices'] === [])
                <p class="cc-empty">No devices enrolled yet.</p>
            @else
                <svg class="cc-ov" viewBox="{{ $ov['viewBox'] }}" role="group" aria-label="Fleet orbit" data-cc-ov>
                    <defs>
                        <radialGradient id="ccOvCore" cx=".5" cy=".4" r=".6"><stop offset="0" stop-color="#f4f4f5" stop-opacity=".35" /><stop offset=".55" stop-color="#18181b" stop-opacity=".85" /><stop offset="1" stop-color="#000" stop-opacity=".9" /></radialGradient>
                    </defs>
                    @foreach ($ovRings as $r)<circle class="cc-ov-ring" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ $r }}" />@endforeach
                    <circle class="cc-ov-ring cc-ov-ring--spin" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ $ov['labelRadius'] - 14 }}" />
                    <circle class="cc-ov-ring cc-ov-ring--hub" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ \App\Services\Dashboard\FleetOrbit::HUB_R }}" />
                    <g class="cc-ov-links">
                        @foreach ($ov['groups'] as $g)
                            <path class="cc-ov-spoke" data-gk="{{ $g['key'] }}" style="--c: {{ $g['color'] }}" pathLength="1" d="M{{ $ovCx }} {{ $ovCy }} L{{ $g['hub']['x'] }} {{ $g['hub']['y'] }}" />
                            <path class="cc-ov-flow" data-gk="{{ $g['key'] }}" style="--c: {{ $g['color'] }}; animation-delay: {{ $loop->index * .4 }}s" pathLength="1" d="M{{ $ovCx }} {{ $ovCy }} L{{ $g['hub']['x'] }} {{ $g['hub']['y'] }}" />
                        @endforeach
                        @foreach ($ov['devices'] as $d)
                            <path class="cc-ov-link" data-gk="{{ $d['gk'] }}" style="--c: {{ $ovHub[$d['gk']]['color'] }}; --t: {{ $d['t'] }}" pathLength="1" d="M{{ $ovHub[$d['gk']]['hub']['x'] }} {{ $ovHub[$d['gk']]['hub']['y'] }} L{{ $d['x'] }} {{ $d['y'] }}" />
                        @endforeach
                    </g>
                    @foreach ($ov['groups'] as $g)
                        <g class="cc-ov-group" data-gk="{{ $g['key'] }}" @if ($g['kind'] === 'group') data-url="{{ route('admin.groups.show', ['groupId' => $g['id']]) }}" @endif style="--c: {{ $g['color'] }}" tabindex="0" role="button" aria-label="{{ $ovGroupName($g) }}">
                            <path class="cc-ov-band" pathLength="1" d="{{ $g['arc'] }}" />
                            <circle class="cc-ov-hub" cx="{{ $g['hub']['x'] }}" cy="{{ $g['hub']['y'] }}" r="15" />
                            <text class="cc-ov-hubn" x="{{ $g['hub']['x'] }}" y="{{ $g['hub']['y'] }}" translate="no">{{ $g['count'] }}</text>
                            <text class="cc-ov-label" x="{{ $g['label']['x'] }}" y="{{ $g['label']['y'] }}" text-anchor="{{ $g['label']['anchor'] }}"><tspan @if ($g['kind'] === 'group') translate="no" @endif>{{ \Illuminate\Support\Str::limit($ovGroupName($g), 24) }}</tspan><tspan class="cc-ov-labelsub" x="{{ $g['label']['x'] }}" dy="16">{{ $g['counts']['on'] }} of {{ $g['count'] }} online</tspan></text>
                        </g>
                    @endforeach
                    <circle class="cc-ov-selring" cx="0" cy="0" r="9" data-cc-ov-selring />
                    <g class="cc-ov-dots">
                        @foreach ($ov['devices'] as $d)
                            <circle class="cc-ov-d cc-od--{{ $d['state'] }}" cx="{{ $d['x'] }}" cy="{{ $d['y'] }}" r="{{ $ov['dot'] }}" style="--t: {{ $d['t'] }}" data-id="{{ $d['id'] }}" data-gk="{{ $d['gk'] }}" data-state="{{ $d['state'] }}" data-name="{{ $d['name'] }}" data-seen="{{ $ovSeen($d['seen'] ?? null) }}" data-os="{{ $d['os'] ?? '' }}" data-agent="{{ $d['agent'] ?? '' }}" data-url="{{ route('admin.devices.show', ['deviceId' => $d['id']]) }}"><title translate="no">{{ $d['name'] }}</title></circle>
                        @endforeach
                    </g>
                    <g class="cc-ov-core">
                        <circle class="cc-ov-core-pulse" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="64" />
                        <circle class="cc-ov-core-bg" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="56" />
                        <text class="cc-ov-core-big" x="{{ $ovCx }}" y="{{ $ovCy - 8 }}" translate="no">{{ strtoupper($foBrand) }}</text>
                        <text class="cc-ov-core-num" x="{{ $ovCx }}" y="{{ $ovCy + 14 }}" translate="no" data-cc-ov-coreline>{{ $ovCounts['on'] }}/{{ count($ov['devices']) }}</text>
                        <text class="cc-ov-core-small" x="{{ $ovCx }}" y="{{ $ovCy + 30 }}">online</text>
                    </g>
                </svg>
                <div class="cc-legend">
                    @foreach ($ovStates as [$k, $label, $color])<span><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span></span>@endforeach
                    @if (($fleetOrbitTotal ?? 0) > count($ov['devices']))<span>{{ count($ov['devices']) }} of {{ $fleetOrbitTotal }} devices shown</span>@endif
                </div>
            @endif
        </section>

        <div class="cc-ov-side">
            <section class="cc-panel cc-glass" aria-labelledby="cc-ov-sel-h" aria-live="polite">
                <h2 class="cc-h" id="cc-ov-sel-h"><x-icon name="target" :size="18" /> <span>Selected</span> <button type="button" class="cc-ov-clear" data-cc-ov-clear hidden title="Clear selection"><x-icon name="x" :size="16" /><span class="cc-sr">Clear selection</span></button></h2>
                <div data-cc-ov-none>
                    <p class="cc-na">Select a PC or a group on the orbit.</p>
                    <ul class="cc-kv">
                        <li><x-icon name="monitor" :size="16" /> <span>Devices</span> <b translate="no">{{ count($ov['devices']) }}</b></li>
                        @foreach ($ovStates as [$k, $label, $color])<li><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span> <b translate="no" data-cc-ov-sum="{{ $k }}">{{ $ovCounts[$k] }}</b></li>@endforeach
                    </ul>
                </div>
                <div data-cc-ov-device hidden>
                    <h3 class="cc-ov-title" translate="no" data-v="name"></h3>
                    <dl class="cc-ov-dl">
                        <dt>Status</dt><dd data-v="state"></dd>
                        <dt>Group</dt><dd data-v="group"></dd>
                        <dt>Last seen</dt><dd data-v="seen" translate="no"></dd>
                        <dt>Operating system</dt><dd data-v="os" translate="no"></dd>
                        <dt>Agent version</dt><dd data-v="agent" translate="no"></dd>
                    </dl>
                    <a class="cc-btn" href="#" data-v-href="url"><x-icon name="arrow-right" :size="16" /> <span>Open device</span></a>
                </div>
                <div data-cc-ov-group hidden>
                    <h3 class="cc-ov-title" data-v="name"></h3>
                    <ul class="cc-kv">
                        <li><x-icon name="monitor" :size="16" /> <span>Devices</span> <b translate="no" data-v="count"></b></li>
                        @foreach ($ovStates as [$k, $label, $color])<li><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span> <b translate="no" data-v="{{ $k }}"></b></li>@endforeach
                    </ul>
                    <ul class="cc-ov-members" translate="no" data-v="members"></ul>
                    <a class="cc-btn" href="#" data-v-href="url"><x-icon name="arrow-right" :size="16" /> <span>Open group</span></a>
                </div>
                <div hidden data-cc-ov-words>
                    @foreach ($ovStates as [$k, $label])<span data-cc-w="{{ $k }}">{{ $label }}</span>@endforeach
                    <span data-cc-w="never">Never</span>
                </div>
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-ov-groups-h">
                <h2 class="cc-h" id="cc-ov-groups-h"><x-icon name="boxes" :size="18" /> <span>Groups</span></h2>
                @if ($ov['groups'] === [])
                    <p class="cc-na">No devices enrolled yet.</p>
                @else
                    <ul class="cc-ov-glist" data-cc-ov-glist>
                        @foreach ($ov['groups'] as $g)
                            <li><button type="button" data-cc-ov-pick="{{ $g['key'] }}" style="--c: {{ $g['color'] }}">
                                <i class="cc-ov-sw"></i>
                                <span class="cc-ov-gname" @if ($g['kind'] === 'group') translate="no" @endif data-cc-ov-gname>{{ $ovGroupName($g) }}</span>
                                <span class="cc-ov-gnum" translate="no">{{ $g['counts']['on'] }}/{{ $g['count'] }}</span>
                                <span class="cc-ov-gbar"><i style="width: {{ $g['count'] > 0 ? round($g['counts']['on'] / $g['count'] * 100) : 0 }}%"></i></span>
                            </button></li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>
</div>

<style>
    {{-- The Fleet orbit: smoky glass windows that follow the Glass slider (--mu-frost), the same look as the Overview board. --}}
    html[data-ui="modern"] .mu-fleetorbit {
        --cc-line: rgba(255, 255, 255, .12); --cc-line-strong: rgba(255, 255, 255, .34); --cc-text: #eef2f7; --cc-dim: #e3e9f1; --cc-faint: #c9d2de;
        --cc-cyan: #f4f4f5; --cc-cyan-soft: rgba(255, 255, 255, .10); --cc-ok: #34d399; --cc-warn: #fbbf24; --cc-bad: #fb7185; --cc-idle: #a1a1aa; --cc-r: 22px;
        container: mu-fleetorbit / inline-size; margin: 0 0 22px; color: var(--cc-text); font-size: 14px; line-height: 1.45; scroll-margin-top: 96px;
    }
    html[data-ui="modern"] .mu-fleetorbit :is(h2, h3, p, ul) { margin: 0; padding: 0; }
    html[data-ui="modern"] .mu-fleetorbit a { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    html[data-ui="modern"] .mu-fleetorbit :focus-visible { outline: 2px solid var(--cc-cyan); outline-offset: 2px; border-radius: 8px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-glass {
        position: relative; border-radius: var(--cc-r);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)) saturate(calc(115% + var(--mu-frost, 0) * 40%));
        backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)) saturate(calc(115% + var(--mu-frost, 0) * 40%));
        border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .22); border-left-color: rgba(255, 255, 255, .16);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .10); text-shadow: 0 1px 2px rgba(0, 0, 0, .8);
    }
    html[data-ui="modern"] .mu-fleetorbit .cc-glass::before { content: ""; position: absolute; inset: 0; border-radius: inherit; pointer-events: none; background: linear-gradient(150deg, rgba(255, 255, 255, .07) 0%, rgba(255, 255, 255, 0) 30%); }
    html[data-ui="modern"] .mu-fleetorbit .cc-glass > * { position: relative; }
    html[data-ui="modern"] .mu-fleetorbit .cc-panel { padding: 16px 18px; min-width: 0; }
    html[data-ui="modern"] .mu-fleetorbit .cc-h { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; font-size: 16px; font-weight: 600; color: var(--cc-text); }
    html[data-ui="modern"] .mu-fleetorbit .cc-h svg { color: #fff; filter: drop-shadow(0 1px 2px rgba(0, 0, 0, .55)); }
    html[data-ui="modern"] .mu-fleetorbit .cc-sub { color: var(--cc-dim); font-size: 12.5px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-live { display: inline-flex; align-items: center; gap: 7px; font-size: 12px; font-weight: 500; color: var(--cc-text); padding: 4px 11px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .40); }
    html[data-ui="modern"] .mu-fleetorbit .cc-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--cc-ok); box-shadow: 0 0 10px var(--cc-ok); display: inline-block; flex: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-na { color: var(--cc-faint); font-size: 12.5px; margin-bottom: 10px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-empty { color: var(--cc-dim); padding: 10px 2px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 10px; border: 1px solid var(--cc-line); background: rgba(255, 255, 255, .03); color: var(--cc-text); font: inherit; font-size: 13px; white-space: nowrap; cursor: pointer; }
    html[data-ui="modern"] .mu-fleetorbit .cc-btn:hover { border-color: var(--cc-line-strong); background: var(--cc-cyan-soft); }
    html[data-ui="modern"] .mu-fleetorbit .cc-btn[hidden] { display: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-kv { list-style: none; padding: 12px 14px; display: grid; gap: 9px; border-radius: 12px; background: rgba(0, 0, 0, .30); border: 1px solid rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-fleetorbit .cc-kv li { display: flex; align-items: center; gap: 10px; font-size: 13px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-kv li b { margin-left: auto; font-weight: 600; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-fleetorbit .cc-legend { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 10px; color: var(--cc-dim); font-size: 12px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-legend span { display: inline-flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-sw { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }

    {{-- Layout: the orbit, and beside it the Selected and Groups panels. --}}
    html[data-ui="modern"] .mu-fleetorbit .cc-orbitview { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 18px; align-items: start; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-side { display: flex; flex-direction: column; gap: 18px; min-width: 0; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-head { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px 18px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-head .cc-h { margin-bottom: 4px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-tools { margin-left: auto; display: flex; align-items: center; gap: 12px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-find { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .40); color: var(--cc-dim); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-find input { background: none; border: 0; color: var(--cc-text); font: inherit; width: 170px; outline: none; box-shadow: none; padding: 0; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-find input::placeholder { color: rgba(255, 255, 255, .5); }
    {{-- On a narrow orbit the group names would be a few pixels tall; the Groups list beside it names them. --}}
    @container mu-fleetorbit (max-width: 560px) { html[data-ui="modern"] .mu-fleetorbit .cc-ov-label { display: none; } }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-nomatch { font-size: .75rem; font-weight: 600; color: #fb7185; white-space: nowrap; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-find:has(.cc-ov-nomatch:not([hidden])) { border-color: rgba(251, 113, 133, .55); }

    {{-- The orbit itself --}}
    html[data-ui="modern"] .mu-fleetorbit .cc-ov { display: block; width: 100%; height: auto; max-height: 74vh; margin: 6px auto 0; overflow: visible; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-ring { fill: none; stroke: rgba(255, 255, 255, .055); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-ring--hub { stroke: rgba(255, 255, 255, .14); stroke-dasharray: 3 5; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-ring--spin { stroke: rgba(255, 255, 255, .3); stroke-dasharray: 2 8; animation: mu-fo-spin 140s linear infinite; transform-origin: 500px 410px; }
    @keyframes mu-fo-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-spoke { fill: none; stroke: var(--c); stroke-opacity: .5; stroke-width: 1.4; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-flow { fill: none; stroke: var(--c); stroke-width: 2.4; stroke-linecap: round; stroke-dasharray: .05 .95; animation: mu-fo-flow 3.4s linear infinite; }
    @keyframes mu-fo-flow { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-link { fill: none; stroke: var(--c); stroke-opacity: .17; stroke-width: .8; transition: opacity .3s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-band { fill: none; stroke: var(--c); stroke-width: 3; stroke-linecap: round; opacity: .8; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-group { cursor: pointer; outline: none; transition: opacity .3s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-hub { fill: rgba(0, 0, 0, .6); stroke: var(--c); stroke-width: 1.6; filter: drop-shadow(0 0 6px var(--c)); transition: stroke-width .15s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-group:is(:hover, :focus-visible, .is-sel) .cc-ov-hub { stroke-width: 3.2; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-group:focus-visible .cc-ov-label { text-decoration: underline; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-hubn { fill: #fff; font-size: 11px; font-weight: 700; text-anchor: middle; dominant-baseline: central; pointer-events: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-label { fill: #f8fafc; font-size: 14px; font-weight: 650; paint-order: stroke; stroke: rgba(0, 0, 0, .65); stroke-width: 3px; stroke-linejoin: round; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-labelsub { fill: var(--c); font-size: 11.5px; font-weight: 500; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d { fill: #8a93a6; stroke: rgba(0, 0, 0, .45); stroke-width: .6; cursor: pointer; transition: opacity .3s, r .15s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d:is(:hover, .is-sel) { r: 7; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d.is-sel { stroke: #fff; stroke-width: 2; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov .is-dim { opacity: .12; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d.cc-od--on { fill: #34d399; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d.cc-od--pending { fill: #fbbf24; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-d.cc-od--quarantined { fill: #fb7185; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-selring { fill: none; stroke: #fff; stroke-width: 1.4; opacity: 0; pointer-events: none; transform-box: fill-box; transform-origin: center; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-selring.is-on { animation: mu-fo-ping 1.6s ease-out infinite; }
    @keyframes mu-fo-ping { from { opacity: .9; transform: scale(.7); } to { opacity: 0; transform: scale(2.4); } }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core { pointer-events: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core-bg { fill: url(#ccOvCore); stroke: rgba(255, 255, 255, .6); stroke-width: 1.6; filter: drop-shadow(0 0 18px rgba(255, 255, 255, .22)); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core-pulse { fill: none; stroke: rgba(255, 255, 255, .4); stroke-width: 1.2; transform-box: fill-box; transform-origin: center; animation: mu-fo-breathe 4s ease-in-out infinite; }
    @keyframes mu-fo-breathe { 50% { transform: scale(1.14); opacity: .15; } }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core-big { fill: #fff; font-size: 24px; font-weight: 800; letter-spacing: .1em; text-anchor: middle; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core-small { fill: #cbd5e1; font-size: 11px; text-anchor: middle; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-core-num { fill: #f4f4f5; font-size: 15px; font-weight: 700; text-anchor: middle; font-variant-numeric: tabular-nums; }

    {{-- Opening: the spokes and bands draw, the hubs pop, then the PCs appear around the circle. --}}
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play .cc-ov-core { animation: mu-fo-pop .6s cubic-bezier(.3, 1.5, .5, 1) both; transform-box: fill-box; transform-origin: center; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play :is(.cc-ov-spoke, .cc-ov-band) { stroke-dasharray: 1; animation: mu-fo-draw .7s ease-out both; animation-delay: .15s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play .cc-ov-band { animation-duration: 1s; animation-delay: .35s; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play :is(.cc-ov-hub, .cc-ov-hubn) { animation: mu-fo-pop .5s cubic-bezier(.3, 1.6, .5, 1) both; animation-delay: .35s; transform-box: fill-box; transform-origin: center; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play .cc-ov-link { stroke-dasharray: 1; animation: mu-fo-draw .5s ease-out both; animation-delay: calc(.45s + var(--t) * .9s); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play .cc-ov-d { animation: mu-fo-pop .45s cubic-bezier(.3, 1.6, .5, 1) both; animation-delay: calc(.55s + var(--t) * .9s); transform-box: fill-box; transform-origin: center; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov.is-play .cc-ov-label { animation: mu-fo-fade .6s ease-out both; animation-delay: 1.1s; }
    @keyframes mu-fo-pop { from { opacity: 0; transform: scale(0); } }
    @keyframes mu-fo-draw { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
    @keyframes mu-fo-fade { from { opacity: 0; } }

    {{-- Selected and Groups panels --}}
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-clear { margin-left: auto; display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 8px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .3); color: var(--cc-text); cursor: pointer; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-clear[hidden] { display: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-title { margin: 0 0 12px; font-size: 18px; font-weight: 700; word-break: break-word; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-dl { display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; margin: 0 0 14px; font-size: 13px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-dl dt { color: var(--cc-dim); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-dl dd { margin: 0; text-align: right; word-break: break-word; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-members { list-style: none; margin: 12px 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; max-height: 150px; overflow: auto; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-members button { font: inherit; font-size: 12px; color: var(--cc-text); background: rgba(0, 0, 0, .35); border: 1px solid rgba(255, 255, 255, .14); border-radius: 999px; padding: 3px 10px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-members button:hover { border-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-fleetorbit :is(.cc-ov-members i, .cc-ov-sw) { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex: none; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-sw { background: var(--c); box-shadow: 0 0 8px var(--c); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-glist { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; max-height: 340px; overflow: auto; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-glist button { width: 100%; display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 4px 10px; padding: 8px 10px; border-radius: 12px; font: inherit; color: var(--cc-text); text-align: left; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .10); cursor: pointer; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-glist button:is(:hover, [aria-pressed="true"]) { border-color: var(--c); background: rgba(0, 0, 0, .45); }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-gname { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-gnum { font-size: 12px; color: var(--cc-dim); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-gbar { grid-column: 1 / -1; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .10); overflow: hidden; }
    html[data-ui="modern"] .mu-fleetorbit .cc-ov-gbar i { display: block; height: 100%; background: var(--c); }

    {{-- Narrow windows: the panels go under the orbit. --}}
    @container mu-fleetorbit (max-width: 1100px) {
        html[data-ui="modern"] .mu-fleetorbit .cc-orbitview { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-fleetorbit .cc-ov-side { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); }
    }
    @container mu-fleetorbit (max-width: 640px) {
        html[data-ui="modern"] .mu-fleetorbit .cc-ov-tools { margin-left: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-fleetorbit, html[data-ui="modern"] .mu-fleetorbit * { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        // Fleet orbit: select a PC or a group to see it in the Selected panel; Find a PC dims the others; Escape clears.
        var root = document.querySelector('[data-mu-fleet-orbit]');
        if (!root || document.documentElement.dataset.ui !== 'modern') return;
        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var q = function (sel) { return root.querySelector(sel); };
        var qa = function (sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); };
        var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]; }); };
        var word = function (k) { var el = q('[data-cc-w="' + k + '"]'); return el ? el.textContent.trim() : k; };
        var groupName = function (gk) {
            var b = qa('[data-cc-ov-pick]').filter(function (x) { return x.dataset.ccOvPick === gk; })[0];
            var n = b ? b.querySelector('[data-cc-ov-gname]') : null;
            return n ? n.textContent.trim() : '';
        };
        var sel = null; // {type: 'device'|'group', key}

        var play = function () {
            var ov = q('[data-cc-ov]');
            if (!ov || reduced) return;
            ov.classList.remove('is-play'); void ov.getBoundingClientRect(); ov.classList.add('is-play');
            clearTimeout(play.t); play.t = setTimeout(function () { ov.classList.remove('is-play'); }, 2600);
        };
        var set = function (box, key, value) { var el = box.querySelector('[data-v="' + key + '"]'); if (el) el.textContent = value; };
        var href = function (box, url) { var a = box.querySelector('[data-v-href]'); if (a) { a.hidden = !url; if (url) a.href = url; } };
        var dim = function (keep) {
            var ov = q('[data-cc-ov]');
            if (!ov) return;
            ov.querySelectorAll('.cc-ov-d').forEach(function (d) { d.classList.toggle('is-dim', keep !== null && !keep.dot(d)); });
            ov.querySelectorAll('.cc-ov-link').forEach(function (l) { l.classList.toggle('is-dim', keep !== null && !keep.group(l.dataset.gk)); });
            ov.querySelectorAll('.cc-ov-group').forEach(function (g) { g.classList.toggle('is-dim', keep !== null && !keep.group(g.dataset.gk)); });
        };
        var paint = function () {
            var ov = q('[data-cc-ov]');
            var none = q('[data-cc-ov-none]'), device = q('[data-cc-ov-device]'), group = q('[data-cc-ov-group]'), clear = q('[data-cc-ov-clear]');
            if (!ov || !none) return;
            var ring = ov.querySelector('[data-cc-ov-selring]');
            ov.querySelectorAll('.cc-ov-d.is-sel, .cc-ov-group.is-sel').forEach(function (el) { el.classList.remove('is-sel'); });
            qa('[data-cc-ov-pick]').forEach(function (b) { b.setAttribute('aria-pressed', sel && sel.type === 'group' && b.dataset.ccOvPick === sel.key ? 'true' : 'false'); });
            if (ring) ring.classList.remove('is-on');
            var dot = sel && sel.type === 'device' ? Array.prototype.slice.call(ov.querySelectorAll('.cc-ov-d')).filter(function (d) { return d.dataset.id === sel.key; })[0] : null;
            if (sel && sel.type === 'device' && !dot) sel = null;
            none.hidden = sel !== null; device.hidden = !dot; group.hidden = !(sel && sel.type === 'group'); clear.hidden = sel === null;
            if (sel === null) { dim(null); return; }
            if (dot) {
                dot.classList.add('is-sel');
                if (ring) { ring.setAttribute('cx', dot.getAttribute('cx')); ring.setAttribute('cy', dot.getAttribute('cy')); void ring.getBoundingClientRect(); ring.classList.add('is-on'); }
                set(device, 'name', dot.dataset.name);
                set(device, 'state', word(dot.dataset.state));
                set(device, 'group', groupName(dot.dataset.gk));
                set(device, 'seen', dot.dataset.seen || word('never'));
                set(device, 'os', dot.dataset.os || '–');
                set(device, 'agent', dot.dataset.agent || '–');
                href(device, dot.dataset.url);
                dim({ dot: function (d) { return d === dot || d.dataset.gk === dot.dataset.gk; }, group: function (gk) { return gk === dot.dataset.gk; } });
                return;
            }
            var gk = sel.key;
            var g = Array.prototype.slice.call(ov.querySelectorAll('.cc-ov-group')).filter(function (x) { return x.dataset.gk === gk; })[0];
            if (g) g.classList.add('is-sel');
            var members = Array.prototype.slice.call(ov.querySelectorAll('.cc-ov-d')).filter(function (d) { return d.dataset.gk === gk; });
            set(group, 'name', groupName(gk));
            set(group, 'count', String(members.length));
            ['on', 'off', 'pending', 'quarantined'].forEach(function (k) { set(group, k, String(members.filter(function (d) { return d.dataset.state === k; }).length)); });
            var colors = { on: '#34d399', pending: '#fbbf24', quarantined: '#fb7185' };
            group.querySelector('[data-v="members"]').innerHTML = members.slice(0, 40).map(function (d) {
                return '<li><button type="button" data-cc-ov-dev="' + esc(d.dataset.id) + '"><i style="background:' + (colors[d.dataset.state] || '#8a93a6') + '"></i>' + esc(d.dataset.name) + '</button></li>';
            }).join('');
            href(group, g ? g.dataset.url || '' : '');
            dim({ dot: function (d) { return d.dataset.gk === gk; }, group: function (k) { return k === gk; } });
        };
        var select = function (next) { sel = next; var find = q('[data-cc-ov-find]'); if (find) find.value = ''; var none = q('[data-cc-ov-nomatch]'); if (none) none.hidden = true; paint(); };

        root.addEventListener('click', function (e) {
            var dot = e.target.closest('.cc-ov-d');
            if (dot) { select({ type: 'device', key: dot.dataset.id }); return; }
            var grp = e.target.closest('.cc-ov-group, [data-cc-ov-pick]');
            if (grp) { var gk = grp.dataset.gk || grp.dataset.ccOvPick; select(sel && sel.type === 'group' && sel.key === gk ? null : { type: 'group', key: gk }); return; }
            var dev = e.target.closest('[data-cc-ov-dev]');
            if (dev) { select({ type: 'device', key: dev.dataset.ccOvDev }); return; }
            if (e.target.closest('[data-cc-ov-clear]')) { select(null); return; }
            if (e.target.closest('[data-cc-ov]')) select(null);
        });
        root.addEventListener('keydown', function (e) {
            var g = e.target.closest('.cc-ov-group');
            if (g && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); g.dispatchEvent(new MouseEvent('click', { bubbles: true })); }
            if (e.key === 'Escape' && sel) select(null);
            if (e.key === 'Enter' && e.target.matches('[data-cc-ov-find]')) {
                e.preventDefault();
                var term = e.target.value.trim().toLowerCase();
                var first = term && qa('[data-cc-ov] .cc-ov-d').filter(function (d) { return d.dataset.name.toLowerCase().indexOf(term) !== -1; })[0];
                if (first) { sel = { type: 'device', key: first.dataset.id }; paint(); }
            }
        });
        root.addEventListener('input', function (e) {
            if (!e.target.matches('[data-cc-ov-find]')) return;
            var term = e.target.value.trim().toLowerCase();
            var none = q('[data-cc-ov-nomatch]');
            sel = null; paint();
            if (none) none.hidden = true;
            if (term === '') return;
            var hit = function (d) { return d.dataset.name.toLowerCase().indexOf(term) !== -1; };
            var groups = {};
            var hits = qa('[data-cc-ov] .cc-ov-d').filter(hit);
            if (none) none.hidden = hits.length > 0;
            hits.forEach(function (d) { groups[d.dataset.gk] = true; });
            dim({ dot: hit, group: function (gk) { return groups[gk] === true; } });
        });

        // Play the opening once the orbit is on screen.
        var stage = q('[data-cc-ov]');
        if (stage && window.IntersectionObserver) {
            var seen = new IntersectionObserver(function (entries) { if (entries[0].isIntersecting) { play(); seen.disconnect(); } }, { threshold: .25 });
            seen.observe(stage);
        } else { play(); }

        // Live: read the page again every 60 seconds; the PCs move state in place, or the orbit is swapped when PCs changed.
        setInterval(function () {
            if (document.hidden || !root.isConnected || (document.activeElement && document.activeElement.matches('[data-cc-ov-find]'))) return;
            fetch(location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' }).then(function (res) {
                return res.ok && !res.redirected ? res.text() : null;
            }).then(function (html) {
                if (!html) return;
                var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-mu-fleet-orbit]');
                if (!fresh) return;
                var ids = function (r) { return Array.prototype.map.call(r.querySelectorAll('.cc-ov-d'), function (d) { return d.dataset.id + d.dataset.gk; }).join(','); };
                if (ids(fresh) !== ids(root)) {
                    var view = root.querySelector('.cc-orbitview'), next = fresh.querySelector('.cc-orbitview');
                    if (view && next) { view.replaceWith(document.importNode(next, true)); sel = null; paint(); play(); }
                    return;
                }
                var byId = {};
                fresh.querySelectorAll('.cc-ov-d').forEach(function (d) { byId[d.dataset.id] = d; });
                root.querySelectorAll('.cc-ov-d').forEach(function (d) {
                    var f = byId[d.dataset.id];
                    if (!f) return;
                    ['state', 'seen', 'os', 'agent', 'name'].forEach(function (k) { d.dataset[k] = f.dataset[k] || ''; });
                    d.setAttribute('class', f.getAttribute('class'));
                });
                ['[data-cc-ov-glist]', '[data-cc-ov-none]', '[data-cc-ov-coreline]'].forEach(function (s) {
                    var a = root.querySelector(s), b = fresh.querySelector(s);
                    if (a && b) a.innerHTML = b.innerHTML;
                });
                var labels = fresh.querySelectorAll('.cc-ov-label');
                root.querySelectorAll('.cc-ov-label').forEach(function (l, i) { if (labels[i]) l.innerHTML = labels[i].innerHTML; });
                paint();
            }).catch(function () { /* offline: keep the last states */ });
        }, 60000);
    })();
</script>
@endif
