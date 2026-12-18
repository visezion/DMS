{{--
    Modern view, Settings > Branding: "The design studio". A live stage that sits INSIDE the one classic form (it holds no fields of its own): a miniature
    desktop (wallpaper, dock, a glass window with the brand) and a miniature sign-in screen, redrawn on every keystroke or pick in the real fields
    (project_name, project_tagline, logo, favicon, the four colors, border_radius_px, wallpaper, wallpaper_file, dock_mode, menu_mode). The dock and
    submenu mini desktops animate the way the chosen mode behaves. Included by admin/settings-branding.blade.php, so it reads that view's $branding,
    $wallChoice, $wallPicture, $dockNow and $menuNow. Nothing is posted from here: the form, its CSRF token, validation messages and old() values stay
    in the classic markup, which is only restyled and regrouped by the CSS below. Shown only in the modern view (.mu-only).
--}}
@php
    $bsHex = fn ($v, string $fallback): string => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtoupper($v) : $fallback;
    $bsPrimary = $bsHex(old('primary_color', $branding['primary_color'] ?? null), '#0EA5E9');
    $bsAccent = $bsHex(old('accent_color', $branding['accent_color'] ?? null), '#F97316');
    $bsBg = $bsHex(old('background_color', $branding['background_color'] ?? null), '#F1F5F9');
    $bsTint = $bsHex(old('sidebar_tint', $branding['sidebar_tint'] ?? null), '#FFFFFF');
    $bsRadius = max(0, min(32, (int) old('border_radius_px', $branding['border_radius_px'] ?? 12)));
    $bsName = trim((string) old('project_name', $branding['project_name'] ?? '')) ?: 'DMS';
    $bsTagline = (string) old('project_tagline', $branding['project_tagline'] ?? '');
    $bsLogo = is_string($branding['logo_url'] ?? null) ? $branding['logo_url'] : '';
    $bsFav = is_string($branding['favicon_url'] ?? null) ? $branding['favicon_url'] : '';
    $bsPic = $wallPicture !== '' ? $wallPicture : '';
    $bsDock = [['layout-grid', 'Overview'], ['monitor', 'Devices'], ['package', 'Apps'], ['settings', 'Settings']];
    $bsSub = ['Overview', 'Devices', 'Apps', 'Settings'];
    $bsPalette = [['primary_color', 'Primary Color', $bsPrimary], ['accent_color', 'Accent Color', $bsAccent], ['background_color', 'Background Color', $bsBg], ['sidebar_tint', 'Sidebar Tint', $bsTint]];
@endphp

