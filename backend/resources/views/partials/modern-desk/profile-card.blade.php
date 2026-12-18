{{--
    Modern view, Profile: a personal ID badge. A glass badge on a lanyard slot (photo, name, e-mail, bio, language and time zone, whether the second step is on)
    stays beside the forms while you scroll; its quick links jump to the preferences, the password and the two-factor card, or open the security keys page.
    The forms themselves are the classic cards of admin/profile.blade.php (same routes, fields, current-password and MFA flows); nothing secret is read here.
    Reads $user, $profileAvatarUrl, $mfaEnabled, $supportedLocales and $profilePref from that view. Modern view only (.mu-only).
--}}
<aside class="mu-only pf-badge" data-mu-desk="profile" aria-label="{{ __('ui.profile.title') }}">
    <span class="pf-badge__slot" aria-hidden="true"></span>
    <div class="pf-badge__photo">
        @if ($profileAvatarUrl !== '')
            <img src="{{ asset(ltrim($profileAvatarUrl, '/')) }}" alt="Avatar">
        @else
            <span translate="no">{{ strtoupper(mb_substr((string) ($user->name ?? 'U'), 0, 1)) }}</span>
        @endif
    </div>
    <h2 translate="no">{{ $user->name }}</h2>
    <p class="pf-badge__mail" translate="no">{{ $user->email }}</p>
    @if (trim((string) ($profilePref['bio'] ?? '')) !== '')<p class="pf-badge__bio" translate="no">{{ \Illuminate\Support\Str::limit((string) $profilePref['bio'], 160) }}</p>@endif
    <div class="pf-badge__chips">
        <span class="pf-chip" data-tone="{{ $mfaEnabled ? 'ok' : 'warn' }}" data-pf-mfa="{{ $mfaEnabled ? 'on' : 'off' }}"><i></i><span>{{ $mfaEnabled ? 'Two-factor on' : 'Two-factor off' }}</span></span>
        <span class="pf-chip"><x-icon name="globe" :size="13" /><span translate="no">{{ $supportedLocales[$profilePref['locale']] ?? $profilePref['locale'] }}</span></span>
        <span class="pf-chip"><x-icon name="clock" :size="13" /><span translate="no">{{ $profilePref['timezone'] }}</span></span>
    </div>
    <nav class="pf-jump" aria-label="{{ __('ui.profile.title') }}">
        <a href="#pf-preferences"><x-icon name="user-cog" :size="17" /><span>{{ __('ui.profile.preferences') }}</span><x-icon name="chevron-right" :size="15" /></a>
        <a href="#pf-password"><x-icon name="key-round" :size="17" /><span>Change password</span><x-icon name="chevron-right" :size="15" /></a>
        <a href="#pf-mfa"><x-icon name="shield-check" :size="17" /><span>Multi-Factor Authentication (TOTP)</span><x-icon name="chevron-right" :size="15" /></a>
        <a href="{{ route('admin.account.keys') }}"><x-icon name="fingerprint" :size="17" /><span>Security keys and passkeys</span><x-icon name="chevron-right" :size="15" /></a>
    </nav>
    @if ($user->created_at)<p class="pf-badge__since"><span>Member since</span> <span>{{ $user->created_at->format('Y-m-d') }}</span></p>@endif
    <span class="pf-badge__bars" aria-hidden="true"></span>
</aside>

