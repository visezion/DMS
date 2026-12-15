<style>
    .protection-shell {
        --pr-border: #d7deea;
        --pr-panel: #ffffff;
        --pr-soft: #f8fafc;
        position: relative;
        /* The page is the content of a flex item (<main class="flex-1">, min-width:auto) of the admin layout. Without this, the
           widest unshrinkable thing inside it (the twelve non-wrapping tab pills, a table with a minimum width) becomes
           the minimum width of <main>: the whole page grows wider than the screen, the sidebar is squeezed, and the tab
           strip and table wrappers never get to scroll inside themselves. Their size must not size the page. */
        contain: inline-size;
    }

    /* The same trap one level down: a grid item has min-width:auto too, so a table inside a scrolling wrapper stretches its
       column past the screen (below the breakpoint a grid without explicit columns has a single auto-sized one). */
    .protection-shell .grid > * {
        min-width: 0;
    }

    /* The same two traps in the admin layout around the page: <main class="flex-1"> has min-width:auto (a wide page then widens
       <main> itself), and the mobile top bar truncates the page title (<p class="truncate">) inside a flex box that cannot shrink.
       A long group, schedule or device name pushes the menu buttons off the screen and widens the whole page. */
    body:has(.protection-shell) main,
    body:has(.protection-shell) main > header > :first-child {
        min-width: 0;
    }

    /* The 10-digit recovery response stays on one line and inside its box on a phone: 2.25rem digits with this spacing are about
       330px wide, more than the box has on a 390px screen. The size follows the screen width and tops out at the usual 2.25rem. */
    .protection-shell .pr-recovery-code {
        font-size: clamp(1.25rem, 6.5vw, 2.25rem);
    }

    /* A badge that holds a name somebody typed (a group, a policy target) wraps instead of running off its card. */
    .protection-shell .pr-badge-wrap {
        max-width: 100%;
        overflow-wrap: anywhere;
        text-align: left;
    }

    html[data-theme="dark"] .protection-shell {
        --pr-border: #334155;
        --pr-panel: #111c2d;
        --pr-soft: #0f172a;
    }

    /* Dark theme: the app turns its own slate text classes light, but these are fixed dark slate values (about 2:1 to 3.6:1 on the
       dark cards), so labels, hints and column heads take the app's dark-theme text variable and errors a lighter rose. */
    html[data-theme="dark"] .protection-shell .pr-label,
    html[data-theme="dark"] .protection-shell .pr-hint,
    html[data-theme="dark"] .protection-shell .pr-table thead th {
        color: var(--theme-text-muted, #94a3b8);
    }

    html[data-theme="dark"] .protection-shell .pr-error {
        color: #fda4af;
    }

    /* The app's dark theme turns bg-sky-50 into a dark tint (the brand color) but leaves text-sky-950 and text-sky-800 dark. */
    html[data-theme="dark"] .protection-shell [data-active-maintenance],
    html[data-theme="dark"] .protection-shell [data-schedule-preview] {
        color: var(--theme-text, #dbe7f5);
    }

    html[data-theme="dark"] .protection-shell [data-schedule-preview] .text-sky-800 {
        color: var(--theme-text-muted, #94a3b8);
    }

    /* The app's dark theme gives every <header> element the card surface (meant for the top bar), which put the page title on a
       lighter rectangle than the page behind it. The page header is not a card: it takes the page background. */
    html[data-theme="dark"] body.admin-layout-shell .protection-shell > header.ds-page-header {
        background: transparent;
    }

    .protection-shell .pr-header__icon {
        border: 1px solid var(--brand-primary-border, #94a3b8);
        background: var(--brand-primary-soft, #e0f2fe);
        color: var(--ds-accent-text, #0ea5e9);
        border-radius: var(--brand-radius-2xl, 1rem);
    }

    .protection-shell .pr-eyebrow {
        color: var(--ds-accent-text, #0ea5e9);
    }

    .protection-shell .pr-tabs {
        scrollbar-width: thin;
    }

    .protection-shell .pr-tab {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        white-space: nowrap;
        border: 1px solid var(--pr-border);
        border-radius: 9999px;
        background: var(--pr-panel);
        padding: 0.4rem 0.8rem;
        color: rgb(51 65 85);
        font-size: 0.78rem;
        font-weight: 600;
    }

    html[data-theme="dark"] .protection-shell .pr-tab {
        color: rgb(203 213 225);
    }

    .protection-shell .pr-tab:hover {
        color: var(--ds-accent-text, #0ea5e9);
    }

    .protection-shell .pr-tab.is-active {
        border-color: var(--brand-primary-border, #94a3b8);
        background: var(--brand-primary-soft, #e0f2fe);
        color: var(--ds-accent-text, #0ea5e9);
    }

    .protection-shell .pr-subtab {
        font-size: 0.8125rem;
        font-weight: 500;
        color: rgb(71 85 105);
        padding: 0.2rem 0;
        border-bottom: 2px solid transparent;
    }

    html[data-theme="dark"] .protection-shell .pr-subtab {
        color: rgb(203 213 225);
    }

    .protection-shell .pr-subtab:hover {
        color: var(--ds-accent-text, #0ea5e9);
    }

    .protection-shell .pr-subtab.is-active {
        color: var(--ds-accent-text, #0ea5e9);
        border-bottom-color: var(--brand-primary, #0ea5e9);
        font-weight: 600;
    }

    /* The status card at the top of Device Detail: a colored edge for the state, the words say the same thing. */
    .protection-shell .pr-status-card {
        border: 1px solid var(--pr-border);
        border-left-width: 6px;
        border-radius: var(--brand-radius-2xl, 1rem);
        background: var(--pr-panel);
        padding: 1.25rem;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.05);
    }

    .protection-shell .pr-status-card[data-tone="protected"] { border-left-color: #10b981; }
    .protection-shell .pr-status-card[data-tone="maintenance"] { border-left-color: #0ea5e9; }
    .protection-shell .pr-status-card[data-tone="attention"] { border-left-color: #f59e0b; }
    .protection-shell .pr-status-card[data-tone="offline"] { border-left-color: #94a3b8; }

    /* Big task buttons (Overview) and quick actions (Device Detail). */
    .protection-shell .pr-big-btn {
        display: flex;
        min-height: 3.5rem;
        align-items: center;
        gap: 0.75rem;
        width: 100%;
        border: 1px solid var(--pr-border);
        border-radius: var(--brand-radius-xl, 1rem);
        background: var(--pr-panel);
        padding: 0.75rem 1rem;
        text-align: left;
        font-size: 0.95rem;
        font-weight: 600;
        color: rgb(15 23 42);
    }

    html[data-theme="dark"] .protection-shell .pr-big-btn {
        color: var(--theme-text, #dbe7f5);
    }

    .protection-shell .pr-big-btn:hover {
        border-color: var(--brand-primary, #0ea5e9);
        background: var(--brand-primary-soft, #e0f2fe);
    }

    .protection-shell .pr-big-btn:focus-visible,
    .protection-shell .pr-subtab:focus-visible,
    .protection-shell .pr-tab:focus-visible {
        outline: 2px solid var(--brand-primary, #0ea5e9);
        outline-offset: 2px;
    }

    .protection-shell .pr-big-btn small {
        display: block;
        font-size: 0.75rem;
        font-weight: 400;
        color: rgb(100 116 139);
    }

    html[data-theme="dark"] .protection-shell .pr-big-btn small {
        color: var(--theme-text-muted, #94a3b8);
    }

    /* "Technical details" sections: collapsed by default, with a plain Show / Hide cue. */
    .protection-shell details.pr-tech > summary {
        cursor: pointer;
        list-style: none;
    }

    .protection-shell details.pr-tech > summary::-webkit-details-marker {
        display: none;
    }

    .protection-shell details.pr-tech > summary::after {
        float: right;
        font-size: 0.75rem;
        font-weight: 500;
        color: rgb(100 116 139);
    }

    html[data-theme="dark"] .protection-shell details.pr-tech > summary::after {
        color: var(--theme-text-muted, #94a3b8);
    }

    .protection-shell .pr-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.8125rem;
    }

    .protection-shell .pr-table thead th {
        padding: 0.5rem 0.75rem;
        text-align: left;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        color: rgb(100 116 139);
        white-space: nowrap;
        border-bottom: 1px solid var(--pr-border);
    }

    .protection-shell .pr-table tbody td {
        padding: 0.6rem 0.75rem;
        vertical-align: top;
        border-bottom: 1px solid rgba(226, 232, 240, 0.9);
    }

    html[data-theme="dark"] .protection-shell .pr-table tbody td {
        border-bottom-color: rgba(51, 65, 85, 0.9);
    }

    .protection-shell .pr-table tbody tr:hover td {
        background: var(--brand-primary-soft, rgba(14, 165, 233, 0.08));
    }

    .protection-shell .pr-table a.pr-sort {
        color: inherit;
        text-decoration: none;
    }

    .protection-shell .pr-table a.pr-sort:hover {
        color: var(--ds-accent-text, #0ea5e9);
    }

    /* Fill the row by default, with no specificity: a field that carries its own width utility (w-44 beside a button) must
       keep it, otherwise it takes the whole row and pushes the button onto the next line. */
    :where(.protection-shell .pr-field) {
        width: 100%;
    }

    .protection-shell .pr-field {
        border: 1px solid rgba(148, 163, 184, 0.6);
        border-radius: var(--brand-radius-lg, 0.75rem);
        background: #ffffff;
        padding: 0.45rem 0.7rem;
        font-size: 0.875rem;
    }

    .protection-shell .pr-field:focus {
        outline: none;
        border-color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-label {
        display: block;
        margin-bottom: 0.25rem;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        color: rgb(71 85 105);
    }

    .protection-shell .pr-hint {
        margin-top: 0.25rem;
        font-size: 0.72rem;
        color: rgb(100 116 139);
    }

    /* A field whose wrapper carries an inline error gets a red border. */
    .protection-shell div:has(> .pr-error) > .pr-field,
    .protection-shell div:has(> .pr-error) > input:not([type="checkbox"]),
    .protection-shell div:has(> .pr-error) > select {
        border-color: rgb(225 29 72);
    }

    .protection-shell .pr-error {
        margin-top: 0.25rem;
        font-size: 0.75rem;
        color: rgb(190 18 60);
    }

    .protection-shell .pr-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        border-radius: var(--brand-radius-lg, 0.75rem);
        padding: 0.5rem 0.9rem;
        font-size: 0.8125rem;
        font-weight: 600;
        line-height: 1.2;
        border: 1px solid transparent;
        cursor: pointer;
    }

    .protection-shell .pr-btn:disabled {
        cursor: not-allowed;
        opacity: 0.55;
    }

    .protection-shell .pr-btn-primary {
        background: var(--ds-accent-strong, #0369a1);
        color: var(--ds-on-accent, #ffffff);
    }

    .protection-shell .pr-btn-primary:hover:not(:disabled) {
        background: var(--ds-accent-strong, #0369a1);
        filter: brightness(0.92);
    }

    .protection-shell .pr-btn-secondary {
        background: #ffffff;
        border-color: rgb(203 213 225);
        color: rgb(51 65 85);
    }

    /* Dark theme: its own surface and text, so the button reads on a dark card and on the pale callouts that stay pale. */
    html[data-theme="dark"] .protection-shell .pr-btn-secondary {
        background: var(--theme-surface-muted, #1e293b);
        border-color: var(--theme-border-strong, #475569);
        color: var(--theme-text, #dbe7f5);
    }

    .protection-shell .pr-btn-secondary:hover:not(:disabled) {
        border-color: var(--brand-primary, #0ea5e9);
        color: var(--ds-accent-text, #0ea5e9);
    }

    .protection-shell .pr-btn-caution {
        background: #d97706;
        color: #ffffff;
    }

    .protection-shell .pr-btn-danger {
        background: #e11d48;
        color: #ffffff;
    }

    .protection-shell .pr-btn-danger:hover:not(:disabled) {
        background: #be123c;
    }

    .protection-shell .pr-btn-sm {
        padding: 0.3rem 0.6rem;
        font-size: 0.72rem;
    }

    .protection-shell summary.pr-summary {
        cursor: pointer;
        list-style: none;
    }

    .protection-shell summary.pr-summary::-webkit-details-marker {
        display: none;
    }

    .protection-shell .pr-mono {
        font-family: ui-monospace, SFMono-Regular, monospace;
    }

    .protection-shell .pr-code {
        max-height: 18rem;
        overflow: auto;
        white-space: pre-wrap;
        word-break: break-all;
        border: 1px solid var(--pr-border);
        border-radius: var(--brand-radius-lg, 0.75rem);
        background: var(--pr-soft);
        padding: 0.6rem 0.75rem;
        font-size: 0.72rem;
    }

    .protection-shell .pr-ring {
        border-radius: 9999px;
        -webkit-mask: radial-gradient(farthest-side, transparent calc(100% - 1.1rem), #000 calc(100% - 1.1rem));
        mask: radial-gradient(farthest-side, transparent calc(100% - 1.1rem), #000 calc(100% - 1.1rem));
    }

    .protection-shell .pr-trend {
        display: grid;
        grid-auto-flow: column;
        grid-auto-columns: minmax(1.1rem, 1fr);
        gap: 0.3rem;
        min-width: 18rem;
    }

    /* 2026-12 refresh: the module's white panels, tables, tabs and big buttons take the dashboard design tokens, so they match
       the other pages in both themes. Only looks change here; markup, hooks and classes are untouched. */
    .protection-shell section.rounded-2xl.border,
    .protection-shell article.rounded-2xl.border,
    .protection-shell details.rounded-2xl.border {
        border-color: var(--ds-border);
        border-radius: var(--ds-radius-xl, 1rem);
        box-shadow: var(--ds-shadow);
    }

    .protection-shell section.rounded-2xl.border.bg-white,
    .protection-shell article.rounded-2xl.border.bg-white,
    .protection-shell details.rounded-2xl.border.bg-white {
        background: var(--ds-surface);
    }

    .protection-shell .pr-table thead th {
        background: var(--ds-surface-2);
        color: var(--ds-muted);
        border-bottom-color: var(--ds-border);
    }

    .protection-shell .pr-table thead th:first-child { border-top-left-radius: var(--ds-radius, 0.5rem); }
    .protection-shell .pr-table thead th:last-child { border-top-right-radius: var(--ds-radius, 0.5rem); }
    .protection-shell .pr-table tbody td { border-bottom-color: var(--ds-border); }
    .protection-shell .pr-table tbody tr:last-child td { border-bottom: 0; }
    .protection-shell .pr-table tbody tr:hover td { background: var(--ds-surface-2); }

    .protection-shell .pr-big-btn {
        border-color: var(--ds-border);
        border-radius: var(--ds-radius-xl, 1rem);
        background: var(--ds-surface);
        box-shadow: var(--ds-shadow);
        transition: box-shadow .15s ease, transform .15s ease, border-color .15s ease;
    }

    .protection-shell .pr-big-btn:hover {
        background: var(--ds-surface);
        box-shadow: var(--ds-shadow-hover, var(--ds-shadow));
        transform: translateY(-1px);
    }

    .protection-shell .pr-big-btn > svg {
        box-sizing: content-box;
        padding: 0.5rem;
        border-radius: 0.75rem;
        background: var(--ds-accent-soft);
        color: var(--ds-accent-text) !important;
    }

    .protection-shell .pr-status-card {
        border-color: var(--ds-border);
        border-radius: var(--ds-radius-xl, 1rem);
        background: var(--ds-surface);
        box-shadow: var(--ds-shadow);
    }

    .protection-shell .pr-tab {
        border-color: var(--ds-border);
        background: var(--ds-surface);
        color: var(--ds-text-2);
    }

    .protection-shell .pr-tab.is-active {
        border-color: var(--ds-accent);
        background: var(--ds-accent-soft);
        color: var(--ds-accent-text);
    }

    /* A summary tile row under the page header (counts that mean something). */
    .protection-shell .pr-summary-row {
        display: grid;
        gap: 0.75rem;
        grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr));
    }

    .protection-shell .pr-metric-value {
        font-variant-numeric: tabular-nums;
    }

    @media (max-width: 768px) {
        .protection-shell .pr-table thead th,
        .protection-shell .pr-table tbody td {
            padding: 0.5rem 0.55rem;
        }
    }
</style>
