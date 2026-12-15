{{--
    DMS design system: tokens and components, inlined (critical CSS) so the layout and every shared component look right even when
    the compiled Tailwind build on a server is stale. Documented in docs/strategy/DESIGN_SYSTEM.md.

    Rules: neutral grays, ONE accent (the brand primary color from Settings > Branding), no gradients/glows, status is never
    color only (icon + words), 16px gutters on phones, visible focus. Dark theme = html[data-theme="dark"] (set by theme-init).
    No external fonts or icons: a system font stack and the inline Lucide icons (<x-icon>).
--}}
<style id="ds-styles">
    :root {
        --ds-font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, "Noto Sans", sans-serif;
        --ds-mono: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace;

        --ds-bg: #f4f6f9;
        --ds-surface: #ffffff;
        --ds-surface-2: #f8fafc;
        --ds-border: #dfe5ee;
        --ds-border-strong: #c5cfdd;
        --ds-text: #0f172a;
        --ds-text-2: #475569;
        --ds-muted: #5b6b80;
        --ds-hover: #eef2f7;

        --ds-accent: var(--brand-primary, #0ea5e9);
        --ds-accent-strong: #0369a1;
        --ds-accent-text: #0369a1;
        --ds-accent-soft: #e6f3fb;
        --ds-on-accent: #ffffff;
        --ds-focus: #0369a1;

        --ds-success-bg: #e3f5e9; --ds-success-fg: #14532d; --ds-success-bd: #a7dcb8;
        --ds-warning-bg: #fdf1d6; --ds-warning-fg: #78350f; --ds-warning-bd: #efcf86;
        --ds-danger-bg: #fde6e6;  --ds-danger-fg: #7f1d1d;  --ds-danger-bd: #f0b3b3;
        --ds-info-bg: #e3f1fa;    --ds-info-fg: #0c4a6e;    --ds-info-bd: #a9d3ee;
        --ds-neutral-bg: #eef1f5; --ds-neutral-fg: #334155; --ds-neutral-bd: #ced6e1;

        --ds-radius: var(--brand-radius-lg, 12px);
        --ds-radius-sm: var(--brand-radius-md, 8px);
        --ds-shadow: 0 1px 2px rgba(15, 23, 42, 0.05);
        --ds-sidebar-w: 17rem;
    }

    /* Branding (App\Support\Branding): --brand-primary-strong / -on-strong / -on-dark are derived server-side so text and buttons
       always reach 4.5:1 contrast, whatever primary color was configured. The fallbacks are the stock sky-blue values. */
    :root {
        --ds-accent-strong: var(--brand-primary-strong, #0369a1);
        --ds-accent-text: var(--brand-primary-strong, #0369a1);
        --ds-on-accent: var(--brand-primary-on-strong, #ffffff);
        --ds-focus: var(--brand-primary-strong, #0369a1);
    }
    @supports (color: color-mix(in srgb, red 50%, blue)) {
        :root {
            --ds-accent-soft: color-mix(in srgb, var(--brand-primary, #0ea5e9) 10%, #fff);
        }
    }

    html[data-theme="dark"] {
        --ds-bg: #0b1220;
        --ds-surface: #111c2d;
        --ds-surface-2: #0f172a;
        --ds-border: #2a3a52;
        --ds-border-strong: #3d4f69;
        --ds-text: #e2eaf4;
        --ds-text-2: #b3c0d2;
        --ds-muted: #9aaabf;
        --ds-hover: #1a2639;

        --ds-accent-soft: #12304a;

        --ds-success-bg: #11301f; --ds-success-fg: #9be3b4; --ds-success-bd: #1f5a37;
        --ds-warning-bg: #3a2a0c; --ds-warning-fg: #f6d58b; --ds-warning-bd: #6b4d12;
        --ds-danger-bg: #3d1717;  --ds-danger-fg: #fbb4b4;  --ds-danger-bd: #7a2a2a;
        --ds-info-bg: #0f2c44;    --ds-info-fg: #a6d8f5;    --ds-info-bd: #1f5278;
        --ds-neutral-bg: #1a2639; --ds-neutral-fg: #c3cfdf; --ds-neutral-bd: #34455e;
    }

    html[data-theme="dark"] {
        --ds-accent-strong: var(--brand-primary-on-dark, #38bdf8);
        --ds-accent-text: var(--brand-primary-on-dark, #7dd3fc);
        --ds-on-accent: var(--brand-primary-on-on-dark, #0b1220);
        --ds-focus: var(--brand-primary-on-dark, #7dd3fc);
    }
    @supports (color: color-mix(in srgb, red 50%, blue)) {
        html[data-theme="dark"] {
            --ds-accent-soft: color-mix(in srgb, var(--brand-primary, #0ea5e9) 18%, #0f172a);
        }
    }

    /* ---- base -------------------------------------------------------------------------------------------------------- */
    body.admin-layout-shell {
        font-family: var(--ds-font);
        color: var(--ds-text);
        background: var(--ds-bg);
        line-height: 1.5;
        -webkit-font-smoothing: antialiased;
    }
    body.admin-layout-shell .font-mono, body.admin-layout-shell code, body.admin-layout-shell pre { font-family: var(--ds-mono); }

    body.admin-layout-shell :focus-visible {
        outline: 2px solid var(--ds-focus);
        outline-offset: 2px;
    }

    .ds-skip {
        position: absolute; left: 0.75rem; top: -3rem; z-index: 100;
        background: var(--ds-surface); color: var(--ds-text); border: 1px solid var(--ds-border-strong);
        border-radius: var(--ds-radius-sm); padding: 0.5rem 0.9rem; font-size: 0.875rem; font-weight: 600;
    }
    .ds-skip:focus { top: 0.75rem; }

    .ds-icon { flex-shrink: 0; display: inline-block; vertical-align: middle; }

    /* ---- shell: sidebar + main -------------------------------------------------------------------------------------- */
    .ds-shell { display: flex; min-height: 100vh; }
    .ds-main { flex: 1 1 0%; min-width: 0; display: flex; flex-direction: column; }

    .ds-sidebar {
        display: none;
        width: var(--ds-sidebar-w);
        flex-shrink: 0;
        flex-direction: column;
        background: var(--ds-surface);
        border-right: 1px solid var(--ds-border);
        position: sticky; top: 0; height: 100vh; overflow-y: auto;
    }
    @media (min-width: 1024px) { .ds-sidebar { display: flex; } }

    .ds-brand { display: flex; align-items: center; gap: 0.75rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--ds-border); min-height: 4rem; }
    .ds-brand img { max-height: 2.25rem; width: auto; max-width: 11rem; object-fit: contain; }
    .ds-brand-mark { display: inline-flex; align-items: center; justify-content: center; width: 2.25rem; height: 2.25rem; border-radius: var(--ds-radius-sm); background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .ds-brand-name { font-weight: 650; font-size: 0.95rem; line-height: 1.2; color: var(--ds-text); overflow-wrap: anywhere; }

    .ds-nav { padding: 0.75rem 0.75rem 1.5rem; font-size: 0.875rem; }
    .ds-nav ul { list-style: none; margin: 0; padding: 0; }
    .ds-nav-group { margin-top: 0.125rem; }
    .ds-nav-summary {
        list-style: none; cursor: pointer; display: flex; align-items: center; gap: 0.6rem;
        padding: 0.5rem 0.75rem; border-radius: var(--ds-radius-sm);
        color: var(--ds-text-2); font-weight: 600; font-size: 0.8125rem; letter-spacing: 0.01em;
    }
    .ds-nav-summary::-webkit-details-marker { display: none; }
    .ds-nav-summary:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-nav-summary .ds-nav-label { flex: 1; min-width: 0; }
    .ds-nav-chevron { transition: transform 0.15s ease; color: var(--ds-muted); }
    .ds-nav-group[open] > .ds-nav-summary .ds-nav-chevron { transform: rotate(180deg); }
    .ds-nav-group.has-active > .ds-nav-summary { color: var(--ds-text); }
    .ds-nav-group > ul { margin: 0.125rem 0 0.375rem 1.05rem; padding-left: 0.5rem; border-left: 1px solid var(--ds-border); }

    .ds-nav-link {
        display: flex; align-items: center; gap: 0.6rem;
        padding: 0.45rem 0.75rem; border-radius: var(--ds-radius-sm);
        color: var(--ds-text-2); text-decoration: none; font-weight: 500;
        position: relative;
    }
    .ds-nav-link:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-nav-link .ds-nav-text { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    .ds-nav-link.is-active { background: var(--ds-accent-soft); color: var(--ds-accent-text); font-weight: 650; }
    .ds-nav-link.is-active::before {
        content: ""; position: absolute; left: -0.5rem; top: 0.3rem; bottom: 0.3rem; width: 3px; border-radius: 2px; background: var(--ds-accent-strong);
    }
    .ds-nav > ul > li > .ds-nav-link.is-active::before { left: -0.75rem; }
    .ds-nav-sub { margin: 0.125rem 0 0.25rem 1.6rem !important; padding-left: 0.5rem !important; border-left: 1px solid var(--ds-border); }
    .ds-nav-sub a {
        display: block; padding: 0.25rem 0.6rem; border-radius: 6px; font-size: 0.8125rem;
        color: var(--ds-muted); text-decoration: none;
    }
    .ds-nav-sub a:hover { color: var(--ds-text); background: var(--ds-hover); }
    .ds-nav-sub a.is-active { color: var(--ds-text); font-weight: 650; }
    .ds-nav-tag {
        font-size: 0.6875rem; font-weight: 600; line-height: 1; padding: 0.2rem 0.4rem; border-radius: 999px;
        border: 1px solid var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg);
    }

    /* ---- mobile drawer ---------------------------------------------------------------------------------------------- */
    .ds-drawer { background: var(--ds-surface); border-right: 1px solid var(--ds-border); }
    .ds-drawer .ds-nav-link, .ds-drawer .ds-nav-summary { padding-top: 0.6rem; padding-bottom: 0.6rem; }

    /* ---- top bar ---------------------------------------------------------------------------------------------------- */
    .ds-topbar {
        position: sticky; top: 0; z-index: 20;
        display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;
        padding: 0.5rem 1rem; min-height: 3.5rem;
        background: var(--ds-surface); border-bottom: 1px solid var(--ds-border);
    }
    @media (min-width: 1024px) { .ds-topbar { padding: 0.5rem 2rem; } }
    .ds-topbar-left { display: flex; align-items: center; gap: 0.75rem; min-width: 0; }
    .ds-topbar-right { display: flex; align-items: center; gap: 0.5rem; flex-shrink: 0; }
    .ds-crumb { min-width: 0; font-size: 0.8125rem; color: var(--ds-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ds-crumb strong { color: var(--ds-text); font-weight: 650; }
    .ds-icon-btn {
        display: inline-flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem;
        border-radius: var(--ds-radius-sm); border: 1px solid var(--ds-border); background: var(--ds-surface); color: var(--ds-text-2); cursor: pointer;
    }
    .ds-icon-btn:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-chip-btn {
        display: inline-flex; align-items: center; gap: 0.5rem; min-height: 2.25rem; padding: 0.25rem 0.75rem;
        border-radius: 999px; border: 1px solid var(--ds-border); background: var(--ds-surface); color: var(--ds-text);
        font-size: 0.8125rem; font-weight: 600; text-decoration: none; cursor: pointer; white-space: nowrap;
    }
    .ds-chip-btn:hover { background: var(--ds-hover); }
    .ds-chip-btn[data-tone="success"] { border-color: var(--ds-success-bd); background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-chip-btn[data-tone="warning"] { border-color: var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-chip-btn[data-tone="danger"] { border-color: var(--ds-danger-bd); background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-only-mobile { display: inline-flex; }
    @media (min-width: 1024px) { .ds-only-mobile { display: none !important; } }
    .ds-only-sm { display: block; }
    @media (min-width: 768px) { .ds-only-sm { display: none !important; } }
    .ds-hide-sm { display: none !important; }
    @media (min-width: 768px) { .ds-hide-sm { display: inline-flex !important; } }
    .ds-show-sm-only { display: inline-flex; }
    @media (min-width: 768px) { .ds-show-sm-only { display: none !important; } }
    .ds-menu {
        position: absolute; right: 0; margin-top: 0.5rem; width: 16rem; z-index: 50;
        background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius); box-shadow: 0 8px 24px rgba(15, 23, 42, 0.14);
    }
    .ds-menu a, .ds-menu button.ds-menu-item {
        display: flex; align-items: center; gap: 0.6rem; width: 100%; text-align: left; padding: 0.5rem 0.75rem; border-radius: 6px;
        font-size: 0.875rem; color: var(--ds-text-2); text-decoration: none; background: none; border: 0; cursor: pointer;
    }
    .ds-menu a:hover, .ds-menu button.ds-menu-item:hover { background: var(--ds-hover); color: var(--ds-text); }
    .ds-avatar {
        display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: 999px; overflow: hidden;
        background: var(--ds-accent-soft); color: var(--ds-accent-text); font-size: 0.8125rem; font-weight: 700; border: 1px solid var(--ds-border);
    }
    .ds-select {
        min-height: 2.5rem; max-width: 100%;
        border: 1px solid var(--ds-border-strong); background: var(--ds-surface); color: var(--ds-text);
        border-radius: var(--ds-radius-sm); padding: 0.35rem 0.6rem; font-size: 0.8125rem;
    }

    /* ---- page ------------------------------------------------------------------------------------------------------- */
    /* Pages use the full width of the content area (owner preference); text blocks keep their own reading measure. */
    .ds-page { width: 100%; max-width: none; margin: 0; padding: 1.25rem 1rem 3rem; display: flex; flex-direction: column; gap: 1.25rem; min-width: 0; }
    @media (min-width: 1024px) { .ds-page { padding-left: 1.75rem; padding-right: 1.75rem; } }
    @media (min-width: 1024px) { .ds-page { padding: 1.75rem 2rem 4rem; gap: 1.5rem; } }
    .ds-page > * { min-width: 0; }

    .ds-page-header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 1rem; }
    .ds-page-header__main { display: flex; align-items: flex-start; gap: 0.875rem; min-width: 0; flex: 1 1 18rem; }
    .ds-page-header__icon {
        display: inline-flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; flex-shrink: 0;
        border-radius: var(--ds-radius-sm); background: var(--ds-accent-soft); color: var(--ds-accent-text);
    }
    .ds-page-header__eyebrow { margin: 0 0 0.125rem; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ds-muted); }
    .ds-page-header h1 { margin: 0; font-size: 1.5rem; line-height: 1.25; font-weight: 700; color: var(--ds-text); overflow-wrap: anywhere; }
    .ds-page-header p.ds-page-header__desc { margin: 0.25rem 0 0; max-width: 46rem; font-size: 0.9375rem; color: var(--ds-text-2); }
    .ds-page-header__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
    /* Short description + "?" that opens the full explanation (native <details>: keyboard and screen-reader friendly, no script). */
    .ds-page-header__descrow { display: flex; flex-wrap: nowrap; align-items: center; gap: 0.375rem; margin-top: 0.25rem; min-width: 0; }
    /* Always one line: a few words; anything longer is cut with an ellipsis and its full text is behind the "?" button. */
    .ds-page-header__descrow p.ds-page-header__desc { margin: 0; min-width: 0; max-width: 40rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ds-help { position: relative; display: inline-block; }
    .ds-help__btn { list-style: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border-radius: 999px; color: var(--ds-muted); }
    .ds-help__btn::-webkit-details-marker { display: none; }
    .ds-help__btn:hover, .ds-help[open] .ds-help__btn { color: var(--ds-accent-text, var(--ds-text)); background: var(--ds-surface-2, rgba(127,127,127,.12)); }
    .ds-help__btn:focus-visible { outline: 2px solid var(--ds-focus, currentColor); outline-offset: 2px; }
    .ds-help__panel { position: absolute; z-index: 30; top: calc(100% + 0.375rem); left: 0; width: min(34rem, calc(100vw - 2rem)); max-height: min(70vh, 32rem); overflow-y: auto; padding: 0.75rem 0.875rem; border: 1px solid var(--ds-border); border-radius: 0.75rem; background: var(--ds-surface, #fff); color: var(--ds-text); box-shadow: 0 10px 30px rgba(15,23,42,.14); font-size: 0.875rem; line-height: 1.55; }
    .ds-help__panel p { margin: 0; }
    .ds-help__panel h3 { margin: 0.75rem 0 0.25rem; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ds-muted); }
    .ds-help__panel ul { margin: 0; padding-left: 1.1rem; list-style: disc; }
    .ds-help__panel li { margin: 0.125rem 0; }
    .ds-help__panel a { color: var(--ds-accent-text, inherit); text-decoration: underline; }
    .ds-help__panel .ds-help__title { margin-bottom: 0.25rem; font-weight: 600; }
    @media (max-width: 639px) { .ds-help__panel { position: fixed; left: 1rem; right: 1rem; top: auto; width: auto; } }

    /* The base line is an inset shadow (not a border + negative tab margin), so nothing overflows vertically: no stray vertical
       scrollbar next to the tabs. Sideways scrolling stays for narrow screens, without a visible scrollbar. */
    .ds-tabs { display: flex; flex-wrap: nowrap; gap: 0.25rem; overflow-x: auto; overflow-y: hidden; max-width: 100%; box-shadow: inset 0 -1px 0 var(--ds-border); scrollbar-width: none; -webkit-overflow-scrolling: touch; }
    .ds-tabs::-webkit-scrollbar { display: none; }
    /* Narrow screens: a fade on the edge that still has hidden tabs tells the user the bar scrolls (set by the script in ui/tabs). */
    .ds-tabs.has-more-end { -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 2.5rem), transparent); mask-image: linear-gradient(to right, #000 calc(100% - 2.5rem), transparent); }
    .ds-tabs.has-more-start { -webkit-mask-image: linear-gradient(to left, #000 calc(100% - 2.5rem), transparent); mask-image: linear-gradient(to left, #000 calc(100% - 2.5rem), transparent); }
    .ds-tabs.has-more-start.has-more-end { -webkit-mask-image: linear-gradient(to right, transparent, #000 2.5rem, #000 calc(100% - 2.5rem), transparent); mask-image: linear-gradient(to right, transparent, #000 2.5rem, #000 calc(100% - 2.5rem), transparent); }
    .ds-tab {
        display: inline-flex; align-items: center; gap: 0.4rem; white-space: nowrap; padding: 0.55rem 0.85rem; flex: 0 0 auto;
        font-size: 0.875rem; font-weight: 600; color: var(--ds-text-2); text-decoration: none; border-bottom: 2px solid transparent;
    }
    .ds-tab:hover { color: var(--ds-text); }
    .ds-tab.is-active { color: var(--ds-accent-text); border-bottom-color: var(--ds-accent-strong); }
    .ds-subtabs { display: flex; flex-wrap: wrap; gap: 0.25rem 1.25rem; padding: 0.5rem 0; }
    .ds-subtabs a { font-size: 0.8125rem; color: var(--ds-muted); text-decoration: none; padding: 0.15rem 0; border-bottom: 2px solid transparent; }
    .ds-subtabs a:hover { color: var(--ds-text); }
    .ds-subtabs a.is-active { color: var(--ds-text); font-weight: 650; border-bottom-color: var(--ds-accent-strong); }

    .ds-card { background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius); box-shadow: var(--ds-shadow); min-width: 0; }
    .ds-card__header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
    .ds-card__title { margin: 0; font-size: 1rem; font-weight: 650; color: var(--ds-text); display: flex; align-items: center; gap: 0.5rem; }
    .ds-card__desc { margin: 0.125rem 0 0; font-size: 0.8125rem; color: var(--ds-muted); }
    .ds-card__body { padding: 1.25rem; }
    .ds-card--flush .ds-card__body { padding: 0; }

    .ds-stats { display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); }
    .ds-stat { background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius); padding: 1rem 1.125rem; box-shadow: var(--ds-shadow); text-decoration: none; display: block; min-width: 0; }
    a.ds-stat:hover { border-color: var(--ds-border-strong); background: var(--ds-surface-2); }
    .ds-stat__label { display: flex; align-items: center; gap: 0.4rem; margin: 0; font-size: 0.8125rem; font-weight: 500; color: var(--ds-text-2); }
    .ds-stat__value { margin: 0.375rem 0 0; font-size: 1.75rem; line-height: 1.15; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; }
    .ds-stat__hint { margin: 0.25rem 0 0; font-size: 0.8125rem; color: var(--ds-muted); }
    .ds-stat[data-tone="warning"] { border-color: var(--ds-warning-bd); }
    .ds-stat[data-tone="danger"] { border-color: var(--ds-danger-bd); }

    /* ---- status badge: icon + words, never color only --------------------------------------------------------------- */
    .ds-badge {
        display: inline-flex; align-items: center; gap: 0.3rem; max-width: 100%; padding: 0.15rem 0.55rem; border-radius: 999px;
        border: 1px solid var(--ds-neutral-bd); background: var(--ds-neutral-bg); color: var(--ds-neutral-fg);
        font-size: 0.75rem; font-weight: 600; line-height: 1.4; white-space: nowrap;
    }
    .ds-badge[data-tone="success"] { border-color: var(--ds-success-bd); background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-badge[data-tone="warning"] { border-color: var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-badge[data-tone="danger"] { border-color: var(--ds-danger-bd); background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-badge[data-tone="info"] { border-color: var(--ds-info-bd); background: var(--ds-info-bg); color: var(--ds-info-fg); }

    /* ---- alerts ------------------------------------------------------------------------------------------------------ */
    .ds-alert { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.75rem 1rem; border-radius: var(--ds-radius-sm); border: 1px solid var(--ds-neutral-bd); background: var(--ds-neutral-bg); color: var(--ds-neutral-fg); font-size: 0.875rem; }
    .ds-alert[data-tone="success"] { border-color: var(--ds-success-bd); background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-alert[data-tone="warning"] { border-color: var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-alert[data-tone="danger"] { border-color: var(--ds-danger-bd); background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-alert[data-tone="info"] { border-color: var(--ds-info-bd); background: var(--ds-info-bg); color: var(--ds-info-fg); }

    /* ---- empty state ------------------------------------------------------------------------------------------------- */
    .ds-empty { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 0.5rem; padding: 2.5rem 1.25rem; color: var(--ds-text-2); }
    .ds-empty__icon { color: var(--ds-muted); }
    .ds-empty__title { margin: 0.25rem 0 0; font-size: 1rem; font-weight: 650; color: var(--ds-text); }
    .ds-empty__text { margin: 0; max-width: 28rem; font-size: 0.875rem; }
    .ds-empty__actions { margin-top: 0.75rem; display: flex; flex-wrap: wrap; justify-content: center; gap: 0.5rem; }

    /* ---- table ------------------------------------------------------------------------------------------------------- */
    .ds-table-wrap { overflow-x: auto; max-width: 100%; }
    .ds-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
    .ds-table th { text-align: left; padding: 0.625rem 1rem; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.03em; text-transform: uppercase; color: var(--ds-muted); background: var(--ds-surface-2); border-bottom: 1px solid var(--ds-border); white-space: nowrap; }
    .ds-table td { padding: 0.75rem 1rem; border-bottom: 1px solid var(--ds-border); color: var(--ds-text); vertical-align: top; }
    .ds-table tbody tr:last-child td { border-bottom: 0; }
    .ds-table tbody tr:hover td { background: var(--ds-surface-2); }

    /* ---- buttons ----------------------------------------------------------------------------------------------------- */
    .ds-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 0.45rem; min-height: 2.25rem; padding: 0.4rem 0.9rem;
        border-radius: var(--ds-radius-sm); border: 1px solid transparent; font-size: 0.875rem; font-weight: 600; line-height: 1.25;
        text-decoration: none; cursor: pointer; white-space: nowrap; font-family: inherit;
    }
    .ds-btn:disabled, .ds-btn[aria-disabled="true"] { opacity: 0.55; cursor: not-allowed; }
    .ds-btn--primary { background: var(--ds-accent-strong); color: var(--ds-on-accent); border-color: var(--ds-accent-strong); }
    .ds-btn--primary:hover:not(:disabled) { filter: brightness(1.1); }
    .ds-btn--secondary { background: var(--ds-surface); color: var(--ds-text); border-color: var(--ds-border-strong); }
    .ds-btn--secondary:hover:not(:disabled) { background: var(--ds-hover); }
    .ds-btn--danger { background: #b42318; color: #fff; border-color: #b42318; }
    .ds-btn--danger:hover:not(:disabled) { background: #9a1c12; }
    .ds-btn--ghost { background: transparent; color: var(--ds-text-2); }
    .ds-btn--ghost:hover:not(:disabled) { background: var(--ds-hover); color: var(--ds-text); }
    .ds-btn--sm { min-height: 1.875rem; padding: 0.25rem 0.65rem; font-size: 0.8125rem; }

    /* ---- form fields ------------------------------------------------------------------------------------------------- */
    .ds-field { display: flex; flex-direction: column; gap: 0.3rem; min-width: 0; }
    .ds-label { font-size: 0.8125rem; font-weight: 600; color: var(--ds-text); }
    .ds-help { font-size: 0.8125rem; color: var(--ds-muted); }
    .ds-error { font-size: 0.8125rem; color: var(--ds-danger-fg); font-weight: 500; }
    .ds-input, .ds-textarea {
        width: 100%; min-height: 2.5rem; padding: 0.45rem 0.7rem; border: 1px solid var(--ds-border-strong); border-radius: var(--ds-radius-sm);
        background: var(--ds-surface); color: var(--ds-text); font-size: 0.9375rem; font-family: inherit;
    }
    .is-invalid { border-color: #e11d48 !important; }
    /* The dark theme gives every input a border with !important; an invalid field must still show red there. */
    html[data-theme="dark"] body.admin-layout-shell input.is-invalid:not([type="checkbox"]):not([type="radio"]),
    html[data-theme="dark"] body.admin-layout-shell select.is-invalid:not([multiple]),
    html[data-theme="dark"] body.admin-layout-shell select.is-invalid[multiple],
    html[data-theme="dark"] body.admin-layout-shell textarea.is-invalid:not([readonly]),
    html[data-theme="dark"] body.admin-layout-shell textarea.is-invalid[readonly] { border-color: #fb7185 !important; }
    .ds-input:focus, .ds-textarea:focus { outline: 2px solid var(--ds-focus); outline-offset: 0; border-color: var(--ds-focus); }

    .ds-section-title { margin: 0; font-size: 0.8125rem; font-weight: 650; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ds-muted); }
    .ds-grid-2 { display: grid; gap: 1rem; grid-template-columns: 1fr; }
    @media (min-width: 1024px) { .ds-grid-2 { grid-template-columns: 1fr 1fr; } }
    .ds-list { list-style: none; margin: 0; padding: 0; }
    .ds-list > li { display: flex; align-items: center; gap: 0.75rem; padding: 0.75rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
    .ds-list > li:last-child { border-bottom: 0; }

    /* ---- Phone width: nothing may push the page wider than the screen ---------------------------------------------------
       Grid and card children default to min-width:auto and grow to their longest word or table; :where() keeps this at
       zero specificity so an explicit min-w-* class still wins. Scrollers are positioned so an absolutely placed child
       (sr-only labels in table headers) is clipped by them instead of widening the page. */
    :where(.grid, .ds-card__body) > * { min-width: 0; }
    :where(.overflow-auto, .overflow-x-auto, .ds-table-wrap, .ds-tabs) { position: relative; }
    :where(.truncate) { max-width: 100%; }
    .ds-chip-btn, .ds-btn { max-width: 100%; }
    :where(.ds-card__header) > * { min-width: 0; }
    @media (max-width: 640px) { .ds-chip-btn, .ds-btn { white-space: normal; text-align: left; } }

    /* Toggle chip after a visually hidden checkbox (weekday pickers). Uses the accent pair so it keeps contrast in both themes. */
    .ds-day-chip {
        display: inline-block; padding: 0.375rem 0.875rem; border: 1px solid var(--ds-border-strong); border-radius: 999px;
        font-size: 0.875rem; font-weight: 500; color: var(--ds-text-2); background: var(--ds-surface); transition: background-color .15s, color .15s, border-color .15s;
    }
    input:checked + .ds-day-chip { background: var(--ds-accent-strong); border-color: var(--ds-accent-strong); color: var(--ds-on-accent); }
    input:focus-visible + .ds-day-chip { box-shadow: 0 0 0 3px color-mix(in srgb, var(--ds-focus) 35%, transparent); }

    /* ---- 2026-12 refresh: depth, icon bubbles and the richer components (hero, progress, steps, choice, timeline) ------ */
    :root {
        --ds-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), 0 6px 18px -10px rgba(15, 23, 42, 0.12);
        --ds-shadow-hover: 0 2px 4px rgba(15, 23, 42, 0.05), 0 12px 28px -12px rgba(15, 23, 42, 0.2);
        --ds-radius-xl: calc(var(--ds-radius) + 4px);
        --ds-accent-2: #6366f1;
    }
    html[data-theme="dark"] {
        --ds-shadow: 0 1px 2px rgba(0, 0, 0, 0.3), 0 8px 20px -12px rgba(0, 0, 0, 0.6);
        --ds-shadow-hover: 0 2px 4px rgba(0, 0, 0, 0.35), 0 14px 30px -12px rgba(0, 0, 0, 0.7);
        --ds-accent-2: #818cf8;
    }
    .ds-card { border-radius: var(--ds-radius-xl); }
    .ds-card__header { padding: 1rem 1.25rem 0.875rem; }
    .ds-card__title > .ds-icon { box-sizing: content-box; padding: 0.3rem; border-radius: 0.5rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .ds-page-header__icon { width: 2.75rem; height: 2.75rem; border-radius: 0.875rem; box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--ds-accent) 22%, transparent); }
    .ds-stat { border-radius: var(--ds-radius-xl); position: relative; overflow: hidden; transition: box-shadow .15s ease, transform .15s ease; }
    a.ds-stat:hover { box-shadow: var(--ds-shadow-hover); transform: translateY(-1px); background: var(--ds-surface); }
    .ds-stat__label > .ds-icon { box-sizing: content-box; padding: 0.3rem; border-radius: 0.5rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .ds-stat::after { content: ""; position: absolute; left: 0; right: 0; top: 0; height: 3px; background: transparent; }
    .ds-stat[data-tone="success"]::after { background: var(--ds-success-bd); }
    .ds-stat[data-tone="warning"]::after { background: #f59e0b; }
    .ds-stat[data-tone="danger"]::after { background: #ef4444; }
    .ds-stat[data-tone="info"]::after { background: var(--ds-accent); }
    .ds-stat[data-tone="warning"] .ds-stat__label > .ds-icon { background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-stat[data-tone="danger"] .ds-stat__label > .ds-icon { background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-stat[data-tone="success"] .ds-stat__label > .ds-icon { background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-empty__icon { box-sizing: content-box; padding: 1rem; border-radius: 999px; background: var(--ds-accent-soft); color: var(--ds-accent-text); box-shadow: 0 0 0 8px color-mix(in srgb, var(--ds-accent) 6%, transparent); }
    .ds-table-wrap { border-radius: inherit; }
    .ds-btn { transition: background-color .15s ease, box-shadow .15s ease, filter .15s ease; }
    .ds-btn--primary { box-shadow: 0 1px 2px rgba(15, 23, 42, 0.12), inset 0 1px 0 rgba(255, 255, 255, 0.12); }

    /* Hero: the summary at the top of a page (state, key numbers, the main action). A thin colored strip says the tone. */
    .ds-hero { position: relative; overflow: hidden; background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow); padding: 1.25rem; }
    @media (min-width: 1024px) { .ds-hero { padding: 1.5rem 1.75rem; } }
    .ds-hero::before { content: ""; position: absolute; inset: 0 0 auto 0; height: 4px; background: linear-gradient(90deg, var(--ds-accent), var(--ds-accent-2)); }
    .ds-hero[data-tone="success"]::before { background: linear-gradient(90deg, #10b981, #14b8a6); }
    .ds-hero[data-tone="warning"]::before { background: linear-gradient(90deg, #f59e0b, #f97316); }
    .ds-hero[data-tone="danger"]::before { background: linear-gradient(90deg, #ef4444, #f97316); }
    .ds-hero[data-tone="neutral"]::before { background: var(--ds-border-strong); }
    .ds-hero__grid { display: grid; gap: 1.25rem; grid-template-columns: 1fr; align-items: center; }
    @media (min-width: 1024px) { .ds-hero__grid.has-aside { grid-template-columns: minmax(0, 1.6fr) minmax(16rem, 1fr); } }
    .ds-hero__head { display: flex; align-items: flex-start; gap: 0.875rem; min-width: 0; }
    .ds-hero__icon { display: inline-flex; align-items: center; justify-content: center; width: 3rem; height: 3rem; flex-shrink: 0; border-radius: 1rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .ds-hero[data-tone="success"] .ds-hero__icon { background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-hero[data-tone="warning"] .ds-hero__icon { background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-hero[data-tone="danger"] .ds-hero__icon { background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-hero__eyebrow { margin: 0; font-size: 0.75rem; font-weight: 650; letter-spacing: 0.05em; text-transform: uppercase; color: var(--ds-muted); }
    .ds-hero__title { margin: 0.125rem 0 0; font-size: 1.25rem; line-height: 1.3; font-weight: 700; color: var(--ds-text); overflow-wrap: anywhere; }
    .ds-hero__text { margin: 0.375rem 0 0; font-size: 0.9375rem; color: var(--ds-text-2); max-width: 48rem; }
    .ds-hero__body { margin-top: 1rem; }

    /* Progress: a bar, or a ring with the number in the middle. */
    .ds-progress { height: 0.625rem; border-radius: 999px; background: var(--ds-neutral-bg); overflow: hidden; }
    .ds-progress > span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, var(--ds-accent), var(--ds-accent-2)); transition: width .4s ease; }
    .ds-progress[data-tone="success"] > span { background: linear-gradient(90deg, #10b981, #14b8a6); }
    .ds-progress[data-tone="warning"] > span { background: linear-gradient(90deg, #f59e0b, #f97316); }
    .ds-progress[data-tone="danger"] > span { background: linear-gradient(90deg, #ef4444, #f97316); }
    .ds-ring { position: relative; display: inline-grid; place-items: center; flex-shrink: 0; }
    .ds-ring svg { transform: rotate(-90deg); }
    .ds-ring__track { stroke: var(--ds-neutral-bg); }
    .ds-ring__value { stroke: var(--ds-accent-strong); transition: stroke-dashoffset .5s ease; }
    .ds-ring[data-tone="success"] .ds-ring__value { stroke: #10b981; }
    .ds-ring[data-tone="warning"] .ds-ring__value { stroke: #f59e0b; }
    .ds-ring[data-tone="danger"] .ds-ring__value { stroke: #ef4444; }
    .ds-ring__label { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; line-height: 1.1; }
    .ds-ring__num { font-size: 1.5rem; font-weight: 750; color: var(--ds-text); font-variant-numeric: tabular-nums; }
    .ds-ring__sub { font-size: 0.6875rem; font-weight: 600; color: var(--ds-muted); text-transform: uppercase; letter-spacing: 0.04em; }

    /* Steps: a numbered vertical path. State per step: done, current, todo, skipped. */
    .ds-steps { list-style: none; margin: 0; padding: 0; }
    .ds-step { position: relative; display: grid; grid-template-columns: 2.25rem minmax(0, 1fr); gap: 0.875rem; padding: 0 0 1.25rem; }
    .ds-step:last-child { padding-bottom: 0; }
    .ds-step::before { content: ""; position: absolute; left: 1.0625rem; top: 2.5rem; bottom: 0.25rem; width: 2px; border-radius: 2px; background: var(--ds-border); }
    .ds-step:last-child::before { display: none; }
    .ds-step[data-state="done"]::before { background: var(--ds-success-bd); }
    .ds-step__dot { width: 2.25rem; height: 2.25rem; border-radius: 999px; display: grid; place-items: center; font-size: 0.875rem; font-weight: 700; background: var(--ds-surface); color: var(--ds-text-2); border: 2px solid var(--ds-border-strong); position: relative; z-index: 1; }
    .ds-step[data-state="done"] .ds-step__dot { background: var(--ds-success-bg); color: var(--ds-success-fg); border-color: var(--ds-success-bd); }
    .ds-step[data-state="current"] .ds-step__dot { background: var(--ds-accent-strong); color: var(--ds-on-accent); border-color: var(--ds-accent-strong); box-shadow: 0 0 0 5px color-mix(in srgb, var(--ds-accent) 20%, transparent); }
    .ds-step[data-state="skipped"] .ds-step__dot { border-style: dashed; color: var(--ds-muted); }
    .ds-step__body { min-width: 0; padding-top: 0.3rem; }
    .ds-step[data-state="current"] .ds-step__body { padding: 0.75rem 1rem; margin-top: -0.25rem; border-radius: var(--ds-radius); background: var(--ds-accent-soft); border: 1px solid color-mix(in srgb, var(--ds-accent) 30%, transparent); }
    .ds-step__title { margin: 0; font-weight: 650; color: var(--ds-text); }

    /* Choice cards: a radio or checkbox shown as a large card (the input stays a real input). */
    .ds-choice { display: flex; align-items: flex-start; gap: 0.75rem; padding: 0.875rem 1rem; border: 2px solid var(--ds-border); border-radius: var(--ds-radius); background: var(--ds-surface); cursor: pointer; transition: border-color .15s ease, background-color .15s ease, box-shadow .15s ease; }
    .ds-choice:hover { border-color: var(--ds-border-strong); }
    .ds-choice:has(input:checked) { border-color: var(--ds-accent-strong); background: var(--ds-accent-soft); box-shadow: var(--ds-shadow); }
    .ds-choice:has(input:focus-visible) { outline: 2px solid var(--ds-focus); outline-offset: 2px; }
    .ds-choice input { margin-top: 0.2rem; width: 1.1rem; height: 1.1rem; flex-shrink: 0; accent-color: var(--ds-accent-strong); }
    .ds-choice__title { display: flex; align-items: center; gap: 0.4rem; margin: 0; font-weight: 650; color: var(--ds-text); }
    .ds-choice__text { margin: 0.2rem 0 0; font-size: 0.8125rem; color: var(--ds-text-2); }

    /* Section heading outside a card: icon, title, one line, actions on the right. */
    .ds-section { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 0.75rem; }
    .ds-section__title { display: flex; align-items: center; gap: 0.5rem; margin: 0; font-size: 1.0625rem; font-weight: 700; color: var(--ds-text); }
    .ds-section__title > .ds-icon { box-sizing: content-box; padding: 0.35rem; border-radius: 0.6rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
    .ds-section__text { margin: 0.25rem 0 0; font-size: 0.875rem; color: var(--ds-text-2); }

    /* Timeline: history entries with a tone dot on a line. */
    .ds-timeline { list-style: none; margin: 0; padding: 0; }
    .ds-timeline__item { position: relative; display: grid; grid-template-columns: 1.75rem minmax(0, 1fr); gap: 0.75rem; padding-bottom: 1rem; }
    .ds-timeline__item:last-child { padding-bottom: 0; }
    .ds-timeline__item::before { content: ""; position: absolute; left: 0.8125rem; top: 1.875rem; bottom: 0; width: 2px; background: var(--ds-border); }
    .ds-timeline__item:last-child::before { display: none; }
    .ds-timeline__dot { width: 1.75rem; height: 1.75rem; border-radius: 999px; display: grid; place-items: center; background: var(--ds-neutral-bg); color: var(--ds-neutral-fg); position: relative; z-index: 1; }
    .ds-timeline__item[data-tone="success"] .ds-timeline__dot { background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-timeline__item[data-tone="warning"] .ds-timeline__dot { background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-timeline__item[data-tone="danger"] .ds-timeline__dot { background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-timeline__item[data-tone="info"] .ds-timeline__dot { background: var(--ds-info-bg); color: var(--ds-info-fg); }
    .ds-timeline__body { min-width: 0; padding: 0.15rem 0 0; }

    /* Chips: small links or labels (targets, filters, missing items). */
    .ds-chip { display: inline-flex; align-items: center; gap: 0.35rem; max-width: 100%; padding: 0.25rem 0.7rem; border-radius: 999px; border: 1px solid var(--ds-border); background: var(--ds-surface-2); color: var(--ds-text); font-size: 0.8125rem; font-weight: 550; text-decoration: none; }
    a.ds-chip:hover { border-color: var(--ds-border-strong); background: var(--ds-hover); }
    .ds-chip[data-tone="warning"] { border-color: var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg); }
    .ds-chip[data-tone="success"] { border-color: var(--ds-success-bd); background: var(--ds-success-bg); color: var(--ds-success-fg); }
    .ds-chip[data-tone="danger"] { border-color: var(--ds-danger-bd); background: var(--ds-danger-bg); color: var(--ds-danger-fg); }
    .ds-chip[data-tone="info"] { border-color: var(--ds-info-bd); background: var(--ds-info-bg); color: var(--ds-info-fg); }

    @media (prefers-reduced-motion: reduce) { .ds-stat, .ds-btn, .ds-progress > span, .ds-ring__value, .ds-choice { transition: none; } a.ds-stat:hover { transform: none; } }

    /* Old pages: keep the unified header from being squeezed by wide content (same trap the Protection pages hit). */
    body.admin-layout-shell main { min-width: 0; }

    @media print { .ds-sidebar, .ds-topbar { display: none !important; } }
</style>
