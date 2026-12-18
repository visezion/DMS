{{--
    Modern view, Settings > Organization: "The organization passport". The organization's identity is a glossy passport data page with a
    hologram that shimmers and tilts with the pointer; it updates live as you type in the form beside it. The two cards of the classic form
    become the passport pages (ruled entry lines, page numbers, a seal-style Save button). The form itself is the classic one, restyled: same
    fields, errors, old() values, route and permission gate. Included by admin/settings-organization.blade.php inside [data-org-stage], so it
    reads that view's $values, $timezones, $locales, $canSave and $presets. Shown only in the modern view (.mu-only); there it hides the
    classic summary strip (data-org-classic).
--}}
@php
    $muName = trim((string) ($values['org_name'] ?? ''));
    $muZone = trim((string) ($values['org_timezone'] ?? ''));
    $muLocale = trim((string) ($values['org_locale'] ?? ''));
    $muLocaleLabel = $muLocale !== '' ? (string) ($locales[$muLocale] ?? $muLocale) : '';
    $muSupport = trim((string) ($values['org_support_contact'] ?? ''));
    $muMrz = fn (string $s, int $n): string => str_pad(substr(preg_replace('/[^A-Z0-9]+/', '<', strtoupper(\Illuminate\Support\Str::ascii($s))) ?? '', 0, $n), $n, '<');
    $muParts = preg_split('/\s+/', $muName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $muInitials = mb_strtoupper(mb_substr($muParts[0] ?? '', 0, 1).(count($muParts) > 1 ? mb_substr($muParts[1], 0, 1) : ''));
    $muStamps = [];
    foreach ($presets as $muField => $muPresetLabel) {
        if (trim((string) ($values[$muField] ?? '')) !== '') {
            $muStamps[] = ['field' => $muField, 'label' => $muPresetLabel, 'value' => trim((string) $values[$muField])];
        }
    }
@endphp

<aside class="mu-only mu-org-card" data-org-card aria-label="Organization passport">
    <div class="mu-org-card__tilt" data-org-tilt>
        <div class="mu-org-holo" aria-hidden="true"></div>
        <div class="mu-org-guilloche" aria-hidden="true"></div>
        <header class="mu-org-card__top">
            <span class="mu-org-card__emblem"><x-icon name="building-2" :size="18" /></span>
            <span class="mu-org-card__kicker">Your organization</span>
        </header>
        <div class="mu-org-card__main">
            <div class="mu-org-seal" aria-hidden="true">
                <span class="mu-org-seal__ico" data-org-ico @if ($muInitials !== '') hidden @endif><x-icon name="building-2" :size="30" /></span>
                <span class="mu-org-seal__ini" data-org-ini translate="no" @if ($muInitials === '') hidden @endif>{{ $muInitials }}</span>
            </div>
            <h2 class="mu-org-card__name" data-org-live="org_name">
                <span data-org-v translate="no" @if ($muName === '') hidden @endif>{{ $muName }}</span>
                <span data-org-e class="is-empty" @if ($muName !== '') hidden @endif>Organization name not set</span>
            </h2>
        </div>
        <dl class="mu-org-card__facts">
            <div>
                <dt>Time zone</dt>
                <dd data-org-live="org_timezone"><span data-org-v translate="no" @if ($muZone === '') hidden @endif>{{ $muZone }}</span><span data-org-e class="is-empty" @if ($muZone !== '') hidden @endif>Not set (server default)</span></dd>
            </div>
            <div>
                <dt>Default language</dt>
                <dd data-org-live="org_locale"><span data-org-v translate="no" @if ($muLocaleLabel === '') hidden @endif>{{ $muLocaleLabel }}</span><span data-org-e class="is-empty" @if ($muLocaleLabel !== '') hidden @endif>Not set (server default)</span></dd>
            </div>
            <div>
                <dt>Support contact</dt>
                <dd data-org-live="org_support_contact"><span data-org-v translate="no" @if ($muSupport === '') hidden @endif>{{ $muSupport }}</span><span data-org-e class="is-empty" @if ($muSupport !== '') hidden @endif>No support contact yet</span></dd>
            </div>
        </dl>
        @if (count($muStamps) > 0)
            <ul class="mu-org-stamps">
                @foreach ($muStamps as $st)
                    <li data-org-stamp="{{ $st['field'] }}"><span>{{ $st['label'] }}</span><strong translate="no">{{ $st['value'] }}</strong></li>
                @endforeach
            </ul>
        @endif
        <div class="mu-org-mrz" aria-hidden="true" translate="no">
            <span data-org-mrz1>{{ 'P<ORG<<'.$muMrz($muName, 21) }}</span>
            <span data-org-mrz2>{{ $muMrz($muZone, 20).'<<'.$muMrz($muLocale, 8) }}</span>
        </div>
    </div>
    @if ($canSave)
        <p class="mu-org-card__hint">Every change you type shows on the card at once.</p>
    @endif
</aside>

<style>
    html[data-ui="modern"] [data-org-classic] { display: none !important; }
    html[data-ui="modern"] [data-org-stage] { display: grid; grid-template-columns: minmax(300px, 400px) minmax(0, 1fr); gap: 28px; align-items: start; margin-top: 20px; }

    {{-- The data page --}}
    html[data-ui="modern"] .mu-org-card { position: sticky; top: 70px; display: grid; gap: 12px; perspective: 1100px; animation: mu-org-rise .7s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-org-card__tilt { position: relative; overflow: hidden; display: grid; gap: 18px; padding: 22px 24px 20px; border-radius: 26px; color: #fff; text-shadow: 0 1px 8px rgba(0, 0, 0, .55); border: 1px solid rgba(255, 255, 255, .55); background: linear-gradient(155deg, rgba(24, 24, 27, calc(.78 + var(--mu-frost, 0) * .15)), rgba(8, 8, 10, calc(.86 + var(--mu-frost, 0) * .1))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 28px 60px rgba(0, 0, 0, .5), 0 0 0 5px rgba(255, 255, 255, .08), inset 0 1px 0 rgba(255, 255, 255, .3), inset 0 0 0 7px rgba(8, 8, 10, .4), inset 0 0 0 8px rgba(255, 255, 255, .25); transform: rotateX(var(--org-rx, 0deg)) rotateY(var(--org-ry, 0deg)); transition: transform .25s ease-out; transform-style: preserve-3d; }
    html[data-ui="modern"] .mu-org-card__tilt > * { position: relative; z-index: 2; }
    html[data-ui="modern"] .mu-org-guilloche { position: absolute !important; inset: 0; z-index: 0 !important; pointer-events: none; opacity: .5; background: repeating-radial-gradient(circle at 100% 0%, transparent 0 9px, rgba(255, 255, 255, .13) 9px 10px), repeating-radial-gradient(circle at 0% 100%, transparent 0 11px, rgba(255, 255, 255, .1) 11px 12px); -webkit-mask-image: linear-gradient(160deg, #000, transparent 75%); mask-image: linear-gradient(160deg, #000, transparent 75%); }
    html[data-ui="modern"] .mu-org-holo { position: absolute !important; inset: 0; z-index: 3 !important; pointer-events: none; mix-blend-mode: screen; opacity: .6; background: linear-gradient(115deg, transparent 20%, rgba(255, 255, 255, .28) 32%, rgba(161, 161, 170, .3) 40%, rgba(255, 255, 255, .2) 48%, rgba(212, 212, 216, .28) 56%, rgba(255, 255, 255, .22) 66%, transparent 80%); background-size: 250% 250%; background-position: var(--org-hx, 0%) var(--org-hy, 0%); animation: mu-org-shimmer 7s ease-in-out infinite alternate; }
    html[data-ui="modern"] .mu-org-card__top { display: flex; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-org-card__emblem { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; color: #d4d4d8; border: 1px solid rgba(255, 255, 255, .6); background: rgba(255, 255, 255, .1); box-shadow: 0 0 14px rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-org-card__kicker { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 11.5px; letter-spacing: .22em; text-transform: uppercase; color: #d4d4d8; }
    html[data-ui="modern"] .mu-org-card__main { display: grid; gap: 14px; justify-items: start; }
    html[data-ui="modern"] .mu-org-seal { display: grid; place-items: center; width: 92px; height: 92px; border-radius: 50%; color: #d4d4d8; border: 2px solid rgba(255, 255, 255, .7); background: radial-gradient(circle at 35% 30%, rgba(255, 255, 255, .2), rgba(255, 255, 255, .06) 60%), rgba(0, 0, 0, .25); box-shadow: 0 0 0 5px rgba(255, 255, 255, .1), inset 0 0 18px rgba(255, 255, 255, .2), 0 10px 24px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .mu-org-seal [hidden] { display: none; }
    html[data-ui="modern"] .mu-org-seal__ini { font-size: 2rem; font-weight: 800; letter-spacing: .04em; color: #fff; text-shadow: 0 0 16px rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-org-card__name { margin: 0; font-size: 1.75rem; font-weight: 800; line-height: 1.15; letter-spacing: -.01em; overflow-wrap: anywhere; color: #fff; }
    html[data-ui="modern"] .mu-org-card__name [hidden], html[data-ui="modern"] .mu-org-card__facts [hidden] { display: none; }
    html[data-ui="modern"] .mu-org-card .is-empty { font-weight: 500; font-style: italic; color: rgba(255, 255, 255, .55); font-size: .62em; }
    html[data-ui="modern"] .mu-org-card__facts { margin: 0; display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-org-card__facts > div { display: grid; gap: 1px; padding-bottom: 8px; border-bottom: 1px dashed rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-org-card__facts dt { font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-org-card__facts dd { margin: 0; font-size: 14.5px; font-weight: 600; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-org-card__facts .is-empty { font-size: 13px; font-weight: 500; }
    html[data-ui="modern"] .mu-org-stamps { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-org-stamps li { display: grid; gap: 0; padding: 4px 10px; border-radius: 8px; border: 1.5px solid rgba(255, 255, 255, .5); color: #d4d4d8; transform: rotate(-2deg); background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-org-stamps li:nth-child(even) { transform: rotate(1.8deg); border-color: rgba(255, 255, 255, .4); color: #a1a1aa; background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .mu-org-stamps li[hidden] { display: none; }
    html[data-ui="modern"] .mu-org-stamps span { font-size: 9.5px; letter-spacing: .1em; text-transform: uppercase; opacity: .85; }
    html[data-ui="modern"] .mu-org-stamps strong { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 12.5px; }
    html[data-ui="modern"] .mu-org-mrz { display: grid; gap: 2px; padding-top: 12px; font-family: var(--mu-mono, ui-monospace, monospace); font-size: clamp(9px, 2.1vw, 12px); letter-spacing: .14em; line-height: 1.3; color: rgba(255, 255, 255, .55); white-space: nowrap; overflow: hidden; border-top: 1px solid rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-org-card__hint { margin: 0; text-align: center; font-size: 12.5px; color: rgba(255, 255, 255, .75); text-shadow: 0 1px 6px rgba(0, 0, 0, .7); }

    {{-- The pages --}}
    html[data-ui="modern"] .mu-org-form { counter-reset: orgp; display: grid; gap: 22px; }
    html[data-ui="modern"] .mu-org-form > .mu-org-page { position: relative; counter-increment: orgp; border-radius: 22px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .3); border-top-color: rgba(255, 255, 255, .55); background: radial-gradient(circle at 110% -10%, rgba(255, 255, 255, .14), transparent 45%), linear-gradient(160deg, rgba(255, 255, 255, calc(.1 + var(--mu-frost, 0) * .04)), rgba(8, 8, 12, calc(.5 + var(--mu-frost, 0) * .3))); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); box-shadow: 0 20px 48px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .2), inset 0 0 0 6px rgba(8, 8, 12, .18), inset 0 0 0 7px rgba(255, 255, 255, .16); animation: mu-org-rise .7s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.12s + var(--p, 0) * .12s); }
    html[data-ui="modern"] .mu-org-form > .mu-org-page:nth-of-type(2) { --p: 1; }
    html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__header { position: relative; padding: 24px 90px 12px 34px; border: 0; background: transparent; }
    html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__header::after { content: counter(orgp, decimal-leading-zero); position: absolute; right: 26px; top: 14px; font-family: var(--mu-mono, ui-monospace, monospace); font-size: 3.2rem; font-weight: 800; line-height: 1; color: transparent; -webkit-text-stroke: 1px rgba(255, 255, 255, .55); opacity: .8; }
    html[data-ui="modern"] .mu-org-form .ds-card__title { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 14px; letter-spacing: .18em; text-transform: uppercase; color: #fff; text-shadow: 0 1px 8px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-org-form .ds-card__title svg { color: #d4d4d8; filter: drop-shadow(0 0 6px rgba(255, 255, 255, .8)); }
    html[data-ui="modern"] .mu-org-form .ds-card__desc { color: rgba(255, 255, 255, .72); text-shadow: 0 1px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__body { padding: 14px 34px 30px; }

    html[data-ui="modern"] .mu-org-form .ds-label { font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: rgba(255, 255, 255, .95); }
    html[data-ui="modern"] .mu-org-form :is(input, select).ds-input { height: auto; padding: 8px 2px 9px; font-size: 1.08rem; color: #fff; border: 0 !important; border-bottom: 1.5px dashed rgba(255, 255, 255, .3) !important; border-radius: 0 !important; background: transparent !important; box-shadow: none; transition: border-color .25s, box-shadow .25s; }
    html[data-ui="modern"] .mu-org-form :is(input, select).ds-input:hover { border-bottom-color: rgba(255, 255, 255, .8) !important; }
    html[data-ui="modern"] .mu-org-form :is(input, select).ds-input:focus { outline: none; border-bottom: 1.5px solid #f4f4f5 !important; box-shadow: 0 8px 14px -8px rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-org-form :is(input, select).ds-input.is-invalid { border-bottom: 1.5px solid #fb7185 !important; box-shadow: 0 8px 14px -8px rgba(251, 113, 133, .8); }
    html[data-ui="modern"] .mu-org-form :is(input, select).ds-input:disabled { opacity: .7; cursor: not-allowed; border-bottom-style: dotted !important; }
    html[data-ui="modern"] .mu-org-form input.ds-input::placeholder { color: rgba(255, 255, 255, .35); font-style: italic; }
    html[data-ui="modern"] .mu-org-form option { color: #111; }
    html[data-ui="modern"] .mu-org-form .ds-help { color: rgba(255, 255, 255, .62); font-size: 12px; line-height: 1.45; text-shadow: 0 1px 6px rgba(0, 0, 0, .6); }
    html[data-ui="modern"] .mu-org-form .ds-field-error, html[data-ui="modern"] .mu-org-form [role="alert"] { color: #fecaca; font-weight: 600; }

    {{-- Save: a seal --}}
    html[data-ui="modern"] .mu-org-form > div:last-child:has(> .ds-btn--primary) { display: flex; justify-content: flex-end; }
    html[data-ui="modern"] .mu-org-form .ds-btn.ds-btn--primary { padding: 13px 34px; border-radius: 99px; font-size: 15px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #0b0b0f !important; border: 1px solid rgba(255, 255, 255, .6); background: linear-gradient(180deg, #ffffff, #d4d4d8) !important; box-shadow: 0 6px 0 #52525b, 0 14px 30px rgba(255, 255, 255, .3), inset 0 1px 0 rgba(255, 255, 255, .7); text-shadow: none; transition: transform .12s, box-shadow .12s; }
    html[data-ui="modern"] .mu-org-form .ds-btn.ds-btn--primary:hover { transform: translateY(2px); box-shadow: 0 4px 0 #52525b, 0 10px 24px rgba(255, 255, 255, .3), inset 0 1px 0 rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-org-form .ds-btn.ds-btn--primary:active { transform: translateY(6px) scale(.97); box-shadow: 0 0 0 #52525b, 0 4px 12px rgba(255, 255, 255, .3); }

    @keyframes mu-org-rise { from { opacity: 0; transform: translateY(20px); } }
    @keyframes mu-org-shimmer { to { background-position: 100% 100%; } }

    @media (max-width: 1000px) {
        html[data-ui="modern"] [data-org-stage] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-org-card { position: static; max-width: 460px; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__header { padding: 20px 64px 10px 20px; }
        html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__header::after { right: 16px; font-size: 2.2rem; }
        html[data-ui="modern"] .mu-org-form > .mu-org-page > .ds-card__body { padding: 12px 20px 24px; }
        html[data-ui="modern"] .mu-org-form .ds-btn--primary { width: 100%; justify-content: center; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-org-card, html[data-ui="modern"] .mu-org-card *, html[data-ui="modern"] .mu-org-form > .mu-org-page { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-org-card__tilt { transform: none !important; }
    }
</style>

<script>
    function muOrgPassport() {
        var card = document.querySelector('[data-org-card]');
        if (!card) { return; }
        var tilt = card.querySelector('[data-org-tilt]');
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        {{-- The hologram and the tilt follow the pointer. --}}
        if (!still && tilt) {
            card.addEventListener('pointermove', function (e) {
                var r = card.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
                tilt.style.setProperty('--org-ry', ((x - .5) * 14).toFixed(2) + 'deg');
                tilt.style.setProperty('--org-rx', ((.5 - y) * 12).toFixed(2) + 'deg');
                tilt.style.setProperty('--org-hx', (x * 100).toFixed(1) + '%');
                tilt.style.setProperty('--org-hy', (y * 100).toFixed(1) + '%');
            });
            card.addEventListener('pointerleave', function () {
                ['--org-ry', '--org-rx', '--org-hx', '--org-hy'].forEach(function (k) { tilt.style.removeProperty(k); });
            });
        }

        {{-- The card follows what is typed in the form. --}}
        function mrz(s, n) {
            s = String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ı/g, 'i').toUpperCase().replace(/[^A-Z0-9]+/g, '<').slice(0, n);
            while (s.length < n) { s += '<'; }
            return s;
        }
        var live = {};
        card.querySelectorAll('[data-org-live]').forEach(function (el) { live[el.getAttribute('data-org-live')] = el; });
        function show(el, text) {
            var v = el.querySelector('[data-org-v]'), e = el.querySelector('[data-org-e]');
            text = (text || '').trim();
            v.textContent = text; v.hidden = text === ''; e.hidden = text !== '';
        }
        function read(id) {
            var f = document.getElementById(id);
            if (!f) { return null; }
            return f.tagName === 'SELECT' ? { value: f.value, text: f.value === '' ? '' : f.options[f.selectedIndex].textContent } : { value: f.value, text: f.value };
        }
        function update() {
            var n = read('org_name'), z = read('org_timezone'), l = read('org_locale'), c = read('org_support_contact');
            if (n) {
                show(live.org_name, n.text);
                var parts = n.text.trim().split(/\s+/).filter(Boolean), ini = ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[1].charAt(0) : '')).toUpperCase();
                var ii = card.querySelector('[data-org-ini]'), ic = card.querySelector('[data-org-ico]');
                ii.textContent = ini; ii.hidden = ini === ''; ic.hidden = ini !== '';
                card.querySelector('[data-org-mrz1]').textContent = 'P<ORG<<' + mrz(n.text, 21);
            }
            if (z) { show(live.org_timezone, z.text); }
            if (l) { show(live.org_locale, l.text); }
            if (c) { show(live.org_support_contact, c.text); }
            if (z && l) { card.querySelector('[data-org-mrz2]').textContent = mrz(z.text, 20) + '<<' + mrz(l.value, 8); }
            card.querySelectorAll('[data-org-stamp]').forEach(function (li) {
                var f = document.getElementById(li.getAttribute('data-org-stamp'));
                if (f) { li.querySelector('strong').textContent = f.value.trim(); li.hidden = f.value.trim() === ''; }
            });
        }
        var form = document.querySelector('[data-org-stage] form');
        if (form) { form.addEventListener('input', update); form.addEventListener('change', update); }
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", muOrgPassport); } else { muOrgPassport(); }
</script>
