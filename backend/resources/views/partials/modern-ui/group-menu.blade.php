{{--
    Modern view: the app's menu card, beside the window, right of the dock (like the Areas card of Command Center). It lists
    the pages of the menu group that holds the current page, with small counts (App\Support\Navigation\ModernMenu::counts),
    the sub-pages of the open page, and the legacy pages under More. Hidden in the classic view, on the Overview home
    screen and below 1024px (phones and tablets keep the drawer menu).

    The same script makes the dock icons open their app's home screen (data-mu-home on the nav group) instead of opening
    the group, and shows the icon's name beside the dock while it is pointed at or focused.

    Input: $group (the active non-flat entry of AdminNavigation::visible(), or null).
--}}
@if ($group !== null)
    @php
        $gmItems = collect($group['items'] ?? []);
        $gmPrimary = $gmItems->reject(fn ($i) => ! empty($i['more']))->values();
        $gmMore = $gmItems->filter(fn ($i) => ! empty($i['more']))->values();
        $gmCounts = \App\Support\Navigation\ModernMenu::counts($gmItems->all());
        $gmHref = fn (array $i): string => route($i['route']).(empty($i['fragment']) ? '' : '#'.$i['fragment']);
    @endphp
    <nav class="mu-only mu-groupmenu" aria-label="Pages in this app" data-mu-group="{{ $group['key'] }}">
        <h2 class="mu-groupmenu__head"><x-icon :name="$group['icon']" :size="18" /> <span>{{ $group['label'] }}</span></h2>
        <ul class="mu-groupmenu__list">
            @foreach ($gmPrimary as $item)
                <li style="--i: {{ $loop->index }}">
                    <a class="mu-groupmenu__item {{ $item['active'] ? 'is-active' : '' }}" href="{{ $gmHref($item) }}" @if ($item['active']) aria-current="page" @endif>
                        @if (! empty($item['icon_raw']))
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="ds-icon" aria-hidden="true" focusable="false">{!! $item['icon_raw'] !!}</svg>
                        @else
                            <x-icon :name="$item['icon']" :size="17" />
                        @endif
                        <span class="mu-groupmenu__label">{{ $item['label'] }}</span>
                        @if (isset($gmCounts[$item['route']]))
                            <span class="mu-groupmenu__count" translate="no">{{ $gmCounts[$item['route']] }}</span>
                        @elseif (! empty($item['badge']))
                            <span class="mu-groupmenu__tag">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                    @if ($item['active'] && count($item['children'] ?? []) > 1)
                        <ul class="mu-groupmenu__sub">
                            @foreach ($item['children'] as $child)
                                <li><a href="{{ $gmHref($child) }}" class="{{ $child['active'] ? 'is-active' : '' }}" @if ($child['active']) aria-current="page" @endif>{{ $child['label'] }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
        @if ($gmMore->isNotEmpty())
            <details class="mu-groupmenu__more" @if ($gmMore->contains(fn ($i) => $i['active'])) open @endif>
                <summary><span>More</span> <x-icon name="chevron-down" :size="14" /></summary>
                <ul class="mu-groupmenu__list">
                    @foreach ($gmMore as $item)
                        <li style="--i: {{ $loop->index }}">
                            <a class="mu-groupmenu__item {{ $item['active'] ? 'is-active' : '' }}" href="{{ $gmHref($item) }}" @if ($item['active']) aria-current="page" @endif>
                                <x-icon :name="$item['icon']" :size="17" />
                                <span class="mu-groupmenu__label">{{ $item['label'] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </nav>
    <script>
        (function () {
            {{-- Moving between pages of the same app keeps the card still; it slides in only when another app opens. --}}
            var card = document.currentScript && document.currentScript.previousElementSibling;
            if (!card || !card.classList.contains('mu-groupmenu')) { return; }
            try {
                var key = card.getAttribute('data-mu-group');
                if (window.sessionStorage.getItem('dms-mu-group') === key) { card.classList.add('is-still'); }
                window.sessionStorage.setItem('dms-mu-group', key);
            } catch (error) { card.classList.remove('is-still'); }
        })();
    </script>
@endif
<script>
    (function () {
        if (window.__muGroupMenu) { return; }
        window.__muGroupMenu = true;
        var root = document.documentElement;
        var wide = function () { return root.dataset.ui === 'modern' && window.matchMedia('(min-width: 1024px)').matches; };
        var dockItem = function (node) { return node && node.closest ? node.closest('.ds-sidebar .ds-nav-summary, .ds-sidebar .ds-nav > ul > li > .ds-nav-link, .ds-sidebar .mu-home') : null; };

        {{-- A dock icon opens its app's home screen. --}}
        document.addEventListener('click', function (event) {
            var summary = event.target.closest ? event.target.closest('.ds-sidebar .ds-nav-summary') : null;
            if (!summary || !wide()) { return; }
            var home = summary.parentElement ? summary.parentElement.getAttribute('data-mu-home') : '';
            if (!home) { return; }
            event.preventDefault();
            window.location.assign(home);
        });

        {{-- The name of the dock icon, beside the dock. --}}
        var tip = null;
        var show = function (item) {
            if (!item || !wide()) { return; }
            var label = item.querySelector('.ds-nav-label, .ds-nav-text');
            if (!label) { return; }
            if (!tip) {
                tip = document.createElement('div');
                tip.className = 'mu-dock-tip';
                tip.setAttribute('aria-hidden', 'true');
                document.body.appendChild(tip);
            }
            var box = item.getBoundingClientRect();
            tip.textContent = label.textContent.trim();
            tip.style.top = Math.round(box.top + box.height / 2) + 'px';
            tip.style.left = Math.round(box.left + 54) + 'px';
            tip.classList.add('is-on');
        };
        var hide = function () { if (tip) { tip.classList.remove('is-on'); } };
        document.addEventListener('mouseover', function (event) { var item = dockItem(event.target); if (item) { show(item); } else { hide(); } });
        document.addEventListener('focusin', function (event) { var item = dockItem(event.target); if (item) { show(item); } else { hide(); } });
        document.addEventListener('scroll', hide, true);
        window.addEventListener('pagehide', hide);
    })();
</script>
<style>
    @media (min-width: 1024px) {
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu {
            display: flex !important; flex-direction: column; position: fixed; left: 86px; top: 56px; z-index: 45; width: 232px; max-height: calc(100vh - 78px);
            padding: 16px 10px 12px; overflow-y: auto; scrollbar-width: none; box-sizing: border-box; border-radius: 22px;
            background: linear-gradient(180deg, rgba(255, 255, 255, .12), rgba(14, 16, 24, .32)); border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .55); text-shadow: 0 1px 3px rgba(0, 0, 0, .55);
            box-shadow: 0 24px 60px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .35);
            backdrop-filter: blur(28px) saturate(170%); -webkit-backdrop-filter: blur(28px) saturate(170%);
            view-transition-name: mu-groupmenu; animation: mu-gm-in .55s var(--mu-ease) both;
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu::-webkit-scrollbar { display: none; }
        html[data-ui="modern"] body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 332px; }
        html[data-ui="modern"][data-mu-wide="1"] body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 324px; }
        {{-- A page's section menu that only repeats this card (marked by the layout script). --}}
        html[data-ui="modern"] body.admin-layout-shell .mu-same-as-card { display: none !important; }
    }
    @media (max-width: 1023.98px) {
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu { display: none !important; }
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__head { display: flex; align-items: center; gap: 10px; margin: 0 8px 12px; font-size: 15px; font-weight: 700; color: #fff; letter-spacing: 0; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__head .ds-icon { color: #fff; flex: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__head > span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 14px; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__list { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited) {
        display: flex; align-items: center; gap: 12px; min-height: 40px; padding: 0 12px; border-radius: 12px; border: 1px solid transparent;
        color: #d6dde6 !important; text-decoration: none !important; font-size: 13.5px; font-weight: 500;
        transition: background-color .15s ease, border-color .15s ease, color .15s ease, transform .2s var(--mu-ease);
    }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item .ds-icon { flex: none; color: #b8c4d2; transition: transform .2s var(--mu-ease), color .15s ease; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited):hover { background: rgba(255, 255, 255, .08); color: #fff !important; transform: translateX(3px); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:hover .ds-icon { transform: scale(1.16); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item.is-active:is(:link, :visited) { background: linear-gradient(160deg, rgba(255, 255, 255, .30), rgba(255, 255, 255, .12)); border-color: rgba(255, 255, 255, .38); border-top-color: rgba(255, 255, 255, .75); color: #fff !important; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .6), 0 0 22px rgba(255, 255, 255, .2); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item.is-active .ds-icon { color: #fff; filter: drop-shadow(0 0 5px rgba(255, 255, 255, .5)); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__label { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__count { flex: none; font-family: var(--mu-mono); font-size: 12px; color: #94a3b8; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__tag { flex: none; padding: 1px 7px; border-radius: 99px; font-size: 10.5px; background: rgba(255, 255, 255, .16); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__sub { list-style: none; display: grid; gap: 1px; margin: 3px 0 6px 20px; padding: 0 0 0 12px; border-left: 1px solid rgba(255, 255, 255, .24); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__sub a:is(:link, :visited) { display: block; padding: 6px 10px; border-radius: 9px; font-size: 12.5px; color: #aab6c4 !important; text-decoration: none !important; transition: background-color .15s ease, color .15s ease; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__sub a:is(:link, :visited):hover { background: rgba(255, 255, 255, .06); color: #fff !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__sub a.is-active:is(:link, :visited) { background: rgba(255, 255, 255, .14); color: #fff !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more { margin-top: 10px; padding-top: 8px; border-top: 1px solid rgba(255, 255, 255, .08); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more > summary { list-style: none; display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 12px; border-radius: 10px; cursor: pointer; font-size: 11.5px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: #94a3b8; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more > summary:hover { background: rgba(255, 255, 255, .06); color: #fff; }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more > summary .ds-icon { transition: transform .2s var(--mu-ease); }
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more[open] > summary .ds-icon { transform: rotate(180deg); }

    {{-- The card slides in when another app opens; its rows follow one after another. --}}
    html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:not(.is-still) .mu-groupmenu__list > li { animation: mu-gm-row .45s var(--mu-ease) both; animation-delay: calc(var(--i, 0) * 45ms + 140ms); }
    html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu.is-still { animation: none; }
    @keyframes mu-gm-in { from { opacity: 0; transform: translateX(-28px) scale(.96); filter: blur(8px); } }
    @keyframes mu-gm-row { from { opacity: 0; transform: translateX(-14px); } }

    {{-- The name tip of a dock icon. --}}
    html[data-ui="modern"] .mu-dock-tip {
        position: fixed; z-index: 60; padding: 6px 12px; border-radius: 10px; pointer-events: none; white-space: nowrap; opacity: 0; transform: translate(-8px, -50%) scale(.96);
        font-size: 12.5px; font-weight: 600; color: #fff; background: rgba(14, 16, 22, .94); border: 1px solid rgba(255, 255, 255, .16);
        box-shadow: 0 10px 30px rgba(0, 0, 0, .45), 0 0 16px rgba(var(--acc, 232, 238, 246), .18); transition: opacity .14s ease, transform .2s var(--mu-ease, ease);
    }
    html[data-ui="modern"] .mu-dock-tip.is-on { opacity: 1; transform: translate(0, -50%) scale(1); }
    {{-- ---- Collapsed by default (mouse screens): a slim glass icon column that opens into the full card when it is pointed at.
         Touch screens (no hover) keep the full card above. The contents keep one width, so nothing reflows while the glass grows. --}}
    @media (min-width: 1024px) and (hover: hover) {
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu {
            left: 82px; width: 58px; padding: 14px 8px 12px; overflow-x: hidden; z-index: 45;
            transition: width .22s cubic-bezier(.4, 0, .2, 1) .12s, box-shadow .25s ease .12s;
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu:is(:hover, :focus-within) {
            width: 232px; transition: width .42s cubic-bezier(.34, 1.56, .64, 1), box-shadow .3s ease;
            box-shadow: 0 34px 80px rgba(0, 0, 0, .5), inset 0 1px 0 rgba(255, 255, 255, .6), inset 0 0 38px rgba(255, 255, 255, .07);
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu > * { width: 212px; flex-shrink: 0; box-sizing: border-box; }
        html[data-ui="modern"] body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 154px; }
        html[data-ui="modern"][data-mu-wide="1"] body.admin-layout-shell:has(.mu-groupmenu) .ds-main { margin-left: 146px; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__head { margin: 0 0 12px; padding: 0 11px; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited) {
            width: 40px; padding: 0 11px; border-radius: 20px; overflow: hidden;
            transition: width .22s cubic-bezier(.4, 0, .2, 1) .12s, border-radius .22s ease .12s, background-color .15s ease, border-color .15s ease, color .15s ease, transform .2s var(--mu-ease);
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) a.mu-groupmenu__item:is(:link, :visited) {
            width: 100%; border-radius: 12px; transition: width .42s cubic-bezier(.34, 1.56, .64, 1), border-radius .3s ease, background-color .15s ease, border-color .15s ease, color .15s ease, transform .2s var(--mu-ease);
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu a.mu-groupmenu__item:is(:link, :visited):hover { transform: none; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) a.mu-groupmenu__item:is(:link, :visited):hover { transform: translateX(3px); }
        {{-- Names, counts and tags slide in from the left, row after row. --}}
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu :is(.mu-groupmenu__head > span, .mu-groupmenu__label, .mu-groupmenu__count, .mu-groupmenu__tag) { opacity: 0; transform: translateX(-12px); transition: opacity .12s ease, transform .12s ease; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) :is(.mu-groupmenu__head > span, .mu-groupmenu__label, .mu-groupmenu__count, .mu-groupmenu__tag) {
            opacity: 1; transform: none; transition: opacity .3s ease calc(var(--i, 0) * 30ms + 110ms), transform .42s var(--mu-ease) calc(var(--i, 0) * 30ms + 110ms);
        }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__head > span { transition-delay: 90ms; }
        {{-- Sub-pages and More only exist in the open card. --}}
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__sub { max-height: 0; margin: 0; overflow: hidden; opacity: 0; transition: max-height .25s ease, opacity .15s ease; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__sub { max-height: 360px; margin: 3px 0 6px 20px; opacity: 1; transition: max-height .5s ease .12s, opacity .3s ease .2s; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu__more { max-height: 0; margin: 0; padding: 0; overflow: hidden; opacity: 0; border-top-color: transparent; transition: max-height .25s ease, opacity .15s ease; }
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu:is(:hover, :focus-within) .mu-groupmenu__more { max-height: 600px; margin-top: 10px; padding-top: 8px; opacity: 1; border-top-color: rgba(255, 255, 255, .14); transition: max-height .5s ease .12s, opacity .3s ease .25s; }
        {{-- The expanded dock already shows the names, so its tip steps aside. --}}
        html[data-ui="modern"] body.admin-layout-shell:has(.ds-sidebar:is(:hover, :focus-within)) ~ .mu-dock-tip,
        html[data-ui="modern"] body:has(.ds-sidebar:is(:hover, :focus-within)) .mu-dock-tip { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu,
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu *,
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar,
        html[data-ui="modern"] body.admin-layout-shell .ds-sidebar * { transition: none !important; transition-delay: 0s !important; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] body.admin-layout-shell .mu-only.mu-groupmenu,
        html[data-ui="modern"] body.admin-layout-shell .mu-groupmenu .mu-groupmenu__list > li { animation: none !important; }
        html[data-ui="modern"] .mu-dock-tip { transition: none; }
    }
</style>
