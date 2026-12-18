{{--
    Modern view, Certificates and trust: the "Keyring vault". Included by admin/certificates.blade.php, which passes its real data:
    $status (mode, root, issuing, server, device_certificates), $trustRoot, $codeSigning and $mtls. Every certificate hangs on the ring
    as a key card with an expiry gauge, a short engraved fingerprint and a link to its drawer (the classic cards and forms below, which
    keep every password confirmation). Chain-of-trust lanes show what signs what. No private key material is ever printed here.
    Shown only in the modern view (.mu-only); it hides the classic three-card certificate chain and the mode line, which it repeats.
--}}
@php
    $muMode = $status['mode'] ?? 'none';
    $muModeText = match ($muMode) { 'internal' => 'Internal certificate authority', 'imported' => 'Imported certificate authority', 'acme' => 'Public certificate managed by the reverse proxy', default => 'Not configured' };

    // Short engraving: the first and last hex groups of a fingerprint or thumbprint.
    $muEngrave = function ($v) {
        $hex = preg_replace('/[^0-9A-F]/', '', strtoupper((string) $v));

        return $hex === '' ? '' : (strlen($hex) > 12 ? substr($hex, 0, 8).' ... '.substr($hex, -4) : $hex);
    };
    $muRatio = function ($days, $from, $to) {
        if ($days === null) {
            return 0;
        }
        $total = ($from && $to) ? max(1, (int) \Illuminate\Support\Carbon::parse($from)->diffInDays(\Illuminate\Support\Carbon::parse($to))) : 365;

        return max(0, min(1, $days / $total));
    };
    $muDayTone = fn ($d) => $d === null ? 'idle' : ($d < 0 ? 'bad' : ($d < 30 ? 'warn' : 'ok'));
    $muDayState = fn ($d) => $d === null ? 'Not issued' : ($d < 0 ? 'Expired' : ($d < 30 ? 'Expires soon' : 'Valid'));

    $muTrustTone = $trustRoot['state'] === 'ready' ? ($trustRoot['unpinned_devices'] > 0 ? 'warn' : 'ok') : 'bad';
    $muPinned = max(0, (int) $trustRoot['enrolled_devices'] - (int) $trustRoot['unpinned_devices']);
    $muTrustRatio = $trustRoot['state'] !== 'ready' ? 0 : ((int) $trustRoot['enrolled_devices'] > 0 ? $muPinned / (int) $trustRoot['enrolled_devices'] : 1);

    $muSignDays = $codeSigning['not_after'] ? (int) floor(now()->diffInDays(\Illuminate\Support\Carbon::parse($codeSigning['not_after']), false)) : null;
    $muSignTone = $codeSigning['state'] === 'ready' ? $muDayTone($muSignDays) : ($codeSigning['state'] === 'unreadable' ? 'bad' : 'idle');

    $muKeys = [];
    $muKeys[] = [
        'id' => 'trust', 'name' => 'Agent trust root', 'tone' => $muTrustTone, 'ratio' => $muTrustRatio,
        'big' => $trustRoot['state'] === 'ready' ? $muPinned.'/'.(int) $trustRoot['enrolled_devices'] : '-', 'unit' => 'pinned',
        'state' => $trustRoot['state'] === 'ready' ? ($trustRoot['unpinned_devices'] > 0 ? 'Needs attention' : 'Ready') : ($trustRoot['state'] === 'unreadable' ? 'Unreadable' : 'Missing'),
        'engrave' => $trustRoot['state'] === 'ready' ? $muEngrave($trustRoot['fingerprint_sha256']) : '', 'href' => '#trust-root', 'go' => 'Show details',
    ];
    $muKeys[] = [
        'id' => 'sign', 'name' => 'Agent code signing', 'tone' => $muSignTone, 'ratio' => $codeSigning['state'] === 'ready' ? $muRatio($muSignDays, $codeSigning['not_before'] ?? $codeSigning['created_at'], $codeSigning['not_after']) : 0,
        'big' => $muSignDays !== null ? (string) $muSignDays : '-', 'unit' => 'days left',
        'state' => $codeSigning['state'] === 'ready' ? $muDayState($muSignDays) : ($codeSigning['state'] === 'unreadable' ? 'Unreadable' : 'Missing'),
        'engrave' => $codeSigning['state'] === 'ready' ? $muEngrave($codeSigning['thumbprint']) : '', 'href' => '#code-signing', 'go' => 'Show details',
    ];
    if ($muMode !== 'acme') {
        foreach ([['root', 'Root CA'], ['issuing', 'Issuing CA'], ['server', 'Server certificate']] as [$k, $label]) {
            $c = $status[$k] ?? null;
            $d = $c ? $c['days_left'] : null;
            $muKeys[] = [
                'id' => $k, 'name' => $label, 'tone' => $muDayTone($d), 'ratio' => $c ? $muRatio($d, $c['not_before'] ?? null, $c['not_after'] ?? null) : 0,
                'big' => $d !== null ? (string) $d : '-', 'unit' => 'days left', 'state' => $muDayState($d),
                'engrave' => $c ? $muEngrave($c['fingerprint_sha256']) : '', 'href' => $k === 'server' ? '#mu-cert-renew' : null, 'go' => $k === 'server' ? 'Renew or re-issue' : null,
                'sub' => ($c && $k === 'server' && ! empty($c['sans'])) ? implode(', ', array_slice($c['sans'], 0, 3)) : null,
                'until' => $c && $c['not_after'] ? $c['not_after']->format('Y-m-d') : null,
            ];
        }
    }
    $muKeys[] = [
        'id' => 'mtls', 'name' => 'Device certificates', 'tone' => $mtls === 'off' ? 'idle' : 'ok', 'ratio' => $mtls === 'off' ? 0 : 1,
        'big' => (string) (int) $status['device_certificates'], 'unit' => 'active', 'state' => ['off' => 'Off', 'optional' => 'Optional', 'required' => 'Required'][$mtls] ?? 'Off',
        'engrave' => '', 'href' => '#mu-cert-mtls', 'go' => 'Mutual TLS settings',
    ];


    $muHasCa = (bool) (($status['root'] ?? null) || ($status['issuing'] ?? null));
