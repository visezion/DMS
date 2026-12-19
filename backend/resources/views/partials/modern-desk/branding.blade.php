{{--
    Modern view, Settings > Branding: "The brand book". Black-and-white page chrome; the only color on it is the organization's own (its four colors,
    its logo, its wallpaper), shown as content. A specimen sheet at the top (logo, name, tagline, favicon sizes, palette, corner radius) and live
    "touchpoint" tiles for every place the brand really appears: the sign-in screen, the browser tab, e-mails, printed labels, the classic view and
    the modern desktop (which is always black-and-white glass, so the colors are not drawn there). Every tile is redrawn on every keystroke or pick in
    the real fields and briefly lights up when a change touches it. Included by admin/settings-branding.blade.php INSIDE the one classic form, so it
    reads that view's $branding, $wallChoice, $wallPicture, $dockNow and $menuNow and holds no field of its own. The section and the controls column
    use display: contents in the modern view, so the stage parts and the classic cards share one grid. Shown only in the modern view (.mu-only).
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
    // The built-in default tagline is interface text and is translated; a tagline the admin typed is data.
    $bsTagNo = $bsTagline === \App\Support\Branding::DEFAULT_TAGLINE ? '' : 'translate="no"';
    $bsLogo = is_string($branding['logo_url'] ?? null) ? $branding['logo_url'] : '';
    $bsFav = is_string($branding['favicon_url'] ?? null) ? $branding['favicon_url'] : '';
    $bsPic = $wallPicture !== '' ? $wallPicture : '';
    $bsLetter = mb_strtoupper(mb_substr($bsName, 0, 1));
    $bsHost = request()->getHost();
    $bsDock = ['layout-grid', 'monitor', 'package', 'settings'];
    $bsSub = ['Overview', 'Devices', 'Apps', 'Settings'];
    $bsPalette = [['primary_color', 'Primary Color', $bsPrimary], ['accent_color', 'Accent Color', $bsAccent], ['background_color', 'Background Color', $bsBg], ['sidebar_tint', 'Sidebar Tint', $bsTint]];
    $bsPoints = [
        ['signin', 'Sign-in screen', 'Wallpaper, logo, name and tagline, with the primary color on the button.'],
        ['tab', 'Browser tab', 'The favicon and the project name.'],
        ['mail', 'E-mails', 'A header in the primary color with the logo or the name.'],
        ['label', 'Printed labels', 'The project name on every asset label.'],
        ['classic', 'Classic view', 'All four colors and the corner radius.'],
    ];
@endphp

<section class="mu-only mu-desk-branding" data-mu-desk="branding" aria-label="Design studio" data-wall="{{ $wallChoice }}" data-dock="{{ $dockNow }}" data-menu="{{ $menuNow }}"
    data-logo="{{ $bsLogo !== '' ? '1' : '0' }}" style="--bs-primary: {{ $bsPrimary }}; --bs-accent: {{ $bsAccent }}; --bs-bg: {{ $bsBg }}; --bs-tint: {{ $bsTint }}; --bs-r: {{ $bsRadius }}; --bs-on: #fff;@if ($bsPic !== '') --bs-pic: url('{{ $bsPic }}');@endif">

    {{-- 1. The specimen sheet --}}
    <div class="bs-book" data-bs-zone="hero">
        <span class="bs-book__light" aria-hidden="true"></span>
        <header class="bs-book__top mu-bs-head">
            <p class="bs-eyebrow"><x-icon name="palette" :size="14" /> <span>Design studio</span> <span class="bs-eyebrow__sep" aria-hidden="true"></span> <span>Brand book</span></p>
            <a class="bs-back" href="{{ route('admin.settings') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Settings</span></a>
        </header>

        <div class="bs-book__body">
            <div class="bs-mark" aria-hidden="true">
                <span class="bs-logo bs-logo--hero">
                    <img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif>
                    <b data-bs-mark @if ($bsLogo !== '') hidden @endif>{{ $bsLetter }}</b>
                </span>
            </div>
            <div class="bs-word">
                <h2 class="bs-word__name" translate="no" data-bs-name>{{ $bsName }}</h2>
                <p class="bs-word__tag" {!! $bsTagNo !!} data-bs-tagline>{{ $bsTagline }}</p>
                <p class="bs-word__note">Change anything below and every place your brand appears is redrawn at once.</p>
            </div>

            <dl class="bs-spec">
                <div class="bs-spec__row">
                    <dt>Favicon</dt>
                    <dd class="bs-favs" aria-hidden="true">
                        @foreach ([16, 32, 56] as $bsSize)
                            <span class="bs-fav" style="--s: {{ $bsSize }}px"><img data-bs-fav alt="" @if ($bsFav !== '') src="{{ $bsFav }}" @else hidden @endif><b data-bs-fav-mark @if ($bsFav !== '') hidden @endif>{{ $bsLetter }}</b></span>
                        @endforeach
                    </dd>
                </div>
                <div class="bs-spec__row">
                    <dt>Corners</dt>
                    <dd class="bs-corner"><span class="bs-corner__box" aria-hidden="true"></span><span class="bs-corner__px" translate="no" data-bs-radius>{{ $bsRadius }}</span></dd>
                </div>
            </dl>
        </div>

        <div class="bs-palette" data-brand-swatches-live>
            <p class="bs-palette__cap">Palette</p>
            @foreach ($bsPalette as [$bsKey, $bsPLabel, $bsPHex])
                <div class="bs-pal" data-bs-pal="{{ $bsKey }}" style="--k: {{ $loop->index }}">
                    <span class="bs-pal__chip" aria-hidden="true"></span>
                    <span class="bs-pal__label">{{ $bsPLabel }}</span>
                    <span class="bs-pal__hex" translate="no">{{ $bsPHex }}</span>
                </div>
            @endforeach
        </div>
    </div>

    {{-- 2. Touchpoints --}}
    <div class="bs-points" data-bs-zone="points">
        <div class="bs-points__head">
            <h3>Where your brand appears</h3>
            <p>Live previews. A tile lights up when your change reaches it.</p>
        </div>
        <ul class="bs-points__grid">
            @foreach ($bsPoints as [$bsKey, $bsTitle, $bsText])
                <li class="bs-tp" data-bs-tp="{{ $bsKey }}" style="--k: {{ $loop->index }}">
                    <div class="bs-tp__view" aria-hidden="true">
                        @if ($bsKey === 'signin')
                            <span class="bs-wall"></span>
                            <span class="bs-si">
                                <span class="bs-logo bs-logo--si"><img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif><b data-bs-mark @if ($bsLogo !== '') hidden @endif>{{ $bsLetter }}</b></span>
                                <strong translate="no" data-bs-name>{{ $bsName }}</strong>
                                <small {!! $bsTagNo !!} data-bs-tagline>{{ $bsTagline }}</small>
                                <i class="bs-si__field"></i><i class="bs-si__field"></i>
                                <i class="bs-si__go"></i>
                            </span>
                        @elseif ($bsKey === 'tab')
                            <span class="bs-br">
                                <span class="bs-br__tabs">
                                    <span class="bs-br__tab"><span class="bs-fav" style="--s: 1.5em"><img data-bs-fav alt="" @if ($bsFav !== '') src="{{ $bsFav }}" @else hidden @endif><b data-bs-fav-mark @if ($bsFav !== '') hidden @endif>{{ $bsLetter }}</b></span><em translate="no" data-bs-name>{{ $bsName }}</em><u>&times;</u></span>
                                    <span class="bs-br__ghost"></span>
                                </span>
                                <span class="bs-br__url"><x-icon name="lock" :size="10" /><em translate="no">{{ $bsHost }}</em></span>
                                <span class="bs-br__page"><i></i><i></i><i></i></span>
                            </span>
                        @elseif ($bsKey === 'mail')
                            <span class="bs-ml">
                                <span class="bs-ml__head"><img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif><b translate="no" data-bs-name @if ($bsLogo !== '') hidden @endif data-bs-mailname>{{ $bsName }}</b></span>
                                <span class="bs-ml__body"><i></i><i></i><i></i><i></i></span>
                                <span class="bs-ml__foot"><i></i></span>
                            </span>
                        @elseif ($bsKey === 'label')
                            <span class="bs-lb">
                                <span class="bs-lb__org" translate="no" data-bs-name>{{ $bsName }}</span>
                                <span class="bs-lb__code"></span>
                                <span class="bs-lb__lines"><i></i><i></i></span>
                            </span>
                        @else
                            <span class="bs-cl">
                                <span class="bs-cl__side"><span class="bs-logo bs-logo--cl"><img data-bs-logo alt="" @if ($bsLogo !== '') src="{{ $bsLogo }}" @else hidden @endif><b data-bs-mark @if ($bsLogo !== '') hidden @endif>{{ $bsLetter }}</b></span><i class="is-on"></i><i></i><i></i><i></i></span>
                                <span class="bs-cl__main">
                                    <span class="bs-cl__card"><i></i><i></i></span>
                                    <span class="bs-cl__row"><span class="bs-cl__btn"></span><span class="bs-cl__badge"></span></span>
                                    <span class="bs-cl__card bs-cl__card--low"><i></i></span>
                                </span>
                            </span>
                        @endif
                    </div>
                    <div class="bs-tp__cap"><strong>{{ $bsTitle }}</strong><span>{{ $bsText }}</span></div>
                </li>
            @endforeach
        </ul>
    </div>

    {{-- 3. The modern desktop, beside the wallpaper and menu cards --}}
    <div class="bs-deskview" data-bs-zone="desk">
        <div class="bs-deskview__head">
            <h3>Modern view</h3>
            <p>Black-and-white glass on your wallpaper. The four colors are not used here.</p>
        </div>
        <div class="bs-desk" data-bs-desk aria-hidden="true">
            <span class="bs-wall"></span>
            <span class="bs-clock">09:41</span>
            <span class="bs-dock" data-bs-dock>
                @foreach ($bsDock as $bsIcon)
                    <span class="bs-dk"><i><x-icon :name="$bsIcon" :size="13" /></i><em>{{ $bsSub[$loop->index] }}</em>@if ($loop->index === 1)<u class="bs-tip">{{ $bsSub[$loop->index] }}</u>@endif</span>
                @endforeach
            </span>
            <span class="bs-win">
                <span class="bs-win__bar"><span class="bs-dots"><i></i><i></i><i></i></span><span class="bs-win__title" translate="no" data-bs-name>{{ $bsName }}</span></span>
                <span class="bs-win__body">
                    <span class="bs-subnav" data-bs-subnav>
                        @foreach ($bsSub as $bsItem)
                            <span class="bs-sn @if ($loop->first) is-on @endif"><i></i><em>{{ $bsItem }}</em>@if ($loop->index === 1)<u class="bs-tip">{{ $bsItem }}</u>@endif</span>
                        @endforeach
                    </span>
                    <span class="bs-main"><i></i><i></i><i></i><span class="bs-main__tiles"><b></b><b></b><b></b></span></span>
                </span>
            </span>
        </div>
    </div>
</section>

<style>
    {{-- The brand book replaces the classic header and hero, and the "Current Assets" card (the specimen shows the logo and favicon). --}}
    html[data-ui="modern"] [data-brand-classic],
    html[data-ui="modern"] [data-brand-assets] { display: none !important; }

    {{-- One grid: the stage parts and the classic cards are all its children. --}}
    html[data-ui="modern"] [data-brand-form] { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 18px; align-items: start;
        grid-template-areas: "hero hero" "points points" "identity colors" "desk walls" "desk menus" "save save"; }
    html[data-ui="modern"] [data-brand-form] > .mu-only.mu-desk-branding,
    html[data-ui="modern"] [data-brand-form] > [data-brand-controls] { display: contents !important; }
    html[data-ui="modern"] .mu-desk-branding .bs-book { grid-area: hero; }
    html[data-ui="modern"] .mu-desk-branding .bs-points { grid-area: points; }
    html[data-ui="modern"] .mu-desk-branding .bs-deskview { grid-area: desk; position: sticky; top: 56px; }
    html[data-ui="modern"] [data-brand-controls] > [data-brand-card="brand"] { grid-area: identity; }
    html[data-ui="modern"] [data-brand-controls] > [data-brand-card="colors"] { grid-area: colors; }
    html[data-ui="modern"] [data-brand-controls] > #wallpaper { grid-area: walls; }
    html[data-ui="modern"] [data-brand-controls] > #menus { grid-area: menus; }
    html[data-ui="modern"] [data-brand-controls] > [data-brand-save] { grid-area: save; }
    @media (max-width: 1100px) {
        html[data-ui="modern"] [data-brand-form] { grid-template-columns: minmax(0, 1fr); grid-template-areas: "hero" "points" "identity" "colors" "desk" "walls" "menus" "save"; }
        html[data-ui="modern"] .mu-desk-branding .bs-deskview { position: static; }
    }

    html[data-ui="modern"] .mu-desk-branding { color: rgba(255, 255, 255, .94); }
    html[data-ui="modern"] .mu-desk-branding :is(h2, h3, p, dl, dd, ul) { margin: 0; }
    html[data-ui="modern"] .mu-desk-branding [hidden] { display: none !important; }
    html[data-ui="modern"] .mu-desk-branding :is(.bs-book, .bs-points, .bs-deskview) {
        border-radius: 26px; border: 1px solid rgba(255, 255, 255, .15); border-top-color: rgba(255, 255, 255, .32);
        background: linear-gradient(160deg, rgba(10, 10, 12, calc(.5 + var(--mu-frost, 0) * .3)), rgba(0, 0, 0, calc(.6 + var(--mu-frost, 0) * .3)));
        -webkit-backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(4px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 22px 56px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .14); animation: bs-rise .6s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    html[data-ui="modern"] .mu-desk-branding .bs-points { animation-delay: .08s; }
    html[data-ui="modern"] .mu-desk-branding .bs-deskview { animation-delay: .16s; }

    {{-- Specimen sheet: a slow spotlight, a big wordmark, a spec list, the palette as paint chips. --}}
    html[data-ui="modern"] .mu-desk-branding .bs-book { position: relative; display: grid; gap: 22px; padding: 22px 28px 26px; overflow: hidden; isolation: isolate; }
    html[data-ui="modern"] .mu-desk-branding .bs-book__light { position: absolute; z-index: -1; inset: -40%; pointer-events: none;
        background: radial-gradient(closest-side, rgba(255, 255, 255, .13), rgba(255, 255, 255, 0)); width: 70%; height: 140%; animation: bs-sweep 14s ease-in-out infinite alternate; }
    @keyframes bs-sweep { from { transform: translate(-10%, -8%); } to { transform: translate(85%, 6%); } }
    html[data-ui="modern"] .mu-desk-branding .bs-book__top { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-eyebrow { display: inline-flex; align-items: center; gap: 8px; font-size: 11.5px; letter-spacing: .18em; text-transform: uppercase; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-desk-branding .bs-eyebrow__sep { width: 22px; height: 1px; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mu-desk-branding .bs-back { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 999px; font-size: 13px; color: #fff !important; text-decoration: none; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .22); transition: background .2s, transform .2s; }
    html[data-ui="modern"] .mu-desk-branding .bs-back:hover { background: rgba(255, 255, 255, .18); transform: translateX(-2px); }

    html[data-ui="modern"] .mu-desk-branding .bs-book__body { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(220px, 300px); gap: 20px 30px; align-items: center; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo { display: inline-grid; place-items: center; flex: none; overflow: hidden; border-radius: calc(var(--bs-r) * 1px + 4px); color: #0b0b0f; background: #f4f4f5;
        box-shadow: 0 10px 30px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .6); transition: border-radius .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo img { width: 100%; height: 100%; object-fit: contain; padding: 8%; box-sizing: border-box; background: #fff; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo b { font-weight: 800; line-height: 1; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--hero { width: 132px; height: 132px; animation: bs-float 7s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--hero b { font-size: 64px; }
    @keyframes bs-float { 50% { transform: translateY(-6px); } }
    html[data-ui="modern"] .mu-desk-branding .bs-word { display: grid; gap: 6px; min-width: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-word__name { font-size: clamp(2.2rem, 5vw, 4.4rem); line-height: .98; font-weight: 800; letter-spacing: -.04em; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; text-shadow: 0 4px 30px rgba(0, 0, 0, .5); }
    html[data-ui="modern"] .mu-desk-branding .bs-word__tag { font-size: clamp(1rem, 1.6vw, 1.25rem); color: rgba(255, 255, 255, .78); min-height: 1.4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-word__note { margin-top: 6px; font-size: 12.5px; color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-desk-branding .bs-spec { display: grid; gap: 10px; padding: 14px 16px; border-radius: 18px; border: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .mu-desk-branding .bs-spec__row { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .mu-desk-branding .bs-spec__row + .bs-spec__row { padding-top: 10px; border-top: 1px dashed rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-desk-branding .bs-spec dt { font-size: 11px; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-desk-branding .bs-favs { display: flex; align-items: flex-end; gap: 10px; }
    html[data-ui="modern"] .mu-desk-branding .bs-fav { display: inline-grid; place-items: center; flex: none; width: var(--s); height: var(--s); border-radius: 22%; overflow: hidden; background: #f4f4f5; color: #0b0b0f; font-size: calc(var(--s) * .6); font-weight: 800; line-height: 1; }
    html[data-ui="modern"] .mu-desk-branding .bs-fav img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
    html[data-ui="modern"] .mu-desk-branding .bs-corner { display: inline-flex; align-items: center; gap: 10px; font-size: 13px; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-desk-branding .bs-corner__px::after { content: " px"; }
    html[data-ui="modern"] .mu-desk-branding .bs-corner__box { width: 34px; height: 34px; border: 2px solid #fff; border-right: 0; border-bottom: 0; border-top-left-radius: calc(var(--bs-r) * 1px); transition: border-radius .3s; }

    html[data-ui="modern"] .mu-desk-branding .bs-palette { display: grid; grid-template-columns: auto repeat(4, minmax(0, 1fr)); align-items: stretch; gap: 12px; }
    html[data-ui="modern"] .mu-desk-branding .bs-palette__cap { align-self: center; font-size: 11px; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .6); writing-mode: vertical-rl; transform: rotate(180deg); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal { display: grid; grid-template-rows: 64px auto auto; gap: 2px; padding: 6px 6px 10px; border-radius: 14px; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .12);
        animation: bs-rise .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.25s + var(--k, 0) * 70ms); transition: transform .25s; }
    html[data-ui="modern"] .mu-desk-branding .bs-pal:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__chip { border-radius: 9px; background: var(--bs-primary); box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .25); margin-bottom: 6px; transition: background .3s; }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="accent_color"] .bs-pal__chip { background: var(--bs-accent); }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="background_color"] .bs-pal__chip { background: var(--bs-bg); }
    html[data-ui="modern"] .mu-desk-branding [data-bs-pal="sidebar_tint"] .bs-pal__chip { background: var(--bs-tint); }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__label { padding: 0 4px; font-size: 12.5px; font-weight: 600; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-pal__hex { padding: 0 4px; font-family: ui-monospace, Consolas, monospace; font-size: 12px; color: rgba(255, 255, 255, .6); }

    {{-- Touchpoint tiles --}}
    html[data-ui="modern"] .mu-desk-branding .bs-points { display: grid; gap: 16px; padding: 20px 24px 24px; }
    html[data-ui="modern"] .mu-desk-branding :is(.bs-points__head, .bs-deskview__head) { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 14px; }
    html[data-ui="modern"] .mu-desk-branding :is(.bs-points__head, .bs-deskview__head) h3 { font-size: 1.1rem; color: #fff; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-desk-branding :is(.bs-points__head, .bs-deskview__head) p { font-size: 12.5px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-desk-branding .bs-points__grid { list-style: none; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-desk-branding .bs-tp { display: grid; gap: 10px; align-content: start; animation: bs-rise .55s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.3s + var(--k, 0) * 80ms); }
    html[data-ui="modern"] .mu-desk-branding .bs-tp__view { position: relative; container-type: inline-size; aspect-ratio: 4 / 3; overflow: hidden; border-radius: 16px; border: 1px solid rgba(255, 255, 255, .18); background: #141416;
        box-shadow: 0 12px 30px rgba(0, 0, 0, .4); transition: transform .3s cubic-bezier(.3, 1.4, .5, 1), box-shadow .3s, border-color .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-tp__view > * { font-size: 4cqw; }
    html[data-ui="modern"] .mu-desk-branding .bs-tp:hover .bs-tp__view { transform: translateY(-4px) scale(1.015); border-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-desk-branding .bs-tp.is-lit .bs-tp__view,
    html[data-ui="modern"] .mu-desk-branding .bs-desk.is-lit { animation: bs-lit .9s ease-out; }
    @keyframes bs-lit { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .85), 0 12px 30px rgba(0, 0, 0, .4); border-color: #fff; } 100% { box-shadow: 0 0 0 14px rgba(255, 255, 255, 0), 0 12px 30px rgba(0, 0, 0, .4); } }
    html[data-ui="modern"] .mu-desk-branding .bs-tp__cap { display: grid; gap: 2px; padding: 0 2px; }
    html[data-ui="modern"] .mu-desk-branding .bs-tp__cap strong { font-size: 13.5px; color: #fff; }
    html[data-ui="modern"] .mu-desk-branding .bs-tp__cap span { font-size: 12px; line-height: 1.4; color: rgba(255, 255, 255, .62); }

    {{-- Wallpapers (the organization's own picture is content and keeps its colors) --}}
    html[data-ui="modern"] .mu-desk-branding .bs-wall { position: absolute; inset: 0; background: #2a2118 center / cover no-repeat; }
    html[data-ui="modern"] .mu-desk-branding[data-wall="painting"] .bs-wall { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}'); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="warm"] .bs-wall { background: radial-gradient(ellipse 40% 50% at 50% 25%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%), radial-gradient(ellipse 30% 40% at 30% 65%, rgba(170, 52, 40, .9), rgba(170, 52, 40, 0) 70%), radial-gradient(ellipse 30% 40% at 68% 66%, rgba(60, 96, 150, .9), rgba(60, 96, 150, 0) 70%), linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="lake"] .bs-wall { background: radial-gradient(ellipse 50% 18% at 30% 22%, rgba(34, 211, 238, .35), rgba(34, 211, 238, 0) 70%), radial-gradient(ellipse 80% 20% at 52% 70%, rgba(255, 176, 122, .5), rgba(255, 176, 122, 0) 70%), linear-gradient(180deg, #040915 0%, #16244a 38%, #4a3263 55%, #b8645a 64%, #e59a6a 70%, #1b2440 72%, #050b18 100%); }
    html[data-ui="modern"] .mu-desk-branding[data-wall="custom"] .bs-wall { background: var(--bs-pic, none) center / contain no-repeat #0b0b0e; }

    {{-- Glass, the same as every window of the modern view --}}
    html[data-ui="modern"] .mu-desk-branding :is(.bs-si, .bs-dock, .bs-win) {
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 16px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 16px));
        border: 1px solid rgba(255, 255, 255, .24); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .2), 0 .6em 1.6em rgba(0, 0, 0, .45); color: #fff;
    }

    {{-- Sign-in --}}
    html[data-ui="modern"] .mu-desk-branding .bs-si { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); width: 46%; display: grid; justify-items: center; gap: .35em; padding: .9em .9em 1em; border-radius: calc(var(--bs-r) * .05em + .5em); text-align: center; box-sizing: border-box; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--si { width: 2.6em; height: 2.6em; border-radius: calc(var(--bs-r) * .04em + .3em); }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--si b { font-size: 1.4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-si strong { font-size: 1.05em; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-si small { font-size: .62em; color: rgba(255, 255, 255, .72); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-si__field { display: block; width: 100%; height: 1.4em; border-radius: calc(var(--bs-r) * .03em + .15em); background: rgba(255, 255, 255, .14); border: 1px solid rgba(255, 255, 255, .22); box-sizing: border-box; }
    html[data-ui="modern"] .mu-desk-branding .bs-si__go { display: block; width: 100%; height: 1.5em; margin-top: .15em; border-radius: calc(var(--bs-r) * .03em + .15em); background: var(--bs-primary); transition: background .3s; }

    {{-- Browser tab --}}
    html[data-ui="modern"] .mu-desk-branding .bs-br { position: absolute; inset: 0; display: grid; grid-template-rows: auto auto minmax(0, 1fr); background: #1c1c1f; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__tabs { display: flex; align-items: flex-end; gap: .4em; padding: .7em .7em 0; background: #0e0e10; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__tab { display: flex; align-items: center; gap: .5em; min-width: 0; max-width: 64%; padding: .55em .8em; border-radius: .6em .6em 0 0; background: #1c1c1f; color: #fff; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__tab em { font-style: normal; font-size: .9em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__tab u { text-decoration: none; margin-left: auto; color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-desk-branding .bs-br__tab .bs-fav { --s: 1.5em; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__ghost { width: 22%; height: 1.6em; margin-bottom: .35em; border-radius: .5em; background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-desk-branding .bs-br__url { display: flex; align-items: center; gap: .5em; margin: .55em .7em; padding: .45em .8em; border-radius: 99px; background: #0e0e10; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-desk-branding .bs-br__url svg { width: .9em; height: .9em; flex: none; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__url em { font-style: normal; font-size: .78em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__page { display: grid; align-content: start; gap: .5em; padding: .5em .9em; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__page i { display: block; height: .6em; border-radius: .3em; background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-desk-branding .bs-br__page i:nth-child(1) { width: 70%; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__page i:nth-child(2) { width: 90%; }
    html[data-ui="modern"] .mu-desk-branding .bs-br__page i:nth-child(3) { width: 55%; }

    {{-- E-mail (a white message, as mail clients show it) --}}
    html[data-ui="modern"] .mu-desk-branding .bs-tp[data-bs-tp="mail"] .bs-tp__view { background: #e9ebee; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml { position: absolute; left: 9%; right: 9%; top: 9%; bottom: -4%; display: grid; grid-template-rows: auto minmax(0, 1fr) auto; border-radius: .5em; overflow: hidden; background: #fff; box-shadow: 0 .4em 1.4em rgba(0, 0, 0, .18); }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__head { display: flex; align-items: center; height: 2.6em; padding: 0 .9em; background: var(--bs-primary); color: var(--bs-on); transition: background .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__head img { max-height: 1.7em; max-width: 60%; border-radius: .2em; background: #fff; padding: .1em; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__head b { font-size: 1em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__body { display: grid; align-content: start; gap: .5em; padding: .9em; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__body i { display: block; height: .55em; border-radius: .3em; background: #d4d4d8; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__body i:first-child { width: 55%; height: .8em; background: #52525b; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__body i:nth-child(3) { width: 85%; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__body i:nth-child(4) { width: 62%; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__foot { padding: .6em .9em 1.4em; border-top: 1px solid #e4e4e7; }
    html[data-ui="modern"] .mu-desk-branding .bs-ml__foot i { display: block; width: 50%; height: .45em; border-radius: .3em; background: #e4e4e7; }

    {{-- Printed label (paper, black ink) --}}
    html[data-ui="modern"] .mu-desk-branding .bs-tp[data-bs-tp="label"] .bs-tp__view { background: repeating-linear-gradient(135deg, #1a1a1d 0 10px, #161618 10px 20px); }
    html[data-ui="modern"] .mu-desk-branding .bs-lb { position: absolute; left: 50%; top: 50%; width: 74%; aspect-ratio: 2 / 1; transform: translate(-50%, -50%) rotate(-3deg); display: grid; grid-template-columns: auto minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr); gap: .4em .7em; padding: .8em .9em;
        border-radius: .4em; background: #fafafa; color: #0b0b0f; box-shadow: 0 .6em 1.6em rgba(0, 0, 0, .55); }
    html[data-ui="modern"] .mu-desk-branding .bs-lb__org { grid-column: 1 / -1; font-size: .95em; font-weight: 800; letter-spacing: .02em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-lb__code { width: 3.4em; aspect-ratio: 1; align-self: start;
        background: conic-gradient(#0b0b0f 0 25%, #fafafa 0 50%, #0b0b0f 0 75%, #fafafa 0) 0 0 / .85em .85em; box-shadow: 0 0 0 .2em #0b0b0f inset; }
    html[data-ui="modern"] .mu-desk-branding .bs-lb__lines { display: grid; align-content: start; gap: .45em; }
    html[data-ui="modern"] .mu-desk-branding .bs-lb__lines i { display: block; height: .55em; background: #3f3f46; border-radius: .1em; }
    html[data-ui="modern"] .mu-desk-branding .bs-lb__lines i + i { width: 70%; background: #a1a1aa; }

    {{-- Classic view: all four colors and the corner radius --}}
    html[data-ui="modern"] .mu-desk-branding .bs-cl { position: absolute; inset: 0; display: grid; grid-template-columns: 22% minmax(0, 1fr); background: var(--bs-bg); transition: background .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__side { display: grid; align-content: start; gap: .5em; padding: .8em .6em; background: var(--bs-tint); border-right: 1px solid rgba(0, 0, 0, .08); transition: background .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--cl { width: 2em; height: 2em; margin-bottom: .3em; border-radius: calc(var(--bs-r) * .03em + .15em); background: var(--bs-primary); color: var(--bs-on); box-shadow: none; }
    html[data-ui="modern"] .mu-desk-branding .bs-logo--cl b { font-size: 1.1em; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__side i { display: block; height: .7em; border-radius: calc(var(--bs-r) * .02em + .1em); background: rgba(0, 0, 0, .14); }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__side i.is-on { background: var(--bs-primary); }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__main { display: grid; align-content: start; gap: .7em; padding: .9em; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__card { display: grid; gap: .45em; padding: .8em; border-radius: calc(var(--bs-r) * .06em); background: #fff; box-shadow: 0 .15em .5em rgba(0, 0, 0, .1); transition: border-radius .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__card i { display: block; height: .55em; border-radius: .3em; background: #d4d4d8; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__card i:first-child { width: 60%; background: #52525b; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__card--low i { width: 80%; background: #e4e4e7; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__row { display: flex; align-items: center; gap: .6em; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__btn { width: 5em; height: 1.6em; border-radius: calc(var(--bs-r) * .05em); background: var(--bs-primary); transition: background .3s, border-radius .3s; }
    html[data-ui="modern"] .mu-desk-branding .bs-cl__badge { width: 3em; height: 1.1em; border-radius: 99px; background: var(--bs-accent); transition: background .3s; }

    {{-- The modern desktop, drawn in em (its text size follows its width) --}}
    html[data-ui="modern"] .mu-desk-branding .bs-deskview { display: grid; gap: 14px; padding: 18px 20px 20px; }
    html[data-ui="modern"] .mu-desk-branding .bs-desk { position: relative; display: block; container-type: inline-size; aspect-ratio: 16 / 10; border-radius: 16px; overflow: hidden; border: 1px solid rgba(255, 255, 255, .22); box-shadow: 0 14px 34px rgba(0, 0, 0, .45); background: #2a2118; }
    html[data-ui="modern"] .mu-desk-branding .bs-desk > * { font-size: 1.8cqw; }
    html[data-ui="modern"] .mu-desk-branding .bs-clock { position: absolute; right: 2.2em; top: 1.2em; font-weight: 600; color: #fff; text-shadow: 0 1px 6px rgba(0, 0, 0, .7); }
    html[data-ui="modern"] .mu-desk-branding .bs-dock { position: absolute; z-index: 4; left: 1.2em; top: 50%; transform: translateY(-50%); display: grid; gap: .5em; padding: .6em; border-radius: 1.4em; width: var(--w0); --w0: 4.4em; --w1: 12em; --l0: 0em; --l1: 6.6em; overflow: visible; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk { position: relative; display: flex; align-items: center; gap: .6em; height: 3em; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk i { display: grid; place-items: center; flex: none; width: 3em; height: 3em; border-radius: 1em; background: rgba(255, 255, 255, .14); border: 1px solid rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-desk-branding .bs-dk:first-child i { background: #f4f4f5; color: #0b0b0f; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk i svg { width: 1.5em; height: 1.5em; }
    html[data-ui="modern"] .mu-desk-branding .bs-dk em { font-style: normal; font-size: 1.15em; max-width: var(--l0); overflow: hidden; opacity: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-tip { position: absolute; left: calc(100% + .9em); top: 50%; transform: translateY(-50%); display: none; padding: .35em .8em; border-radius: .6em; font-size: 1.1em; text-decoration: none; background: rgba(0, 0, 0, .8); border: 1px solid rgba(255, 255, 255, .25); color: #fff; z-index: 6; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="icons"] .bs-dock .bs-tip { display: block; animation: bs-tip 4.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="hover"] .bs-dock { animation: bs-grow 4.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding[data-dock="hover"] .bs-dock .bs-dk em { animation: bs-label 4.2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-desk-branding .bs-win { position: absolute; left: 7.2em; right: 2.4em; top: 4.2em; bottom: 3em; display: grid; grid-template-rows: auto minmax(0, 1fr); border-radius: 1.2em; overflow: hidden; }
    html[data-ui="modern"] .mu-desk-branding .bs-win__bar { display: flex; align-items: center; gap: .8em; padding: .6em 1em; border-bottom: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mu-desk-branding .bs-win__title { font-size: 1.05em; color: rgba(255, 255, 255, .85); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-dots { display: inline-flex; gap: .4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-dots i { width: .8em; height: .8em; border-radius: 50%; background: rgba(255, 255, 255, .35); }
    html[data-ui="modern"] .mu-desk-branding .bs-dots i:first-child { background: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-desk-branding .bs-win__body { display: grid; grid-template-columns: auto minmax(0, 1fr); min-height: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-subnav { position: relative; display: grid; align-content: start; gap: .35em; padding: .8em .6em; border-right: 1px solid rgba(255, 255, 255, .12); background: rgba(255, 255, 255, .04); width: var(--w0); --w0: 3.6em; --w1: 9.6em; --l0: 0em; --l1: 6em; overflow: visible; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="open"] .bs-subnav { --w0: 9.6em; --l0: 6em; }
    html[data-ui="modern"] .mu-desk-branding .bs-sn { position: relative; display: flex; align-items: center; gap: .6em; height: 2.1em; padding: 0 .5em; border-radius: .7em; white-space: nowrap; }
    html[data-ui="modern"] .mu-desk-branding .bs-sn i { flex: none; width: 1.2em; height: 1.2em; border-radius: .35em; background: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-desk-branding .bs-sn.is-on { background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-desk-branding .bs-sn em { font-style: normal; font-size: 1em; max-width: var(--l0); overflow: hidden; opacity: 0; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="open"] .bs-sn em { opacity: 1; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="icons"] .bs-subnav .bs-tip { display: block; animation: bs-tip 4.2s ease-in-out infinite; animation-delay: 1.4s; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="hover"] .bs-subnav { animation: bs-grow 4.2s ease-in-out infinite; animation-delay: 1.4s; }
    html[data-ui="modern"] .mu-desk-branding[data-menu="hover"] .bs-subnav .bs-sn em { animation: bs-label 4.2s ease-in-out infinite; animation-delay: 1.4s; }
    html[data-ui="modern"] .mu-desk-branding .bs-main { display: grid; align-content: start; gap: .7em; padding: 1.2em 1.4em; min-width: 0; }
    html[data-ui="modern"] .mu-desk-branding .bs-main > i { display: block; height: .8em; border-radius: .4em; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-desk-branding .bs-main > i:first-child { width: 45%; height: 1.4em; background: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-desk-branding .bs-main > i:nth-child(2) { width: 80%; }
    html[data-ui="modern"] .mu-desk-branding .bs-main > i:nth-child(3) { width: 62%; }
    html[data-ui="modern"] .mu-desk-branding .bs-main__tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .7em; margin-top: .4em; }
    html[data-ui="modern"] .mu-desk-branding .bs-main__tiles b { aspect-ratio: 4 / 3; border-radius: .8em; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .14); }

    {{-- The classic cards, restyled as chapters of the brand book --}}
    html[data-ui="modern"] [data-brand-form] { counter-reset: bs-chapter; }
    html[data-ui="modern"] [data-brand-controls] > .ds-card { counter-increment: bs-chapter; position: relative; border-radius: 22px; overflow: hidden; animation: bs-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    html[data-ui="modern"] [data-brand-controls] > .ds-card::after { content: counter(bs-chapter, decimal-leading-zero); position: absolute; right: 18px; top: 8px; font-size: 44px; font-weight: 800; letter-spacing: -.04em; line-height: 1; color: rgba(255, 255, 255, .07); pointer-events: none; }
    html[data-ui="modern"] [data-brand-card="brand"] #brand-project_name { font-size: 1.3rem; font-weight: 700; padding-top: .55rem; padding-bottom: .55rem; border-color: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker { width: 3rem; height: 3rem; padding: 0; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .7); background: transparent; cursor: pointer; overflow: hidden; transition: transform .2s; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker:hover { transform: scale(1.08) rotate(-4deg); }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-webkit-color-swatch-wrapper { padding: 0; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-webkit-color-swatch { border: 0; border-radius: 50%; }
    html[data-ui="modern"] [data-brand-controls] .brand-color-picker::-moz-color-swatch { border: 0; border-radius: 50%; }
    html[data-ui="modern"] [data-brand-controls] .brand-walls { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__name { color: #fff; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__view { border-color: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] [data-brand-controls] .brand-wall input:checked + .brand-wall__view { border-color: #fff; box-shadow: 0 0 0 3px rgba(255, 255, 255, .3), 0 0 26px rgba(255, 255, 255, .2); }
    html[data-ui="modern"] [data-brand-controls] .brand-wall input:focus-visible + .brand-wall__view,
    html[data-ui="modern"] [data-brand-controls] .brand-mode input:focus-visible + .brand-mode__view { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__tick { background: #f4f4f5; color: #0b0b0f; }
    html[data-ui="modern"] [data-brand-controls] .brand-wall__empty { color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] [data-brand-controls] .brand-mode__view { background: linear-gradient(160deg, #3f3f46, #18181b); }
    html[data-ui="modern"] [data-brand-controls] .brand-mode input:checked + .brand-mode__view { border-color: #fff; box-shadow: 0 0 0 3px rgba(255, 255, 255, .28); }
    html[data-ui="modern"] [data-brand-controls] > [data-brand-save] { position: sticky; bottom: 10px; z-index: 6; justify-content: space-between; padding: 12px 16px; border-radius: 18px;
        background: linear-gradient(160deg, rgba(10, 10, 12, .9), rgba(0, 0, 0, .94)); border: 1px solid rgba(255, 255, 255, .22); box-shadow: 0 14px 40px rgba(0, 0, 0, .5);
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); }
    html[data-ui="modern"] [data-brand-controls] > [data-brand-save] .ds-btn--primary { background: #f4f4f5 !important; color: #0b0b0f !important; border-color: #fff !important; }

    @media (max-width: 900px) {
        html[data-ui="modern"] .mu-desk-branding .bs-book__body { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .mu-desk-branding .bs-spec { grid-column: 1 / -1; }
        html[data-ui="modern"] .mu-desk-branding .bs-logo--hero { width: 96px; height: 96px; }
        html[data-ui="modern"] .mu-desk-branding .bs-logo--hero b { font-size: 46px; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-desk-branding .bs-book { padding: 18px; }
        html[data-ui="modern"] .mu-desk-branding .bs-book__body { grid-template-columns: minmax(0, 1fr); justify-items: start; }
        html[data-ui="modern"] .mu-desk-branding .bs-palette { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-desk-branding .bs-palette__cap { display: none; }
        html[data-ui="modern"] .mu-desk-branding .bs-clock { display: none; }
        html[data-ui="modern"] .mu-desk-branding .bs-points { padding: 16px; }
    }

    @keyframes bs-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } }
    @keyframes bs-grow { 0%, 22% { width: var(--w0); } 38%, 72% { width: var(--w1); } 88%, 100% { width: var(--w0); } }
    @keyframes bs-label { 0%, 22% { max-width: var(--l0); opacity: 0; } 38%, 72% { max-width: var(--l1); opacity: 1; } 88%, 100% { max-width: var(--l0); opacity: 0; } }
    @keyframes bs-tip { 0%, 20% { opacity: 0; transform: translate(-6px, -50%); } 32%, 70% { opacity: 1; transform: translate(0, -50%); } 84%, 100% { opacity: 0; transform: translate(-6px, -50%); } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-branding, html[data-ui="modern"] .mu-desk-branding *,
        html[data-ui="modern"] [data-brand-controls] > .ds-card { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-desk-branding[data-dock="icons"] .bs-dock .bs-tip,
        html[data-ui="modern"] .mu-desk-branding[data-menu="icons"] .bs-subnav .bs-tip { opacity: 1; }
    }
</style>

<script>
    // The stage sits at the top of the form, so its fields are parsed after this script: start once the page is read.
    (document.readyState === 'loading' ? function (fn) { document.addEventListener('DOMContentLoaded', fn); } : function (fn) { fn(); })(function () {
        const root = document.querySelector('[data-mu-desk="branding"]');
        const form = root ? root.closest('form') : null;
        if (!root || !form) return;
        const field = function (n) { const e = form.elements[n]; return e && typeof e.value === 'string' ? e.value : ''; };
        const isHex = function (v) { return /^#[0-9a-fA-F]{6}$/.test(String(v || '').trim()); };
        const each = function (sel, fn) { root.querySelectorAll(sel).forEach(fn); };
        const objectUrls = {};
        // Which previews a field reaches: those tiles light up when it changes.
        const reach = {
            project_name: ['hero', 'signin', 'tab', 'mail', 'label', 'desk'], project_tagline: ['hero', 'signin'], logo: ['hero', 'signin', 'mail', 'classic'], remove_logo: ['hero', 'signin', 'mail', 'classic'],
            favicon: ['hero', 'tab'], remove_favicon: ['hero', 'tab'], primary_color: ['hero', 'signin', 'mail', 'classic'], accent_color: ['hero', 'classic'], background_color: ['hero', 'classic'],
            sidebar_tint: ['hero', 'classic'], border_radius_px: ['hero', 'signin', 'classic'], wallpaper: ['signin', 'desk'], wallpaper_file: ['signin', 'desk'], remove_wallpaper: ['signin', 'desk'],
            dock_mode: ['desk'], menu_mode: ['desk']
        };
        const target = function (zone) {
            if (zone === 'hero') return root.querySelector('.bs-book');
            if (zone === 'desk') return root.querySelector('.bs-desk');
            const tile = root.querySelector('[data-bs-tp="' + zone + '"]');
            return tile ? tile.querySelector('.bs-tp__view') && tile : null;
        };
        function light(name) {
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            (reach[name] || []).forEach(function (zone) {
                const el = target(zone);
                if (!el || zone === 'hero') return;
                el.classList.remove('is-lit'); void el.offsetWidth; el.classList.add('is-lit');
            });
        }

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
            if (!isNaN(r)) {
                const rr = Math.max(0, Math.min(32, r));
                s.setProperty('--bs-r', rr);
                each('[data-bs-radius]', function (e) { e.textContent = String(rr); });
            }
            const name = field('project_name').trim() || 'DMS';
            each('[data-bs-name]', function (e) { e.textContent = name; });
            each('[data-bs-tagline]', function (e) { e.textContent = field('project_tagline'); });
            const letter = Array.from(name)[0].toUpperCase();
            each('[data-bs-mark], [data-bs-fav-mark]', function (e) { e.textContent = letter; });

            const logoBox = form.elements['remove_logo'];
            const removeLogo = logoBox && logoBox.checked;
            const firstLogo = root.querySelector('img[data-bs-logo]');
            const hasLogo = !removeLogo && !!(logoSrc || (firstLogo && firstLogo.getAttribute('src')));
            each('img[data-bs-logo]', function (e) { if (logoSrc) e.src = logoSrc; e.hidden = !hasLogo; });
            each('[data-bs-mark], [data-bs-mailname]', function (e) { e.hidden = hasLogo; });
            const favBox = form.elements['remove_favicon'];
            const firstFav = root.querySelector('img[data-bs-fav]');
            const hasFav = !(favBox && favBox.checked) && !!(favSrc || (firstFav && firstFav.getAttribute('src')));
            each('img[data-bs-fav]', function (e) { if (favSrc) e.src = favSrc; e.hidden = !hasFav; });
            each('[data-bs-fav-mark]', function (e) { e.hidden = hasFav; });

            const picked = form.querySelector('input[name="wallpaper"]:checked');
            if (wallSrc) s.setProperty('--bs-pic', 'url("' + wallSrc + '")');
            root.dataset.wall = (picked && picked.value) || root.dataset.wall;
            const dock = form.querySelector('input[name="dock_mode"]:checked');
            const menu = form.querySelector('input[name="menu_mode"]:checked');
            root.dataset.dock = (dock && dock.value) || root.dataset.dock;
            root.dataset.menu = (menu && menu.value) || root.dataset.menu;
        }
        function onEdit(e) {
            const n = e.target && e.target.name;
            if (n === 'logo') logoSrc = preview(e.target, 'logo') || logoSrc;
            if (n === 'favicon') favSrc = preview(e.target, 'favicon') || favSrc;
            if (n === 'wallpaper_file') wallSrc = preview(e.target, 'wall') || wallSrc;
            // The small color pickers write into the hex fields; light up for the field they target.
            const via = e.target && e.target.getAttribute ? e.target.getAttribute('data-target') : null;
            sync();
            if (e.type === 'change' || via || n === 'project_name' || n === 'project_tagline' || n === 'border_radius_px' || /_color$|sidebar_tint/.test(n || '')) light(via || n);
        }
        let lastLit = 0;
        form.addEventListener('input', function (e) { const t = Date.now(); if (t - lastLit < 350 && e.type === 'input') { sync(); return; } lastLit = t; onEdit(e); });
        form.addEventListener('change', onEdit);
        sync();
    });
</script>