<style>
    html[data-ui="modern"] [data-pf-classic] { display: none !important; }
    html[data-ui="modern"] [data-pf-stack] { display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 18px 22px; align-items: start; }
    html[data-ui="modern"] [data-pf-stack] > .ds-card { grid-column: 2; min-width: 0; scroll-margin-top: 72px; animation: pf-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-pf-stack] > .ds-card:nth-of-type(2) { animation-delay: .08s; }
    html[data-ui="modern"] [data-pf-stack] > .ds-card:nth-of-type(3) { animation-delay: .16s; }
    html[data-ui="modern"] #pf-password { scroll-margin-top: 72px; }
    html[data-ui="modern"] .mu-only.pf-badge { grid-column: 1; grid-row: 1 / span 6; position: sticky; top: 14px; display: grid !important; justify-items: center; gap: 8px; padding: 46px 24px 22px; text-align: center; border-radius: var(--lg-r-xl);
        background: var(--lg-sheen), var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-top-color: rgba(255, 255, 255, .5);
        box-shadow: var(--lg-edge), 0 30px 70px rgba(0, 0, 0, .4); color: var(--lg-text); font-family: var(--lg-font); animation: pf-drop .8s var(--lg-spring) backwards; transform-origin: top center; }
    html[data-ui="modern"] .pf-badge :is(h2, p) { margin: 0; }
    html[data-ui="modern"] .pf-badge__slot { position: absolute; top: 16px; left: 50%; width: 64px; height: 12px; margin-left: -32px; border-radius: 8px; background: rgba(0, 0, 0, .45); box-shadow: inset 0 1px 3px rgba(0, 0, 0, .6), 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .pf-badge__photo { display: grid; place-items: center; width: 112px; height: 112px; border-radius: 50%; overflow: hidden; margin-bottom: 6px; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: 0 0 0 6px rgba(255, 255, 255, .1), 0 16px 34px rgba(0, 0, 0, .35); font-size: 44px; font-weight: 700; letter-spacing: -.03em; }
    html[data-ui="modern"] .pf-badge__photo img { width: 100%; height: 100%; object-fit: cover; }
    html[data-ui="modern"] .pf-badge h2 { font-size: 26px; font-weight: 700; letter-spacing: -.035em; line-height: 1.1; overflow-wrap: anywhere; }
    html[data-ui="modern"] .pf-badge__mail { font-size: 14px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .pf-badge__bio { font-size: 13.5px; color: var(--lg-text-2); max-width: 28ch; }
    html[data-ui="modern"] .pf-badge__chips { display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; margin: 6px 0 4px; }
    html[data-ui="modern"] .pf-chip { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px; background: var(--lg-control); font-size: 12px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .pf-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .pf-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .pf-chip[data-tone="warn"] i { background: var(--lg-warn); animation: pf-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"] .pf-jump { display: grid; width: 100%; margin-top: 8px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); overflow: hidden; text-align: left; }
    html[data-ui="modern"] .pf-jump a { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 12px 14px; color: var(--lg-text); font-size: 14px; font-weight: 550; text-decoration: none; transition: background .2s ease, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .pf-jump a + a { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .pf-jump a:hover { background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .pf-jump a:active { transform: scale(.98); }
    html[data-ui="modern"] .pf-jump a:focus-visible { outline: 2px solid #fff; outline-offset: -3px; }
    html[data-ui="modern"] .pf-jump a > .ds-icon:last-child { color: var(--lg-text-3); }
    html[data-ui="modern"] .pf-badge__since { margin-top: 8px; font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .pf-badge__bars { width: 100%; height: 26px; margin-top: 4px; opacity: .5; background: repeating-linear-gradient(90deg, #f5f5f7 0 2px, transparent 2px 5px, #f5f5f7 5px 6px, transparent 6px 11px, #f5f5f7 11px 14px, transparent 14px 17px); -webkit-mask: linear-gradient(90deg, transparent, #000 15%, #000 85%, transparent); mask: linear-gradient(90deg, transparent, #000 15%, #000 85%, transparent); }
    @keyframes pf-rise { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }
    @keyframes pf-drop { from { opacity: 0; transform: translateY(-28px) rotate(-2.5deg); } to { opacity: 1; transform: none; } }
    @keyframes pf-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .4; } }
    @media (max-width: 980px) {
        html[data-ui="modern"] [data-pf-stack] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] [data-pf-stack] > .ds-card, html[data-ui="modern"] .mu-only.pf-badge { grid-column: 1; }
        html[data-ui="modern"] .mu-only.pf-badge { grid-row: auto; position: static; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is([data-pf-stack] > .ds-card, .mu-only.pf-badge, .pf-chip i) { animation: none !important; }
        html[data-ui="modern"] .pf-jump a { transition: none; }
    }
</style>
