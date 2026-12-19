{{--
    Modern view, Settings > General: "The mixing desk". The posture numbers become a meter bridge (one LED column per control), every group of
    settings is a rack panel, and every form is a channel strip: checkboxes are physical switches, number fields are lit displays with a
    fader under them, selects get a detent selector, and the emergency kill switch sits under a hazard guard. A strip lights amber when you
    change something, and a bar at the bottom lists the strips with unsaved changes. All of it is the classic page restyled: the same forms,
    fields, routes, errors, confirmations and permission gates. Included by admin/settings.blade.php, so it reads that view's variables
    ($signatureBypassEnabled, $endpointIntelligenceEnabled, $httpsEnabled, $debugDisabled, $secureCookies, $killSwitchEnabled,
    $killSwitchStatus, $postureWarnings). Shown only in the modern view (.mu-only); there it hides the classic stat tiles (data-gen-classic).
--}}
@php
    $muMeters = [
        ['label' => 'Signature Bypass', 'value' => $signatureBypassEnabled ? 'Enabled' : 'Disabled', 'state' => $signatureBypassEnabled ? 'warn' : 'ok', 'icon' => 'shield-alert', 'to' => '#settings-security'],
        ['label' => 'Endpoint Intelligence', 'value' => $endpointIntelligenceEnabled ? 'Enabled' : 'Disabled', 'state' => $endpointIntelligenceEnabled ? 'ok' : 'idle', 'icon' => 'activity', 'to' => '#settings-security'],
        ['label' => 'APP URL TLS', 'value' => $httpsEnabled ? 'HTTPS' : 'Needs HTTPS', 'state' => $httpsEnabled ? 'ok' : 'warn', 'icon' => 'lock', 'to' => '#settings-environment'],
        ['label' => 'Debug Mode', 'value' => $debugDisabled ? 'Disabled' : 'Enabled', 'state' => $debugDisabled ? 'ok' : 'warn', 'icon' => 'wrench', 'to' => '#settings-environment'],
        ['label' => 'Session Cookie', 'value' => $secureCookies ? 'Secure' : 'Insecure', 'state' => $secureCookies ? 'ok' : 'warn', 'icon' => 'key-round', 'to' => '#settings-environment'],
        ['label' => 'Emergency Kill Switch', 'value' => $killSwitchStatus, 'state' => $killSwitchEnabled ? 'warn' : 'ok', 'icon' => 'siren', 'to' => '#settings-emergency'],
    ];
    $muSegs = 10;
@endphp

