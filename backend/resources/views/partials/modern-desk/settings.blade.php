{{--
    Modern view, Settings: "System Preferences". Included by admin/settings-hub.blade.php, so it reads that view's $categories
    (App\Support\Navigation\SettingsCatalog::visible, already filtered by the signed-in person's permissions and the target
    route's own middleware). One tile per entry, each linking to the same URL as the classic list. The account card shows the
    signed-in person's own name and role names only. Shown only in the modern view (.mu-only).
--}}
@php
    $muUser = auth()->user();
    $muName = trim((string) ($muUser?->name ?? ''));
    $muParts = preg_split('/\s+/', $muName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $muInitials = mb_strtoupper(mb_substr($muParts[0] ?? '?', 0, 1).(count($muParts) > 1 ? mb_substr(end($muParts), 0, 1) : ''));
    $muRoles = $muUser ? $muUser->roles()->pluck('name')->filter()->take(3)->implode(', ') : '';

    // Deterministic colors: every category owns one gradient, picked from its key.
    $muGradients = [
        ['#60a5fa', '#2563eb'], ['#f472b6', '#db2777'], ['#34d399', '#059669'], ['#fbbf24', '#d97706'],
        ['#a78bfa', '#7c3aed'], ['#fb7185', '#e11d48'], ['#22d3ee', '#0891b2'], ['#a3e635', '#65a30d'],
        ['#fb923c', '#ea580c'], ['#94a3b8', '#475569'], ['#e879f9', '#a21caf'], ['#2dd4bf', '#0d9488'],
    ];
    $muTiles = [];
    $muPending = false;
    foreach ($categories as $muCat) {
        if (($muCat['entries'] ?? []) === []) { $muPending = true; continue; }
        $muG = $muGradients[crc32((string) $muCat['key']) % count($muGradients)];
        foreach ($muCat['entries'] as $muEntry) {
            $muTiles[] = ['entry' => $muEntry, 'cat' => (string) $muCat['title'], 'g' => $muG];
        }
    }
@endphp

<section class="mu-only mu-desk-settings" data-mu-desk="settings" aria-label="System Preferences">
    <header class="mu-settings-account">
        <span class="mu-settings-avatar" aria-hidden="true" translate="no">{{ $muInitials }}</span>
        <div class="mu-settings-who">
            <strong translate="no">{{ $muName !== '' ? $muName : '–' }}</strong>
            <span class="mu-settings-role">@if ($muRoles !== '')<span translate="no">{{ $muRoles }}</span>@else<span>Administrator</span>@endif</span>
        </div>
        <a class="mu-settings-profile" href="{{ route('admin.profile') }}"><x-icon name="user-cog" :size="16" /> <span>My profile and MFA</span></a>
        @if (count($muTiles) > 0)
            <ul class="mu-settings-counts">
                <li><strong translate="no">{{ count($muTiles) }}</strong> <span>Settings pages you can open</span></li>
                <li><strong translate="no">{{ count($categories) - ($muPending ? collect($categories)->filter(fn ($c) => ($c['entries'] ?? []) === [])->count() : 0) }}</strong> <span>Categories</span></li>
            </ul>
        @endif
    </header>

    @if (count($muTiles) > 0)
        <div class="mu-settings-search">
            <x-icon name="search" :size="22" />
            <label class="sr-only" for="mu-settings-q">Search settings</label>
            <input id="mu-settings-q" type="search" autocomplete="off" placeholder="Search settings" data-mu-settings-q>
        </div>

        <div class="mu-settings-grid" data-mu-settings-grid>
            @foreach ($muTiles as $i => $t)
                @php $e = $t['entry']; @endphp
                <a class="mu-settings-tile" href="{{ $e['url'] }}" style="--i: {{ $i }}; --g1: {{ $t['g'][0] }}; --g2: {{ $t['g'][1] }}" data-mu-settings-tile data-text="{{ strtolower($e['label'].' '.$e['description'].' '.$e['keywords'].' '.$t['cat']) }}">
                    <span class="mu-settings-icon"><x-icon :name="$e['icon']" :size="28" /></span>
                    <span class="mu-settings-text">
                        <strong>{{ $e['label'] }}</strong>
                        <span class="mu-settings-desc">{{ $e['description'] }}</span>
                        <span class="mu-settings-cat">{{ $t['cat'] }}</span>
                    </span>
                </a>
            @endforeach
        </div>
        <p class="mu-settings-none" data-mu-settings-none hidden><x-icon name="search" :size="20" /> <span>No settings match</span></p>
    @else
        <p class="mu-settings-none mu-settings-none--static"><x-icon name="lock-keyhole" :size="20" /> <span>Nothing to configure with your permissions</span></p>
    @endif
</section>

<script>
    (function () {
        var grid = document.querySelector('[data-mu-settings-grid]');
        if (!grid || grid.dataset.muReady) return;
        grid.dataset.muReady = '1';
        var box = document.querySelector('[data-mu-settings-q]');
        var none = document.querySelector('[data-mu-settings-none]');
        var tiles = Array.prototype.slice.call(grid.querySelectorAll('[data-mu-settings-tile]'));
        box.addEventListener('input', function () {
            var q = box.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
            var shown = 0;
            tiles.forEach(function (t) {
                var text = t.getAttribute('data-text') || '';
                var ok = q.every(function (w) { return text.indexOf(w) >= 0; });
                t.hidden = !ok;
                if (ok) shown++;
            });
            none.hidden = shown > 0;
        });
        // Subtle 3D tilt toward the pointer; skipped for reduced motion and for touch.
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        tiles.forEach(function (t) {
            t.addEventListener('pointermove', function (e) {
                if (e.pointerType === 'touch') return;
                var r = t.getBoundingClientRect();
                var x = (e.clientX - r.left) / r.width - .5;
                var y = (e.clientY - r.top) / r.height - .5;
                t.style.setProperty('--ry', (x * 9).toFixed(2) + 'deg');
                t.style.setProperty('--rx', (-y * 9).toFixed(2) + 'deg');
            });
            t.addEventListener('pointerleave', function () {
                t.style.removeProperty('--rx');
                t.style.removeProperty('--ry');
            });
        });
    })();
</script>

<style>
    {{-- The tiles replace the classic header, counters, filter and category cards, but only when every category has pages (otherwise the classic list keeps the "not available yet" notes). --}}
    @if (count($muTiles) > 0 && ! $muPending)
    html[data-ui="modern"] .mu-desk-settings ~ :is(.ds-page-header, .ds-stats, .hub-filter, [data-settings-hub], #hub-none) { display: none !important; }
    @endif

    html[data-ui="modern"] .mu-only.mu-desk-settings { display: grid !important; gap: 18px; margin-bottom: 18px; color: #e8eef5; animation: mu-settings-in .45s cubic-bezier(.2, .8, .2, 1) both; }
    @keyframes mu-settings-in { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }

    {{-- Account card --}}
    html[data-ui="modern"] .mu-settings-account { display: flex; align-items: center; flex-wrap: wrap; gap: 16px; padding: 18px 22px; border-radius: 22px; border: 1px solid rgba(255, 255, 255, .14); background: linear-gradient(160deg, rgba(40, 52, 70, .55), rgba(10, 14, 22, .6)); box-shadow: 0 16px 40px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-settings-avatar { display: grid; place-items: center; width: 64px; height: 64px; border-radius: 50%; font-size: 1.4rem; font-weight: 700; color: #fff; background: linear-gradient(145deg, #60a5fa, #7c3aed); box-shadow: 0 8px 22px rgba(96, 120, 255, .45), inset 0 1px 0 rgba(255, 255, 255, .35); animation: mu-settings-pop .6s cubic-bezier(.3, 1.5, .5, 1) both .1s; }
    @keyframes mu-settings-pop { from { transform: scale(.4); opacity: 0; } to { transform: none; opacity: 1; } }
    html[data-ui="modern"] .mu-settings-who { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .mu-settings-who strong { font-size: 1.2rem; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-settings-role { font-size: 13.5px; color: #a9b8c8; }
    html[data-ui="modern"] .mu-settings-profile { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; font-weight: 600; color: #f1f5f9 !important; text-decoration: none; border: 1px solid rgba(255, 255, 255, .18); background: rgba(255, 255, 255, .06); transition: background .18s, border-color .18s, transform .18s; }
    html[data-ui="modern"] .mu-settings-profile:hover { background: rgba(var(--acc), .2); border-color: rgba(var(--acc), .7); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-settings-counts { list-style: none; display: flex; flex-wrap: wrap; gap: 6px 22px; margin: 0 0 0 auto; padding: 0; font-size: 13.5px; color: #a9b8c8; }
    html[data-ui="modern"] .mu-settings-counts strong { font-size: 1.15rem; color: #fff; font-variant-numeric: tabular-nums; margin-right: 4px; }

    {{-- Search --}}
    html[data-ui="modern"] .mu-settings-search { display: flex; align-items: center; gap: 14px; padding: 0 22px; height: 60px; border-radius: 18px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(8, 12, 20, .55); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); transition: border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-settings-search:focus-within { border-color: rgba(var(--acc), .85); box-shadow: 0 0 0 4px rgba(var(--acc), .18), 0 10px 30px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-settings-search .ds-icon { flex: none; color: #cbd5e1; }
    html[data-ui="modern"] .mu-settings-search input { flex: 1 1 auto; min-width: 0; height: 100%; padding: 0; border: 0; outline: 0; background: none; box-shadow: none; color: #f8fafc; font: inherit; font-size: 1.15rem; }
    html[data-ui="modern"] .mu-settings-search input::placeholder { color: #8b9bb0; }

    {{-- Tile grid --}}
    html[data-ui="modern"] .mu-settings-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 290px), 1fr)); gap: 16px; perspective: 1100px; }
    html[data-ui="modern"] .mu-settings-tile[hidden] { display: none; }
    html[data-ui="modern"] .mu-settings-tile {
        --rx: 0deg; --ry: 0deg;
        display: flex; align-items: flex-start; gap: 16px; padding: 18px; border-radius: 22px; min-width: 0;
        color: #eef2f7 !important; text-decoration: none; border: 1px solid rgba(255, 255, 255, .13);
        background: linear-gradient(160deg, rgba(34, 44, 60, .62), rgba(10, 14, 22, .66));
        box-shadow: 0 12px 30px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .08);
        transform: rotateX(var(--rx)) rotateY(var(--ry)); transform-style: preserve-3d;
        transition: transform .18s ease-out, border-color .2s, box-shadow .2s;
        animation: mu-settings-flip .65s cubic-bezier(.2, .8, .2, 1) both; animation-delay: calc(min(var(--i), 30) * 28ms + 120ms);
    }
    @keyframes mu-settings-flip { from { opacity: 0; transform: perspective(900px) rotateX(-70deg) translateY(18px) scale(.92); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-settings-tile:hover, html[data-ui="modern"] .mu-settings-tile:focus-visible { border-color: rgba(255, 255, 255, .38); box-shadow: 0 22px 44px rgba(0, 0, 0, .4), 0 0 26px color-mix(in srgb, var(--g1) 35%, transparent); outline: 0; }
    html[data-ui="modern"] .mu-settings-icon { flex: none; display: grid; place-items: center; width: 56px; height: 56px; border-radius: 16px; color: #fff; background: linear-gradient(145deg, var(--g1), var(--g2)); box-shadow: 0 8px 18px color-mix(in srgb, var(--g2) 55%, transparent), inset 0 1px 0 rgba(255, 255, 255, .4); transform: translateZ(24px); transition: transform .25s cubic-bezier(.3, 1.6, .5, 1); }
    html[data-ui="modern"] .mu-settings-tile:hover .mu-settings-icon { transform: translateZ(34px) scale(1.08) rotate(-4deg); }
    html[data-ui="modern"] .mu-settings-text { display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .mu-settings-text strong { font-size: 1.02rem; color: #fff; line-height: 1.3; }
    html[data-ui="modern"] .mu-settings-desc { font-size: 13px; line-height: 1.45; color: #b4c1d0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    html[data-ui="modern"] .mu-settings-cat { margin-top: 3px; font-size: 11.5px; letter-spacing: .02em; color: #8b9bb0; }

    html[data-ui="modern"] .mu-settings-none { display: flex; align-items: center; justify-content: center; gap: 10px; margin: 8px 0; padding: 30px; border-radius: 18px; border: 1px dashed rgba(255, 255, 255, .2); font-size: 15px; color: #cbd5e1; }
    html[data-ui="modern"] .mu-settings-none[hidden] { display: none; }

    @media (max-width: 700px) {
        html[data-ui="modern"] .mu-settings-account { padding: 16px; }
        html[data-ui="modern"] .mu-settings-counts { margin-left: 0; width: 100%; }
        html[data-ui="modern"] .mu-settings-search { height: 54px; padding: 0 16px; }
        html[data-ui="modern"] .mu-settings-grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-settings, html[data-ui="modern"] .mu-desk-settings * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-settings-tile, html[data-ui="modern"] .mu-settings-icon { transform: none !important; }
    }
</style>
