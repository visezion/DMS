{{--
    Modern view, Software and updates: an "App Store" home. Included by admin/packages.blade.php, so it reads that view's data
    ($packages, $versionsByPackage, $deploymentJobs, $versionsById, $typeCounts, $typeLabels ...). Real data only.
    The classic page keeps working underneath: the search box and the type chips here drive the classic filter (same input and
    chips, hidden in this view), the buttons are the page's own buttons, and every package with its Delete form stays in the
    "All software" grid below.
--}}
@php
    $muPackages = $packages->getCollection();
    $muTypeLabels = $typeLabels ?? [];
    $muTypeCounts = $muPackages
        ->countBy(fn ($p) => strtolower((string) ($p->package_type ?: 'custom')))
        ->sortKeys();

    // Deployments per package, from the deployment jobs the page already loaded.
    $muDeployed = [];
    foreach (collect($deploymentJobs ?? []) as $muJob) {
        $muPayload = is_array($muJob->payload) ? $muJob->payload : [];
        $muVid = (string) ($muPayload['package_version_id'] ?? '');
        $muPid = $muVid === '' ? '' : (string) optional(($versionsById ?? collect())->get($muVid))->package_id;
        if ($muPid !== '') {
            $muDeployed[$muPid] = ($muDeployed[$muPid] ?? 0) + 1;
        }
    }

    // One tile per package: a gradient whose hue comes from the name, so the same app always has the same colors.
    $muCard = function ($p) use ($versionsByPackage, $muDeployed, $muTypeLabels): array {
        $name = trim((string) $p->name);
        $words = preg_split('/[\s\-_.]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = count($words) > 1
            ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1)
            : mb_substr($name !== '' ? $name : '?', 0, 2);
        $hue = crc32(strtolower($name)) % 360;
        $type = strtolower((string) ($p->package_type ?: 'custom'));
        $versions = collect($versionsByPackage->get($p->id, collect()));

        return [
            'id' => $p->id,
            'name' => $name,
            'publisher' => trim((string) $p->publisher),
            'initials' => mb_strtoupper($initials),
            'h1' => $hue,
            'h2' => ($hue + 48) % 360,
            'type' => $type,
            'typeLabel' => $muTypeLabels[$type] ?? \Illuminate\Support\Str::headline(str_replace('_', ' ', $type)),
            'version' => optional($versions->first())->version,
            'versions' => $versions->count(),
            'deployments' => (int) ($muDeployed[$p->id] ?? 0),
            'search' => strtolower(trim(implode(' ', [$p->name, $p->slug, $p->publisher, $p->package_type]))),
            'url' => route('admin.packages.show', $p->id),
            'updated' => $p->updated_at,
        ];
    };
    $muAll = $muPackages->map($muCard)->values();
    $muFeatured = $muAll->sortByDesc(fn (array $c) => $c['updated']?->getTimestamp() ?? 0)->first();
    $muPopular = $muAll->sortBy([['deployments', 'desc'], ['versions', 'desc'], ['name', 'asc']])->take(8)->values();
@endphp

