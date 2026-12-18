{{-- Modern view: panels that the classic dark theme paints with fixed navy fills (resources/css/app.css: enrollment,
     groups, policies, catalog) and the bright blue action buttons and tabs become the same clear glass as every page,
     following the Glass slider (--mu-panel-fill). --}}
<style>
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(
        .enroll-feature-panel, .enroll-success-panel, .enroll-card, .enroll-pane, .enroll-side-panel, .enroll-table-panel,
        .groups-simple .panel, .groups-simple .group-card, .groups-simple .empty-state-shell, .groups-simple .empty-badge, .groups-simple .metric-box,
        .policy-shell .quick-catalog-btn, .policy-cat-shell .panel, .policy-cat-shell .soft-block,
        .catalog-shell .panel, .catalog-shell .soft-block, .catalog-shell .catalog-edit-shell
    ) {
        background: var(--mu-panel-fill) !important; background-image: none !important; color: #eef2f6 !important;
        border-color: rgba(255, 255, 255, .16) !important; border-top-color: rgba(255, 255, 255, .28) !important;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12) !important;
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.groups-simple, .policy-cat-shell, .catalog-shell) .field {
        background: rgba(255, 255, 255, calc(.05 + var(--mu-frost) * .08)) !important; border-color: rgba(255, 255, 255, .22) !important; color: #f1f5f9 !important;
    }
    {{-- A panel inside a panel is a lighter shade of the same glass, never a dark well. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(.enroll-feature-panel, .enroll-pane, .enroll-success-panel) :is(.bg-white, [class*="bg-white/"], .bg-slate-50, .bg-slate-100) {
        background: rgba(255, 255, 255, .06) !important; border-color: rgba(255, 255, 255, .14) !important;
    }
    {{-- Bright blue action buttons: the same white glass as the primary button. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(button, a, [role="button"]):is(.bg-skyline, .bg-sky-500, .bg-sky-600, .bg-sky-700, .bg-blue-500, .bg-blue-600, .bg-blue-700, .bg-indigo-600) {
        background: linear-gradient(180deg, rgba(255, 255, 255, .30), rgba(255, 255, 255, .16)) !important; color: #fff !important;
        border: 1px solid rgba(255, 255, 255, .42) !important; border-top-color: rgba(255, 255, 255, .7) !important;
        box-shadow: 0 8px 22px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .5) !important; text-shadow: 0 1px 2px rgba(0, 0, 0, .4);
    }
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(button, a, [role="button"]):is(.bg-skyline, .bg-sky-500, .bg-sky-600, .bg-sky-700, .bg-blue-500, .bg-blue-600, .bg-blue-700, .bg-indigo-600):hover {
        background: linear-gradient(180deg, rgba(255, 255, 255, .40), rgba(255, 255, 255, .24)) !important;
    }
    {{-- Light-blue selected tabs and chips (bg-sky-50 on a button): selected glass with white text. --}}
    html[data-ui="modern"][data-theme] body.admin-layout-shell .ds-page :is(button, a):is(.bg-sky-50, .bg-sky-100, .bg-blue-50, .bg-blue-100, .bg-indigo-50) {
        background: rgba(255, 255, 255, .16) !important; color: #fff !important; border-color: rgba(255, 255, 255, .34) !important;
    }
</style>