<section class="mu-only mu-desk-gen" data-mu-desk="settings-general" aria-label="Posture meters">
    <div class="mu-gen-bridge" data-state="{{ $postureWarnings > 0 ? 'warn' : 'ok' }}">
        <div class="mu-gen-master">
            <span class="mu-gen-lamp" aria-hidden="true"></span>
            <p class="mu-gen-master__kicker">Posture meters</p>
            <p class="mu-gen-master__big"><strong translate="no">{{ $postureWarnings }}</strong> <span>{{ $postureWarnings > 0 ? 'Channels needing attention' : 'All channels are clear' }}</span></p>
        </div>
        <ul class="mu-gen-meters">
            @foreach ($muMeters as $i => $m)
                @php $lit = match ($m['state']) { 'ok' => $muSegs, 'idle' => 3, default => 4 }; @endphp
                <li style="--i: {{ $i }}">
                    <a href="{{ $m['to'] }}" class="mu-gen-meter" data-state="{{ $m['state'] }}">
                        <span class="mu-gen-meter__leds" aria-hidden="true">
                            @for ($s = 1; $s <= $muSegs; $s++)<i @if ($s <= $lit) class="on" @endif style="--s: {{ $s }}"></i>@endfor
                        </span>
                        <span class="mu-gen-meter__name"><x-icon :name="$m['icon']" :size="14" /> <span>{{ $m['label'] }}</span></span>
                        <span class="mu-gen-meter__val">{{ $m['value'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
</section>

<div class="mu-only mu-gen-bar" data-gen-bar role="status" aria-live="polite">
    <span class="mu-gen-bar__lamp" aria-hidden="true"></span>
    <span class="mu-gen-bar__lead">Unsaved changes</span>
    <strong class="mu-gen-bar__count" data-gen-count translate="no">0</strong>
    <ul class="mu-gen-bar__chips" data-gen-chips></ul>
</div>

<style>
    html[data-ui="modern"] [data-gen-classic] { display: none !important; }

    {{-- Meter bridge --}}
    html[data-ui="modern"] .mu-desk-gen { margin-top: 18px; }
    html[data-ui="modern"] .mu-gen-bridge { position: relative; display: grid; grid-template-columns: minmax(200px, 260px) minmax(0, 1fr); gap: 8px 26px; align-items: stretch; padding: 20px 26px 18px; border-radius: 28px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .32); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 20px 50px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .14); animation: mu-gen-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-gen-bridge::before { content: ""; position: absolute; inset: 0; pointer-events: none; background: repeating-linear-gradient(0deg, rgba(255, 255, 255, .025) 0 1px, transparent 1px 4px); }
    html[data-ui="modern"] .mu-gen-master { position: relative; display: grid; align-content: center; gap: 6px; text-shadow: 0 1px 8px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-lamp { width: 12px; height: 12px; border-radius: 50%; background: #34d399; box-shadow: 0 0 0 3px rgba(52, 211, 153, .18), 0 0 12px 2px rgba(52, 211, 153, .6); animation: mu-gen-pulse 2.6s ease-in-out infinite; }
    html[data-ui="modern"] .mu-gen-bridge[data-state="warn"] .mu-gen-lamp { background: #fbbf24; box-shadow: 0 0 0 3px rgba(251, 191, 36, .2), 0 0 18px 3px rgba(251, 191, 36, .85); }
    html[data-ui="modern"] .mu-gen-master__kicker { margin: 0; font-family: var(--mu-mono, ui-monospace, monospace); font-size: 11.5px; letter-spacing: .2em; text-transform: uppercase; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .mu-gen-master__big { margin: 0; display: grid; gap: 0; line-height: 1.05; color: #fff; }
    html[data-ui="modern"] .mu-gen-master__big strong { font-size: 3.4rem; font-weight: 800; letter-spacing: -.04em; color: #f4f4f5; text-shadow: 0 0 22px rgba(255, 255, 255, .28); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-gen-bridge[data-state="warn"] .mu-gen-master__big strong { color: #fbbf24; text-shadow: 0 0 22px rgba(251, 191, 36, .55); }
    html[data-ui="modern"] .mu-gen-master__big span { font-size: 14px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-gen-meters { position: relative; list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .mu-gen-meter { position: relative; display: grid; gap: 6px; justify-items: center; padding: 12px 6px 10px; border-radius: 18px; color: #fff !important; text-align: center; border: 1px solid rgba(255, 255, 255, .1); background: rgba(0, 0, 0, .28); transition: transform .25s cubic-bezier(.3, 1.4, .5, 1), border-color .2s, background .2s; text-decoration: none; }
    html[data-ui="modern"] .mu-gen-meter:hover { transform: translateY(-4px); border-color: rgba(255, 255, 255, .34); background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mu-gen-meter__leds { display: flex; flex-direction: column-reverse; gap: 3px; width: 26px; padding: 5px; border-radius: 8px; background: rgba(0, 0, 0, .55); box-shadow: inset 0 1px 4px rgba(0, 0, 0, .8); }
    html[data-ui="modern"] .mu-gen-meter__leds i { display: block; height: 6px; border-radius: 2px; background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .mu-gen-meter__leds i.on { background: #34d399; box-shadow: 0 0 6px rgba(52, 211, 153, .6); animation: mu-gen-lit .5s ease backwards; animation-delay: calc(.3s + var(--s) * 45ms); }
    html[data-ui="modern"] .mu-gen-meter[data-state="warn"] .mu-gen-meter__leds i.on { background: #fbbf24; box-shadow: 0 0 8px rgba(251, 191, 36, .9); }
    html[data-ui="modern"] .mu-gen-meter[data-state="warn"] .mu-gen-meter__leds i.on:last-of-type, html[data-ui="modern"] .mu-gen-meter[data-state="warn"] .mu-gen-meter__leds i:nth-child(4) { animation: mu-gen-blink 1.3s ease-in-out infinite; }
    html[data-ui="modern"] .mu-gen-meter[data-state="idle"] .mu-gen-meter__leds i.on { background: #a1a1aa; box-shadow: 0 0 6px rgba(161, 161, 170, .6); }
    html[data-ui="modern"] .mu-gen-meter__leds i:nth-child(n+9).on { background: #6ee7b7; }
    html[data-ui="modern"] .mu-gen-meter__name { min-height: 2.7em; display: inline-flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 4px; font-size: 11px; letter-spacing: .04em; color: rgba(255, 255, 255, .72); text-shadow: 0 1px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-meter__val { font-size: 13px; font-weight: 700; color: #fff; text-shadow: 0 1px 8px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-gen-meter[data-state="warn"] .mu-gen-meter__val { color: #fde68a; }

    {{-- The desk: racks and channel strips --}}
    html[data-ui="modern"] [data-gen-desk] { display: grid; gap: 22px; margin-top: 22px; }
    html[data-ui="modern"] [data-gen-desk] > .mu-gen-rack { margin: 0; }
    html[data-ui="modern"] .mu-gen-rack { position: relative; scroll-margin-top: 90px; }
    html[data-ui="modern"] .mu-gen-rack.xl\:grid-cols-2 { grid-template-columns: minmax(0, 1fr); gap: 22px; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card { position: relative; border-radius: 28px; border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .3); background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 20px 50px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .14); overflow: hidden; scroll-margin-top: 90px; animation: mu-gen-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: .1s; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card::before, html[data-ui="modern"] .mu-gen-rack > .ds-card::after { content: ""; position: absolute; top: 0; bottom: 0; width: 14px; pointer-events: none; background: radial-gradient(circle at 50% 22px, rgba(255, 255, 255, .45) 0 2.5px, transparent 3.5px) 0 0 / 14px 56px repeat-y; opacity: .55; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card::before { left: 4px; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card::after { right: 4px; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__header { position: relative; margin: 0; padding: 18px 40px 14px; border: 0; background: linear-gradient(90deg, rgba(255, 255, 255, .12), transparent 70%); }
    html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__header::after { content: ""; position: absolute; left: 40px; right: 40px; bottom: 0; height: 1px; background: linear-gradient(90deg, #f4f4f5, rgba(255, 255, 255, .0) 80%); box-shadow: 0 0 12px 1px rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-gen-rack > .ds-card .ds-card__title { display: flex; align-items: center; gap: 10px; font-family: var(--mu-mono, ui-monospace, monospace); font-size: 14px; letter-spacing: .16em; text-transform: uppercase; color: #fff; text-shadow: 0 0 14px rgba(255, 255, 255, .55), 0 1px 6px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-gen-rack > .ds-card .ds-card__title svg { color: #f4f4f5; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .9)); }
    html[data-ui="modern"] .mu-gen-rack > .ds-card .ds-card__desc { margin-top: 4px; color: rgba(255, 255, 255, .66); text-shadow: 0 1px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__body { padding: 20px 40px 24px; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__body > .space-y-4 { display: flex; flex-wrap: wrap; gap: 18px; }
    html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__body > .space-y-4 > * { margin: 0; }

    html[data-ui="modern"] .mu-gen-rack form { position: relative; display: block; flex: 1 1 360px; min-width: 0; padding: 18px 20px 16px 26px; border-radius: 20px; color: rgba(255, 255, 255, .86); border: 1px solid rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .26); background: linear-gradient(180deg, rgba(255, 255, 255, .075), rgba(255, 255, 255, .02) 55%), rgba(0, 0, 0, .22); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12), inset 0 -10px 24px rgba(0, 0, 0, .25), 0 10px 26px rgba(0, 0, 0, .25); transition: border-color .3s, box-shadow .3s; }
    html[data-ui="modern"] .mu-gen-rack form.grid { display: grid; gap: 14px 18px; }
    html[data-ui="modern"] .mu-gen-rack form::before { content: ""; position: absolute; left: 11px; top: 18px; bottom: 18px; width: 4px; border-radius: 3px; background: rgba(255, 255, 255, .4); box-shadow: 0 0 8px rgba(255, 255, 255, .25); transition: background .3s, box-shadow .3s; }
    html[data-ui="modern"] .mu-gen-rack form.is-dirty { border-color: rgba(251, 191, 36, .55); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12), 0 0 0 1px rgba(251, 191, 36, .25), 0 0 16px rgba(251, 191, 36, .1); }
    html[data-ui="modern"] .mu-gen-rack form.is-dirty::before { background: #fbbf24; box-shadow: 0 0 14px rgba(251, 191, 36, .95); animation: mu-gen-blink 1.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-gen-rack form p { color: rgba(255, 255, 255, .7) !important; text-shadow: 0 1px 6px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-gen-rack form p.mu-gen-name { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 12.5px; letter-spacing: .14em; text-transform: uppercase; color: #fff !important; }
    html[data-ui="modern"] .mu-gen-rack form p.text-red-700 { color: #fecaca !important; font-weight: 600; }
    html[data-ui="modern"] .mu-gen-rack .ds-label { font-size: 11.5px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .62); }

    {{-- Fields: lit displays, dark wells --}}
    html[data-ui="modern"] .mu-gen-rack :is(input:not([type="checkbox"]):not([type="range"]), select, textarea).ds-input { color: #fff; border-radius: 12px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .42); box-shadow: inset 0 2px 6px rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-gen-rack :is(input, select, textarea).ds-input:focus { outline: none; border-color: #f4f4f5; box-shadow: inset 0 2px 6px rgba(0, 0, 0, .55), 0 0 0 3px rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mu-gen-rack input[type="number"].ds-input { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 1.35rem; font-weight: 700; color: #f4f4f5; letter-spacing: .08em; text-shadow: 0 0 12px rgba(255, 255, 255, .25); border-radius: 10px; background: linear-gradient(180deg, rgba(0, 0, 0, .85), rgba(0, 0, 0, .6)); }
    html[data-ui="modern"] .mu-gen-rack option { color: #111; }
    html[data-ui="modern"] .mu-gen-rack select.mu-gen-has-seg { display: none; }

    {{-- Physical switches --}}
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none) { appearance: none; -webkit-appearance: none; position: relative; flex: none; width: 46px; height: 26px; margin: 0; border-radius: 99px; cursor: pointer; border: 1px solid rgba(255, 255, 255, .22) !important; background: linear-gradient(180deg, rgba(0, 0, 0, .7), rgba(255, 255, 255, .06)); box-shadow: inset 0 2px 5px rgba(0, 0, 0, .8); transition: background .25s, box-shadow .25s, border-color .25s; vertical-align: middle; }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none)::before { content: ""; position: absolute; top: 2px; left: 2px; width: 20px; height: 20px; border-radius: 50%; background: radial-gradient(circle at 35% 30%, #fff, #d4d4d8 60%, #a1a1aa); box-shadow: 0 2px 5px rgba(0, 0, 0, .6); transition: transform .28s cubic-bezier(.3, 1.5, .5, 1); }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none)::after { content: ""; position: absolute; right: 7px; top: 50%; width: 5px; height: 5px; margin-top: -2.5px; border-radius: 50%; background: rgba(255, 255, 255, .2); transition: background .25s, box-shadow .25s; }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none):checked { border-color: rgba(255, 255, 255, .7) !important; background: linear-gradient(180deg, rgba(82, 82, 91, .9), rgba(161, 161, 170, .45)); box-shadow: inset 0 2px 5px rgba(0, 0, 0, .5), 0 0 16px rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none):checked::before { transform: translateX(20px); }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none):checked::after { right: auto; left: 8px; background: #f4f4f5; box-shadow: 0 0 6px 1px rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-gen-rack input[type="checkbox"]:not(#mu-gen-none):focus-visible { outline: 2px solid #f4f4f5; outline-offset: 3px; }
    html[data-ui="modern"] .mu-gen-rack label:has(> input[type="checkbox"]) { display: flex; align-items: center; gap: 12px; padding: 9px 12px; border-radius: 14px; font-size: 13.5px; color: rgba(255, 255, 255, .88) !important; cursor: pointer; border: 1px solid rgba(255, 255, 255, .08); background: rgba(0, 0, 0, .22); transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .mu-gen-rack label:has(> input[type="checkbox"]):hover { background: rgba(255, 255, 255, .07); border-color: rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-gen-rack label:has(> input[type="checkbox"]:checked) { border-color: rgba(255, 255, 255, .28); }
    html[data-ui="modern"] .mu-gen-rack .flex.items-start.justify-between > label { flex: none; }

    {{-- Faders and detent selectors (built by the script below, no field names) --}}
    html[data-ui="modern"] .mu-gen-fader { display: block; width: 100%; height: 26px; margin: 8px 0 2px; padding: 0; background: transparent; cursor: pointer; appearance: none; -webkit-appearance: none; --f: 0%; }
    html[data-ui="modern"] .mu-gen-fader::-webkit-slider-runnable-track { height: 6px; border-radius: 4px; border: 1px solid rgba(255, 255, 255, .12); background: linear-gradient(90deg, #f4f4f5 var(--f), rgba(0, 0, 0, .55) var(--f)); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .7), 0 0 10px rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-gen-fader::-moz-range-track { height: 6px; border-radius: 4px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-gen-fader::-moz-range-progress { height: 6px; border-radius: 4px; background: #f4f4f5; }
    html[data-ui="modern"] .mu-gen-fader::-webkit-slider-thumb { -webkit-appearance: none; width: 16px; height: 26px; margin-top: -11px; border-radius: 4px; border: 1px solid rgba(255, 255, 255, .6); background: repeating-linear-gradient(0deg, transparent 0 11px, rgba(0, 0, 0, .55) 11px 13px), linear-gradient(90deg, #d4d4d8, #fff 45%, #a1a1aa); box-shadow: 0 3px 8px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-fader::-moz-range-thumb { width: 14px; height: 24px; border-radius: 4px; border: 1px solid rgba(255, 255, 255, .6); background: linear-gradient(90deg, #d4d4d8, #fff 45%, #a1a1aa); box-shadow: 0 3px 8px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-fader:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 4px; border-radius: 4px; }
    html[data-ui="modern"] .mu-gen-seg { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; padding: 4px; border-radius: 14px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(0, 0, 0, .4); box-shadow: inset 0 2px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-seg button { position: relative; flex: 1 1 auto; padding: 8px 14px 8px 28px; border-radius: 10px; font-size: 13px; text-align: left; color: rgba(255, 255, 255, .72); border: 1px solid transparent; background: transparent; cursor: pointer; transition: background .2s, color .2s, border-color .2s; }
    html[data-ui="modern"] .mu-gen-seg button::before { content: ""; position: absolute; left: 11px; top: 50%; width: 8px; height: 8px; margin-top: -4px; border-radius: 50%; background: rgba(255, 255, 255, .18); transition: background .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-gen-seg button:hover { background: rgba(255, 255, 255, .08); color: #fff; }
    html[data-ui="modern"] .mu-gen-seg button[aria-checked="true"] { color: #fff; background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-gen-seg button[aria-checked="true"]::before { background: #f4f4f5; box-shadow: 0 0 6px 1px rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-gen-seg button:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }

    {{-- Strip buttons --}}
    html[data-ui="modern"] .mu-gen-rack form .ds-btn { border-radius: 12px; color: #fff; font-weight: 600; border: 1px solid rgba(255, 255, 255, .26); border-top-color: rgba(255, 255, 255, .5); background: linear-gradient(180deg, rgba(255, 255, 255, .2), rgba(255, 255, 255, .06)); box-shadow: 0 4px 12px rgba(0, 0, 0, .3); transition: transform .2s, box-shadow .2s, background .2s; }
    html[data-ui="modern"] .mu-gen-rack form .ds-btn:hover { transform: translateY(-2px); background: linear-gradient(180deg, rgba(255, 255, 255, .3), rgba(255, 255, 255, .1)); }
    html[data-ui="modern"] .mu-gen-rack form.is-dirty .ds-btn[type="submit"] { border-color: rgba(251, 191, 36, .8); background: linear-gradient(180deg, #ffffff, #d4d4d8); color: #0b0b0f; box-shadow: 0 0 14px rgba(255, 255, 255, .22); }

    {{-- Emergency: hazard guard --}}
    html[data-ui="modern"] #settings-emergency { position: relative; margin-top: 22px; border-radius: 28px; overflow: hidden; border: 1px solid rgba(251, 113, 133, .55) !important; background: linear-gradient(160deg, rgba(40, 6, 12, calc(.55 + var(--mu-frost, 0) * .25)), rgba(8, 0, 2, calc(.6 + var(--mu-frost, 0) * .25))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 20px 50px rgba(0, 0, 0, .4), 0 0 40px rgba(251, 113, 133, .18); }
    html[data-ui="modern"] #settings-emergency::before { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 12px; background: repeating-linear-gradient(-45deg, #fbbf24 0 14px, #1a1204 14px 28px); opacity: .9; animation: mu-gen-hazard 1.4s linear infinite; background-size: 40px 40px; }
    html[data-ui="modern"] #settings-emergency > .ds-card__header { padding: 30px 40px 6px; border: 0; background: transparent; }
    html[data-ui="modern"] #settings-emergency .ds-card__title { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 15px; letter-spacing: .16em; text-transform: uppercase; color: #fff; }
    html[data-ui="modern"] #settings-emergency .ds-card__title svg { color: #fb7185; filter: drop-shadow(0 0 8px rgba(251, 113, 133, .95)); }
    html[data-ui="modern"] #settings-emergency .ds-card__desc { color: rgba(255, 255, 255, .78); text-shadow: 0 1px 6px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] #settings-emergency > .ds-card__body { padding: 16px 40px 28px; }
    html[data-ui="modern"] #settings-emergency > .ds-card__body > div { padding: 16px 20px; border-radius: 20px; border: 1px dashed rgba(251, 113, 133, .5); background: rgba(0, 0, 0, .35); }
    html[data-ui="modern"] #settings-emergency .ds-btn { padding: 12px 26px; border-radius: 14px; font-size: 14.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #fff; border: 1px solid rgba(255, 255, 255, .5); background: linear-gradient(180deg, #fb7185, #be123c); box-shadow: 0 6px 0 #7f1230, 0 12px 28px rgba(251, 113, 133, .3); transition: transform .12s, box-shadow .12s; }
    html[data-ui="modern"] #settings-emergency .ds-btn:hover { transform: translateY(2px); box-shadow: 0 4px 0 #7f1230, 0 10px 24px rgba(251, 113, 133, .3); }
    html[data-ui="modern"] #settings-emergency .ds-btn:active { transform: translateY(6px); box-shadow: 0 0 0 #7f1230, 0 4px 12px rgba(251, 113, 133, .3); }
    html[data-ui="modern"] #settings-emergency .ds-btn--secondary { background: linear-gradient(180deg, rgba(255, 255, 255, .7), rgba(82, 82, 91, .9)); box-shadow: 0 6px 0 #27272a, 0 12px 28px rgba(255, 255, 255, .12); }
    html[data-ui="modern"] #settings-emergency .ds-badge { font-weight: 700; }

    {{-- Unsaved bar --}}
    html[data-ui="modern"] .mu-gen-bar { position: fixed !important; left: 50%; bottom: 22px; z-index: 60; display: flex !important; align-items: center; flex-wrap: wrap; gap: 10px 14px; max-width: min(860px, calc(100vw - 32px)); padding: 11px 20px; border-radius: 99px; color: #fff; border: 1px solid rgba(255, 255, 255, .3); background: linear-gradient(160deg, rgba(30, 30, 33, .94), rgba(8, 8, 10, .96)); -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 18px 44px rgba(0, 0, 0, .5), 0 0 24px rgba(255, 255, 255, .12); opacity: 0; transform: translate(-50%, 30px) scale(.96); pointer-events: none; transition: opacity .3s, transform .4s cubic-bezier(.3, 1.4, .5, 1); animation: mu-gen-barglow 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-gen-bar.is-on { opacity: 1; transform: translate(-50%, 0); pointer-events: auto; }
    html[data-ui="modern"] .mu-gen-bar__lamp { width: 10px; height: 10px; border-radius: 50%; background: #fbbf24; box-shadow: 0 0 14px 3px rgba(251, 191, 36, .9); }
    html[data-ui="modern"] .mu-gen-bar__lead { font-size: 13px; font-weight: 700; letter-spacing: .04em; text-shadow: 0 1px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-gen-bar__count { display: inline-grid; place-items: center; min-width: 24px; height: 24px; padding: 0 7px; border-radius: 99px; font-size: 13px; color: #1a1204; background: #fbbf24; }
    html[data-ui="modern"] .mu-gen-bar__chips { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-gen-bar__chips button { padding: 4px 12px; border-radius: 99px; font-size: 12.5px; color: #fff; cursor: pointer; border: 1px solid rgba(251, 191, 36, .55); background: rgba(251, 191, 36, .16); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .mu-gen-bar__chips button:hover { background: rgba(251, 191, 36, .34); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-gen-bar__chips button:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }

    @keyframes mu-gen-rise { from { opacity: 0; transform: translateY(18px); } }
    @keyframes mu-gen-lit { from { opacity: 0; transform: scaleX(.3); } }
    @keyframes mu-gen-pulse { 50% { transform: scale(1.35); } }
    @keyframes mu-gen-blink { 50% { opacity: .35; } }
    @keyframes mu-gen-hazard { to { background-position: 40px 0; } }
    @keyframes mu-gen-barglow { 50% { box-shadow: 0 18px 44px rgba(0, 0, 0, .5), 0 0 50px rgba(255, 255, 255, .22); } }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-gen-bridge { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-gen-meters { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-gen-bridge { padding: 16px; }
        html[data-ui="modern"] .mu-gen-meters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__header, html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__body, html[data-ui="modern"] #settings-emergency > .ds-card__header, html[data-ui="modern"] #settings-emergency > .ds-card__body { padding-left: 22px; padding-right: 22px; }
        html[data-ui="modern"] .mu-gen-rack > .ds-card > .ds-card__header::after { left: 22px; right: 22px; }
        html[data-ui="modern"] .mu-gen-rack form { flex-basis: 100%; }
        html[data-ui="modern"] .mu-gen-bar { border-radius: 24px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-gen *, html[data-ui="modern"] [data-gen-desk] *, html[data-ui="modern"] .mu-gen-bar, html[data-ui="modern"] #settings-emergency::before { animation: none !important; transition: none !important; }
    }
</style>

<script>
    function muGenDesk() {
        var desk = document.querySelector('[data-gen-desk]');
        var bar = document.querySelector('[data-gen-bar]');
        if (!desk) { return; }
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        {{-- Faders: a range input without a name that mirrors every bounded number field. --}}
        desk.querySelectorAll('input[type="number"][min][max]').forEach(function (num) {
            var lo = parseFloat(num.min), hi = parseFloat(num.max);
            if (!(hi > lo)) { return; }
            var r = document.createElement('input');
            r.type = 'range'; r.min = lo; r.max = hi; r.step = num.step || 1; r.value = num.value || lo;
            r.className = 'mu-only mu-gen-fader';
            var lab = num.parentNode.querySelector('label');
            if (lab) { r.setAttribute('aria-label', lab.textContent.trim()); }
            function paint() { r.style.setProperty('--f', (Math.min(1, Math.max(0, (r.value - lo) / (hi - lo))) * 100).toFixed(1) + '%'); }
            r.addEventListener('input', function () { num.value = r.value; paint(); num.dispatchEvent(new Event('input', { bubbles: true })); });
            num.addEventListener('input', function () { if (num.value !== '') { r.value = num.value; paint(); } });
            num.insertAdjacentElement('afterend', r);
            paint();
        });

        {{-- Detent selectors: buttons that drive the real select. --}}
        desk.querySelectorAll('select').forEach(function (sel) {
            if (sel.options.length < 2 || sel.options.length > 4) { return; }
            var seg = document.createElement('div');
            seg.className = 'mu-only mu-gen-seg'; seg.setAttribute('role', 'radiogroup');
            var lab = sel.parentNode.querySelector('label');
            if (lab) { seg.setAttribute('aria-label', lab.textContent.trim()); }
            var buttons = [];
            Array.prototype.forEach.call(sel.options, function (o) {
                var b = document.createElement('button');
                b.type = 'button'; b.setAttribute('role', 'radio'); b.textContent = o.textContent.trim();
                b.addEventListener('click', function () { sel.value = o.value; sel.dispatchEvent(new Event('change', { bubbles: true })); sync(); });
                buttons.push([b, o]); seg.appendChild(b);
            });
            function sync() { buttons.forEach(function (p) { p[0].setAttribute('aria-checked', p[1].value === sel.value ? 'true' : 'false'); }); }
            sel.addEventListener('change', sync);
            sel.classList.add('mu-gen-has-seg');
            sel.insertAdjacentElement('beforebegin', seg);
            sync();
        });

        {{-- Unsaved changes: a strip lights up when its fields differ from what was loaded. --}}
        function snap(f) { var o = []; new FormData(f).forEach(function (v, k) { if (k !== '_token') { o.push(k + '=' + v); } }); return o.join('&'); }
        var strips = Array.prototype.slice.call(desk.querySelectorAll('form')).filter(function (f) { return !f.hasAttribute('data-gen-nodirty'); });
        strips.forEach(function (f) { f.setAttribute('data-gen-was', snap(f)); });
        function title(f) {
            var n = f.querySelector('.mu-gen-name') || (f.closest('.ds-card') || document).querySelector('.ds-card__title span');
            return n ? n.textContent.trim() : '';
        }
        function refresh() {
            var chips = bar ? bar.querySelector('[data-gen-chips]') : null, count = 0;
            if (chips) { chips.innerHTML = ''; }
            strips.forEach(function (f) {
                var dirty = snap(f) !== f.getAttribute('data-gen-was');
                f.classList.toggle('is-dirty', dirty);
                if (!dirty) { return; }
                count++;
                if (!chips) { return; }
                var li = document.createElement('li'), b = document.createElement('button');
                b.type = 'button'; b.textContent = title(f);
                b.addEventListener('click', function () {
                    f.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'center' });
                    var s = f.querySelector('button[type="submit"]'); if (s) { s.focus({ preventScroll: true }); }
                });
                li.appendChild(b); chips.appendChild(li);
            });
            if (bar) {
                bar.querySelector('[data-gen-count]').textContent = count;
                bar.classList.toggle('is-on', count > 0);
            }
        }
        strips.forEach(function (f) { f.addEventListener('input', refresh); f.addEventListener('change', refresh); });
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", muGenDesk); } else { muGenDesk(); }
</script>
