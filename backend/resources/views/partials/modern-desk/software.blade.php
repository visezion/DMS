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
    $muDeployCounts = $deploymentCountsByPackage ?? null;
    $muCard = function ($p) use ($versionsByPackage, $muDeployed, $muTypeLabels, $muDeployCounts): array {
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
            'deployments' => (int) ($muDeployCounts ? $muDeployCounts->get($p->id, $muDeployed[$p->id] ?? 0) : ($muDeployed[$p->id] ?? 0)),
            'search' => strtolower(trim(implode(' ', [$p->name, $p->slug, $p->publisher, $p->package_type]))),
            'url' => route('admin.packages.show', $p->id),
            'updated' => $p->updated_at,
        ];
    };
    $muAll = $muPackages->map($muCard)->values();
    $muFeatured = $muAll->sortByDesc(fn (array $c) => $c['updated']?->getTimestamp() ?? 0)->first();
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

    <div class="mu-software-bar">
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
    </div>

    @if ($muAll->isEmpty())
        {{-- No packages yet: one clear place to start (the buttons above do the same). --}}
        <div class="mu-software-empty">
            <span class="mu-software-tile" aria-hidden="true"><x-icon name="package-open" :size="40" /></span>
            <h3>No software packages yet</h3>
            <p>Create your first software package from the modal to start building the catalog.</p>
        </div>
    @else
        @if ($muFeatured && $muAll->count() >= 6)
            {{-- Featured: the package that changed most recently (only when the library is big enough that it helps). --}}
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
        @endif

        {{-- Every package once: one card each, with its facts, Open, and Delete in the card's menu. --}}
        <div class="mu-software-head">
            <h3>All software</h3>
            <span class="mu-software-head__n"><span translate="no">{{ $packages->total() }}</span> <span>packages in library</span></span>
            <span class="mu-software-head__rule"></span>
        </div>
        <div class="mu-software-grid">
            @foreach ($muAll as $muI => $c)
                <article class="mu-software-card" data-mu-software-card data-type="{{ $c['type'] }}" data-search="{{ $c['search'] }}" style="--h1: {{ $c['h1'] }}; --h2: {{ $c['h2'] }}; --i: {{ $muI }}">
                    <a class="mu-software-card__main" href="{{ $c['url'] }}">
                        <span class="mu-software-tile mu-software-tile--card" aria-hidden="true"><span translate="no">{{ $c['initials'] }}</span></span>
                        <span class="mu-software-card__text">
                            <strong translate="no" title="{{ $c['name'] }}">{{ $c['name'] }}</strong>
                            <span class="mu-software-pub">@if ($c['publisher'] !== '')<span translate="no">{{ $c['publisher'] }}</span>@else<span>Unknown publisher</span>@endif</span>
                        </span>
                        <span class="mu-software-badge" translate="no">{{ $c['typeLabel'] }}</span>
                    </a>
                    <dl class="mu-software-facts">
                        <div><dt>Latest</dt><dd translate="no">{{ $c['version'] ?: '-' }}</dd></div>
                        <div><dt>Versions</dt><dd translate="no">{{ $c['versions'] }}</dd></div>
                        <div><dt>Deployments</dt><dd translate="no">{{ $c['deployments'] }}</dd></div>
                        <div><dt>Updated</dt><dd translate="no">{{ $c['updated']?->isoFormat('YYYY-MM-DD') ?? '-' }}</dd></div>
                    </dl>
                    <div class="mu-software-card__actions">
                        <a class="mu-software-btn mu-software-btn--primary" href="{{ $c['url'] }}"><x-icon name="package" :size="16" /> <span>Open Package</span></a>
                        <details class="mu-software-more">
                            <summary title="{{ \App\Support\Admin\UiText::t('More actions') }}" aria-label="{{ \App\Support\Admin\UiText::t('More actions') }}"><x-icon name="ellipsis-vertical" :size="17" /></summary>
                            <div class="mu-software-more__list">
                                {{-- Presses the package's own Delete form (kept underneath), so the same confirmation appears. --}}
                                <button type="button" class="mu-software-more__danger" data-mu-software-delete="{{ route('admin.packages.delete', $c['id']) }}"><x-icon name="trash-2" :size="16" /> <span>Delete</span></button>
                            </div>
                        </details>
                    </div>
                </article>
            @endforeach
        </div>
        <p class="mu-software-none" data-mu-software-none hidden><x-icon name="search" :size="18" /> <span>No software matches the current filter</span></p>
        @if ($packages->hasPages())
            <div class="mu-software-pages">{{ $packages->links() }}</div>
        @endif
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
        {{-- Delete in a card's menu presses that package's own Delete form (same confirmation); one menu open at a time. --}}
        root.addEventListener('click', function (e) {
            var del = e.target.closest ? e.target.closest('[data-mu-software-delete]') : null;
            if (!del) return;
            var path = new URL(del.getAttribute('data-mu-software-delete'), window.location.href).pathname;
            var form = Array.prototype.find.call(document.querySelectorAll('.package-library form[method="POST"]'), function (f) { return new URL(f.action, window.location.href).pathname === path; });
            if (!form) return;
            if (form.requestSubmit) { form.requestSubmit(); } else if (!form.onsubmit || form.onsubmit() !== false) { form.submit(); }
        });
        var menus = Array.prototype.slice.call(root.querySelectorAll('.mu-software-more'));
        menus.forEach(function (m) { m.addEventListener('toggle', function () { if (m.open) menus.forEach(function (o) { if (o !== m) o.open = false; }); }); });
        document.addEventListener('click', function (e) { menus.forEach(function (m) { if (m.open && !m.contains(e.target)) m.open = false; }); });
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
         counters, the search card (the desk's search and capsules press them) and the classic package grid (the desk shows every
         package once; its Delete presses the classic Delete form, which stays in the page). --}}
    html[data-ui="modern"] .package-library > .ds-page-header,
    html[data-ui="modern"] .package-library > .ds-stats,
    html[data-ui="modern"] .package-library > .ds-card:has(#package-catalog-search),
    html[data-ui="modern"] .package-library > .ds-card:has(#package-catalog-grid, .ds-empty [data-open-package-modal]) { display: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-desk-software .mu-software-title { background: none !important; border: 0 !important; box-shadow: none !important; -webkit-backdrop-filter: none !important; backdrop-filter: none !important; }
    html[data-ui="modern"] body.admin-layout-shell .mu-desk-software .mu-software-search input { flex: 1 1 auto; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; border-radius: 0 !important; color: #fff; font-size: 1.1rem; }
    html[data-ui="modern"] .mu-software-title { text-align: center; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-software-title h2 { margin: 0; font-size: 2.5rem; font-weight: 700; letter-spacing: -.02em; color: #fff; text-shadow: 0 2px 18px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mu-software-title p { margin: 4px 0 0; font-size: 15px; color: #b6c2d0; }

    html[data-ui="modern"] .mu-only.mu-desk-software { position: relative; display: grid !important; gap: 22px; justify-items: center; margin: 0 0 26px; color: #e8eef5; }
    html[data-ui="modern"] .mu-desk-software > * { position: relative; }
    html[data-ui="modern"] .mu-software-glow { position: absolute !important; left: 50%; top: -120px; width: min(900px, 100%); height: 320px; transform: translateX(-50%); pointer-events: none; z-index: 0; background: radial-gradient(closest-side, rgba(255, 255, 255, .07), transparent); filter: blur(14px); animation: mu-software-breathe 6s ease-in-out infinite; }
    @keyframes mu-software-breathe { 50% { opacity: .6; transform: translateX(-50%) scale(1.08); } }
    html[data-ui="modern"] .mu-desk-software > :not(.mu-software-glow) { z-index: 1; }

    html[data-ui="modern"] .mu-software-search { display: flex; align-items: center; gap: 14px; width: min(720px, 100%); padding: 0 26px; height: 60px; border-radius: 99px; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .2); -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px); box-shadow: 0 18px 44px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .1); transition: border-color .2s, box-shadow .2s, transform .2s; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-software-search:focus-within { border-color: rgba(255, 255, 255, .5); box-shadow: 0 18px 44px rgba(0, 0, 0, .38), 0 0 0 4px rgba(255, 255, 255, .1); transform: scale(1.012); }
    html[data-ui="modern"] .mu-software-search .ds-icon { flex: none; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] body.admin-layout-shell .mu-software-search input[type="search"] { flex: 1 1 auto; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; border-radius: 0 !important; color: #fff; font-size: 1.1rem; }
    @keyframes mu-software-drop { from { opacity: 0; transform: translateY(-16px) scale(.96); } to { opacity: 1; transform: none; } }

    html[data-ui="modern"] .mu-software-caps { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards .08s; }
    html[data-ui="modern"] .mu-software-cap { display: inline-flex; align-items: center; gap: 9px; padding: 8px 18px; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 600; color: #dbe4ee; cursor: pointer; background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .16); transition: background .2s, border-color .2s, transform .2s, color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-software-cap:hover { transform: translateY(-2px); border-color: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mu-software-cap.is-active { background: rgba(255, 255, 255, .2); color: #fff; border-color: rgba(255, 255, 255, .5); box-shadow: 0 8px 26px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-software-cap__n { font-size: 12px; padding: 1px 8px; border-radius: 99px; background: rgba(0, 0, 0, .28); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-software-cap.is-active .mu-software-cap__n { background: rgba(0, 0, 0, .22); }

    html[data-ui="modern"] .mu-software-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; animation: mu-software-drop .6s cubic-bezier(.2, .8, .2, 1) backwards .14s; }
    html[data-ui="modern"] .mu-software-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 9px 20px; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; color: #f1f5f9 !important; text-decoration: none; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); transition: transform .2s, background .2s, border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-software-btn:hover { transform: translateY(-2px); border-color: rgba(255, 255, 255, .5); box-shadow: 0 10px 26px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mu-software-btn--primary { background: rgba(255, 255, 255, .16); border-color: rgba(255, 255, 255, .4); color: #fff !important; box-shadow: 0 8px 26px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .28); }

    html[data-ui="modern"] .mu-software-featured { display: grid; grid-template-columns: 220px minmax(0, 1fr); align-items: center; gap: 34px; width: min(1000px, 100%); padding: 26px 34px; border-radius: 28px; overflow: hidden; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .18); border-top-color: rgba(255, 255, 255, .32); -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px); box-shadow: 0 26px 60px rgba(0, 0, 0, .42), inset 0 1px 0 rgba(255, 255, 255, .12); animation: mu-software-hero .8s cubic-bezier(.2, .8, .2, 1) backwards .2s; }
    @keyframes mu-software-hero { from { opacity: 0; transform: translateY(26px) scale(.95); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-software-featured::after { content: ""; position: absolute; inset: 0; pointer-events: none; background: linear-gradient(105deg, transparent 40%, rgba(255, 255, 255, .1) 50%, transparent 60%); transform: translateX(-120%); animation: mu-software-sheen 5.5s ease-in-out infinite 1.4s; }
    @keyframes mu-software-sheen { 60%, 100% { transform: translateX(120%); } }
    html[data-ui="modern"] .mu-software-featured__art { display: grid; place-items: center; width: 200px; height: 200px; border-radius: 46px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .4); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); box-shadow: 0 24px 50px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .3); animation: mu-software-float 5s ease-in-out infinite; }
    html[data-ui="modern"] .mu-software-featured__art span { font-size: 4.6rem; font-weight: 700; color: #fff; letter-spacing: -.03em; text-shadow: 0 6px 20px rgba(0, 0, 0, .35); }
    @keyframes mu-software-float { 50% { transform: translateY(-8px) rotate(-2deg); } }
    html[data-ui="modern"] .mu-software-featured__text { display: grid; gap: 8px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .mu-software-eyebrow { display: inline-flex; align-items: center; gap: 7px; margin: 0; font-size: 12.5px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: #cbd5e1; }
    html[data-ui="modern"] .mu-software-featured h3 { margin: 0; font-size: 2.1rem; font-weight: 700; letter-spacing: -.02em; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-software-pub { margin: 0; font-size: 14px; color: #b6c2d0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
    html[data-ui="modern"] .mu-software-meta { display: flex; flex-wrap: wrap; gap: 8px; margin: 4px 0 8px; }
    html[data-ui="modern"] .mu-software-pill { display: inline-flex; gap: 6px; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); color: #e2e8f0; }

    html[data-ui="modern"] .mu-software-head { display: flex; align-items: baseline; gap: 14px; width: 100%; margin-top: 6px; }
    html[data-ui="modern"] .mu-software-head h3 { margin: 0; font-size: 1.5rem; font-weight: 650; color: #fff; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-software-head__rule { flex: 1; height: 1px; background: linear-gradient(90deg, rgba(255, 255, 255, .35), transparent); }

    {{-- Type capsules on the left, the page actions on the right, in one row under the search. --}}
    html[data-ui="modern"] .mu-software-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 20px; width: 100%; }
    html[data-ui="modern"] .mu-software-bar > * { justify-content: flex-start; }
    html[data-ui="modern"] .mu-software-bar > .mu-software-actions { justify-content: flex-end; }
    html[data-ui="modern"] .mu-software-head__n { display: inline-flex; gap: 5px; font-size: 13px; color: #cbd5e1; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px; width: 100%; }
    html[data-ui="modern"] .mu-software-card {
        position: relative; display: flex; flex-direction: column; gap: 14px; min-width: 0; padding: 18px; border-radius: 22px;
        background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .28);
        box-shadow: 0 14px 34px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .12);
        animation: mu-software-pop .55s cubic-bezier(.2, .8, .2, 1) backwards calc(var(--i, 0) * 45ms + .15s);
        transition: transform .25s cubic-bezier(.2, .8, .2, 1), border-color .25s ease, box-shadow .25s ease;
    }
    @keyframes mu-software-pop { from { opacity: 0; transform: translateY(22px) scale(.94); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-software-card:hover { transform: translateY(-4px); border-color: rgba(255, 255, 255, .38); box-shadow: 0 22px 48px rgba(0, 0, 0, .36), inset 0 1px 0 rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .mu-software-card:focus-within { z-index: 3; }
    html[data-ui="modern"] .mu-software-card__main { display: grid; grid-template-columns: 64px minmax(0, 1fr) auto; align-items: center; gap: 14px; color: inherit !important; text-decoration: none; }
    html[data-ui="modern"] .mu-software-tile { display: grid; place-items: center; width: 92px; height: 92px; border-radius: 24px; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); border-top-color: rgba(255, 255, 255, .38); box-shadow: 0 12px 26px rgba(0, 0, 0, .28), inset 0 1px 0 rgba(255, 255, 255, .3); color: #fff; transition: transform .3s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] .mu-software-tile span { font-size: 2.1rem; font-weight: 700; color: #fff; text-shadow: 0 3px 10px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-software-tile--card { width: 64px; height: 64px; border-radius: 18px; }
    html[data-ui="modern"] .mu-software-tile--card span { font-size: 1.45rem; }
    html[data-ui="modern"] .mu-software-card:hover .mu-software-tile--card { transform: scale(1.08) rotate(-4deg); }
    html[data-ui="modern"] .mu-software-card__text { display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .mu-software-card__text strong { font-size: 1.08rem; font-weight: 650; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-badge { align-self: start; padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 650; letter-spacing: .06em; text-transform: uppercase; color: #e2e8f0; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .mu-software-facts { display: grid; grid-template-columns: minmax(0, .8fr) minmax(0, .8fr) minmax(0, 1.15fr) minmax(0, 1.35fr); margin: 0; padding: 10px 0; border-top: 1px solid rgba(255, 255, 255, .1); border-bottom: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-software-facts > div { display: grid; gap: 3px; min-width: 0; padding: 0 6px; text-align: center; }
    html[data-ui="modern"] .mu-software-facts > div + div { border-left: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .mu-software-facts dt { font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: #cbd5e1; }
    html[data-ui="modern"] .mu-software-facts dd { margin: 0; font-size: 14px; font-weight: 650; color: #fff; font-variant-numeric: tabular-nums; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-card__actions { display: flex; align-items: center; gap: 8px; margin-top: auto; }
    html[data-ui="modern"] .mu-software-card__actions > .mu-software-btn { flex: 1 1 auto; }
    html[data-ui="modern"] .mu-software-more { position: relative; flex: none; }
    html[data-ui="modern"] .mu-software-more > summary { list-style: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 50%; cursor: pointer; color: #f1f5f9; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .22); transition: background .2s ease, transform .2s ease; }
    html[data-ui="modern"] .mu-software-more > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-software-more > summary:hover, html[data-ui="modern"] .mu-software-more[open] > summary { background: rgba(255, 255, 255, .18); transform: scale(1.06); }
    html[data-ui="modern"] .mu-software-more__list { position: absolute; right: 0; bottom: calc(100% + 8px); z-index: 5; min-width: 180px; padding: 6px; border-radius: 14px; background: rgba(40, 44, 54, .94); border: 1px solid rgba(255, 255, 255, .2); box-shadow: 0 18px 40px rgba(0, 0, 0, .45); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); animation: mu-software-drop .22s cubic-bezier(.2, .8, .2, 1); }
    html[data-ui="modern"] .mu-software-more__danger { display: flex; align-items: center; gap: 9px; width: 100%; padding: 9px 12px; border: 0; border-radius: 10px; font: inherit; font-size: 14px; color: #ffc9d2; background: transparent; cursor: pointer; }
    html[data-ui="modern"] .mu-software-more__danger:hover, html[data-ui="modern"] .mu-software-more__danger:focus-visible { background: rgba(251, 113, 133, .16); color: #fff; }
    html[data-ui="modern"] .mu-software-empty { display: grid; justify-items: center; gap: 10px; width: min(560px, 100%); padding: 34px 20px; text-align: center; border-radius: 24px; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-software-empty h3 { margin: 6px 0 0; font-size: 1.3rem; color: #fff; }
    html[data-ui="modern"] .mu-software-empty p { margin: 0; color: #dde3ea; }
    html[data-ui="modern"] .mu-software-pages { width: 100%; }

    html[data-ui="modern"] .mu-software-featured.is-off, html[data-ui="modern"] .mu-software-card.is-off { display: none; }
    html[data-ui="modern"] .mu-software-none { display: flex; align-items: center; gap: 10px; margin: 0; color: #cbd5e1; }
    html[data-ui="modern"] .mu-software-none[hidden] { display: none; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-software-featured { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 22px 18px; gap: 18px; }
        html[data-ui="modern"] .mu-software-featured__art { width: 128px; height: 128px; border-radius: 32px; }
        html[data-ui="modern"] .mu-software-featured__art span { font-size: 3rem; }
        html[data-ui="modern"] .mu-software-featured__text { justify-items: center; }
        html[data-ui="modern"] .mu-software-meta { justify-content: center; }
        html[data-ui="modern"] .mu-software-grid { grid-template-columns: minmax(0, 1fr); gap: 12px; }
        html[data-ui="modern"] .mu-software-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); row-gap: 10px; }
        html[data-ui="modern"] .mu-software-search { height: 54px; padding: 0 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-software, html[data-ui="modern"] .mu-desk-software *, html[data-ui="modern"] .mu-desk-software *::after { animation: none !important; transition: none !important; }
    }
</style>