@endphp

<section class="mu-only mu-desk-cert" data-mu-desk="certificates" aria-label="{{ \App\Support\Admin\UiText::t('Certificate keyring') }}">
    <header class="mu-cert-head">
        <div>
            <p class="mu-cert-eyebrow">Trust vault</p>
            <p class="mu-cert-mode" data-trust-mode-modern="{{ $muMode }}"><span>Certificate mode</span> <strong>{{ $muModeText }}</strong></p>
        </div>
        @if ($muHasCa)
            <a class="mu-cert-dl" href="{{ route('admin.settings.certificates.root') }}"><span>Download the root CA (PEM)</span></a>
        @endif
    </header>

    <div class="mu-cert-ring" aria-hidden="true"><i></i></div>
    <div class="mu-cert-keys">
        @foreach ($muKeys as $k)
            <article class="mu-cert-key" data-tone="{{ $k['tone'] }}" data-key="{{ $k['id'] }}" style="--mu-i: {{ $loop->index }}; --mu-p: {{ round($k['ratio'], 3) }}">
                <span class="mu-cert-hook" aria-hidden="true"></span>
                <div class="mu-cert-gauge">
                    <svg viewBox="0 0 44 44" aria-hidden="true" focusable="false"><circle class="mu-cert-gauge__bed" cx="22" cy="22" r="18" /><circle class="mu-cert-gauge__arc" cx="22" cy="22" r="18" /></svg>
                    <div><b translate="no">{{ $k['big'] }}</b><small>{{ $k['unit'] }}</small></div>
                </div>
                <h3>{{ $k['name'] }}</h3>
                <p class="mu-cert-state"><i aria-hidden="true"></i><span>{{ $k['state'] }}</span></p>
                @if (! empty($k['engrave']))
                    <p class="mu-cert-engrave" translate="no">{{ $k['engrave'] }}</p>
                @endif
                @if (! empty($k['until']))
                    <p class="mu-cert-sub"><span>Valid until</span> <span translate="no">{{ $k['until'] }}</span></p>
                @endif
                @if (! empty($k['sub']))
                    <p class="mu-cert-sub" translate="no">{{ $k['sub'] }}</p>
                @endif
                @if (! empty($k['href']))
                    <a class="mu-cert-go" href="{{ $k['href'] }}">{{ $k['go'] }}</a>
                @endif
            </article>
        @endforeach
    </div>

    <div class="mu-cert-chains" aria-label="{{ \App\Support\Admin\UiText::t('Chain of trust') }}">
        <div class="mu-cert-lane">
            <span class="mu-cert-lane__title">Agent trust</span>
            <span class="mu-cert-node" data-tone="{{ $muTrustTone }}"><i></i><span>Agent trust root</span></span>
            <span class="mu-cert-link" aria-hidden="true"></span>
            <span class="mu-cert-node" data-tone="{{ $muTrustTone }}"><i></i><span>Signed command keys</span></span>
            <span class="mu-cert-link" aria-hidden="true"></span>
            <span class="mu-cert-node" data-tone="{{ $muTrustTone }}"><i></i><span>Agents</span> <b translate="no">{{ (int) $trustRoot['enrolled_devices'] }}</b></span>
        </div>
        <div class="mu-cert-lane">
            <span class="mu-cert-lane__title">Code signing</span>
            <span class="mu-cert-node" data-tone="{{ $muSignTone }}"><i></i><span>Code-signing certificate</span></span>
            <span class="mu-cert-link" aria-hidden="true"></span>
            <span class="mu-cert-node" data-tone="{{ $muSignTone }}"><i></i><span>Signed agent builds</span></span>
            <span class="mu-cert-link" aria-hidden="true"></span>
            <span class="mu-cert-node" data-tone="{{ $muSignTone }}"><i></i><span>PCs that trust it</span> <b translate="no">{{ (int) $codeSigning['trusting_devices'] }}/{{ (int) $codeSigning['enrolled_devices'] }}</b></span>
        </div>
        <div class="mu-cert-lane">
            <span class="mu-cert-lane__title">Server TLS</span>
            @if ($muMode === 'acme')
                <span class="mu-cert-node" data-tone="idle"><i></i><span>Public certificate authority</span></span>
                <span class="mu-cert-link" aria-hidden="true"></span>
                <span class="mu-cert-node" data-tone="idle"><i></i><span>Reverse proxy</span></span>
            @else
                <span class="mu-cert-node" data-tone="{{ $muDayTone($status['root']['days_left'] ?? null) }}"><i></i><span>Root CA</span></span>
                <span class="mu-cert-link" aria-hidden="true"></span>
                <span class="mu-cert-node" data-tone="{{ $muDayTone($status['issuing']['days_left'] ?? null) }}"><i></i><span>Issuing CA</span></span>
                <span class="mu-cert-link" aria-hidden="true"></span>
                <span class="mu-cert-node" data-tone="{{ $muDayTone($status['server']['days_left'] ?? null) }}"><i></i><span>Server certificate</span></span>
            @endif
            <span class="mu-cert-link" aria-hidden="true"></span>
            <span class="mu-cert-node" data-tone="idle"><i></i><span>Browsers and devices</span></span>
        </div>
    </div>
