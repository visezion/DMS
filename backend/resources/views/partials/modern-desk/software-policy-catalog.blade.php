{{--
    Modern view, Policy catalog: a preset shelf. A large title with the counters, a search pill, "New preset" that opens the create
    sheet, and every preset as a glass card (an Edit sheet opens inside the card). Included at the top of admin/catalog.blade.php, so
    it reads that view's data ($totalCatalog, $customCount, $ruleTypes ...). The page's own forms, routes, field names and the
    delete confirmation are the classic page's; only the look and the open/close of the create sheet are added here.
--}}
@php
    $swpOpen = $errors->any() || filled(old('label')) || filled(old('slug')) || filled(old('name'));
@endphp

<header class="mu-only swp-top" data-mu-desk="policy-catalog">
    <div class="swp-top__text">
        <a class="swp-back" href="{{ route('admin.policies') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Policies</span></a>
        <h2>Policy Catalog</h2>
        <p class="swp-sub"><span>Reusable policy templates</span></p>
        <p class="swp-counts">
            <span class="swp-count"><b translate="no">{{ $totalCatalog }}</b> <span>Total presets</span></span>
            <span class="swp-count"><b translate="no">{{ $customCount }}</b> <span>Custom</span></span>
            <span class="swp-count"><b translate="no">{{ $ruleTypes }}</b> <span>Rule types</span></span>
        </p>
    </div>
    @if (auth()->user()?->hasPermission('policies.write'))
        <button type="button" class="swp-btn swp-btn--primary" data-swp-toggle aria-expanded="{{ $swpOpen ? 'true' : 'false' }}"><x-icon name="plus" :size="17" /> <span>Create Catalog Preset</span></button>
    @endif
</header>

<script>
    (function () {
        var page = document.querySelector('.swp-page');
        var toggle = document.querySelector('[data-swp-toggle]');
        if (!page || !toggle || toggle.dataset.ready) return;
        toggle.dataset.ready = '1';
        var set = function (open, focus) {
            page.classList.toggle('is-creating', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open && focus) {
                var sheet = page.querySelector('.swp-create');
                if (sheet) { sheet.scrollIntoView({ block: 'start', behavior: 'smooth' }); var f = sheet.querySelector('input[name="label"]'); if (f) f.focus({ preventScroll: true }); }
            }
        };
        set(toggle.getAttribute('aria-expanded') === 'true', false);
        toggle.addEventListener('click', function () { set(!page.classList.contains('is-creating'), true); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && page.classList.contains('is-creating')) set(false, false); });
    })();
</script>

