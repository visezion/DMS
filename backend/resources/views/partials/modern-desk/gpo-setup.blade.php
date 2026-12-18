{{--
    Modern view, Group Policy Domain connection: "The network pane". A status panel like a network settings pane: a big state glyph (changes possible or
    viewing only), an inset grouped list of the connection facts (how samba-tool runs, whether changes are possible, the Windows sign-in account, the Group
    Policy account, the Administrator password mode, the samba-tool version, the SSH host and its pinned key). The page's own forms (host key, set up,
    forget the password) sit beside it, restyled as grouped settings with switches by the rules at the end of this file. Reads $channel, $capability,
    $signinAccount, $gpoAccount, $perSession, $version, $sshHost, $pinned. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php $glOk = $capability->available; @endphp
<aside class="mu-only gl-app gl-netpane" data-mu-desk="gpo-setup" aria-label="Connection status">
    <div class="gl-net__state mu-lg gl-rise" style="--i: 1" data-tone="{{ $glOk ? 'ok' : 'warn' }}">
        <span class="gl-net__glyph" aria-hidden="true"><x-icon :name="$glOk ? 'circle-check' : 'triangle-alert'" :size="30" /></span>
        <h2>{{ $glOk ? 'Changes are possible' : 'Viewing only' }}</h2>
        <p>{{ $glOk ? 'DMS can create, link and change Group Policy objects in this domain.' : ($capability->message ?? 'Changes are not possible yet.') }}</p>
    </div>

    <ul class="gl-list mu-lg gl-net__facts gl-rise" style="--i: 2" data-gl-facts>
        <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="cpu" :size="16" /> samba-tool runs</span><strong>{{ $channel === 'ssh' ? 'Over SSH' : 'On this server' }}</strong></li>
        <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="circle-check" :size="16" /> Changes</span><span class="gl-pill" data-tone="{{ $glOk ? 'ok' : 'warn' }}" @if ($glOk) data-live @endif>{{ $glOk ? 'Possible' : 'Not yet' }}</span></li>
        <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="user" :size="16" /> Windows sign-in account</span><span class="gl-pill" data-tone="{{ $signinAccount !== '' ? 'ok' : 'warn' }}">{{ $signinAccount !== '' ? 'Set' : 'Not set' }}</span></li>
        <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="key-round" :size="16" /> Group Policy account</span>@if ($gpoAccount !== '')<strong class="gl-wrap" translate="no">{{ $gpoAccount }}</strong>@else<span class="gl-pill" data-tone="warn">Not set</span>@endif</li>
        @if ($gpoAccount !== '')<li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="lock" :size="16" /> Administrator password</span><strong>{{ $perSession ? 'Not stored' : 'Stored encrypted' }}</strong></li>@endif
        @if ($version)<li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="tag" :size="16" /> samba-tool</span><code class="gl-wrap" translate="no">{{ $version }}</code></li>@endif
        @if ($channel === 'ssh')
            <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="server" :size="16" /> SSH host</span><code class="gl-wrap" translate="no">{{ $sshHost }}</code></li>
            <li class="gl-row gl-row--flat"><span class="gl-net__k"><x-icon name="shield" :size="16" /> Pinned key</span>@if ($pinned !== '')<span class="gl-pill" data-tone="ok">Pinned</span>@else<span class="gl-pill" data-tone="warn">None yet</span>@endif</li>
        @endif
    </ul>
</aside>

<style>
    html[data-ui="modern"] [data-gpo-setup] .gl-net { display: grid; gap: 16px; align-items: start; }
    @media (min-width: 1100px) {
        html[data-ui="modern"] [data-gpo-setup] .gl-net { grid-template-columns: minmax(280px, 340px) minmax(0, 1fr); }
        html[data-ui="modern"] [data-gpo-setup] .gl-net > .gl-netpane { position: sticky; top: 12px; }
    }
    html[data-ui="modern"] [data-gpo-setup] .gl-net__main { min-width: 0; display: grid; gap: 16px; }
    html[data-ui="modern"] [data-gpo-setup] .gl-net__main > * { margin: 0 !important; }
    html[data-ui="modern"] .gl-netpane { align-content: start; }
    html[data-ui="modern"] .gl-net__state { display: grid; justify-items: center; gap: 8px; padding: 28px 24px 24px; text-align: center; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .gl-net__glyph { display: grid; place-items: center; width: 68px; height: 68px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-ok); box-shadow: 0 0 0 0 currentColor; }
    html[data-ui="modern"] .gl-net__state[data-tone="ok"] .gl-net__glyph { animation: gl-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .gl-net__state[data-tone="warn"] .gl-net__glyph { color: var(--lg-warn); }
    html[data-ui="modern"] .gl-net__state h2 { font-size: 1.35rem; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .gl-net__state p { font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-net__facts .gl-row { justify-content: space-between; flex-wrap: nowrap; }
    html[data-ui="modern"] .gl-net__k { display: inline-flex; align-items: center; gap: 8px; color: var(--lg-text-2); font-size: 13.5px; flex: none; }
    html[data-ui="modern"] .gl-net__facts strong { color: #fff; font-size: 13.5px; font-weight: 600; text-align: right; }
    html[data-ui="modern"] .gl-net__facts code { color: var(--lg-text); text-align: right; min-width: 0; }

    {{-- The setup form as grouped settings: each tick box is a switch row --}}
    html[data-ui="modern"] [data-gl-setup-form] { gap: 14px; }
    html[data-ui="modern"] [data-gl-setup-form] .md\:col-span-2.space-y-2 { border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .1); overflow: hidden; display: grid; gap: 0; }
    html[data-ui="modern"] [data-gl-setup-form] label.block { position: relative; display: block; padding: 14px 76px 14px 16px; line-height: 1.5; color: var(--lg-text-2); font-size: 13.5px; cursor: pointer; margin: 0 !important; }
    html[data-ui="modern"] [data-gl-setup-form] label.block + label.block { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] [data-gl-setup-form] label.block.pl-5 { padding-left: 34px; }
    html[data-ui="modern"] [data-gl-setup-form] label.block strong { color: #fff; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page [data-gl-setup-form] label.block input[type="checkbox"][role="switch"] { position: absolute; right: 16px; top: 13px; }
    html[data-ui="modern"] [data-gpo-setup] .text-amber-700 { color: var(--lg-warn) !important; }
    html[data-ui="modern"] [data-gpo-setup] [data-gpo-presented] { border-radius: var(--lg-r-md); border-color: rgba(255, 255, 255, .16); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] [data-gpo-setup] [data-gpo-setup-log] .ds-timeline__item, html[data-ui="modern"] [data-gpo-setup] [data-gpo-setup-log] li { border-radius: 12px; }
    html[data-ui="modern"] [data-gpo-setup] [data-gpo-password-mode] { box-shadow: var(--lg-edge), var(--lg-shadow), inset 3px 0 0 var(--lg-bad); }
</style>
