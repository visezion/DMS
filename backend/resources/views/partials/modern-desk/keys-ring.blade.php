{{--
    Modern view, My security keys: a keychain. The hero is a key ring with one tag per registered key (up to six drawn, a number for the rest) and says
    plainly whether the sign-in is protected; each registered key below is a key-shaped row with its own password-confirmed Remove form; the add form is a
    "new key" tag with a dashed edge; the recovery codes are a backup card. All forms, routes and the WebAuthn script are the classic ones.
    Included by admin/directory/security-keys.blade.php; reads $keys and $recoveryLeft. No secrets are shown here. Modern view only (.mu-only).
--}}
@php $kcCount = $keys->count(); @endphp
<section class="mu-only kc-ring" data-mu-desk="security-keys" aria-label="Security keys and passkeys">
    <div class="kc-ring__art" aria-hidden="true">
        <span class="kc-ring__loop"></span>
        @foreach ($keys->take(6) as $k)
            <span class="kc-tag" style="--n: {{ $loop->index }}"><i></i></span>
        @endforeach
        @if ($kcCount === 0)<span class="kc-tag kc-tag--empty" style="--n: 0"><i></i></span>@endif
    </div>
    <div class="kc-ring__text">
        <p class="kc-eyebrow"><x-icon name="fingerprint" :size="14" /> <span>Security keys and passkeys</span></p>
        <h2>{{ $kcCount > 0 ? 'A key or passkey protects your sign-in.' : 'Add a key or passkey to protect your sign-in.' }}</h2>
        <p>Hardware keys and passkeys</p>
        <div class="kc-ring__chips">
            <span class="kc-chip" data-tone="{{ $kcCount > 0 ? 'ok' : 'warn' }}"><i></i><span>Registered keys</span> <b data-kc-count>{{ $kcCount }}</b></span>
            <span class="kc-chip" data-tone="{{ $recoveryLeft > 0 ? 'ok' : 'warn' }}"><i></i><span>Unused recovery codes</span> <b>{{ $recoveryLeft }}</b></span>
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-kc-classic] { display: none !important; }
    html[data-ui="modern"] [data-kc-stack] { display: grid; gap: 16px; max-width: 860px; margin-inline: auto; width: 100%; }
    html[data-ui="modern"] .mu-only.kc-ring { display: flex !important; align-items: center; gap: 30px; padding: 26px 30px; border-radius: var(--lg-r-xl); color: var(--lg-text); font-family: var(--lg-font);
        background: var(--lg-sheen), var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-top-color: rgba(255, 255, 255, .5); box-shadow: var(--lg-edge), var(--lg-shadow); animation: kc-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .kc-ring :is(h2, p) { margin: 0; }
    html[data-ui="modern"] .kc-ring__art { position: relative; flex: none; width: 150px; height: 170px; }
    html[data-ui="modern"] .kc-ring__loop { position: absolute; left: 50%; top: 0; width: 78px; height: 78px; margin-left: -39px; border-radius: 50%; border: 7px solid rgba(255, 255, 255, .75); box-shadow: 0 6px 18px rgba(0, 0, 0, .35), inset 0 0 0 1px rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .kc-tag { position: absolute; left: 50%; top: 60px; width: 30px; height: 84px; margin-left: -15px; border-radius: 14px 14px 10px 10px; transform-origin: 50% -22px; transform: rotate(calc((var(--n) - 2.5) * 15deg));
        background: linear-gradient(160deg, rgba(255, 255, 255, .5), rgba(255, 255, 255, .16)); border: 1px solid rgba(255, 255, 255, .55); box-shadow: 0 10px 22px rgba(0, 0, 0, .3); animation: kc-swing 1s var(--lg-spring) backwards; animation-delay: calc(var(--n) * 90ms + .2s); }
    html[data-ui="modern"] .kc-tag i { position: absolute; left: 50%; top: 8px; width: 9px; height: 9px; margin-left: -4.5px; border-radius: 50%; background: rgba(0, 0, 0, .45); box-shadow: inset 0 1px 2px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .kc-tag--empty { background: transparent; border: 2px dashed rgba(255, 255, 255, .45); box-shadow: none; transform: none; }
    html[data-ui="modern"] .kc-ring__text { min-width: 0; display: grid; gap: 8px; }
    html[data-ui="modern"] .kc-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .kc-ring h2 { font-size: clamp(1.5rem, 1.1rem + 1.4vw, 2.1rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.1; }
    html[data-ui="modern"] .kc-ring__text > p:not(.kc-eyebrow) { color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"] .kc-ring__chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; }
    html[data-ui="modern"] .kc-chip { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 999px; background: var(--lg-control); font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .kc-chip b { color: var(--lg-text); font-size: 15px; }
    html[data-ui="modern"] .kc-chip i { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .kc-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .kc-chip[data-tone="warn"] i { background: var(--lg-warn); animation: kc-pulse 1.8s ease-in-out infinite; }

    html[data-ui="modern"] [data-kc-stack] > .ds-card { animation: kc-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-kc-stack] > [data-kc-add] { border-style: dashed !important; border-color: rgba(255, 255, 255, .4) !important; }
    html[data-ui="modern"] [data-key-row] { align-items: center; gap: 14px; border-bottom: 0 !important; box-shadow: inset 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] [data-key-row]:last-child { box-shadow: none; }
    html[data-ui="modern"] [data-key-row] > .kc-key + span { flex: 1 1 220px; }
    html[data-ui="modern"] .mu-only.kc-key { position: relative; flex: none; display: block !important; width: 70px; height: 30px; }
    html[data-ui="modern"] .kc-key::before { content: ""; position: absolute; left: 0; top: 3px; width: 24px; height: 24px; border-radius: 50%; background: rgba(255, 255, 255, .85); box-shadow: 0 2px 8px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .kc-key i { position: absolute; left: 8px; top: 11px; width: 8px; height: 8px; border-radius: 50%; background: rgba(0, 0, 0, .55); z-index: 1; }
    html[data-ui="modern"] .kc-key::after { content: ""; position: absolute; left: 22px; top: 12px; width: 44px; height: 6px; border-radius: 3px; background: rgba(255, 255, 255, .75); box-shadow: 30px 6px 0 -1px rgba(255, 255, 255, .75), 38px 6px 0 -1px rgba(255, 255, 255, .75); }
    @keyframes kc-rise { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    @keyframes kc-swing { from { opacity: 0; transform: rotate(0deg) translateY(-10px); } to { opacity: 1; } }
    @keyframes kc-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .4; } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-only.kc-ring { flex-direction: column; text-align: center; padding: 22px 18px; }
        html[data-ui="modern"] .kc-ring__chips { justify-content: center; }
        html[data-ui="modern"] [data-key-row] > .kc-key { display: none !important; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.mu-only.kc-ring, .kc-tag, .kc-chip i, [data-kc-stack] > .ds-card) { animation: none !important; }
    }
</style>