<style>
    html[data-ui="modern"] .swp-page > .ds-page-header, html[data-ui="modern"] .swp-page > .ds-stats { display: none !important; }
    html[data-ui="modern"] .swp-page { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .swp-page > :not([hidden]) { margin: 0 !important; }
    html[data-ui="modern"] .swp-page > * { animation: swp-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .swp-page > :nth-child(n+3) { animation-delay: .07s; }
    @keyframes swp-rise { from { opacity: 0; transform: translateY(16px); } }

    html[data-ui="modern"] .mu-only.swp-top { display: flex !important; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; }
    html[data-ui="modern"] .swp-top__text { display: grid; justify-items: start; gap: 6px; }
    html[data-ui="modern"] .swp-back { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px 6px 10px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swp-back:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .swp-back:active { transform: scale(.97); }
    html[data-ui="modern"] .swp-top h2 { margin: 8px 0 0; font-size: clamp(2.4rem, 4vw, 3.6rem); font-weight: 800; letter-spacing: -.04em; line-height: 1; color: var(--lg-text); }
    html[data-ui="modern"] .swp-sub { margin: 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .swp-counts { display: flex; flex-wrap: wrap; gap: 8px; margin: 6px 0 0; }
    html[data-ui="modern"] .swp-count { display: inline-flex; align-items: center; gap: 6px; padding: 4px 13px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .swp-count b { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .swp-btn { display: inline-flex; align-items: center; gap: 8px; padding: 11px 22px; border: 0; border-radius: 99px; font: inherit; font-size: 14px; font-weight: 650; cursor: pointer; color: var(--lg-text); background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swp-btn--primary { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .swp-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .swp-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .swp-btn[aria-expanded="true"] { background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] :is(.swp-btn, .swp-back):focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- The grid collapses to one column: the shelf, with the create sheet above it when opened. --}}
    html[data-ui="modern"] .swp-page > section.grid { grid-template-columns: minmax(0, 1fr) !important; gap: 18px; }
    html[data-ui="modern"] .swp-page .swp-create { display: none; }
    html[data-ui="modern"] .swp-page.is-creating .swp-create { display: block; animation: swp-rise .5s var(--lg-spring); scroll-margin-top: 100px; }

    {{-- Glass sheets: the create card, and every preset. --}}
    html[data-ui="modern"] .swp-page :is(.swp-create, .catalog-item) { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); }
    html[data-ui="modern"] .swp-page :is(.swp-create, .catalog-item)::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .swp-page .swp-create .ds-card__title { font-size: 1.35rem; font-weight: 750; letter-spacing: -.025em; color: var(--lg-text); }
    html[data-ui="modern"] .swp-page .swp-create .ds-card__desc { color: var(--lg-text-2); }
    html[data-ui="modern"] .swp-page .swp-create .ds-card__header { border-bottom: 1px solid var(--lg-sep); }

    {{-- The search pill replaces the "Catalog Presets" card. --}}
    html[data-ui="modern"] .swp-page .ds-card:has(#catalog-filter) { padding: 0; border: 0; background: transparent; box-shadow: none; -webkit-backdrop-filter: none; backdrop-filter: none; }
    html[data-ui="modern"] .swp-page .ds-card:has(#catalog-filter) .ds-card__header { display: none; }
    html[data-ui="modern"] .swp-page .ds-card:has(#catalog-filter) .ds-card__body { padding: 0; }
    html[data-ui="modern"] .swp-page #catalog-filter { height: 50px; max-width: 560px; padding: 0 22px; border: 1px solid var(--lg-border); border-radius: 99px; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); font-size: 15px; }
    html[data-ui="modern"] .swp-page #catalog-filter:focus { outline: 0; border-color: rgba(255, 255, 255, .6); }

    {{-- The shelf. --}}
    html[data-ui="modern"] .swp-page .catalog-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(380px, 1fr)); gap: 14px; align-items: start; }
    html[data-ui="modern"] .swp-page .catalog-list > .ds-empty, html[data-ui="modern"] .swp-page .catalog-list > :not(.catalog-item) { grid-column: 1 / -1; }
    html[data-ui="modern"] .swp-page .catalog-item { border-radius: var(--lg-r-lg); animation: swp-pop .5s var(--lg-spring) backwards; transition: transform .35s var(--lg-spring); }
    @keyframes swp-pop { from { opacity: 0; transform: translateY(14px) scale(.97); } }
    html[data-ui="modern"] .swp-page .catalog-item:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .swp-page .catalog-item:has(details[open]) { grid-column: 1 / -1; }
    html[data-ui="modern"] .swp-page .catalog-item h3 { font-size: 1.2rem; font-weight: 750; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] .swp-page .catalog-item p { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swp-page .catalog-item .mono { color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .swp-page .catalog-item .ds-chip { border: 0; border-radius: 99px; color: var(--lg-text); background: var(--lg-control); }
    html[data-ui="modern"] .swp-page .catalog-item .ds-badge { border: 0; border-radius: 99px; background: var(--lg-control); color: var(--lg-text); }

    {{-- Edit and Delete are round icon buttons at the card's corner; the Edit sheet opens from Edit (its summary is not repeated). --}}
    html[data-ui="modern"] .swp-page .catalog-item .ds-card__body > div:first-child { flex-wrap: nowrap; gap: 12px; }
    html[data-ui="modern"] .swp-page .catalog-item .ds-card__body > div:first-child > div:first-child { flex: 1 1 auto; }
    html[data-ui="modern"] .swp-page .catalog-item .ds-card__body > div:first-child > div:last-child { flex: none; flex-wrap: nowrap; }
    html[data-ui="modern"] .swp-page .catalog-item :is([data-preset-edit], form .ds-btn--danger) { justify-content: center; width: 38px; height: 38px; padding: 0; }
    html[data-ui="modern"] .swp-page .catalog-item :is([data-preset-edit], form .ds-btn--danger) > span { display: none; }

    {{-- The Edit sheet inside a card, an inset group. --}}
    html[data-ui="modern"] .swp-page .catalog-edit-shell { border: 1px solid var(--lg-sep) !important; border-radius: var(--lg-r-md) !important; background: rgba(0, 0, 0, .18) !important; }
    html[data-ui="modern"] .swp-page .catalog-edit-shell:not([open]) { display: none; }
    html[data-ui="modern"] .swp-page .catalog-edit-shell > summary { display: none; }
    html[data-ui="modern"] .swp-page .catalog-edit-shell[open] > form { animation: swp-rise .4s var(--lg-spring); }

    {{-- Fields. --}}
    html[data-ui="modern"] .swp-page :is(input.field, select.field, textarea.field) { border: 1px solid var(--lg-border); border-radius: 14px; background: rgba(0, 0, 0, .26); color: var(--lg-text); transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .swp-page :is(.field)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .swp-page :is(.field):focus { outline: 0; border-color: rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .34); }
    html[data-ui="modern"] .swp-page select.field option { color: #111; }
    html[data-ui="modern"] .swp-page .ds-label { color: var(--lg-text-2); }
    html[data-ui="modern"] .swp-page .ds-help { color: var(--lg-text-3); }

    {{-- Buttons. --}}
    html[data-ui="modern"] .swp-page .ds-btn { border-radius: 99px; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swp-page .ds-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .swp-page .ds-btn--primary { border: 0; background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .swp-page .ds-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .swp-page .ds-btn--secondary, html[data-ui="modern"] .swp-page .ds-btn--ghost { border: 0; background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] .swp-page .ds-btn--danger { border: 0; background: rgba(251, 113, 133, .16); color: var(--lg-bad); }
    html[data-ui="modern"] .swp-page .ds-btn--danger:hover { background: rgba(251, 113, 133, .28); }
    html[data-ui="modern"] .swp-page :is(button, a, summary):focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .swp-page .catalog-list { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .swp-page, html[data-ui="modern"] .swp-page *, html[data-ui="modern"] .swp-top * { animation: none !important; transition: none !important; }
    }
</style>
