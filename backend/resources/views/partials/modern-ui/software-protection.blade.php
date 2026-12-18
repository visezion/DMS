{{-- Modern view fixes for the software-protection pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Solid navy buttons (bg-ink) become bright glass buttons like the Command Center actions. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a, label, span).bg-ink,
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-slate-900 {
        background-color: rgba(255, 255, 255, .20) !important; border: 1px solid rgba(255, 255, 255, .42); border-top-color: rgba(255, 255, 255, .65); color: #ffffff !important;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .45);
    }
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-ink:hover,
    html[data-ui="modern"] body.admin-layout-shell .ds-page :is(button, a).bg-slate-900:hover { background-color: rgba(255, 255, 255, .30) !important; }
</style>
