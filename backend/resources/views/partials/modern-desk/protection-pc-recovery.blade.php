{{--
    Modern view, Workstation Protection > Recovery codes: the "Key rack". The classic coverage tiles are hidden (the same five numbers are the
    keys below, and the approvals one links to the approvals list). Approvals, the recovery-code form (password confirmation),
    the engine uninstall form and the audit list stay as they are, re-skinned as glass.
    Uses the page's $coverage and $can.
--}}
@php
    $pdKeys = [
        ['label' => 'Devices with a recovery key', 'value' => $coverage['devices_with_recovery_key'], 'state' => 'ok', 'hint' => 'Codes can be produced for these'],
        ['label' => 'Engines installed', 'value' => $coverage['engines_installed'], 'state' => 'maint', 'hint' => null],
        ['label' => 'Installed without a key', 'value' => $coverage['engines_installed_without_key'], 'state' => $coverage['engines_installed_without_key'] > 0 ? 'warn' : 'off', 'hint' => 'No code possible until the key arrives'],
        ['label' => 'Approvals waiting', 'value' => $coverage['pending_approvals'], 'state' => $coverage['pending_approvals'] > 0 ? 'warn' : 'off', 'hint' => "Waiting for an admin's password", 'href' => '#approvals'],
        ['label' => 'Codes issued, 24 h', 'value' => $coverage['issued_last_24h'], 'state' => 'maint', 'hint' => null],
    ];
@endphp
@include('partials.modern-desk.protection-pc-base')

<section class="mu-only mu-pd mu-pd-recovery" data-mu-pd="recovery" aria-label="Recovery coverage">
    <div class="mu-pd-hero mu-lg">
        <div class="mu-pd-between">
            <div>
                <p class="mu-pd-eyebrow">Workstation Protection</p>
                <h1 class="mu-pd-title">Recovery codes and approvals</h1>
                <p class="mu-pd-sub">Give a recovery code to someone locked out at a PC, and decide requests that are waiting for an admin's password.</p>
            </div>
            <div class="pr-handoff" aria-hidden="true">
                <span><b>9</b><em>digits from the PC</em></span>
                <i></i>
                <span><b>10</b><em>digits from you</em></span>
            </div>
        </div>
        <div class="pr-keys">
            @foreach ($pdKeys as $key)
                @php $tag = isset($key['href']) ? 'a' : 'div'; @endphp
                <{{ $tag }} class="pr-key" data-state="{{ $key['state'] }}" style="--i: {{ $loop->index }}" @isset($key['href']) href="{{ $key['href'] }}" @endisset>
                    <b translate="no">{{ number_format($key['value']) }}</b>
                    <span>{{ $key['label'] }}</span>
                    @if ($key['hint'])<small>{{ $key['hint'] }}</small>@endif
                </{{ $tag }}>
            @endforeach
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] .pr-handoff { display: flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .pr-handoff > span { display: grid; justify-items: center; gap: 2px; padding: 10px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .pr-handoff b { font-size: 1.7rem; font-weight: 750; letter-spacing: -.03em; line-height: 1; }
    html[data-ui="modern"] .pr-handoff em { font-style: normal; font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pr-handoff > i { width: 34px; height: 2px; border-radius: 2px; background: linear-gradient(90deg, rgba(255, 255, 255, .15), rgba(255, 255, 255, .8)); position: relative; overflow: hidden; }
    html[data-ui="modern"] .pr-handoff > i::after { content: ""; position: absolute; inset: 0; width: 12px; background: #fff; animation: pr-hand 2.2s var(--lg-spring) infinite; }
    html[data-ui="modern"] .pr-keys { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin-top: 22px; }
    html[data-ui="modern"] .pr-key:is(div, a) { display: grid; gap: 4px; align-content: start; padding: 14px 16px; border-radius: var(--lg-r-md); text-decoration: none; color: var(--lg-text) !important; background: rgba(0, 0, 0, .26); border: 1px solid var(--lg-sep); border-top: 3px solid color-mix(in srgb, var(--pd-c) 75%, transparent); animation: mu-pd-rise .55s var(--lg-spring) both; animation-delay: calc(var(--i, 0) * 70ms + 150ms); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] a.pr-key:hover { transform: translateY(-3px); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .pr-key b { font-size: 2.1rem; font-weight: 760; letter-spacing: -.04em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .pr-key span { font-size: 13px; font-weight: 600; color: var(--lg-text); }
    html[data-ui="modern"] .pr-key small { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .protection-shell:has(.mu-pd-recovery) [data-approval-row] { padding: 16px !important; border-radius: var(--lg-r-md); }
    @keyframes pr-hand { from { transform: translateX(-14px); } to { transform: translateX(40px); } }
    @media (max-width: 600px) { html[data-ui="modern"] .pr-handoff { display: none; } }
</style>
