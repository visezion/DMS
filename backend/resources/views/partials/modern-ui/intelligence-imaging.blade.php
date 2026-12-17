{{-- Modern view fixes for the intelligence-imaging pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- AI assistant page: its solid navy panels become glass, bubbles and chips become faint tints, the thread is a console. --}}
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-assistant-sidebar, .ei-assistant-panel) {
        background: var(--mu-glass-fill); border-color: rgba(255, 255, 255, .13); border-radius: 22px; box-shadow: var(--ds-shadow);
        backdrop-filter: var(--mu-glass-blur); -webkit-backdrop-filter: var(--mu-glass-blur);
    }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-panel-head, .ei-thread-head, .ei-assistant-form) { background: transparent; border-color: rgba(255, 255, 255, .10); }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-history-item, .ei-side-link, .ei-guide-step, .ei-prompt-chip, .ei-quick-guide, .ei-history-empty, .ei-detail, .ei-detail-item, .ei-detail summary, .ei-response-kpis .chip) {
        background: rgba(255, 255, 255, .045); border-color: rgba(255, 255, 255, .13); color: #e9eef4;
    }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-history-item.is-active, .ei-side-link:hover, .ei-prompt-chip:hover) {
        background: rgba(94, 234, 212, .12); border-color: rgba(94, 234, 212, .4); color: #ccfbf1;
    }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell .ei-chat-thread { background: rgba(4, 6, 10, .55); border-top: 1px solid rgba(255, 255, 255, .08); }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-thread-empty, .ei-status-bar) { background: rgba(255, 255, 255, .04); border-color: rgba(255, 255, 255, .16); color: #cfd8e2; }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell .ei-msg-bubble { background: rgba(255, 255, 255, .06); border-color: rgba(255, 255, 255, .14); color: #eef2f6; }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell .ei-msg-row.is-user .ei-msg-bubble { background: rgba(94, 234, 212, .12); border-color: rgba(94, 234, 212, .35); }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell .ei-detail-code { background: rgba(4, 6, 10, .8); border-color: rgba(255, 255, 255, .14); color: #a7f3d0; }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell :is(.ei-msg-meta, .ei-detail-item-meta, .ei-field-label) { color: #b8c2ce; }
    html[data-ui="modern"] body.admin-layout-shell .endpoint-intelligence-shell .ei-assistant-form button[type="submit"] { background: #5eead4; border-color: #5eead4; color: #04201c; box-shadow: 0 0 22px rgba(94, 234, 212, .22); }
</style>
