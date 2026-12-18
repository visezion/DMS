{{--
    Modern view, application control on one PC: "The PC card". A big audit-hours ring beside the PC's state, what the PC refused and when it last
    reported, the programs seen as a ranked list with bars (would be blocked versus blocked), the policies on the PC, the kill switch history as a
    timeline, and the danger zone (Revert to audit, Remove with the typed REMOVE) kept exactly. Reads $device, $summary, $can. Modern view only.
--}}
@include('partials.modern-desk.gl-kit')
@php
    use App\Services\Lockdown\LockdownText;

    $glRow = $summary['row'];
    $glReport = $summary['report'];
    $glEvents = $glReport?->report['events'] ?? null;
    $glPolicies = $glReport?->report['active_policies'] ?? [];
    $glDms = $glRow['dms_would_block'] + $glRow['dms_blocked'];
    $glTone = $glDms > 0 ? 'bad' : ($glRow['mode'] === 'enforce' ? 'ok' : ($glRow['mode'] === 'audit' ? 'warn' : ''));
    $glHours = (int) ($glRow['audit_hours'] ?? 0);
    $glReq = max(1, (int) $glRow['required_hours']);
    $glPct = $glRow['mode'] === 'enforce' ? 100 : (int) min(100, round($glHours / $glReq * 100));
    $glTop = collect($glEvents['top'] ?? []);
    $glMax = max(1, (int) $glTop->max(fn ($f) => $f['would_block'] + $f['blocked']));
