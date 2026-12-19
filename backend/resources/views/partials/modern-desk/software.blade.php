{{--
    Modern view, Software and updates: the package library as an app-store shelf. Included by admin/packages.blade.php, so it reads
    that view's data ($packages, $versionsByPackage, $deploymentJobs, $versionsById, $typeLabels, $libraryQuery, $libraryType,
    $libraryTypeCounts ...). Real data only.
    The classic page keeps working underneath: the create modal, the search box and every package with its Delete form stay in the
    page (hidden in this view); the shelf's buttons press them, so each confirmation is the same one.
--}}
@php
    $muPackages = $packages->getCollection();
    $muTypeLabels = $typeLabels ?? [];
    $muQuery = (string) ($libraryQuery ?? '');
    $muType = (string) ($libraryType ?? '');
    $muFiltered = $muQuery !== '' || $muType !== '';
    // Types and counts of the whole library (not only this page), so the shelf names every kind there is.
    $muTypeCounts = collect($libraryTypeCounts ?? $muPackages->countBy(fn ($p) => strtolower((string) ($p->package_type ?: 'custom'))))->sortKeys();
    $muLibraryTotal = (int) $muTypeCounts->sum();
    $muTypeIcon = ['winget' => 'globe', 'msi' => 'package', 'exe' => 'app-window', 'custom' => 'app-window', 'config_file' => 'file-text', 'archive_bundle' => 'folder-open'];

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

    $muDeployCounts = $deploymentCountsByPackage ?? null;
    $muCard = function ($p) use ($versionsByPackage, $muDeployed, $muTypeLabels, $muDeployCounts, $muTypeIcon): array {
        $name = trim((string) $p->name);
        $words = preg_split('/[\s\-_.]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = count($words) > 1
            ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1)
            : mb_substr($name !== '' ? $name : '?', 0, 2);
        $type = strtolower((string) ($p->package_type ?: 'custom'));
        $versions = collect($versionsByPackage->get($p->id, collect()));

        return [
            'id' => $p->id,
            'name' => $name,
            'publisher' => trim((string) $p->publisher),
            'initials' => mb_strtoupper($initials),
            'type' => $type,
            'icon' => $muTypeIcon[$type] ?? 'package',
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
    // Featured: the package that changed most recently, on the first page of an unfiltered library of six or more.
    $muFeatured = (! $muFiltered && $packages->currentPage() === 1 && $muAll->count() >= 6)
        ? $muAll->sortByDesc(fn (array $c) => $c['updated']?->getTimestamp() ?? 0)->first()
        : null;
    $muShelf = $muFeatured ? $muAll->reject(fn (array $c) => $c['id'] === $muFeatured['id'])->values() : $muAll;
    $muUrl = fn (array $q): string => route('admin.packages', array_filter($q, fn ($v) => $v !== '' && $v !== null));
@endphp

<section class="mu-only mu-desk-software" data-mu-desk="software" aria-label="App Store">
    <header class="mu-software-top">
        <div class="mu-software-title">
            <h2>Software</h2>
            <p><span translate="no">{{ number_format($muLibraryTotal) }}</span> <span>packages in library</span></p>
        </div>
        <div class="mu-software-actions">
            <button type="button" class="mu-software-btn mu-software-btn--primary" data-open-package-modal><x-icon name="plus" :size="17" /> <span>Create Package</span></button>
        </div>
    </header>

    <div class="mu-software-find">
        {{-- Search: filters this page as you type; Enter asks the whole library (?q=). --}}
        <form class="mu-software-search" role="search" method="GET" action="{{ route('admin.packages') }}" data-mu-software-form>
            <x-icon name="search" :size="20" />
            <input type="search" id="mu-software-q" name="q" value="{{ $muQuery }}" maxlength="100" autocomplete="off" aria-label="{{ \App\Support\Admin\UiText::t('Search software by name, publisher, type, or slug') }}" placeholder="{{ \App\Support\Admin\UiText::t('Search software by name, publisher, type, or slug') }}" />
            @if ($muType !== '')<input type="hidden" name="type" value="{{ $muType }}" />@endif
        </form>
        {{-- Package types as one segmented control. --}}
        <nav class="mu-software-seg" aria-label="{{ \App\Support\Admin\UiText::t('Package Type') }}">
            <a class="mu-software-cap {{ $muType === '' ? 'is-active' : '' }}" href="{{ $muUrl(['q' => $muQuery]) }}" @if ($muType === '') aria-current="page" @endif><span>All software</span> <span class="mu-software-cap__n" translate="no">{{ $muLibraryTotal }}</span></a>
            @foreach ($muTypeCounts as $muKind => $muCount)
                <a class="mu-software-cap {{ $muType === $muKind ? 'is-active' : '' }}" href="{{ $muUrl(['q' => $muQuery, 'type' => $muKind]) }}" @if ($muType === $muKind) aria-current="page" @endif><span>{{ $muTypeLabels[$muKind] ?? \Illuminate\Support\Str::headline(str_replace('_', ' ', $muKind)) }}</span> <span class="mu-software-cap__n" translate="no">{{ $muCount }}</span></a>
            @endforeach
        </nav>
    </div>

    {{-- Get more: where new software comes from. --}}
    <div class="mu-software-get">
        <a class="mu-software-getcard" href="{{ route('admin.packages.catalog') }}">
            <span class="mu-software-glyph"><x-icon name="layout-grid" :size="22" /></span>
            <span class="mu-software-getcard__text"><strong>App catalog</strong><span>Common apps, ready to deploy</span></span>
            <x-icon name="arrow-right" :size="16" class="mu-software-getcard__go" />
        </a>
        <a class="mu-software-getcard" href="{{ route('admin.packages.import.form') }}">
            <span class="mu-software-glyph"><x-icon name="download" :size="22" /></span>
            <span class="mu-software-getcard__text"><strong>Import from URL</strong><span>Paste an installer's download link</span></span>
            <x-icon name="arrow-right" :size="16" class="mu-software-getcard__go" />
        </a>
    </div>

    @if ($muAll->isEmpty())
        <div class="mu-software-empty">
            <span class="mu-software-tile" aria-hidden="true"><x-icon name="package-open" :size="40" /></span>
            @if ($muFiltered)
                <h3>No software matches the current filter</h3>
                <p>Change the search text or select another package type.</p>
                <a class="mu-software-btn" href="{{ route('admin.packages') }}"><x-icon name="x" :size="16" /> <span>All software</span></a>
            @else
                <h3>No software packages yet</h3>
                <p>Create your first software package from the modal to start building the catalog.</p>
            @endif
        </div>
    @else
        @if ($muFeatured)
            <article class="mu-software-featured" data-mu-software-card data-type="{{ $muFeatured['type'] }}" data-search="{{ $muFeatured['search'] }}">
                <div class="mu-software-featured__art" aria-hidden="true"><span translate="no">{{ $muFeatured['initials'] }}</span></div>
                <div class="mu-software-featured__text">
                    <p class="mu-software-eyebrow"><x-icon name="sparkles" :size="14" /> <span>Featured</span></p>
                    <h3 translate="no">{{ $muFeatured['name'] }}</h3>
                    <p class="mu-software-pub">@if ($muFeatured['publisher'] !== '')<span translate="no">{{ $muFeatured['publisher'] }}</span>@else<span>Unknown publisher</span>@endif</p>
                    <p class="mu-software-meta">
                        <span class="mu-software-pill"><x-icon name="{{ $muFeatured['icon'] }}" :size="13" /> <span>{{ $muFeatured['typeLabel'] }}</span></span>
                        @if (strcasecmp((string) $muFeatured['version'], 'latest') === 0 || ($muFeatured['type'] === 'winget' && ! $muFeatured['version']))
                            <span class="mu-software-pill"><span>Always the newest version</span></span>
                        @elseif (! $muFeatured['version'])
                            <span class="mu-software-pill"><span>No version yet</span></span>
                        @else
                            <span class="mu-software-pill"><span>Latest</span> <span translate="no">{{ $muFeatured['version'] }}</span></span>
                        @endif
                        @if ($muFeatured['updated'])<span class="mu-software-pill"><span>Updated</span> <span translate="no">{{ $muFeatured['updated']->isoFormat('YYYY-MM-DD') }}</span></span>@endif
                    </p>
                    <a class="mu-software-btn mu-software-btn--primary mu-software-open" href="{{ $muFeatured['url'] }}"><span>Open</span> <x-icon name="arrow-right" :size="16" /></a>
                </div>
            </article>
        @endif

        <div class="mu-software-head">
            <h3>{{ $muFiltered ? 'Results' : 'All software' }}</h3>
            <span class="mu-software-head__n"><span translate="no">{{ $packages->total() }}</span> <span>packages in library</span></span>
        </div>
        <div class="mu-software-grid">
            @foreach ($muShelf as $muI => $c)
                <article class="mu-software-card" data-mu-software-card data-type="{{ $c['type'] }}" data-search="{{ $c['search'] }}" style="--i: {{ $muI }}">
                    <a class="mu-software-card__main" href="{{ $c['url'] }}">
                        <span class="mu-software-tile mu-software-tile--card" aria-hidden="true"><span translate="no">{{ $c['initials'] }}</span><span class="mu-software-tile__kind"><x-icon name="{{ $c['icon'] }}" :size="12" /></span></span>
                        <span class="mu-software-card__text">
                            <strong translate="no" title="{{ $c['name'] }}">{{ $c['name'] }}</strong>
                            <span class="mu-software-pub">@if ($c['publisher'] !== '')<span translate="no">{{ $c['publisher'] }}</span>@else<span>Unknown publisher</span>@endif</span>
                            <span class="mu-software-line">
                                <span>{{ $c['typeLabel'] }}</span>
                                <span class="mu-software-line__dot" aria-hidden="true"></span>
                                <span translate="no">{{ $c['version'] ?: ($c['type'] === 'winget' ? 'latest' : '-') }}</span>
                            </span>
                        </span>
                    </a>
                    <dl class="mu-software-facts">
                        <div><dt>Versions</dt><dd translate="no">{{ $c['versions'] }}</dd></div>
                        <div><dt>Deployments</dt><dd translate="no" class="{{ $c['deployments'] > 0 ? 'is-ok' : '' }}">{{ $c['deployments'] }}</dd></div>
                        <div><dt>Updated</dt><dd translate="no">{{ $c['updated']?->isoFormat('YYYY-MM-DD') ?? '-' }}</dd></div>
                    </dl>
                    <div class="mu-software-card__actions">
                        <a class="mu-software-btn mu-software-btn--primary" href="{{ $c['url'] }}"><span>Open Package</span></a>
                        <details class="mu-software-more">
                            <summary title="{{ \App\Support\Admin\UiText::t('More actions') }}" aria-label="{{ \App\Support\Admin\UiText::t('More actions') }}"><x-icon name="ellipsis-vertical" :size="17" /></summary>
                            <div class="mu-software-more__list">
                                {{-- Presses the package's own Delete form (kept underneath), so the same confirmation appears. --}}
                                <button type="button" class="mu-software-more__danger" data-mu-software-delete="{{ route('admin.packages.delete', $c['id']) }}"><x-icon name="trash-2" :size="16" /> <span>Delete</span></button>
                            </div>
                        </details>
                    </div>
                    @if ($c['versions'] === 0)<span class="mu-software-flag" title="{{ \App\Support\Admin\UiText::t('No version yet') }}"><span>No version yet</span></span>@endif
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
        var input = document.getElementById('mu-software-q');
        var cards = Array.prototype.slice.call(root.querySelectorAll('[data-mu-software-card]'));
        var none = root.querySelector('[data-mu-software-none]');
        var norm = function (v) { return (v || '').toString().toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, ' ').trim(); };
        // Typing narrows the packages on this page at once; Enter searches the whole library.
        var apply = function () {
            var q = norm(input ? input.value : '');
            var shown = 0;
            cards.forEach(function (c) {
                var ok = q === '' || norm(c.dataset.search).indexOf(q) !== -1;
                c.classList.toggle('is-off', !ok);
                if (ok) shown++;
            });
            if (none) none.hidden = shown !== 0 || cards.length === 0;
        };
        if (input) {
            input.addEventListener('input', apply);
            apply();
        }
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
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') menus.forEach(function (m) { m.open = false; }); });
    })();
</script>

<style>
    {{-- What the shelf replaces is hidden in the modern view: the page header (the shelf has its own title and the same buttons), the
         three counters, the search card and the classic package grid (the shelf shows every package once; its Delete presses the
         classic Delete form, which stays in the page). The create modal stays and is dressed as a glass sheet below. --}}
    html[data-ui="modern"] .package-library > .ds-page-header,
    html[data-ui="modern"] .package-library > .ds-stats,
    html[data-ui="modern"] .package-library > .ds-card:has(#package-catalog-search),
    html[data-ui="modern"] .package-library > .ds-card:has(#package-catalog-grid, .ds-empty [data-open-package-modal]) { display: none !important; }
    html[data-ui="modern"] .package-library { margin: 0 !important; }

    html[data-ui="modern"] .mu-only.mu-desk-software { position: relative; display: grid !important; grid-template-columns: minmax(0, 1fr); gap: 20px; width: 100%; margin: 0 0 26px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-software > * { animation: mu-software-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-desk-software > :nth-child(2) { animation-delay: .06s; }
    html[data-ui="modern"] .mu-desk-software > :nth-child(3) { animation-delay: .12s; }
    html[data-ui="modern"] .mu-desk-software > :nth-child(n+4) { animation-delay: .18s; }
    @keyframes mu-software-rise { from { opacity: 0; transform: translateY(16px); } }

    html[data-ui="modern"] .mu-software-top { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; }
    html[data-ui="modern"] .mu-software-title h2 { margin: 0; font-size: clamp(2.4rem, 4vw, 3.6rem); font-weight: 800; letter-spacing: -.04em; line-height: 1; color: var(--lg-text); }
    html[data-ui="modern"] .mu-software-title p { display: flex; gap: 5px; margin: 6px 0 0; font-size: 15px; color: var(--lg-text-2); }

    html[data-ui="modern"] .mu-software-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 20px; border: 0; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-software-btn:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-software-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-software-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light) !important; }
    html[data-ui="modern"] .mu-software-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mu-software-btn:focus-visible, html[data-ui="modern"] .mu-software-cap:focus-visible, html[data-ui="modern"] .mu-software-getcard:focus-visible, html[data-ui="modern"] .mu-software-card__main:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    html[data-ui="modern"] .mu-software-find { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 16px; }
    html[data-ui="modern"] .mu-software-search { display: flex; align-items: center; gap: 12px; flex: 1 1 320px; max-width: 520px; height: 48px; padding: 0 20px; border-radius: 99px; background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); transition: border-color .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-search:focus-within { border-color: rgba(255, 255, 255, .6); transform: scale(1.01); }
    html[data-ui="modern"] .mu-software-search .ds-icon { flex: none; color: var(--lg-text-2); }
    html[data-ui="modern"] body.admin-layout-shell .mu-software-search input[type="search"] { flex: 1 1 auto; min-width: 0; height: 100%; border: 0 !important; outline: 0 !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; border-radius: 0 !important; color: var(--lg-text); font-size: 15px; }
    html[data-ui="modern"] .mu-software-search input::placeholder { color: var(--lg-text-3); }

    {{-- Types: a segmented control (a scrolling capsule track), the open one is the light lens. --}}
    html[data-ui="modern"] .mu-software-seg { display: flex; gap: 2px; max-width: 100%; padding: 4px; border-radius: 99px; overflow-x: auto; scrollbar-width: none; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-software-seg::-webkit-scrollbar { display: none; }
    html[data-ui="modern"] .mu-software-cap { display: inline-flex; flex: none; align-items: center; gap: 8px; padding: 7px 16px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-text-2) !important; text-decoration: none; white-space: nowrap; transition: background .35s var(--lg-spring), color .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-cap:hover { color: var(--lg-text) !important; }
    html[data-ui="modern"] .mu-software-cap:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-software-cap.is-active { background: var(--lg-control-on); color: var(--lg-on-light) !important; box-shadow: 0 2px 10px rgba(0, 0, 0, .28); }
    html[data-ui="modern"] .mu-software-cap__n { font-size: 11.5px; font-variant-numeric: tabular-nums; opacity: .7; }

    {{-- Get more: two glass lenses to the catalog and the import. --}}
    html[data-ui="modern"] .mu-software-get { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-software-getcard { position: relative; isolation: isolate; display: flex; align-items: center; gap: 14px; min-width: 0; padding: 16px 18px; border-radius: var(--lg-r-lg); color: var(--lg-text) !important; text-decoration: none; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-getcard::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-software-getcard:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-software-getcard:active { transform: scale(.98); }
    html[data-ui="modern"] .mu-software-glyph { display: grid; flex: none; place-items: center; width: 46px; height: 46px; border-radius: 15px; color: var(--lg-on-light); background: var(--lg-control-on); }
    html[data-ui="modern"] .mu-software-getcard__text { display: grid; flex: 1 1 auto; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .mu-software-getcard__text strong { font-size: 16px; font-weight: 700; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-software-getcard__text span { font-size: 13px; color: var(--lg-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-getcard__go { flex: none; color: var(--lg-text-3); transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-getcard:hover .mu-software-getcard__go { transform: translateX(4px); color: var(--lg-text); }

    {{-- Featured: one wide glass card, the squircle icon on the left. --}}
    html[data-ui="modern"] .mu-software-featured { position: relative; isolation: isolate; overflow: hidden; display: grid; grid-template-columns: 168px minmax(0, 1fr); align-items: center; gap: 30px; padding: 26px 32px; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-software-featured::before { content: ""; position: absolute; inset: 0; z-index: -1; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-software-featured__art { display: grid; place-items: center; width: 168px; height: 168px; border-radius: 38px; background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 18px 40px rgba(0, 0, 0, .35), inset 0 1px 0 #fff; animation: mu-software-float 6s ease-in-out infinite; }
    html[data-ui="modern"] .mu-software-featured__art span { font-size: 3.8rem; font-weight: 800; letter-spacing: -.04em; }
    @keyframes mu-software-float { 50% { transform: translateY(-6px); } }
    html[data-ui="modern"] .mu-software-featured__text { display: grid; gap: 8px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .mu-software-eyebrow { display: inline-flex; align-items: center; gap: 6px; margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-software-featured h3 { margin: 0; font-size: clamp(1.8rem, 3vw, 2.5rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.05; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-software-pub { margin: 0; font-size: 13.5px; color: var(--lg-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
    html[data-ui="modern"] .mu-software-meta { display: flex; flex-wrap: wrap; gap: 8px; margin: 4px 0 8px; }
    html[data-ui="modern"] .mu-software-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text); background: var(--lg-control); }

    html[data-ui="modern"] .mu-software-head { display: flex; align-items: baseline; justify-content: space-between; gap: 14px; margin-top: 6px; padding: 0 4px; }
    html[data-ui="modern"] .mu-software-head h3 { margin: 0; font-size: 1.45rem; font-weight: 750; letter-spacing: -.025em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-software-head__n { display: inline-flex; gap: 5px; font-size: 13px; color: var(--lg-text-2); white-space: nowrap; }

    html[data-ui="modern"] .mu-software-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); gap: 14px; width: 100%; }
    html[data-ui="modern"] .mu-software-card { position: relative; isolation: isolate; display: flex; flex-direction: column; gap: 12px; min-width: 0; padding: 16px; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-software-pop .55s var(--lg-spring) backwards calc(var(--i, 0) * 40ms + .12s); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-card::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    @keyframes mu-software-pop { from { opacity: 0; transform: translateY(18px) scale(.96); } }
    html[data-ui="modern"] .mu-software-card:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mu-software-card:focus-within { z-index: 3; }
    html[data-ui="modern"] .mu-software-card__main { display: grid; grid-template-columns: 68px minmax(0, 1fr); align-items: center; gap: 14px; color: inherit !important; text-decoration: none; border-radius: var(--lg-r-md); }
    html[data-ui="modern"] .mu-software-tile { position: relative; display: grid; place-items: center; width: 84px; height: 84px; border-radius: 22px; color: var(--lg-on-light); background: linear-gradient(160deg, #fff, #d4d4d8); box-shadow: 0 10px 22px rgba(0, 0, 0, .3), inset 0 1px 0 #fff; transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-tile span { font-size: 1.9rem; font-weight: 800; letter-spacing: -.03em; color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-software-tile--card { width: 68px; height: 68px; border-radius: 18px; }
    html[data-ui="modern"] .mu-software-tile--card > span:first-child { font-size: 1.5rem; }
    html[data-ui="modern"] .mu-software-tile__kind { position: absolute; right: -5px; bottom: -5px; display: grid !important; place-items: center; width: 24px; height: 24px; border-radius: 50%; color: var(--lg-text) !important; background: rgba(24, 24, 28, .86); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-software-card:hover .mu-software-tile--card { transform: scale(1.06) rotate(-3deg); }
    html[data-ui="modern"] .mu-software-card__text { display: grid; gap: 2px; min-width: 0; }
    html[data-ui="modern"] .mu-software-card__text strong { font-size: 16.5px; font-weight: 700; letter-spacing: -.015em; color: var(--lg-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-line { display: flex; align-items: center; gap: 7px; font-size: 12.5px; color: var(--lg-text-3); overflow: hidden; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-line__dot { flex: none; width: 3px; height: 3px; border-radius: 50%; background: currentColor; }

    {{-- Facts: one inset row, hairline separators. --}}
    html[data-ui="modern"] .mu-software-facts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); margin: 0; padding: 9px 0; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .18); }
    html[data-ui="modern"] .mu-software-facts > div { display: grid; gap: 2px; min-width: 0; padding: 0 8px; text-align: center; }
    html[data-ui="modern"] .mu-software-facts > div + div { border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-software-facts dt { font-size: 10.5px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-software-facts dd { margin: 0; font-size: 14px; font-weight: 700; color: var(--lg-text); font-variant-numeric: tabular-nums; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-software-facts dd.is-ok { color: var(--lg-ok); }
    html[data-ui="modern"] .mu-software-card__actions { display: flex; align-items: center; gap: 8px; margin-top: auto; }
    html[data-ui="modern"] .mu-software-card__actions > .mu-software-btn { flex: 1 1 auto; padding: 9px 16px; }
    html[data-ui="modern"] .mu-software-flag { position: absolute; top: 12px; right: 14px; display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; color: var(--lg-warn); background: rgba(251, 191, 36, .14); }
    html[data-ui="modern"] .mu-software-flag::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"] .mu-software-more { position: relative; flex: none; }
    html[data-ui="modern"] .mu-software-more > summary { list-style: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 50%; cursor: pointer; color: var(--lg-text); background: var(--lg-control); transition: background .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-more > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-software-more > summary:hover, html[data-ui="modern"] .mu-software-more[open] > summary { background: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-software-more > summary:active { transform: scale(.94); }
    html[data-ui="modern"] .mu-software-more > summary:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .mu-software-more__list { position: absolute; right: 0; bottom: calc(100% + 8px); z-index: 5; min-width: 180px; padding: 6px; border-radius: var(--lg-r-md); background: rgba(30, 30, 34, .9); border: 1px solid var(--lg-border); box-shadow: var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); animation: mu-software-rise .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-software-more__danger { display: flex; align-items: center; gap: 9px; width: 100%; padding: 10px 12px; border: 0; border-radius: 12px; font: inherit; font-size: 14px; font-weight: 600; color: var(--lg-bad); background: transparent; cursor: pointer; }
    html[data-ui="modern"] .mu-software-more__danger:hover, html[data-ui="modern"] .mu-software-more__danger:focus-visible { background: rgba(251, 113, 133, .16); outline: 0; }

    html[data-ui="modern"] .mu-software-empty { display: grid; justify-items: center; gap: 10px; width: min(560px, 100%); margin: 8px auto; padding: 36px 22px; text-align: center; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-software-empty h3 { margin: 6px 0 0; font-size: 1.35rem; font-weight: 750; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-software-empty p { margin: 0; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-software-pages { width: 100%; }
    html[data-ui="modern"] .mu-software-featured.is-off, html[data-ui="modern"] .mu-software-card.is-off { display: none; }
    html[data-ui="modern"] .mu-software-none { display: flex; align-items: center; justify-content: center; gap: 10px; margin: 0; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-software-none[hidden] { display: none; }

    {{-- The create modal (kept from the classic page) as a glass sheet. --}}
    html[data-ui="modern"] #create-package-modal .modal-backdrop { background: rgba(0, 0, 0, .5); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
    html[data-ui="modern"] #create-package-modal .modal-panel { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); background: var(--lg-fill), rgba(18, 18, 22, .78); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 30px 80px rgba(0, 0, 0, .55); color: var(--lg-text); font-family: var(--lg-font); animation: mu-software-rise .45s var(--lg-spring); }
    html[data-ui="modern"] #create-package-modal .modal-panel :is(h3, label, .text-slate-900, .text-slate-600, .text-slate-500) { color: var(--lg-text) !important; }
    html[data-ui="modern"] #create-package-modal .modal-panel :is(p, label) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] #create-package-modal .modal-panel h3 { font-size: 1.7rem !important; font-weight: 800; letter-spacing: -.03em; color: var(--lg-text) !important; }
    html[data-ui="modern"] #create-package-modal .modal-panel :is(input, select) { border: 1px solid var(--lg-border) !important; border-radius: 16px !important; background: rgba(0, 0, 0, .28) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] #create-package-modal .modal-panel :is(input, select):focus { outline: 0; border-color: rgba(255, 255, 255, .6) !important; }
    html[data-ui="modern"] #create-package-modal .modal-panel select option { color: #111; }
    html[data-ui="modern"] #create-package-modal [data-package-modal-close][aria-label] { border: 0; background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] #create-package-modal .ds-btn { border-radius: 99px; border: 0; background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] #create-package-modal .ds-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] #create-package-modal .rounded-2xl.border-red-200 { border-color: rgba(251, 113, 133, .4); background: rgba(251, 113, 133, .12); color: var(--lg-bad); }
    html[data-ui="modern"] #create-package-modal .text-red-600, html[data-ui="modern"] #create-package-modal .text-red-700 { color: var(--lg-bad) !important; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-software-get { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-software-featured { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 22px 18px; gap: 16px; }
        html[data-ui="modern"] .mu-software-featured__art { width: 112px; height: 112px; border-radius: 28px; }
        html[data-ui="modern"] .mu-software-featured__art span { font-size: 2.6rem; }
        html[data-ui="modern"] .mu-software-featured__text { justify-items: center; }
        html[data-ui="modern"] .mu-software-meta { justify-content: center; }
        html[data-ui="modern"] .mu-software-grid { grid-template-columns: minmax(0, 1fr); gap: 12px; }
        html[data-ui="modern"] .mu-software-search { flex-basis: 100%; max-width: none; }
        html[data-ui="modern"] .mu-software-seg { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-software, html[data-ui="modern"] .mu-desk-software *, html[data-ui="modern"] .mu-desk-software *::after, html[data-ui="modern"] #create-package-modal * { animation: none !important; transition: none !important; }
    }
</style>
