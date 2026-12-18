{{--
    Modern view, Remove from DMS and the domain ("a flight checklist"): a hero for the PC, then the steps as a vertical timeline whose
    line draws itself. Included by admin/devices/decommission-review.blade.php (mode "review", reads $device and $plan) and by
    admin/devices/decommission-show.blade.php (mode "show", reads $device, $run and $laps). The forms (start with the typed PC name and
    the admin password; Retry, Skip, Cancel) stay in the classic markup, unchanged, and are restyled here as glass sheets. The classic
    header, plain list and plan are hidden in the modern view (data-dc-classic) and stay in the page for the classic one.
--}}
@php
    $dcMode = $dcMode ?? 'review';
    $dcLabels = [
        'remove_protection' => 'Remove DMS protection',
        'revoke_admin_rights' => 'Remove temporary administrator rights',
        'remove_software' => 'Uninstall the apps DMS installed',
        'remove_settings' => 'Remove DMS settings',
        'final_password' => 'Set a new local administrator password',
        'leave_domain' => 'Leave the domain',
        'remove_agent' => 'Remove the DMS agent',
        'server_cleanup' => 'Clean up on the server',
    ];
    $dcStatusText = ['pending' => 'Waiting', 'running' => 'In progress', 'done' => 'Done', 'skipped' => 'Skipped', 'failed' => 'Failed'];
    $dcRunText = [
        'running' => 'In progress: each step waits until the PC confirms it. This page refreshes by itself.',
        'failed' => 'Stopped: a step failed. Retry it, skip it, or cancel the run.',
        'completed' => 'Done: the PC was removed from DMS and the domain.',
        'cancelled' => 'Canceled. What the PC already removed stays removed.',
    ];
    $dcSteps = $dcMode === 'show' ? collect($run->steps ?? []) : collect();
    $dcDone = $dcSteps->filter(fn ($s) => in_array($s['status'] ?? '', ['done', 'skipped'], true))->count();
    $dcTotal = max(1, $dcSteps->count());
    $dcPct = (int) round($dcDone * 100 / $dcTotal);
    $dcTone = $dcMode === 'show' ? ($run->status === 'completed' ? 'done' : ($run->status === 'failed' ? 'failed' : ($run->status === 'cancelled' ? 'off' : 'running'))) : (($plan['blockers'] ?? []) !== [] ? 'failed' : 'idle');
@endphp