@endphp
<section class="mu-only gl-app gl-pc" data-mu-desk="lockdown-device" data-gl-mode="{{ $glRow['mode'] }}" aria-label="Application control on this PC">
    <div class="gl-head gl-rise" style="--i: 0">
        <div>
            <p class="gl-cap"><a href="{{ route('admin.lockdown.index') }}"><x-icon name="chevron-left" :size="14" /> <span>Application control</span></a></p>
            <h1 translate="no">{{ $device->hostname }}</h1>
            <p class="gl-sub">Application control on this PC: what mode it is in, how far the audit is, and what would be blocked.</p>
        </div>
        <nav class="gl-seg" aria-label="Application control sections">
            <a href="{{ route('admin.lockdown.index') }}"><x-icon name="app-window" :size="15" /><span>Overview</span></a>
            <a href="{{ route('admin.lockdown.policies') }}"><x-icon name="list-checks" :size="15" /><span>Policies</span></a>
        </nav>
    </div>

    <div class="gl-pc__hero mu-lg gl-rise" style="--i: 1" data-gl-hero data-tone="{{ $glTone }}">
        <div class="gl-ring gl-pc__ring" style="--p: {{ $glPct }}; --d: 148px" @if ($glRow['mode'] === 'enforce') data-tone="ok" @endif>
            <b translate="no">{{ $glRow['mode'] === 'enforce' ? '100%' : $glHours.' / '.$glReq }}</b>
        </div>
        <div class="gl-pc__text">
            <div class="gl-chips">
                <span class="gl-pill" data-tone="{{ $glTone }}" data-live data-mode="{{ $glRow['mode'] }}">{{ LockdownText::mode($glRow['mode']) }}</span>
                @if ($glRow['reboot_required'])<span class="gl-pill" data-tone="warn">Restart needed</span>@endif
                @if ($glRow['drift'])<span class="gl-pill" data-tone="bad">DMS policy missing: it will be re-applied</span>@endif
            </div>
            <h2>{{ LockdownText::mode($glRow['mode']) }}</h2>
            <p>{{ LockdownText::MODE_HINTS[$glRow['mode']] ?? '' }}. @if ($summary['policy'])Policy: <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $summary['policy']->id]) }}"><u translate="no">{{ $summary['policy']->name }}</u></a>.@endif</p>
            @if ($glRow['last_refusal'])
                <p class="gl-notice mu-lg" data-tone="warn" data-last-refusal>The PC did not switch to blocking: {{ LockdownText::refusal($glRow['last_refusal']) }}</p>
            @endif
            @if ($glRow['gate'] && ! $glRow['gate']['ready'] && $glRow['wanted_mode'] === 'audit')
                <p class="gl-dim">Not ready to enforce: {{ $glRow['gate']['reason'] }}</p>
            @endif
            <p class="gl-dim">Last report {{ $glRow['reported_at']?->diffForHumans() ?? 'never' }}.</p>
            <form method="post" action="{{ route('admin.lockdown.devices.report', ['deviceId' => $device->id]) }}" class="gl-inline">@csrf
                <button type="submit" class="gl-btn" data-gl-refresh><x-icon name="refresh-cw" :size="16" /><span>Refresh report</span></button>
            </form>
        </div>
        @if ($glRow['mode'] === 'audit' || $glRow['mode'] === 'enforce')
            <dl class="gl-pc__nums">
                <div><dt>Audit hours</dt><dd translate="no">{{ $glHours }} / {{ $glReq }}</dd><small>Hours of audit on this version</small></div>
                <div @if ($glRow['would_block'] > 0) data-tone="warn" @endif><dt>Would be blocked</dt><dd translate="no">{{ number_format($glRow['would_block']) }}</dd><small>Event 3076, last 24 hours</small></div>
                <div @if ($glRow['blocked'] > 0) data-tone="bad" @endif><dt>Blocked</dt><dd translate="no">{{ number_format($glRow['blocked']) }}</dd><small>Event 3077</small></div>
                <div @if ($glDms > 0) data-tone="bad" @endif><dt>DMS affected</dt><dd translate="no">{{ number_format($glDms) }}</dd><small>Must be 0 to enforce</small></div>
            </dl>
        @endif
    </div>

    <div class="gl-pc__cols">
        <section class="gl-card mu-lg gl-rise" style="--i: 2" data-gl-top aria-label="Programs seen">
            <div class="gl-card__head"><h2>Programs seen</h2></div>
            @if ($glEvents === null)
                <div class="gl-empty"><x-icon name="app-window" :size="26" /><strong>No event data</strong><span>{{ $glReport ? 'The PC could not read its Code Integrity log.' : 'This PC has not sent an application control report yet.' }}</span></div>
            @elseif ($glTop->isEmpty())
                <div class="gl-empty"><x-icon name="circle-check" :size="26" /><strong>Nothing would be blocked</strong><span>No program was blocked or would have been blocked in the last {{ $glEvents['window_hours'] }} hours.</span></div>
            @else
                <ul class="gl-list">
                    @foreach ($glTop as $file)
                        <li class="gl-row gl-row--flat gl-prog" style="--i: {{ min($loop->index, 10) }}">
                            <div class="gl-row__main">
                                <strong class="gl-mono" style="font-size: 13px">{{ $file['file'] }}</strong>
                                <span class="gl-bar" style="--p: {{ (int) round(($file['would_block'] + $file['blocked']) / $glMax * 100) }}%" data-tone="warn" aria-hidden="true"><i></i></span>
                                <small>Would be blocked: <span translate="no">{{ $file['would_block'] }}</span> &middot; Blocked: <span translate="no">{{ $file['blocked'] }}</span> &middot; Last seen <span translate="no">{{ $file['last_seen_utc'] }}</span></small>
                            </div>
                            @if ($file['dms_component'])<span class="gl-pill" data-tone="bad">DMS component</span>@endif
                        </li>
                    @endforeach
                </ul>
                <p class="gl-card__sub" style="margin-top: 12px">To allow apps, use <a href="{{ route('admin.lockdown.index') }}#apps-to-approve"><u>Apps to approve</u></a> on the overview.</p>
            @endif
        </section>

        <div class="gl-pc__col">
            @if (count($glPolicies) > 0)
                <section class="gl-card mu-lg gl-rise" style="--i: 3" data-gl-active-policies aria-label="Policies on this PC">
                    <div class="gl-card__head"><h2>Policies on this PC</h2></div>
                    <ul class="gl-list">
                        @foreach ($glPolicies as $p)
                            <li class="gl-row gl-row--flat">
                                <div class="gl-row__main"><strong translate="no">{{ $p['name'] ?? $p['policy_id'] }}</strong><small>{{ $p['version'] }}@if ($p['system_policy']) &middot; Windows policy, never changed by DMS @endif</small></div>
                                @if ($p['enforced'] === true)<span class="gl-pill" data-tone="ok">enforced</span>@elseif ($p['enforced'] === false)<span class="gl-pill" data-tone="warn">audit</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($summary['kill_switches']->isNotEmpty())
                <section class="gl-card mu-lg gl-rise" style="--i: 4" data-gl-kill-history aria-label="Kill switch and removals">
                    <div class="gl-card__head"><h2>Kill switch and removals</h2></div>
                    <ol class="gl-ks">
                        @foreach ($summary['kill_switches'] as $k)
                            <li><span class="gl-ks__dot"></span><span>{{ $k->created_at?->diffForHumans() }}: {{ $k->action === 'remove' ? 'removed' : 'reverted to audit' }} ({{ $k->reason }})</span></li>
                        @endforeach
                    </ol>
                </section>
            @endif

            <section class="gl-card mu-lg gl-rise" style="--i: 5" data-gl-notes aria-label="What this does and does not do">
                <div class="gl-card__head"><h2>What this does and does not do</h2></div>
                <ul class="gl-notes">
                    <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                    <li>{{ LockdownText::ADMIN_NOTE }}</li>
                    <li>{{ LockdownText::TOOLS_NOTE }}</li>
                </ul>
            </section>
        </div>
    </div>

    @if ($can['killswitch'])
        <section class="gl-card mu-lg gl-rise gl-danger" style="--i: 6" data-gl-danger aria-label="Danger zone">
            <div class="gl-card__head"><h2>Danger zone</h2></div>
            <form method="post" action="{{ route('admin.lockdown.devices.kill-switch', ['deviceId' => $device->id]) }}" class="gl-inline">@csrf
                <input type="hidden" name="reason" value="Reverted to audit from the PC page">
                <button type="submit" class="gl-btn" data-danger data-gl-kill-switch><x-icon name="undo-2" :size="16" /><span>Revert to audit now</span></button>
            </form>
            <details class="gl-more" style="margin-top: 14px">
                <summary class="gl-btn" data-sm data-danger><x-icon name="trash-2" :size="14" /><span>Remove application control from this PC</span></summary>
                <form method="post" action="{{ route('admin.lockdown.devices.remove', ['deviceId' => $device->id]) }}" class="gl-form">@csrf
                    <p class="gl-card__sub">Removes the DMS policies from this PC and takes the policy assigned to this PC off it. A policy that reaches the PC through a group stays assigned to that group, so DMS puts it back. Windows' own policies are never touched.</p>
                    <label class="gl-field">Type REMOVE to confirm<input type="text" name="confirm" autocomplete="off"></label>
                    <button type="submit" class="gl-btn" data-danger data-primary><x-icon name="trash-2" :size="16" /><span>Remove from this PC</span></button>
                </form>
            </details>
        </section>
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-pc .gl-pc__hero { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 20px 34px; align-items: center; padding: 30px 32px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .gl-pc .gl-pc__ring { box-shadow: 0 0 40px rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .gl-pc .gl-pc__ring::before { inset: 10px; }
    html[data-ui="modern"] .gl-pc .gl-pc__ring > b { font-size: 1.5rem; font-weight: 300; }
    html[data-ui="modern"] .gl-pc .gl-pc__text { display: grid; gap: 9px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .gl-pc .gl-pc__text h2 { font-size: clamp(1.6rem, 2.6vw, 2.3rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.05; }
    html[data-ui="modern"] .gl-pc .gl-pc__text p { color: var(--lg-text-2); font-size: 14.5px; }
    html[data-ui="modern"] .gl-pc .gl-dim { color: var(--lg-text-3) !important; font-size: 13px !important; }
    html[data-ui="modern"] .gl-pc .gl-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .gl-pc .gl-inline { display: inline-flex; margin: 0; }
    html[data-ui="modern"] .gl-pc .gl-pc__nums { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 0; padding-top: 18px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-pc .gl-pc__nums > div { display: grid; gap: 2px; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); animation: gl-rise .55s var(--lg-spring) backwards .4s; }
    html[data-ui="modern"] .gl-pc .gl-pc__nums dt { font-size: 11.5px; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-pc .gl-pc__nums dd { font-size: 1.9rem; font-weight: 250; letter-spacing: -.04em; color: #fff; line-height: 1.1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-pc .gl-pc__nums small { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-pc .gl-pc__nums > div[data-tone="warn"] dd { color: var(--lg-warn); }
    html[data-ui="modern"] .gl-pc .gl-pc__nums > div[data-tone="bad"] dd { color: var(--lg-bad); }
    html[data-ui="modern"] .gl-pc .gl-pc__cols { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .gl-pc .gl-pc__col { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .gl-pc .gl-prog { animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.35s + var(--i, 0) * 50ms); }
    html[data-ui="modern"] .gl-pc .gl-prog .gl-bar { margin: 4px 0; max-width: 340px; }
    html[data-ui="modern"] .gl-pc .gl-ks { position: relative; display: grid; gap: 12px; padding-left: 4px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-pc .gl-ks li { display: grid; grid-template-columns: 10px 1fr; gap: 12px; align-items: start; }
    html[data-ui="modern"] .gl-pc .gl-ks__dot { width: 10px; height: 10px; margin-top: 5px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"] .gl-pc .gl-notes { display: grid; gap: 9px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-pc .gl-notes li { position: relative; padding-left: 16px; }
    html[data-ui="modern"] .gl-pc .gl-notes li::before { content: ""; position: absolute; left: 0; top: .6em; width: 6px; height: 6px; border-radius: 50%; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .gl-pc .gl-form { display: grid; gap: 12px; max-width: 440px; }
    html[data-ui="modern"] .gl-pc .gl-form .gl-btn { justify-self: start; }
    html[data-ui="modern"] .gl-pc .gl-notice { padding: 10px 14px; font-size: 13.5px; }
    html[data-ui="modern"] .gl-pc .gl-danger { box-shadow: var(--lg-edge), var(--lg-shadow), inset 0 0 0 1px rgba(251, 113, 133, .35); }
    @media (max-width: 980px) {
        html[data-ui="modern"] .gl-pc .gl-pc__hero { grid-template-columns: minmax(0, 1fr); padding: 22px; justify-items: start; }
        html[data-ui="modern"] .gl-pc .gl-pc__cols { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-pc .gl-pc__nums { grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-pc :is(.gl-pc__nums > div, .gl-prog) { animation: none !important; }
    }
</style>
