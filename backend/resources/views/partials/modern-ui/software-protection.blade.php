{{-- Modern view fixes for the software-protection pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Solid navy buttons (bg-ink) become teal glass buttons like the Command Center actions. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a, label, span).bg-ink,
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-slate-900 {
        background-color: rgba(94, 234, 212, .16) !important; border: 1px solid rgba(94, 234, 212, .45); color: #ccfbf1 !important;
        box-shadow: 0 0 18px rgba(94, 234, 212, .14);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-ink:hover,
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-slate-900:hover { background-color: rgba(94, 234, 212, .26) !important; }
</style>