<section class="mu-only mu-desk-branding" data-mu-desk="branding" aria-label="Design studio" data-wall="{{ $wallChoice }}" data-dock="{{ $dockNow }}" data-menu="{{ $menuNow }}"
    data-logo="{{ $bsLogo !== '' ? '1' : '0' }}" style="--bs-primary: {{ $bsPrimary }}; --bs-accent: {{ $bsAccent }}; --bs-bg: {{ $bsBg }}; --bs-tint: {{ $bsTint }}; --bs-r: {{ $bsRadius }}; --bs-on: #fff;@if ($bsPic !== '') --bs-pic: url('{{ $bsPic }}');@endif">
    <div class="bs-stage">
        <header class="bs-head mu-bs-head">
            <div class="bs-head__text">
                <h2 class="bs-title"><x-icon name="palette" :size="18" /> <span>Design studio</span></h2>
                <p class="bs-sub-title">Your brand, live. Change anything on the right and watch it here.</p>
            </div>
            <a class="bs-back" href="{{ route('admin.settings') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Settings</span></a>
        </header>

        <div class="bs-tabrow" aria-hidden="true">
            <span class="bs-tab">
                <span class="bs-fav"><img data-bs-fav alt="" @if ($bsFav !== '') src="{{ $bsFav }}" @else hidden @endif><b data-bs-fav-mark @if ($bsFav !== '') hidden @endif>{{ mb_strtoupper(mb_substr($bsName, 0, 1)) }}</b></span>
                <span class="bs-tab__name" translate="no" data-bs-name>{{ $bsName }}</span>
            </span>
            <span class="bs-switch" role="group" aria-label="Preview">
                <button type="button" class="bs-sw is-on" data-bs-scene="desk" aria-pressed="true">Desktop</button>
                <button type="button" class="bs-sw" data-bs-scene="lock" aria-pressed="false">Sign-in screen</button>
            </span>
        </div>

        <figure class="bs-scene bs-scene--desk" aria-hidden="true">
            <div class="bs-desk" data-bs-desk>
                <div class="bs-wall"></div>
                <div class="bs-clock">09:41</div>
                <div class="bs-dock" data-bs-dock>
                    @foreach ($bsDock as [$bsIcon, $bsLabel])
                        <span class="bs-dk"><i><x-icon :name="$bsIcon" :size="13" /></i><em>{{ $bsLabel }}</em>@if ($loop->index === 1)<u class="bs-tip">{{ $bsLabel }}</u>@endif</span>
                    @endforeach
                </div>
                <div class="bs-win">
                    <div class="bs-win__bar"><span class="bs-dots"><i></i><i></i><i></i></span><span class="bs-win__title">Overview</span></div>
                    <div class="bs-win__body">
                        <div class="bs-subnav" data-bs-subnav>
                            @foreach ($bsSub as $bsItem)
                                <span class="bs-sn @if ($loop->first) is-on @endif"><i></i><em>{{ $bsItem }}</em>@if ($loop->index === 1)<u class="bs-tip">{{ $bsItem }}</u>@endif</span>
                            @endforeach
                        </div>
                        <div class="bs-main">
                            <div class="bs-plate">
                                <span class="bs-logo">
                                    <img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif>
                                    <b data-bs-mark @if ($bsLogo !== '') hidden @endif>{{ mb_strtoupper(mb_substr($bsName, 0, 1)) }}</b>
                                </span>
                                <span class="bs-plate__text">
                                    <strong translate="no" data-bs-name>{{ $bsName }}</strong>
                                    <small translate="no" data-bs-tagline>{{ $bsTagline }}</small>
                                </span>
                            </div>
                            <div class="bs-chips"><span class="bs-btn"></span><span class="bs-pill"></span><span class="bs-pill bs-pill--bg"></span><span class="bs-pill bs-pill--tint"></span></div>
                            <div class="bs-bars"><i></i><i></i><i></i></div>
                        </div>
                    </div>
                </div>
            </div>
        </figure>

        <div class="bs-row">
            <figure class="bs-scene bs-scene--lock" aria-hidden="true">
                <div class="bs-desk bs-desk--lock">
                    <div class="bs-wall"></div>
                    <div class="bs-lockclock">09:41</div>
                    <div class="bs-card">
                        <span class="bs-logo bs-logo--lg">
                            <img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif>
                            <b data-bs-mark @if ($bsLogo !== '') hidden @endif>{{ mb_strtoupper(mb_substr($bsName, 0, 1)) }}</b>
                        </span>
                        <strong translate="no" data-bs-name>{{ $bsName }}</strong>
                        <small translate="no" data-bs-tagline>{{ $bsTagline }}</small>
                        <span class="bs-field">Email</span>
                        <span class="bs-field">Password</span>
                        <span class="bs-go">Sign in</span>
                    </div>
                </div>
            </figure>

            <div class="bs-palette" data-brand-swatches-live>
                <p class="bs-cap bs-cap--flat">Palette</p>
                @foreach ($bsPalette as [$bsKey, $bsPLabel, $bsPHex])
                    <div class="bs-pal" data-bs-pal="{{ $bsKey }}">
                        <span class="bs-pal__dot"></span>
                        <span class="bs-pal__label">{{ $bsPLabel }}</span>
                        <span class="bs-pal__hex" translate="no">{{ $bsPHex }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</section>

<style>
    {{-- The studio replaces the classic header and hero, and the "Current Assets" card (the stage shows the logo and favicon). --}}
    html[data-ui="modern"] [data-brand-classic],
    html[data-ui="modern"] [data-brand-assets] { display: none !important; }

    {{-- The form becomes two columns: the sticky stage on the left, the controls on the right. --}}
    html[data-ui="modern"] [data-brand-form] { display: grid; grid-template-columns: minmax(0, 1.08fr) minmax(0, 1fr); gap: 20px; align-items: start; }
    html[data-ui="modern"] [data-brand-form] > .mu-desk-branding { grid-column: 1; grid-row: 1; position: sticky; top: 6px; }
    html[data-ui="modern"] [data-brand-form] > [data-brand-controls] { grid-column: 2; grid-row: 1; min-width: 0; }
    html[data-ui="modern"] [data-brand-controls] [data-brand-card="brand"] { order: 1; }
    html[data-ui="modern"] [data-brand-controls] #wallpaper { order: 2; }
    html[data-ui="modern"] [data-brand-controls] #menus { order: 3; }
    html[data-ui="modern"] [data-brand-controls] [data-brand-card="colors"] { order: 4; }
    html[data-ui="modern"] [data-brand-controls] [data-brand-save] { order: 5; }
    @media (max-width: 1100px) {
        html[data-ui="modern"] [data-brand-form] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] [data-brand-form] > .mu-desk-branding { grid-column: 1; position: static; }
        html[data-ui="modern"] [data-brand-form] > [data-brand-controls] { grid-column: 1; grid-row: 2; }
    }

    html[data-ui="modern"] .mu-only.mu-desk-branding { display: block !important; color: rgba(255, 255, 255, .94); }
    html[data-ui="modern"] .mu-desk-branding .bs-stage {
        position: relative; display: grid; gap: 12px; padding: 16px; border-radius: 20px; border: 1px solid rgba(255, 255, 255, .16);
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .18), 0 24px 60px rgba(0, 0, 0, .35);
        animation: bs-rise .6s cubic-bezier(.2, .8, .2, 1) both;
    }
    html[data-ui="modern"] .mu-desk-branding .bs-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-title { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 1.25rem; font-weight: 700; color: #fff; }
    html[data-ui="modern"] .mu-desk-branding .bs-title svg { color: #5eead4; }
    html[data-ui="modern"] .mu-desk-branding .bs-sub-title { margin: 2px 0 0; font-size: .85rem; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-desk-branding .bs-back { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; font-size: .8rem; color: #fff; text-decoration: none; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .2); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .mu-desk-branding .bs-back:hover { background: rgba(94, 234, 212, .2); transform: translateX(-2px); }

    html[data-ui="modern"] .mu-desk-branding .bs-tabrow { display: flex; align-items: flex-end; gap: 10px; }
    html[data-ui="modern"] .mu-desk-branding .bs-tab { display: inline-flex; align-items: center; gap: 8px; max-width: 70%; padding: 6px 14px; border-radius: 10px 10px 0 0; background: rgba(255, 255, 255, .14); border: 1px solid rgba(255, 255, 255, .18); border-bottom: 0; font-size: .78rem; color: #fff; margin-bottom: -12px; position: relative; z-index: 2; }
    html[data-ui="modern"] .mu-desk-branding .bs-tab__name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-fav { display: inline-grid; place-items: center; width: 16px; height: 16px; border-radius: 4px; overflow: hidden; background: var(--bs-primary); color: var(--bs-on); font-size: 10px; flex: none; }
    html[data-ui="modern"] .mu-desk-branding .bs-fav img { width: 100%; height: 100%; object-fit: contain; }
    html[data-ui="modern"] .mu-desk-branding [hidden] { display: none !important; }

    html[data-ui="modern"] .mu-desk-branding .bs-scene { position: relative; margin: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-cap { position: absolute; z-index: 5; left: 10px; top: 8px; margin: 0; padding: 2px 9px; border-radius: 999px; font-size: .68rem; letter-spacing: .04em; text-transform: uppercase; color: #fff; background: rgba(0, 0, 0, .55); border: 1px solid rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-desk-branding .bs-cap--flat { position: static; display: none; }

    {{-- A scene is drawn in em, and its text size follows its width, so it keeps its proportions on any screen. --}}
    html[data-ui="modern"] .mu-desk-branding .bs-desk { position: relative; container-type: inline-size; aspect-ratio: 16 / 10; border-radius: 14px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .25); box-shadow: 0 14px 34px rgba(0, 0, 0, .45); background: #2a2118; }
    html[data-ui="modern"] .mu-desk-branding .bs-desk > * { font-size: 1.8cqw; }
    html[data-ui="modern"] .mu-desk-branding .bs-wall { position: absolute; inset: 0; background: #2a2118 center / cover no-repeat; transition: filter .4s; }
    html[data-ui="modern"] .mu-desk-branding[data-wall="painting"] .bs-wall { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}'); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="warm"] .bs-wall { background: radial-gradient(ellipse 40% 50% at 50% 25%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%), radial-gradient(ellipse 30% 40% at 30% 65%, rgba(170, 52, 40, .9), rgba(170, 52, 40, 0) 70%), radial-gradient(ellipse 30% 40% at 68% 66%, rgba(60, 96, 150, .9), rgba(60, 96, 150, 0) 70%), linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="lake"] .bs-wall { background: radial-gradient(ellipse 50% 18% at 30% 22%, rgba(34, 211, 238, .35), rgba(34, 211, 238, 0) 70%), radial-gradient(ellipse 80% 20% at 52% 70%, rgba(255, 176, 122, .5), rgba(255, 176, 122, 0) 70%), linear-gradient(180deg, #040915 0%, #16244a 38%, #4a3263 55%, #b8645a 64%, #e59a6a 70%, #1b2440 72%, #050b18 100%); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="custom"] .bs-wall { background: var(--bs-pic, none) center / contain no-repeat #0b0b0e; }
    html[data-ui="modern"] .mu-desk-branding .bs-desk.is-pop { animation: bs-pop .5s ease; }
    html[data-ui="modern"] .mu-desk-branding .bs-clock { position: absolute; right: 2.2em; top: 1.2em; font-size: 1.8cqw; font-weight: 600; color: #fff; text-shadow: 0 1px 6px rgba(0, 0, 0, .7); }

    {{-- Glass, the same as every window of the modern view. --}}
    html[data-ui="modern"] .mu-desk-branding .bs-dock,
    html[data-ui="modern"] .mu-desk-branding .bs-win,
    html[data-ui="modern"] .mu-desk-branding .bs-card {
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        border: 1px solid rgba(255, 255, 255, .22); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .2), 0 .8em 2em rgba(0, 0, 0, .4); color: #fff;
    }

    {{-- Dock --}}
    html[data-ui="modern"] .mu-desk-branding .bs-dock { position: absolute; z-index: 4; left: 1.2em; top: 50%; transform: translateY(-50%); display: grid; gap: .5em; padding: .6em; border-radius: calc(var(--bs-r) * .1em + .6em); width: var(--w0); --w0: 4.4em; --w1: 12em; --l0: 0em; --l1: 6.6em; overflow: visible; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk { position: relative; display: flex; align-items: center; gap: .6em; height: 3em; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk i { display: grid; place-items: center; flex: none; width: 3em; height: 3em; border-radius: calc(var(--bs-r) * .08em + .5em); background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-desk-branding .bs-dk:first-child i { background: var(--bs-primary); color: var(--bs-on); }
    html[data-ui="modern"] .mu-desk-branding .bs-dk i svg { width: 1.5em; height: 1.5em; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk em { font-style: normal; font-size: 1.15em; max-width: var(--l0); overflow: hidden; opacity: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-tip { position: absolute; left: calc(100% + .9em); top: 50%; transform: translateY(-50%); display: none; padding: .35em .8em; border-radius: .6em; font-size: 1.1em; text-decoration: none; background: rgba(0, 0, 0, .75); border: 1px solid rgba(255, 255, 255, .25); color: #fff; z-index: 6; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="icons"] .bs-dock .bs-tip { display: block; animation: bs-tip 4.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="hover"] .bs-dock { animation: bs-grow 4.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="hover"] .bs-dock .bs-dk em { animation: bs-label 4.2s ease-in-out infinite; }

    {{-- Window --}}
    html[data-ui="modern"] .mu-desk-branding .bs-win { position: absolute; left: 7.2em; right: 2.4em; top: 4.2em; bottom: 3em; display: grid; grid-template-rows: auto minmax(0, 1fr); border-radius: calc(var(--bs-r) * .1em + .4em); overflow: hidden; }
    html[data-ui="modern"] .mu-desk-branding .bs-win__bar { display: flex; align-items: center; gap: .8em; padding: .6em 1em; border-bottom: 1px solid rgba(255, 255, 255, .14); font-size: 1em; }
    html[data-ui="modern"] .mu-desk-branding .bs-win__title { font-size: 1.05em; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-desk-branding .bs-dots { display: inline-flex; gap: .4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-dots i { width: .8em; height: .8em; border-radius: 50%; background: rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-desk-branding .bs-dots i:first-child { background: var(--bs-accent); }
    html[data-ui="modern"] .mu-desk-branding .bs-win__body { display: grid; grid-template-columns: auto minmax(0, 1fr); min-height: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-subnav { position: relative; display: grid; align-content: start; gap: .35em; padding: .8em .6em; border-right: 1px solid rgba(255, 255, 255, .12); background: color-mix(in srgb, var(--bs-tint) 8%, transparent); width: var(--w0); --w0: 3.6em; --w1: 9.6em; --l0: 0em; --l1: 6em; overflow: visible; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="open"] .bs-subnav { --w0: 9.6em; --l0: 6em; }
    html[data-ui="modern"] .mu-desk-branding .bs-sn { position: relative; display: flex; align-items: center; gap: .6em; height: 2.1em; padding: 0 .5em; border-radius: calc(var(--bs-r) * .06em + .3em); white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-sn i { flex: none; width: 1.2em; height: 1.2em; border-radius: .35em; background: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-desk-branding .bs-sn.is-on { background: color-mix(in srgb, var(--bs-primary) 45%, transparent); }
    html[data-ui="modern"] .mu-desk-branding .bs-sn em { font-style: normal; font-size: 1em; max-width: var(--l0); overflow: hidden; opacity: 0; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="open"] .bs-sn em { opacity: 1; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="icons"] .bs-subnav .bs-tip { display: block; animation: bs-tip 4.2s ease-in-out infinite; animation-delay: 1.4s; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="hover"] .bs-subnav { animation: bs-grow 4.2s ease-in-out infinite; animation-delay: 1.4s; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="hover"] .bs-subnav .bs-sn em { animation: bs-label 4.2s ease-in-out infinite; animation-delay: 1.4s; }

    html[data-ui="modern"] .mu-desk-branding .bs-main { display: grid; align-content: start; gap: 1.1em; padding: 1.2em 1.4em; min-width: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-plate { display: flex; align-items: center; gap: 1.1em; min-width: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-plate__text { display: grid; gap: .15em; min-width: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-plate__text strong { font-size: 2.3em; line-height: 1.1; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-plate__text small { font-size: 1.1em; color: rgba(255, 255, 255, .72); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo { display: inline-grid; place-items: center; flex: none; width: 4.6em; height: 4.6em; overflow: hidden; border-radius: calc(var(--bs-r) * .12em); background: var(--bs-primary); color: var(--bs-on); box-shadow: 0 .4em 1.2em rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-desk-branding .bs-logo img { width: 100%; height: 100%; object-fit: contain; background: rgba(255, 255, 255, .92); padding: .3em; box-sizing: border-box; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo b { font-size: 2.4em; line-height: 1; }
    html[data-ui="modern"] .mu-desk-branding .bs-chips { display: flex; align-items: center; gap: .7em; }
    html[data-ui="modern"] .mu-desk-branding .bs-btn { width: 7em; height: 2.2em; border-radius: calc(var(--bs-r) * .08em + .2em); background: var(--bs-primary); box-shadow: 0 .3em .9em color-mix(in srgb, var(--bs-primary) 60%, transparent); }
    html[data-ui="modern"] .mu-desk-branding .bs-pill { width: 2.2em; height: 2.2em; border-radius: 50%; background: var(--bs-accent); border: 2px solid rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-desk-branding .bs-pill--bg { background: var(--bs-bg); }
    html[data-ui="modern"] .mu-desk-branding .bs-pill--tint { background: var(--bs-tint); }
    html[data-ui="modern"] .mu-desk-branding .bs-bars { display: grid; gap: .5em; }
    html[data-ui="modern"] .mu-desk-branding .bs-bars i { display: block; height: .7em; border-radius: .35em; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-desk-branding .bs-bars i:nth-child(1) { width: 80%; }
    html[data-ui="modern"] .mu-desk-branding .bs-bars i:nth-child(2) { width: 58%; }
    html[data-ui="modern"] .mu-desk-branding .bs-bars i:nth-child(3) { width: 68%; }

    {{-- Sign-in --}}
    html[data-ui="modern"] .mu-desk-branding .bs-row { display: contents; }
    html[data-ui="modern"] .mu-desk-branding .bs-scene--lock { display: none; }
    html[data-ui="modern"] .mu-desk-branding[data-scene="lock"] .bs-scene--lock { display: block; }
    html[data-ui="modern"] .mu-desk-branding[data-scene="lock"] .bs-scene--desk { display: none; }
    html[data-ui="modern"] .mu-desk-branding .bs-switch { display: inline-flex; gap: 2px; padding: 3px; margin-left: auto; align-self: center; border-radius: 999px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-desk-branding .bs-sw { padding: 4px 12px; border-radius: 999px; font-size: .74rem; color: rgba(255, 255, 255, .8); background: transparent; border: 0; cursor: pointer; transition: background .2s, color .2s; }
    html[data-ui="modern"] .mu-desk-branding .bs-sw.is-on { background: #5eead4; color: #04211d; font-weight: 600; }
    html[data-ui="modern"] .mu-desk-branding .bs-sw:focus-visible { outline: 2px solid #5eead4; outline-offset: 2px; }
    html[data-ui="modern"] .mu-desk-branding .bs-scene { animation: bs-rise .4s ease both; }
    html[data-ui="modern"] .mu-desk-branding .bs-lockclock { position: absolute; left: 0; right: 0; top: 1.2em; text-align: center; font-size: 3.4cqw; font-weight: 300; color: #fff; text-shadow: 0 2px 10px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-desk-branding .bs-card { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -36%); width: 15em; display: grid; justify-items: center; gap: .5em; padding: 1.1em 1.2em 1.2em; border-radius: calc(var(--bs-r) * .12em + .6em); text-align: center; font-size: 1.8cqw; }
    html[data-ui="modern"] .mu-desk-branding .bs-card strong { font-size: 1.5em; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-card small { font-size: .95em; color: rgba(255, 255, 255, .72); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-bottom: .3em; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--lg { width: 3.4em; height: 3.4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-field { width: 100%; padding: .55em .8em; border-radius: calc(var(--bs-r) * .06em + .2em); background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .22); font-size: .95em; text-align: left; color: rgba(255, 255, 255, .65); box-sizing: border-box; }
    html[data-ui="modern"] .mu-desk-branding .bs-go { width: 100%; padding: .6em; border-radius: calc(var(--bs-r) * .06em + .2em); background: var(--bs-primary); color: var(--bs-on); font-weight: 700; font-size: 1em; box-sizing: border-box; }

    {{-- Palette --}}
    html[data-ui="modern"] .mu-desk-branding .bs-palette { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); align-items: center; gap: 8px 10px; padding: 10px 12px; border-radius: 14px; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal { display: grid; grid-template-columns: auto minmax(0, 1fr); column-gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__dot { grid-row: span 2; width: 24px; height: 24px; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .7); box-shadow: 0 3px 10px rgba(0, 0, 0, .4); background: var(--bs-primary); transition: background .25s; }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="accent_color"] .bs-pal__dot { background: var(--bs-accent); }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="background_color"] .bs-pal__dot { background: var(--bs-bg); }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="sidebar_tint"] .bs-pal__dot { background: var(--bs-tint); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__label { font-size: .7rem; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__hex { font-family: ui-monospace, Consolas, monospace; font-size: .7rem; color: rgba(255, 255, 255, .6); }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-desk-branding .bs-palette { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-desk-branding .bs-clock { display: none; }
    }

    {{-- Controls: glass panels, a film strip of wallpapers, bigger paint pots. --}}
    html[data-ui="modern"] [data-brand-controls] .ds-card { border-radius: 18px; }
    html[data-ui="modern"] [data-brand-card="brand"] #brand-project_name { font-size: 1.35rem; font-weight: 700; letter-spacing: .01em; padding-top: .55rem; padding-bottom: .55rem; border-color: rgba(94, 234, 212, .5); box-shadow: inset 0 0 0 1px rgba(94, 234, 212, .15), 0 0 24px rgba(94, 234, 212, .08); }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker { width: 3rem; height: 3rem; padding: 0; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .65); background: transparent; cursor: pointer; overflow: hidden; transition: transform .2s; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker:hover { transform: scale(1.08) rotate(-4deg); }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-webkit-color-swatch-wrapper { padding: 0; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-webkit-color-swatch { border: 0; border-radius: 50%; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-moz-color-swatch { border: 0; border-radius: 50%; }

    html[data-ui="modern"] [data-brand-controls] .brand-walls { position: relative; display: flex; gap: 12px; overflow-x: auto; padding: 22px 16px 34px; border-radius: 10px; background: #0a0a0d; border: 1px solid rgba(255, 255, 255, .14); scroll-snap-type: x proximity; }
    html[data-ui="modern"] [data-brand-controls] .brand-walls::before,
    html[data-ui="modern"] [data-brand-controls] .brand-walls::after { content: ""; position: absolute; left: 0; right: 0; height: 8px; background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .5) 0 10px, transparent 10px 20px); opacity: .7; pointer-events: none; }
    html[data-ui="modern"] [data-brand-controls] .brand-walls::before { top: 6px; }
    html[data-ui="modern"] [data-brand-controls] .brand-walls::after { bottom: 6px; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall { flex: 1 0 104px; scroll-snap-align: start; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__name { color: #fff; text-align: center; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__view { border-radius: 4px; border-width: 2px; border-color: rgba(255, 255, 255, .18); }
    html[data-ui="modern"] [data-brand-controls] .brand-wall input:checked + .brand-wall__view { border-color: #5eead4; box-shadow: 0 0 0 3px rgba(94, 234, 212, .35), 0 0 26px rgba(94, 234, 212, .35); }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__tick { background: #0d9488; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__empty { color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] [data-brand-controls] .brand-mode input:checked + .brand-mode__view { border-color: #5eead4; box-shadow: 0 0 0 3px rgba(94, 234, 212, .3), 0 0 22px rgba(94, 234, 212, .3); }
    html[data-ui="modern"] [data-brand-controls] [data-brand-save] { position: sticky; bottom: 8px; z-index: 6; padding: 10px 14px; border-radius: 16px; background: linear-gradient(160deg, rgba(8, 8, 12, calc(.78 + var(--mu-frost, 0) * .20)), rgba(0, 0, 0, calc(.86 + var(--mu-frost, 0) * .14))); border: 1px solid rgba(255, 255, 255, .2); -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); }

    @keyframes bs-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes bs-pop { 0% { filter: brightness(1.4); transform: scale(.985); } 100% { filter: none; transform: none; } }
    @keyframes bs-grow { 0%, 22% { width: var(--w0); } 38%, 72% { width: var(--w1); } 88%, 100% { width: var(--w0); } }
    @keyframes bs-label { 0%, 22% { max-width: var(--l0); opacity: 0; } 38%, 72% { max-width: var(--l1); opacity: 1; } 88%, 100% { max-width: var(--l0); opacity: 0; } }
    @keyframes bs-tip { 0%, 20% { opacity: 0; transform: translate(-6px, -50%); } 32%, 70% { opacity: 1; transform: translate(0, -50%); } 84%, 100% { opacity: 0; transform: translate(-6px, -50%); } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-branding .bs-stage,
        html[data-ui="modern"] .mu-desk-branding .bs-desk,
        html[data-ui="modern"] .mu-desk-branding .bs-dock,
        html[data-ui="modern"] .mu-desk-branding .bs-subnav,
        html[data-ui="modern"] .mu-desk-branding .bs-dk em,
        html[data-ui="modern"] .mu-desk-branding .bs-sn em,
        html[data-ui="modern"] .mu-desk-branding .bs-tip { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-desk-branding[data-dock="icons"] .bs-dock .bs-tip,
        html[data-ui="modern"] .mu-desk-branding[data-menu="icons"] .bs-subnav .bs-tip { opacity: 1; }
    }
</style>

<script>
    (function () {
        const root = document.querySelector('[data-mu-desk="branding"]');
        const form = root ? root.closest('form') : null;
        if (!root || !form) return;
        const field = function (n) { const e = form.elements[n]; return e ? e.value : ''; };
        const isHex = function (v) { return /^#[0-9a-fA-F]{6}$/.test(String(v || '').trim()); };
        const each = function (sel, fn) { root.querySelectorAll(sel).forEach(fn); };
        const objectUrls = {};
        root.dataset.scene = 'desk';
        root.querySelectorAll('[data-bs-scene]').forEach(function (b) {
            b.addEventListener('click', function () {
                root.dataset.scene = b.getAttribute('data-bs-scene');
                root.querySelectorAll('[data-bs-scene]').forEach(function (o) { const on = o === b; o.classList.toggle('is-on', on); o.setAttribute('aria-pressed', on ? 'true' : 'false'); });
            });
        });
        let first = true;

        // Black or white text, whichever reads better on the primary color.
        function onColor(hex) {
            const n = parseInt(hex.slice(1), 16);
            const lin = function (c) { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
            const l = 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255);
            return l > 0.4 ? '#0b1220' : '#ffffff';
        }
        function preview(input, name) {
            const chosen = input && input.files && input.files[0];
            if (!chosen || !/^image\//.test(chosen.type)) return null;
            if (objectUrls[name]) URL.revokeObjectURL(objectUrls[name]);
            objectUrls[name] = URL.createObjectURL(chosen);
            return objectUrls[name];
        }
        let logoSrc = null, favSrc = null, wallSrc = null;
        function sync() {
            const s = root.style;
            [['primary_color', '--bs-primary'], ['accent_color', '--bs-accent'], ['background_color', '--bs-bg'], ['sidebar_tint', '--bs-tint']].forEach(function (p) {
                const v = field(p[0]).trim();
                if (isHex(v)) {
                    s.setProperty(p[1], v);
                    const hex = root.querySelector('[data-bs-pal="' + p[0] + '"] .bs-pal__hex');
                    if (hex) hex.textContent = v.toUpperCase();
                    if (p[0] === 'primary_color') s.setProperty('--bs-on', onColor(v));
                }
            });
            const r = parseInt(field('border_radius_px'), 10);
            if (!isNaN(r)) s.setProperty('--bs-r', Math.max(0, Math.min(32, r)));
            const name = field('project_name').trim() || 'DMS';
            each('[data-bs-name]', function (e) { e.textContent = name; });
            each('[data-bs-tagline]', function (e) { e.textContent = field('project_tagline'); });
            const letter = Array.from(name)[0].toUpperCase();
            each('[data-bs-mark], [data-bs-fav-mark]', function (e) { e.textContent = letter; });

            const logoBox = form.elements['remove_logo'];
            const removeLogo = logoBox && logoBox.checked;
            const hasLogo = !removeLogo && (logoSrc || root.querySelector('img[data-bs-logo]').getAttribute('src'));
            each('img[data-bs-logo]', function (e) { if (logoSrc) e.src = logoSrc; e.hidden = !hasLogo; });
            each('[data-bs-mark]', function (e) { e.hidden = !!hasLogo; });
            const favBox = form.elements['remove_favicon'];
            const hasFav = !(favBox && favBox.checked) && (favSrc || root.querySelector('img[data-bs-fav]').getAttribute('src'));
            each('img[data-bs-fav]', function (e) { if (favSrc) e.src = favSrc; e.hidden = !hasFav; });
            each('[data-bs-fav-mark]', function (e) { e.hidden = !!hasFav; });

            const wall = field('wallpaper') || root.dataset.wall;
            if (wallSrc) s.setProperty('--bs-pic', 'url("' + wallSrc + '")');
            const changed = root.dataset.wall !== wall || root.dataset.dock !== (field('dock_mode') || root.dataset.dock) || root.dataset.menu !== (field('menu_mode') || root.dataset.menu);
            root.dataset.wall = wall;
            root.dataset.dock = field('dock_mode') || root.dataset.dock;
            root.dataset.menu = field('menu_mode') || root.dataset.menu;
            if (changed && !first) {
                each('.bs-desk', function (e) { e.classList.remove('is-pop'); void e.offsetWidth; e.classList.add('is-pop'); });
            }
            first = false;
        }
        form.addEventListener('input', function (e) {
            if (e.target.name === 'logo') logoSrc = preview(e.target, 'logo') || logoSrc;
            if (e.target.name === 'favicon') favSrc = preview(e.target, 'favicon') || favSrc;
            if (e.target.name === 'wallpaper_file') wallSrc = preview(e.target, 'wall') || wallSrc;
            sync();
        });
        form.addEventListener('change', function (e) {
            if (e.target.name === 'logo') logoSrc = preview(e.target, 'logo') || logoSrc;
            if (e.target.name === 'favicon') favSrc = preview(e.target, 'favicon') || favSrc;
            if (e.target.name === 'wallpaper_file') wallSrc = preview(e.target, 'wall') || wallSrc;
            sync();
        });
        sync();
    })();
</script>