<section class="mu-only mu-desk-software" data-mu-desk="software" aria-label="App Store">
    <div class="mu-software-glow" aria-hidden="true"></div>
    <header class="mu-software-title">
        <h2>Software Packages</h2>
        <p>Software you deploy</p>
    </header>

    {{-- Search: a large pill that drives the page's own search box (the classic one is hidden in this view). --}}
    <form class="mu-software-search" role="search" data-mu-software-form>
        <x-icon name="search" :size="22" />
        <input type="search" id="mu-software-q" autocomplete="off" aria-label="{{ \App\Support\Admin\UiText::t('Search software by name, publisher, type, or slug') }}" placeholder="{{ \App\Support\Admin\UiText::t('Search software by name, publisher, type, or slug') }}" />
    </form>

    {{-- Categories: the package types this page knows, as capsules (they press the page's own type chips). --}}
    <nav class="mu-software-caps" aria-label="{{ \App\Support\Admin\UiText::t('Package Type') }}">
        <button type="button" class="mu-software-cap is-active" data-mu-software-type="all"><span>All software</span> <span class="mu-software-cap__n" translate="no">{{ $muPackages->count() }}</span></button>
        @foreach ($muTypeCounts as $muType => $muCount)
            <button type="button" class="mu-software-cap" data-mu-software-type="{{ $muType }}"><span translate="no">{{ $muTypeLabels[$muType] ?? \Illuminate\Support\Str::headline(str_replace('_', ' ', $muType)) }}</span> <span class="mu-software-cap__n" translate="no">{{ $muCount }}</span></button>
        @endforeach
    </nav>

    {{-- The page's actions. --}}
    <div class="mu-software-actions">
        <a class="mu-software-btn" href="{{ route('admin.packages.catalog') }}"><x-icon name="layout-grid" :size="17" /> <span>App catalog</span></a>
        <a class="mu-software-btn" href="{{ route('admin.packages.import.form') }}"><x-icon name="download" :size="17" /> <span>Import from URL</span></a>
        <button type="button" class="mu-software-btn mu-software-btn--primary" data-open-package-modal><x-icon name="plus" :size="17" /> <span>Create Package</span></button>
    </div>

    @if ($muFeatured)
        {{-- Featured: the package that changed most recently. --}}
        <article class="mu-software-featured" data-mu-software-card data-type="{{ $muFeatured['type'] }}" data-search="{{ $muFeatured['search'] }}" style="--h1: {{ $muFeatured['h1'] }}; --h2: {{ $muFeatured['h2'] }}">
            <div class="mu-software-featured__art" aria-hidden="true"><span translate="no">{{ $muFeatured['initials'] }}</span></div>
            <div class="mu-software-featured__text">
                <p class="mu-software-eyebrow"><x-icon name="sparkles" :size="15" /> <span>Featured</span></p>
                <h3 translate="no">{{ $muFeatured['name'] }}</h3>
                <p class="mu-software-pub">@if ($muFeatured['publisher'] !== '')<span translate="no">{{ $muFeatured['publisher'] }}</span>@else<span>Unknown publisher</span>@endif</p>
                <p class="mu-software-meta">
                    <span class="mu-software-pill" translate="no">{{ $muFeatured['typeLabel'] }}</span>
                    <span class="mu-software-pill"><span>Latest</span> <span translate="no">{{ $muFeatured['version'] ?: '-' }}</span></span>
                    @if ($muFeatured['updated'])<span class="mu-software-pill"><span>Updated</span> <span translate="no">{{ $muFeatured['updated']->isoFormat('YYYY-MM-DD') }}</span></span>@endif
                </p>
                <a class="mu-software-btn mu-software-btn--primary mu-software-open" href="{{ $muFeatured['url'] }}"><span>Open</span> <x-icon name="arrow-right" :size="16" /></a>
            </div>
        </article>

        {{-- Popular: the most deployed packages first, then the ones with the most versions. --}}
        <div class="mu-software-head"><h3>Popular</h3><span class="mu-software-head__rule"></span></div>
        <div class="mu-software-row">
            @foreach ($muPopular as $muI => $c)
                <article class="mu-software-app" data-mu-software-card data-type="{{ $c['type'] }}" data-search="{{ $c['search'] }}" style="--h1: {{ $c['h1'] }}; --h2: {{ $c['h2'] }}; --i: {{ $muI }}">
                    <div class="mu-software-tile" aria-hidden="true"><span translate="no">{{ $c['initials'] }}</span></div>
                    <h4 translate="no" title="{{ $c['name'] }}">{{ $c['name'] }}</h4>
                    <p class="mu-software-pub">@if ($c['publisher'] !== '')<span translate="no">{{ $c['publisher'] }}</span>@else<span>Unknown publisher</span>@endif</p>
                    <p class="mu-software-ver"><span translate="no">{{ $c['version'] ?: '-' }}</span> <span class="mu-software-dep"><span translate="no">{{ $c['deployments'] }}</span> <span>Deployments</span></span></p>
                    <a class="mu-software-btn mu-software-open" href="{{ $c['url'] }}"><span>Open</span></a>
                </article>
            @endforeach
        </div>
        <p class="mu-software-none" data-mu-software-none hidden><x-icon name="search" :size="18" /> <span>No software matches the current filter</span></p>

        <div class="mu-software-head"><h3>All software</h3><span class="mu-software-head__rule"></span></div>
    @endif
</section>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="software"]');
        if (!root || root.dataset.ready) return;
        root.dataset.ready = '1';
        var classicInput = document.getElementById('package-catalog-search');
        var input = document.getElementById('mu-software-q');
        var caps = Array.prototype.slice.call(root.querySelectorAll('[data-mu-software-type]'));
        var cards = Array.prototype.slice.call(root.querySelectorAll('[data-mu-software-card]'));
        var none = root.querySelector('[data-mu-software-none]');
        var type = 'all';
        var norm = function (v) { return (v || '').toString().toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, ' ').trim(); };
        var apply = function () {
            var q = norm(input ? input.value : '');
            var shown = 0;
            cards.forEach(function (c) {
                var ok = (type === 'all' || c.dataset.type === type) && (q === '' || norm(c.dataset.search).indexOf(q) !== -1);
                c.classList.toggle('is-off', !ok);
                if (ok) shown++;
            });
            if (none) none.hidden = shown !== 0 || cards.length === 0;
            if (classicInput) {
                classicInput.value = input ? input.value : '';
                classicInput.dispatchEvent(new Event('input', { bubbles: true }));
            }
        };
        if (input) {
            input.addEventListener('input', apply);
            input.addEventListener('search', apply);
        }
        var form = root.querySelector('[data-mu-software-form]');
        if (form) form.addEventListener('submit', function (e) { e.preventDefault(); apply(); });
        caps.forEach(function (cap) {
            cap.addEventListener('click', function () {
                type = cap.dataset.muSoftwareType;
                caps.forEach(function (x) { x.classList.toggle('is-active', x === cap); });
                var chip = document.querySelector('[data-package-filter="' + type + '"]');
                if (chip) chip.click();
                apply();
            });
        });
    })();
</script>

<style>
    {{-- What the desk replaces is hidden in the modern view: the page header (the desk has its own title and the same buttons), the three
         counters and the search card (the desk's search and capsules press them). The package grid with Open and Delete stays. --}}
    html[data-ui="modern"] .package-library > .ds-page-header,
    html[data-ui="modern"] .package-library > .ds-stats,
    html[data-ui="modern"] .package-library > .ds-card:has(#package-catalog-search) { display: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-desk-software .mu-software-title { background: none !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-desk-software .mu-software-search input { flex: 1 1 auto; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; border-radius: 0 !important; color: #fff; font-size: 1.1rem; }
    html[data-ui="modern"] .mu-software-title { text-align: center; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-software-title h2 { margin: 0; font-size: 2.9rem; font-weight: 700; letter-spacing: -.02em; color: #fff; text-shadow: 0 0 30px rgba(var(--acc), .8), 0 0 80px rgba(var(--acc), .45); }
    html[data-ui="modern"] .mu-software-title p { margin: 4px 0 0; font-size: 15px; color: #b6c2d0; }

    html[data-ui="modern"] .mu-only.mu-desk-software { position: relative; display: grid !important; gap: 22px; justify-items: center; margin: 0 0 26px; color: #e8eef5; }
    html[data-ui="modern"] .mu-desk-software > * { position: relative; }
    html[data-ui="modern"] .mu-software-glow { position: absolute !important; left: 50%; top: -120px; width: min(900px, 100%); height: 320px; transform: translateX(-50%); pointer-events: none; z-index: 0; background: radial-gradient(closest-side, rgba(var(--acc), .32), transparent); filter: blur(14px); animation: mu-software-breathe 6s ease-in-out infinite; }
    @keyframes mu-software-breathe { 50% { opacity: .6; transform: translateX(-50%) scale(1.08); } }
    html[data-ui="modern"] .mu-desk-software > :not(.mu-software-glow) { z-index: 1; }

    html[data-ui="modern"] .mu-software-search { display: flex; align-items: center; gap: 14px; width: min(720px, 100%); padding: 0 26px; height: 60px; border-radius: 99px; background: rgba(12, 12, 20, .62); border: 1px solid rgba(255, 255, 255, .2); -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 18px 44px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .1); transition: border-color .2s, box-shadow .2s, transform .2s; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-software-search:focus-within { border-color: rgb(var(--acc)); box-shadow: 0 18px 44px rgba(0, 0, 0, .38), 0 0 0 4px rgba(var(--acc), .22), 0 0 34px rgba(var(--acc), .35); transform: scale(1.012); }
    html[data-ui="modern"] .mu-software-search .ds-icon { flex: none; color: rgb(var(--acc)); }
    html[data-ui="modern"] body.admin-layout-shell .mu-software-search input[type="search"] { flex: 1 1 auto; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; border-radius: 0 !important; color: #fff; font-size: 1.1rem; }
    @keyframes mu-software-drop { from { opacity: 0; transform: translateY(-16px) scale(.96); } to { opacity: 1; transform: none; } }

    html[data-ui="modern"] .mu-software-caps { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards .08s; }
    html[data-ui="modern"] .mu-software-cap { display: inline-flex; align-items: center; gap: 9px; padding: 8px 18px; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 600; color: #dbe4ee; cursor: pointer; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .16); transition: background .2s, border-color .2s, transform .2s, color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-software-cap:hover { transform: translateY(-2px); border-color: rgba(var(--acc), .7); }
    html[data-ui="modern"] .mu-software-cap.is-active { background: rgb(var(--acc)); color: var(--acc-on, #fff); border-color: transparent; box-shadow: 0 8px 26px rgba(var(--acc), .45); }
    html[data-ui="modern"] .mu-software-cap__n { font-size: 12px; padding: 1px 8px; border-radius: 99px; background: rgba(0, 0, 0, .28); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-software-cap.is-active .mu-software-cap__n { background: rgba(0, 0, 0, .22); }

    html[data-ui="modern"] .mu-software-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards .14s; }
    html[data-ui="modern"] .mu-software-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 9px 20px; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; color: #f1f5f9 !important; text-decoration: none; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); transition: transform .2s, background .2s, border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-software-btn:hover { transform: translateY(-2px); border-color: rgba(var(--acc), .8); box-shadow: 0 10px 26px rgba(0, 0, 0, .35), 0 0 20px rgba(var(--acc), .3); }
    html[data-ui="modern"] .mu-software-btn--primary { background: rgb(var(--acc)); border-color: transparent; color: var(--acc-on, #fff) !important; box-shadow: 0 8px 26px rgba(var(--acc), .4); }

    html[data-ui="modern"] .mu-software-featured { display: grid; grid-template-columns: 220px minmax(0, 1fr); align-items: center; gap: 34px; width: min(1000px, 100%); padding: 26px 34px; border-radius: 28px; overflow: hidden; background: linear-gradient(120deg, hsla(var(--h1), 70%, 40%, .38), rgba(12, 12, 20, .72) 62%); border: 1px solid rgba(255, 255, 255, .18); -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px); box-shadow: 0 26px 60px rgba(0, 0, 0, .42), inset 0 1px 0 rgba(255, 255, 255, .12); animation: mu-software-hero .8s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    @keyframes mu-software-hero { from { opacity: 0; transform: translateY(26px) scale(.95); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-software-featured::after { content: ""; position: absolute; inset: 0; pointer-events: none; background: linear-gradient(105deg, transparent 40%, rgba(255, 255, 255, .1) 50%, transparent 60%); transform: translateX(-120%); animation: mu-software-sheen 5.5s ease-in-out infinite 1.4s; }
    @keyframes mu-software-sheen { 60%, 100% { transform: translateX(120%); } }
    html[data-ui="modern"] .mu-software-featured__art { display: grid; place-items: center; width: 200px; height: 200px; border-radius: 46px; background: linear-gradient(140deg, hsl(var(--h1), 82%, 60%), hsl(var(--h2), 80%, 38%)); box-shadow: 0 24px 50px hsla(var(--h1), 80%, 40%, .5), inset 0 2px 0 rgba(255, 255, 255, .35), inset 0 -10px 24px rgba(0, 0, 0, .25); animation: mu-software-float 5s ease-in-out infinite; }
    html[data-ui="modern"] .mu-software-featured__art span { font-size: 4.6rem; font-weight: 700; color: #fff; letter-spacing: -.03em; text-shadow: 0 6px 20px rgba(0, 0, 0, .35); }
    @keyframes mu-software-float { 50% { transform: translateY(-8px) rotate(-2deg); } }
    html[data-ui="modern"] .mu-software-featured__text { display: grid; gap: 8px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .mu-software-eyebrow { display: inline-flex; align-items: center; gap: 7px; margin: 0; font-size: 12.5px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: rgb(var(--acc)); }
    html[data-ui="modern"] .mu-software-featured h3 { margin: 0; font-size: 2.1rem; font-weight: 700; letter-spacing: -.02em; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-software-pub { margin: 0; font-size: 14px; color: #b6c2d0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
    html[data-ui="modern"] .mu-software-meta { display: flex; flex-wrap: wrap; gap: 8px; margin: 4px 0 8px; }
    html[data-ui="modern"] .mu-software-pill { display: inline-flex; gap: 6px; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; background: rgba(0, 0, 0, .3); border: 1px solid rgba(255, 255, 255, .14); color: #e2e8f0; }

    html[data-ui="modern"] .mu-software-head { display: flex; align-items: center; gap: 16px; width: min(1180px, 100%); margin-top: 6px; }
    html[data-ui="modern"] .mu-software-head h3 { margin: 0; font-size: 1.5rem; font-weight: 650; color: #fff; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-software-head__rule { flex: 1; height: 1px; background: linear-gradient(90deg, rgba(var(--acc), .6), transparent); }

    html[data-ui="modern"] .mu-software-row { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 16px; width: min(1180px, 100%); }
    html[data-ui="modern"] .mu-software-app { display: grid; justify-items: center; gap: 6px; padding: 22px 16px 18px; text-align: center; border-radius: 24px; min-width: 0; background: linear-gradient(165deg, rgba(26, 26, 40, .66), rgba(10, 10, 18, .74)); border: 1px solid rgba(255, 255, 255, .14); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); box-shadow: 0 14px 34px rgba(0, 0, 0, .32), inset 0 1px 0 rgba(255, 255, 255, .08); transition: transform .25s cubic-bezier(.2, .8, .2, 1), border-color .2s, box-shadow .25s; animation: mu-software-pop .55s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(.35s + var(--i, 0) * 70ms); }
    @keyframes mu-software-pop { from { opacity: 0; transform: translateY(22px) scale(.9); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-software-app:hover { transform: translateY(-6px); border-color: hsla(var(--h1), 80%, 65%, .7); box-shadow: 0 24px 50px rgba(0, 0, 0, .45), 0 0 30px hsla(var(--h1), 80%, 55%, .28); }
    html[data-ui="modern"] .mu-software-tile { display: grid; place-items: center; width: 92px; height: 92px; margin-bottom: 8px; border-radius: 24px; background: linear-gradient(140deg, hsl(var(--h1), 82%, 60%), hsl(var(--h2), 80%, 38%)); box-shadow: 0 12px 26px hsla(var(--h1), 80%, 40%, .45), inset 0 2px 0 rgba(255, 255, 255, .32), inset 0 -6px 14px rgba(0, 0, 0, .22); transition: transform .3s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] .mu-software-app:hover .mu-software-tile { transform: scale(1.1) rotate(-4deg); }
    html[data-ui="modern"] .mu-software-tile span { font-size: 2.1rem; font-weight: 700; color: #fff; text-shadow: 0 3px 10px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-software-app h4 { margin: 0; max-width: 100%; font-size: 1.05rem; font-weight: 650; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-ver { display: flex; flex-direction: column; gap: 2px; margin: 0 0 10px; font-size: 13px; color: #e2e8f0; max-width: 100%; }
    html[data-ui="modern"] .mu-software-dep { display: inline-flex; justify-content: center; gap: 5px; font-size: 12px; color: #94a3b8; }
    html[data-ui="modern"] .mu-software-open { padding: 7px 26px; margin-top: auto; }

    html[data-ui="modern"] .mu-software-featured.is-off, html[data-ui="modern"] .mu-software-app.is-off { display: none; }
    html[data-ui="modern"] .mu-software-none { display: flex; align-items: center; gap: 10px; margin: 0; color: #cbd5e1; }
    html[data-ui="modern"] .mu-software-none[hidden] { display: none; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-software-featured { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 22px 18px; gap: 18px; }
        html[data-ui="modern"] .mu-software-featured__art { width: 128px; height: 128px; border-radius: 32px; }
        html[data-ui="modern"] .mu-software-featured__art span { font-size: 3rem; }
        html[data-ui="modern"] .mu-software-featured__text { justify-items: center; }
        html[data-ui="modern"] .mu-software-meta { justify-content: center; }
        html[data-ui="modern"] .mu-software-row { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        html[data-ui="modern"] .mu-software-search { height: 54px; padding: 0 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-software, html[data-ui="modern"] .mu-desk-software *, html[data-ui="modern"] .mu-desk-software *::after { animation: none !important; transition: none !important; }
    }
</style>
