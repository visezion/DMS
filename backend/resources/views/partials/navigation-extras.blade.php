{{-- Styles for the navigation extras: breadcrumb trail, module tabs, "More" (legacy) group, top-bar search, quick search and the Settings hub. Uses only the design-system tokens, so dark mode follows. --}}
<style>
    .ds-crumb ol { display: flex; align-items: center; gap: 0.35rem; margin: 0; padding: 0; list-style: none; min-width: 0; }
    .ds-crumb li { display: inline-flex; align-items: center; gap: 0.35rem; min-width: 0; }
    .ds-crumb li + li::before { content: "\203A"; color: var(--ds-muted); }
    .ds-crumb a { color: var(--ds-muted); text-decoration: none; }
    .ds-crumb a:hover { color: var(--ds-text); text-decoration: underline; }
    .ds-crumb li:not(:last-child) { flex-shrink: 0; }
    .ds-crumb li:last-child { overflow: hidden; text-overflow: ellipsis; }
    @media (max-width: 639px) { .ds-crumb li:not(:last-child):not(:first-child) { display: none; } }

    .ds-module-menu { margin: -0.25rem 0 0.25rem; }

    .ds-nav-more { margin: 0.125rem 0; }
    .ds-nav-more-summary {
        display: flex; align-items: center; gap: 0.5rem; padding: 0.35rem 0.6rem; border-radius: 6px; cursor: pointer; list-style: none;
        font-size: 0.8125rem; font-weight: 600; color: var(--ds-muted);
    }
    .ds-nav-more-summary::-webkit-details-marker { display: none; }
    .ds-nav-more-summary:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-nav-more-summary .ds-nav-chevron { margin-left: auto; }
    .ds-nav-more[open] > .ds-nav-more-summary .ds-nav-chevron { transform: rotate(180deg); }
    .ds-nav-more > ul { margin-left: 0.5rem; padding-left: 0.5rem; border-left: 1px solid var(--ds-border); }

    .ds-search-btn {
        display: inline-flex; align-items: center; gap: 0.5rem; min-height: 2.25rem; padding: 0.25rem 0.5rem 0.25rem 0.7rem; min-width: 12rem;
        border-radius: var(--ds-radius-sm); border: 1px solid var(--ds-border); background: var(--ds-bg); color: var(--ds-muted);
        font-size: 0.8125rem; cursor: pointer;
    }
    .ds-search-btn:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-search-btn kbd { margin-left: auto; font-family: var(--ds-mono); font-size: 0.6875rem; padding: 0.1rem 0.35rem; border: 1px solid var(--ds-border-strong); border-radius: 4px; background: var(--ds-surface); color: var(--ds-muted); }
    .ds-search-btn--icon { display: none; }
    @media (max-width: 1023px) { .ds-search-btn { display: none; } .ds-search-btn--icon { display: inline-flex; } }

    html.cmdk-open { overflow: hidden; }
    .cmdk[hidden] { display: none; }
    .cmdk { position: fixed; inset: 0; z-index: 200; display: flex; align-items: flex-start; justify-content: center; padding: 8vh 1rem 1rem; }
    .cmdk__backdrop { position: absolute; inset: 0; background: rgba(15, 23, 42, 0.55); }
    .cmdk__panel {
        position: relative; width: 100%; max-width: 40rem; max-height: 76vh; display: flex; flex-direction: column;
        background: var(--ds-surface); color: var(--ds-text); border: 1px solid var(--ds-border-strong); border-radius: var(--ds-radius);
        box-shadow: 0 20px 50px rgba(2, 6, 23, 0.35); overflow: hidden;
    }
    .cmdk__bar { display: flex; align-items: center; gap: 0.6rem; padding: 0.6rem 0.85rem; border-bottom: 1px solid var(--ds-border); color: var(--ds-muted); }
    .cmdk__input { flex: 1; min-width: 0; border: 0; outline: none; background: transparent; color: var(--ds-text); font-size: 1rem; padding: 0.35rem 0; }
    .cmdk__input:focus-visible { outline: none; }
    .cmdk__bar:focus-within { box-shadow: inset 0 -2px 0 var(--ds-focus); }
    .cmdk__close { display: none; border: 0; background: transparent; color: var(--ds-muted); cursor: pointer; padding: 0.35rem; border-radius: 6px; }
    .cmdk__list { list-style: none; margin: 0; padding: 0.35rem; overflow-y: auto; flex: 1; }
    .cmdk__item a { display: flex; flex-direction: column; gap: 0.1rem; padding: 0.5rem 0.65rem; border-radius: var(--ds-radius-sm); text-decoration: none; color: var(--ds-text); }
    .cmdk__item.is-active a { background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .cmdk__label { font-size: 0.9375rem; font-weight: 600; overflow-wrap: anywhere; }
    .cmdk__meta { font-size: 0.75rem; color: var(--ds-muted); overflow-wrap: anywhere; }
    .cmdk__item.is-active .cmdk__meta { color: var(--ds-accent-text); }
    .cmdk__empty { margin: 0; padding: 1.25rem; font-size: 0.875rem; color: var(--ds-muted); text-align: center; }
    .cmdk__empty a { color: var(--ds-accent-text); }
    .cmdk__foot { display: flex; gap: 1rem; margin: 0; padding: 0.5rem 0.85rem; border-top: 1px solid var(--ds-border); font-size: 0.75rem; color: var(--ds-muted); }
    .cmdk__foot kbd { font-family: var(--ds-mono); font-size: 0.6875rem; padding: 0.05rem 0.3rem; border: 1px solid var(--ds-border-strong); border-radius: 4px; }
    @media (max-width: 639px) {
        .cmdk { padding: 0; }
        .cmdk__panel { max-width: none; max-height: none; height: 100%; border: 0; border-radius: 0; }
        .cmdk__close { display: inline-flex; }
        .cmdk__foot { display: none; }
        .cmdk__item a { padding: 0.75rem; }
    }

    .hub-grid { display: grid; gap: 1rem; grid-template-columns: 1fr; }
    @media (min-width: 720px) { .hub-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (min-width: 1280px) { .hub-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    .hub-card { display: flex; flex-direction: column; }
    .hub-card ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.15rem; }
    .hub-link { display: flex; gap: 0.65rem; padding: 0.5rem 0.6rem; border-radius: var(--ds-radius-sm); text-decoration: none; color: var(--ds-text); }
    .hub-link:hover { background: var(--ds-hover); }
    .hub-link .ds-icon { margin-top: 0.15rem; color: var(--ds-accent-text); flex-shrink: 0; }
    .hub-link strong { display: block; font-size: 0.9375rem; font-weight: 650; }
    .hub-link span.hub-desc { display: block; font-size: 0.8125rem; color: var(--ds-muted); }
    .hub-pending { font-size: 0.875rem; color: var(--ds-muted); margin: 0; }
    .hub-filter { max-width: 28rem; }
</style>