<section class="mu-only mu-desk-dc" data-mu-desk="device-decommission" data-mode="{{ $dcMode }}" aria-label="Remove from DMS and the domain">
    <a class="dc-back" href="{{ route('admin.devices.show', $device->id) }}"><x-icon name="arrow-left" :size="15" /> <span>Back to the device</span></a>

    <div class="dc-hero mu-lg" data-tone="{{ $dcTone }}">
        <span class="dc-hero__ic"><x-icon name="log-out" :size="30" /></span>
        <div class="dc-hero__text">
            <p class="dc-eyebrow">{{ $dcMode === 'show' ? 'Progress of each step' : 'Take a PC out of management' }}</p>
            <h1>{{ $dcMode === 'show' ? 'Removal from DMS and the domain' : 'Remove from DMS and the domain' }}</h1>
            <p class="dc-host" translate="no">{{ $dcMode === 'show' ? $run->hostname : $device->hostname }}</p>
            @if ($dcMode === 'show')
                <p class="dc-sub"><span>Started:</span> {{ $run->created_at?->format('Y-m-d H:i') }} <span class="dc-sep">|</span> <span>Reason:</span> <span translate="no">{{ $run->reason }}</span></p>
            @else
                <p class="dc-sub">This takes the PC out of management and out of the domain, step by step. Nothing is sent before you confirm below.</p>
            @endif
        </div>
        @if ($dcMode === 'show')
            <div class="dc-ring" data-tone="{{ $dcTone }}" role="img" aria-label="{{ $dcDone }} / {{ $dcSteps->count() }}">
                <svg viewBox="0 0 80 80" aria-hidden="true" focusable="false"><circle class="dc-ring__track" cx="40" cy="40" r="32" /><circle class="dc-ring__bar" cx="40" cy="40" r="32" pathLength="100" stroke-dasharray="{{ $dcPct }} 100" /></svg>
                <strong translate="no">{{ $dcDone }}/{{ $dcSteps->count() }}</strong>
            </div>
        @endif
    </div>

    @if ($dcMode === 'review')
        @if (($plan['blockers'] ?? []) !== [])
            <div class="dc-blockers mu-lg" role="alert">
                <p class="dc-blockers__title"><x-icon name="triangle-alert" :size="18" /> <span>This PC cannot be removed yet</span></p>
                <ul>
                    @foreach ($plan['blockers'] as $dcBlocker)
                        <li>{{ $dcBlocker }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @php $dcP = $plan['protection']; @endphp
        <div class="dc-plan mu-lg">
            <h2>What happens, in this order</h2>
            <p class="dc-plan__hint">Each step waits until the PC confirms it. If a step fails, the run stops there and you can retry it, skip it or cancel.</p>
            <ol class="dc-line">
                <li style="--i:0"><span class="dc-node">1</span><div><strong>Remove DMS protection.</strong>
                    @if ($dcP['native'])<span>DMS Native Protection is removed first: the PC restarts into its original Windows, and everything stored only inside the protected disk since the last baseline is lost.</span>@endif
                    @if ($dcP['engine'])<span>The protection engine is removed.</span>@endif
                    @if (! $dcP['native'] && ! $dcP['engine'])<span>No DMS protection is installed.</span>@endif
                </div></li>
                <li style="--i:1"><span class="dc-node">2</span><div><strong>Remove temporary administrator rights.</strong> <span>{{ $plan['grants'] > 0 ? 'Still active: '.$plan['grants'] : 'None are active.' }}</span></div></li>
                <li style="--i:2"><span class="dc-node">3</span><div><strong>Uninstall the apps DMS installed.</strong>
                    @if ($plan['packages'] !== [])
                        <span translate="no">{{ implode(', ', array_slice($plan['packages'], 0, 10)) }}{{ count($plan['packages']) > 10 ? ' (+'.(count($plan['packages']) - 10).')' : '' }}</span>
                    @else
                        <span>None.</span>
                    @endif
                    <span>The PC also leaves its DMS groups.</span>
                </div></li>
                <li style="--i:3"><span class="dc-node">4</span><div><strong>Remove DMS settings.</strong>
                    <span>Policies: {{ $plan['policies'] }}</span>
                    @if ($plan['app_control'])<span>Application control</span>@endif
                    @if ($plan['windows_update'])<span>The Windows Update policy</span>@endif
                    @if ($plan['sign_in'])<span>The Windows sign-in package</span>@endif
                </div></li>
                <li style="--i:4"><span class="dc-node">5</span><div><strong>Set a new local administrator password.</strong>
                    @if ($plan['laps'])
                        <span>It stays viewable on the server after the removal, so you can always sign in to the PC.</span>
                        <span><span>Account:</span> <code translate="no">{{ $plan['laps']->account_name }}</code></span>
                    @else
                        <span>No managed local administrator account.</span>
                    @endif
                </div></li>
                <li style="--i:5"><span class="dc-node">6</span><div><strong>Leave the domain.</strong> <span>The PC joins the workgroup WORKGROUP. Domain accounts can no longer sign in to it; use the local administrator.</span></div></li>
                <li style="--i:6"><span class="dc-node">7</span><div><strong>Remove the DMS agent.</strong> <span>Also its watchdog task and its device certificate. The PC restarts a minute later.</span></div></li>
                <li style="--i:7"><span class="dc-node">8</span><div><strong>Clean up on the server.</strong>
                    @if ($plan['ad']['connected'])
                        <span>The computer account is deleted from Active Directory (Samba).</span>
                    @else
                        <span>{{ $plan['ad']['message'] }}</span>
                    @endif
                    <span>The device certificate is revoked and the device is marked "Removed from DMS".</span>
                </div></li>
            </ol>
        </div>

        <div class="dc-stays mu-lg">
            <h2>What stays</h2>
            <ul>
                <li><x-icon name="check" :size="15" /> <span>Windows, every user file and profile, and the apps DMS did not install.</span></li>
                <li><x-icon name="check" :size="15" /> <span>The device record in DMS, with its history and the local administrator password.</span></li>
            </ul>
        </div>
    @else
        <div class="dc-plan mu-lg">
            <ol class="dc-line">
                @foreach ($dcSteps as $dcI => $dcStep)
                    <li style="--i: {{ $dcI }}" data-dc-step="{{ $dcStep['key'] }}" data-dc-state="{{ $dcStep['status'] }}">
                        <span class="dc-node">@if ($dcStep['status'] === 'done')<x-icon name="check" :size="14" />@elseif ($dcStep['status'] === 'failed')<x-icon name="x" :size="14" />@elseif ($dcStep['status'] === 'skipped')<x-icon name="skip-forward" :size="13" />@else{{ $dcI + 1 }}@endif</span>
                        <div>
                            <strong>{{ $dcLabels[$dcStep['key']] ?? $dcStep['key'] }}</strong> <em class="dc-badge" data-state="{{ $dcStep['status'] }}">{{ $dcStatusText[$dcStep['status']] ?? $dcStep['status'] }}</em>
                            @if (! empty($dcStep['message']))
                                @foreach (explode("\n", (string) $dcStep['message']) as $dcLine)<span>{{ $dcLine }}</span>@endforeach
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
</section>

<style>
    {{-- The hero and the timeline replace the classic header, the device name block and the plain lists. --}}
    html[data-ui="modern"] .ds-page-header:has(~ .mu-desk-dc), html[data-ui="modern"] [data-dc-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-dc { display: grid !important; gap: 14px; margin-bottom: 14px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-dc :where(a:is(:link, :visited)) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .dc-back { justify-self: start; display: inline-flex; align-items: center; gap: 6px; min-height: 34px; padding: 0 14px 0 10px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-text) !important; background: var(--lg-control); border: 1px solid var(--lg-border); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .dc-back:hover { transform: translateX(-3px); }
    html[data-ui="modern"] .dc-hero { display: flex; align-items: center; gap: 20px; padding: 24px 28px; border-radius: var(--lg-r-xl); animation: dc-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .dc-hero__ic { display: grid; place-items: center; width: 68px; height: 68px; flex: none; border-radius: 22px; color: var(--lg-text); background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .dc-hero[data-tone="failed"] .dc-hero__ic { color: var(--lg-bad); border-color: rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .dc-hero[data-tone="done"] .dc-hero__ic { color: var(--lg-ok); border-color: rgba(52, 211, 153, .5); }
    html[data-ui="modern"] .dc-hero__text { flex: 1; min-width: 0; }
    html[data-ui="modern"] .dc-eyebrow { margin: 0 0 4px; font-size: 12px; font-weight: 650; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .dc-hero h1 { margin: 0; font-size: clamp(1.6rem, 3.4vw, 2.3rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.1; }
    html[data-ui="modern"] .dc-host { margin: 6px 0 0; font-size: 1.1rem; font-weight: 700; letter-spacing: -.01em; }
    html[data-ui="modern"] .dc-sub { margin: 6px 0 0; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .dc-sep { opacity: .4; margin: 0 4px; }
    html[data-ui="modern"] .dc-ring { --rc: 245, 245, 247; position: relative; display: grid; place-items: center; width: 92px; height: 92px; flex: none; }
    html[data-ui="modern"] .dc-ring[data-tone="done"] { --rc: 52, 211, 153; } html[data-ui="modern"] .dc-ring[data-tone="failed"] { --rc: 251, 113, 133; }
    html[data-ui="modern"] .dc-ring svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .dc-ring circle { fill: none; stroke-width: 7; stroke-linecap: round; }
    html[data-ui="modern"] .dc-ring__track { stroke: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .dc-ring__bar { stroke: rgb(var(--rc)); animation: dc-ring 1.2s var(--lg-spring) .2s backwards; }
    @keyframes dc-ring { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .dc-ring strong { font-size: 1.15rem; font-weight: 750; font-variant-numeric: tabular-nums; }

    html[data-ui="modern"] .dc-blockers { padding: 18px 24px; border-radius: var(--lg-r-lg); border-color: rgba(251, 113, 133, .55); animation: dc-rise .5s var(--lg-spring) .05s backwards; }
    html[data-ui="modern"] .dc-blockers__title { display: flex; align-items: center; gap: 8px; margin: 0 0 8px; font-weight: 700; color: var(--lg-bad); }
    html[data-ui="modern"] .dc-blockers ul { margin: 0; padding-left: 20px; font-size: 14px; color: var(--lg-text); display: grid; gap: 4px; }

    html[data-ui="modern"] .dc-plan, html[data-ui="modern"] .dc-stays { padding: 22px 26px; border-radius: var(--lg-r-xl); animation: dc-rise .6s var(--lg-spring) .1s backwards; }
    html[data-ui="modern"] .dc-plan h2, html[data-ui="modern"] .dc-stays h2 { margin: 0; font-size: 1.25rem; font-weight: 750; letter-spacing: -.02em; }
    html[data-ui="modern"] .dc-plan__hint { margin: 4px 0 16px; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .dc-line { list-style: none; margin: 0; padding: 0; position: relative; display: grid; gap: 4px; }
    html[data-ui="modern"] .dc-line::before { content: ""; position: absolute; left: 17px; top: 18px; bottom: 18px; width: 2px; border-radius: 2px; background: linear-gradient(to bottom, rgba(255, 255, 255, .5), rgba(255, 255, 255, .12)); transform-origin: top; animation: dc-draw 1.4s var(--lg-spring) .3s backwards; }
    @keyframes dc-draw { from { transform: scaleY(0); } }
    html[data-ui="modern"] .dc-line > li { position: relative; display: grid; grid-template-columns: 36px minmax(0, 1fr); gap: 16px; padding: 8px 0; animation: dc-rise .5s var(--lg-spring) backwards; animation-delay: calc(.25s + var(--i, 0) * 70ms); }
    html[data-ui="modern"] .dc-node { position: relative; z-index: 1; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; font-size: 13.5px; font-weight: 700; color: var(--lg-text); background: rgba(40, 40, 46, .9); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .dc-line > li > div { display: grid; gap: 3px; padding: 6px 0; min-width: 0; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .dc-line > li > div strong { font-size: 15px; color: var(--lg-text); font-weight: 650; letter-spacing: -.01em; }
    html[data-ui="modern"] .dc-line code { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; color: var(--lg-text); }
    html[data-ui="modern"] .dc-badge { justify-self: start; font-style: normal; font-size: 11.5px; font-weight: 650; padding: 2px 10px; border-radius: 99px; background: rgba(255, 255, 255, .1); color: var(--lg-text-2); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .dc-badge[data-state="done"] { color: #6ee7b7; border-color: rgba(52, 211, 153, .45); background: rgba(52, 211, 153, .14); }
    html[data-ui="modern"] .dc-badge[data-state="failed"] { color: #fda4af; border-color: rgba(251, 113, 133, .5); background: rgba(251, 113, 133, .14); }
    html[data-ui="modern"] .dc-badge[data-state="running"] { color: var(--lg-text); border-color: var(--lg-border); animation: dc-blink 1.4s ease-in-out infinite; }
    @keyframes dc-blink { 50% { opacity: .45; } }
    html[data-ui="modern"] .dc-line > li[data-dc-state="done"] .dc-node { color: var(--lg-on-light); background: var(--lg-ok); border-color: transparent; }
    html[data-ui="modern"] .dc-line > li[data-dc-state="failed"] .dc-node { color: var(--lg-on-light); background: var(--lg-bad); border-color: transparent; }
    html[data-ui="modern"] .dc-line > li[data-dc-state="skipped"] .dc-node { opacity: .6; }
    html[data-ui="modern"] .dc-line > li[data-dc-state="running"] .dc-node { color: var(--lg-on-light); background: var(--lg-control-on); animation: dc-pulse 1.6s ease-in-out infinite; }
    @keyframes dc-pulse { 50% { box-shadow: 0 0 0 7px rgba(255, 255, 255, .16); } }
    html[data-ui="modern"] .dc-stays ul { list-style: none; margin: 10px 0 0; padding: 0; display: grid; gap: 6px; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .dc-stays li { display: flex; gap: 10px; align-items: flex-start; }
    html[data-ui="modern"] .dc-stays li svg { color: var(--lg-ok); margin-top: 2px; flex: none; }

    {{-- The classic forms, as glass sheets --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.dc-form, [data-decommission-status]) { border-radius: var(--lg-r-xl) !important; color: var(--lg-text) !important; background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] body.admin-layout-shell .dc-form { padding: 24px 26px !important; border-color: rgba(251, 113, 133, .5) !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-form :is(label, .text-slate-500, .text-slate-700) { color: var(--lg-text-2) !important; text-transform: none; font-size: 13px; }
    html[data-ui="modern"] body.admin-layout-shell .dc-form :is(input, textarea) { border-radius: 16px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); padding: 10px 14px; }
    html[data-ui="modern"] body.admin-layout-shell .dc-form :is(input, textarea):focus { outline: 2px solid var(--lg-text); outline-offset: 1px; }
    html[data-ui="modern"] body.admin-layout-shell .dc-form :is(.bg-red-50, .border-red-300) { background: rgba(251, 113, 133, .14) !important; color: #ffd5db !important; border-color: rgba(251, 113, 133, .5) !important; }
    html[data-ui="modern"] body.admin-layout-shell .dc-form :is(.text-red-700, .text-red-800) { color: #fda4af !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-start] { border-radius: 99px !important; padding: 11px 22px !important; font-weight: 700; color: #fff !important; background: rgba(251, 113, 133, .85) !important; border: 1px solid rgba(255, 255, 255, .35); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), 0 8px 22px rgba(251, 113, 133, .3); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-start]:active { transform: scale(.97); }
    html[data-ui="modern"] body.admin-layout-shell .dc-form a.border-slate-300 { border-radius: 99px !important; padding: 11px 22px !important; color: var(--lg-text) !important; background: var(--lg-control) !important; border-color: var(--lg-border) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-status] { padding: 16px 24px !important; font-size: 14px; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-status="completed"] { border-color: rgba(52, 211, 153, .5) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-status="failed"] { border-color: rgba(251, 113, 133, .5) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-status] a { color: var(--lg-text) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-actions] { border-radius: var(--lg-r-xl) !important; color: var(--lg-text) !important; background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow); padding: 16px 20px !important; margin-top: 0 !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-actions] button { border-radius: 99px !important; padding: 9px 18px !important; font-size: 13px; font-weight: 650; color: var(--lg-text) !important; background: var(--lg-control) !important; border: 1px solid var(--lg-border) !important; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-actions] button[data-decommission-retry] { color: var(--lg-on-light) !important; background: var(--lg-control-on) !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-actions] button:active { transform: scale(.97); }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-actions] button:focus-visible, html[data-ui="modern"] body.admin-layout-shell .dc-form :is(a, button):focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] body.admin-layout-shell [data-dc-wrap] { background: none !important; border: 0 !important; padding: 0 !important; box-shadow: none !important; }
    html[data-ui="modern"] body.admin-layout-shell [data-decommission-flash] { border-radius: var(--lg-r-md) !important; color: var(--lg-text) !important; background: var(--lg-control) !important; border: 1px solid var(--lg-border) !important; }

    @keyframes dc-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .dc-hero { flex-wrap: wrap; padding: 18px; gap: 14px; }
        html[data-ui="modern"] .dc-hero__ic { width: 56px; height: 56px; }
        html[data-ui="modern"] .dc-plan, html[data-ui="modern"] .dc-stays { padding: 18px 16px; }
        html[data-ui="modern"] .dc-line > li { gap: 12px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-dc, html[data-ui="modern"] .mu-desk-dc * { animation: none !important; transition: none !important; }
    }
</style>
