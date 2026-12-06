{{-- Organisation page: tree on the left, the selected OU on the right. Design-system tokens only, so the dark theme works too. --}}
<style>
    .ou-layout { display: grid; gap: 1rem; grid-template-columns: 1fr; align-items: start; }
    @media (min-width: 1024px) { .ou-layout { grid-template-columns: minmax(16rem, 22rem) minmax(0, 1fr); } .ou-tree-card { position: sticky; top: 1rem; } }
    .ou-tree-card { display: flex; flex-direction: column; max-height: calc(100vh - 2rem); overflow: hidden; }
    .ou-tree-head { padding: 0.75rem; border-bottom: 1px solid var(--ds-border); display: grid; gap: 0.5rem; }
    .ou-tree-search { position: relative; color: var(--ds-muted); }
    .ou-tree-search .ds-icon { position: absolute; left: 0.65rem; top: 50%; transform: translateY(-50%); pointer-events: none; }
    .ou-tree-search .ds-input { padding-left: 2.1rem; }
    .ou-tree-tools { display: flex; gap: 0.25rem; justify-content: flex-end; }
    .ou-tree { overflow: auto; padding: 0.5rem 0.5rem 0.75rem; }
    .ou-children { list-style: none; margin: 0; padding: 0 0 0 1.1rem; position: relative; }
    .ou-children--root { padding-left: 0; }
    .ou-children:not(.ou-children--root)::before { content: ""; position: absolute; left: 0.55rem; top: 0; bottom: 0.6rem; border-left: 1px solid var(--ds-border); }
    .ou-node[data-ou-open="0"] > .ou-children { display: none; }
    .ou-node[data-ou-open="0"] > .ou-row .ou-toggle .ds-icon { transform: rotate(-90deg); }
    .ou-row { display: flex; align-items: center; gap: 0.15rem; border-radius: var(--ds-radius-sm); }
    .ou-row:hover { background: var(--ds-hover); }
    .ou-row.is-selected { background: var(--ds-accent-soft); box-shadow: inset 3px 0 0 var(--ds-accent-strong); }
    .ou-row.is-selected .ou-name { color: var(--ds-accent-text); font-weight: 650; }
    .ou-row.is-on-path .ou-name { font-weight: 600; }
    .ou-toggle { flex: 0 0 1.5rem; width: 1.5rem; height: 1.75rem; display: inline-flex; align-items: center; justify-content: center; border: 0; background: none; color: var(--ds-muted); border-radius: 6px; cursor: pointer; padding: 0; }
    span.ou-toggle { cursor: default; }
    button.ou-toggle:hover { color: var(--ds-text); background: var(--ds-border); }
    .ou-toggle .ds-icon { transition: transform 0.12s ease; }
    .ou-link { flex: 1 1 auto; min-width: 0; display: flex; align-items: center; gap: 0.45rem; padding: 0.35rem 0.5rem 0.35rem 0.2rem; color: var(--ds-text); text-decoration: none; font-size: 0.875rem; }
    .ou-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    body.admin-layout-shell .ds-icon.ou-folder { color: #c48a0e; flex: 0 0 auto; }
    body.admin-layout-shell .ds-icon.ou-folder--domain { color: var(--ds-text-2); }
    html[data-theme="dark"] body.admin-layout-shell .ds-icon.ou-folder { color: #e8b84a; }
    html[data-theme="dark"] body.admin-layout-shell .ds-icon.ou-folder--domain { color: var(--ds-text-2); }
    .ou-flag { color: var(--ds-warning-fg); flex: 0 0 auto; }
    .ou-chips { margin-left: auto; display: inline-flex; gap: 0.25rem; flex: 0 0 auto; }
    .ou-chip { display: inline-flex; align-items: center; gap: 0.2rem; padding: 0 0.4rem; border-radius: 999px; background: var(--ds-neutral-bg); color: var(--ds-neutral-fg); font-size: 0.7rem; font-weight: 600; line-height: 1.35rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .ou-node[hidden] { display: none; }
    .ou-tree-none { margin: 0.5rem; font-size: 0.8125rem; color: var(--ds-muted); }
    .ou-unplaced { display: flex; align-items: center; gap: 0.5rem; margin: 0 0.5rem 0.5rem; padding: 0.5rem 0.65rem; border: 1px dashed var(--ds-border-strong); border-radius: var(--ds-radius-sm); color: var(--ds-text-2); text-decoration: none; font-size: 0.875rem; }
    .ou-unplaced:hover { background: var(--ds-hover); }
    .ou-unplaced.is-selected { background: var(--ds-accent-soft); border-style: solid; border-color: var(--ds-accent-strong); }
    .ou-unplaced .ou-chip { margin-left: auto; }

    .ou-head { padding: 1rem 1.25rem; display: grid; gap: 0.75rem; }
    .ou-crumbs { display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem; font-size: 0.8125rem; color: var(--ds-muted); }
    .ou-crumbs a { color: var(--ds-text-2); text-decoration: none; }
    .ou-crumbs a:hover { color: var(--ds-text); text-decoration: underline; }
    .ou-head-main { display: flex; align-items: center; gap: 0.75rem; min-width: 0; }
    .ou-head-icon { flex: 0 0 auto; width: 2.75rem; height: 2.75rem; border-radius: var(--ds-radius-sm); display: inline-flex; align-items: center; justify-content: center; background: var(--ds-warning-bg); color: #b07a06; }
    html[data-theme="dark"] .ou-head-icon { color: #e8b84a; }
    .ou-head-title { margin: 0; font-size: 1.35rem; line-height: 1.2; font-weight: 700; color: var(--ds-text); overflow-wrap: anywhere; }
    .ou-head-dn { margin: 0.15rem 0 0; font-size: 0.75rem; color: var(--ds-muted); overflow-wrap: anywhere; }
    .ou-stats { display: grid; gap: 0.5rem; grid-template-columns: repeat(auto-fit, minmax(8.5rem, 1fr)); }
    .ou-stat { padding: 0.55rem 0.75rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface-2); display: flex; flex-direction: column; }
    .ou-stat-value { font-size: 1.25rem; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; line-height: 1.2; }
    .ou-stat-label { font-size: 0.75rem; color: var(--ds-muted); }
    .ou-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; padding-top: 0.75rem; border-top: 1px solid var(--ds-border); }
    .ou-pop { position: relative; }
    .ou-pop > summary, .ou-add > summary { list-style: none; }
    .ou-pop > summary::-webkit-details-marker, .ou-add > summary::-webkit-details-marker { display: none; }
    .ou-pop-body { position: absolute; z-index: 30; top: calc(100% + 0.35rem); left: 0; width: min(22rem, calc(100vw - 2rem)); display: grid; gap: 0.6rem; padding: 0.9rem; background: var(--ds-surface); border: 1px solid var(--ds-border-strong); border-radius: var(--ds-radius-sm); box-shadow: 0 8px 24px rgba(15, 23, 42, 0.16); }

    .ou-panels { display: grid; gap: 1rem; grid-template-columns: 1fr; }
    @media (min-width: 1700px) { .ou-panels { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } .ou-panels > :first-child { grid-column: 1 / -1; } }
    .ou-pc { display: inline-flex; align-items: center; gap: 0.4rem; font-weight: 600; }
    .ou-pc-link { text-decoration: none; }
    .ou-move { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; }
    .ou-move .ds-select { width: auto; max-width: 15rem; min-height: 1.875rem; padding-top: 0.15rem; padding-bottom: 0.15rem; font-size: 0.8125rem; }
    .ou-add { margin-top: 1rem; }
    .ou-add-body { margin-top: 0.75rem; display: grid; gap: 0.6rem; padding: 0.9rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface-2); }
    .ou-pick-filter { max-width: 16rem; min-height: 2rem; }
    .ou-pick { list-style: none; margin: 0; padding: 0; max-height: 16rem; overflow: auto; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); }
    .ou-pick li { border-bottom: 1px solid var(--ds-border); }
    .ou-pick li:last-child { border-bottom: 0; }
    .ou-pick li[hidden] { display: none; }
    .ou-pick label { display: flex; align-items: center; gap: 0.6rem; padding: 0.45rem 0.7rem; cursor: pointer; font-size: 0.875rem; }
    .ou-pick label:hover { background: var(--ds-hover); }
    .ou-pc-where { color: var(--ds-muted); font-size: 0.8125rem; margin-right: auto; }

    .ou-gpos, .ou-effective, .ou-summary { list-style: none; margin: 0.5rem 0 0; padding: 0; }
    .ou-gpos > li, .ou-effective > li { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 0.65rem; padding: 0.6rem 0; border-bottom: 1px solid var(--ds-border); }
    .ou-gpos > li:last-child, .ou-effective > li:last-child { border-bottom: 0; }
    .ou-order { flex: 0 0 1.6rem; height: 1.6rem; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; background: var(--ds-neutral-bg); color: var(--ds-neutral-fg); font-size: 0.75rem; font-weight: 700; font-variant-numeric: tabular-nums; }
    .ou-gpo-name { font-weight: 600; color: var(--ds-text); text-decoration: none; }
    .ou-gpo-name:hover { text-decoration: underline; }
    .ou-gpo-tools { flex: 1 0 100%; display: flex; flex-wrap: wrap; gap: 0.15rem; padding-left: 2.25rem; }
    .ou-section-gap { margin-top: 1.5rem; }
    .ou-from { display: block; font-size: 0.75rem; color: var(--ds-muted); }
    .ou-from a { color: var(--ds-text-2); }
    .ou-gpo-add { margin-top: 0.9rem; display: grid; gap: 0.75rem; padding: 0.9rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface-2); }
    .ou-inline-form { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0.6rem; }
    .ou-inline-form .ds-field { flex: 1 1 14rem; }
    .ou-summary > li { display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.45rem 0.25rem; border-bottom: 1px solid var(--ds-border); }
    .ou-summary > li:last-child { border-bottom: 0; }
    .ou-summary a { display: inline-flex; align-items: center; gap: 0.45rem; color: var(--ds-text); text-decoration: none; font-weight: 600; font-size: 0.875rem; }
    .ou-summary a:hover { text-decoration: underline; }
    .ou-outline { font-family: var(--ds-mono); font-size: 0.8125rem; tab-size: 4; }
    .ou-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
</style>