</section>

<style>
    {{-- The keyring repeats the mode line and the three-card chain; the drawers (trust root, code signing, forms) stay below. --}}
    html[data-ui="modern"] [data-cert-chain-classic], html[data-ui="modern"] [data-cert-mode-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-cert { display: block !important; color: #f4f4f5; margin: 4px 0 18px; animation: mu-cert-in .5s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mu-cert-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-cert-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; text-shadow: 0 1px 8px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-cert-eyebrow { margin: 0; font-size: 11px; letter-spacing: .22em; text-transform: uppercase; color: #f4f4f5; font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-cert-mode { margin: 4px 0 0; font-size: 14px; color: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .mu-cert-mode strong { color: #fff; }
    html[data-ui="modern"] a.mu-cert-dl:is(:link, :visited) {
        color: #0b0b0f !important; background: #f4f4f5; border-radius: 99px; padding: 7px 16px; font-size: 13px; font-weight: 600; text-decoration: none; text-shadow: none;
        box-shadow: 0 0 0 0 rgba(255, 255, 255, .5); animation: mu-cert-pulse 2.6s ease-out infinite;
    }
    @keyframes mu-cert-pulse { 70% { box-shadow: 0 0 0 12px rgba(255, 255, 255, 0); } 100% { box-shadow: 0 0 0 0 rgba(255, 255, 255, 0); } }

    html[data-ui="modern"] .mu-cert-ring { position: relative; height: 34px; margin: 0 4% -20px; z-index: 1; pointer-events: none; }
    html[data-ui="modern"] .mu-cert-ring i {
        position: absolute; inset: 0; border-radius: 999px; border: 4px solid transparent;
        background: linear-gradient(rgba(0, 0, 0, 0), rgba(0, 0, 0, 0)) padding-box, linear-gradient(110deg, #a1a1aa, #fafafa 30%, #71717a 55%, #e4e4e7 80%, #a1a1aa) border-box;
        box-shadow: 0 10px 24px rgba(0, 0, 0, .35), inset 0 2px 6px rgba(0, 0, 0, .35); animation: mu-cert-ring-in .7s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-cert-ring-in { from { opacity: 0; transform: scaleX(.6); } to { opacity: 1; transform: none; } }

    html[data-ui="modern"] .mu-cert-keys { display: grid; grid-template-columns: repeat(auto-fit, minmax(148px, 1fr)); gap: 14px; padding-top: 22px; position: relative; z-index: 2; }
    html[data-ui="modern"] .mu-cert-key {
        --mu-c: 52, 211, 153; position: relative; display: grid; justify-items: center; gap: 6px; text-align: center; padding: 26px 14px 16px; border-radius: 18px; min-width: 0;
        border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(var(--mu-c), .7);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 18px 38px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .16), 0 0 26px rgba(var(--mu-c), .08);
        transform-origin: 50% -16px; text-shadow: 0 1px 6px rgba(0, 0, 0, .55);
        animation: mu-cert-drop .7s cubic-bezier(.2, .9, .3, 1.2) backwards, mu-cert-swing 7s ease-in-out infinite; animation-delay: calc(var(--mu-i) * 90ms), calc(var(--mu-i) * 90ms + .8s);
    }
    html[data-ui="modern"] .mu-cert-key[data-tone="warn"] { --mu-c: 251, 191, 36; }
    html[data-ui="modern"] .mu-cert-key[data-tone="bad"] { --mu-c: 251, 113, 133; }
    html[data-ui="modern"] .mu-cert-key[data-tone="idle"] { --mu-c: 138, 160, 191; border-style: dashed; }
    @keyframes mu-cert-drop { from { opacity: 0; transform: translateY(-34px) rotate(-5deg); } to { opacity: 1; transform: none; } }
    @keyframes mu-cert-swing { 0%, 100% { transform: rotate(-1.1deg); } 50% { transform: rotate(1.1deg); } }
    html[data-ui="modern"] .mu-cert-key:hover { animation-play-state: running, paused; transform: translateY(-3px); }
    html[data-ui="modern"] .mu-cert-hook {
        position: absolute; top: -20px; left: 50%; width: 22px; height: 30px; margin-left: -11px; border-radius: 50%; border: 4px solid #d4d4d8; border-bottom-color: transparent; box-shadow: 0 2px 4px rgba(0, 0, 0, .4);
    }

    html[data-ui="modern"] .mu-cert-gauge { position: relative; width: 104px; aspect-ratio: 1; }
    html[data-ui="modern"] .mu-cert-gauge svg { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); fill: none; }
    html[data-ui="modern"] .mu-cert-gauge__bed { stroke: rgba(255, 255, 255, .14); stroke-width: 3.2; }
    html[data-ui="modern"] .mu-cert-gauge__arc {
        stroke: rgb(var(--mu-c)); stroke-width: 3.2; stroke-linecap: round; stroke-dasharray: calc(var(--mu-p) * 113px) 113px; filter: drop-shadow(0 0 4px rgba(var(--mu-c), .7));
        animation: mu-cert-draw 1.2s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(var(--mu-i) * 90ms + .3s);
    }
    @keyframes mu-cert-draw { from { stroke-dasharray: 0 113px; } }
    html[data-ui="modern"] .mu-cert-gauge > div { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; }
    html[data-ui="modern"] .mu-cert-gauge b { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 1.55rem; line-height: 1; color: #fff; }
    html[data-ui="modern"] .mu-cert-gauge small { margin-top: 2px; font-size: 10px; letter-spacing: .06em; text-transform: uppercase; color: rgba(255, 255, 255, .7); max-width: 70px; line-height: 1.15; }
    html[data-ui="modern"] .mu-cert-key h3 { margin: 4px 0 0; font-size: 14.5px; font-weight: 650; color: #fff; }
    html[data-ui="modern"] .mu-cert-state { display: inline-flex; align-items: center; gap: 6px; margin: 0; font-size: 12px; color: rgb(var(--mu-c)); font-weight: 600; }
    html[data-ui="modern"] .mu-cert-state i { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--mu-c)); box-shadow: 0 0 8px rgb(var(--mu-c)); }
    html[data-ui="modern"] .mu-cert-key[data-tone="bad"] .mu-cert-state i { animation: mu-cert-blink 1.4s steps(2, jump-none) infinite; }
    @keyframes mu-cert-blink { 50% { opacity: .35; } }
    html[data-ui="modern"] .mu-cert-engrave {
        margin: 2px 0 0; padding: 3px 8px; border-radius: 6px; font-family: var(--mu-mono, ui-monospace, monospace); font-size: 11px; letter-spacing: .08em; color: rgba(255, 255, 255, .85);
        background: rgba(0, 0, 0, .35); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .6), 0 1px 0 rgba(255, 255, 255, .12); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    }
    html[data-ui="modern"] .mu-cert-sub { margin: 0; font-size: 11.5px; color: rgba(255, 255, 255, .72); overflow-wrap: anywhere; }
    html[data-ui="modern"] a.mu-cert-go:is(:link, :visited) { margin-top: 4px; font-size: 11.5px; color: #fff !important; text-decoration: none; border: 1px solid rgba(255, 255, 255, .25); border-radius: 99px; padding: 2px 11px; transition: background .15s, border-color .15s; }
    html[data-ui="modern"] a.mu-cert-go:hover { background: rgba(var(--mu-c), .22); border-color: rgb(var(--mu-c)); }

    html[data-ui="modern"] .mu-cert-chains {
        display: grid; gap: 4px; margin-top: 18px; padding: 12px 14px; border-radius: 16px; border: 1px solid rgba(255, 255, 255, .14);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); text-shadow: 0 1px 6px rgba(0, 0, 0, .55);
    }
    html[data-ui="modern"] .mu-cert-lane { display: flex; align-items: center; flex-wrap: wrap; gap: 0; padding: 6px 0; }
    html[data-ui="modern"] .mu-cert-lane + .mu-cert-lane { border-top: 1px dashed rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mu-cert-lane__title { flex: 0 0 112px; font-size: 11px; letter-spacing: .16em; text-transform: uppercase; color: rgba(255, 255, 255, .6); font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-cert-node { --mu-c: 52, 211, 153; display: inline-flex; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; color: #fff; border: 1px solid rgba(var(--mu-c), .55); background: rgba(var(--mu-c), .1); }
    html[data-ui="modern"] .mu-cert-node[data-tone="warn"] { --mu-c: 251, 191, 36; }
    html[data-ui="modern"] .mu-cert-node[data-tone="bad"] { --mu-c: 251, 113, 133; }
    html[data-ui="modern"] .mu-cert-node[data-tone="idle"] { --mu-c: 138, 160, 191; }
    html[data-ui="modern"] .mu-cert-node i { width: 7px; height: 7px; border-radius: 50%; background: rgb(var(--mu-c)); box-shadow: 0 0 7px rgb(var(--mu-c)); }
    html[data-ui="modern"] .mu-cert-node b { font-family: var(--mu-mono, ui-monospace, monospace); color: rgb(var(--mu-c)); }
    html[data-ui="modern"] .mu-cert-link {
        flex: 0 1 44px; min-width: 18px; height: 2px; border-radius: 2px; background: linear-gradient(90deg, rgba(255, 255, 255, .15), rgba(255, 255, 255, .95), rgba(255, 255, 255, .15)); background-size: 200% 100%;
        animation: mu-cert-flow 2.4s linear infinite;
    }
    @keyframes mu-cert-flow { to { background-position: -200% 0; } }

    {{-- The drawers: the classic cards and forms below the keyring, restyled as vault drawers. --}}
    html[data-ui="modern"] #trust-root, html[data-ui="modern"] #code-signing { border-left: 3px solid rgba(255, 255, 255, .7) !important; scroll-margin-top: 80px; }
    html[data-ui="modern"] #mu-cert-renew, html[data-ui="modern"] #mu-cert-mtls { scroll-margin-top: 80px; }
    html[data-ui="modern"] #trust-root:target, html[data-ui="modern"] #code-signing:target, html[data-ui="modern"] #mu-cert-renew:target, html[data-ui="modern"] #mu-cert-mtls:target { animation: mu-cert-target 1.6s ease-out; }
    @keyframes mu-cert-target { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .8); } 100% { box-shadow: 0 0 0 22px rgba(255, 255, 255, 0); } }

    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-cert-ring { display: none; }
        html[data-ui="modern"] .mu-cert-keys { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; padding-top: 14px; }
        html[data-ui="modern"] .mu-cert-hook { display: none; }
        html[data-ui="modern"] .mu-cert-lane__title { flex-basis: 100%; margin-bottom: 4px; }
        html[data-ui="modern"] .mu-cert-link { flex-basis: 14px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-cert, html[data-ui="modern"] .mu-desk-cert * { animation: none !important; transition: none !important; }
    }
</style>
