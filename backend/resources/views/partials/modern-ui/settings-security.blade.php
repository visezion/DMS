{{-- Modern view fixes for the settings-security pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Quick search (Ctrl+K): Command Center glass, teal selection, no boxed input. --}}
    html[data-ui="modern"] body.admin-layout-shell .cmdk__backdrop { background: rgba(0, 0, 0, .55); }
    html[data-ui="modern"] body.admin-layout-shell .cmdk__panel { background: rgba(50, 54, 66, .86); border: 1px solid rgba(255, 255, 255, .18); border-radius: 22px; box-shadow: 0 28px 70px rgba(0, 0, 0, .6); backdrop-filter: blur(22px); -webkit-backdrop-filter: blur(22px); }
    html[data-ui="modern"] body.admin-layout-shell #cmdk-input.cmdk__input { background: transparent !important; border: 0 !important; box-shadow: none !important; outline: none !important; color: #f1f5f9 !important; }
    html[data-ui="modern"] body.admin-layout-shell #cmdk-input.cmdk__input::placeholder { color: rgba(226, 232, 240, .55); }
    html[data-ui="modern"] body.admin-layout-shell .cmdk__bar:focus-within { box-shadow: inset 0 -2px 0 #eef2f8; }
    html[data-ui="modern"] body.admin-layout-shell .cmdk__item.is-active a { background: rgba(232, 238, 246, .14); color: #ffffff; box-shadow: inset 0 0 0 1px rgba(232, 238, 246, .25); }
    html[data-ui="modern"] body.admin-layout-shell .cmdk__item.is-active .cmdk__meta { color: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell .cmdk__foot kbd { background: rgba(255, 255, 255, .06); border-color: rgba(255, 255, 255, .22); color: #dbe3ec; }

    {{-- Help panel next to page titles. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-help__panel { border-radius: 18px; box-shadow: 0 24px 60px rgba(0, 0, 0, .55); color: #e9eef4; }
    html[data-ui="modern"] body.admin-layout-shell .ds-help__panel h3 { color: #ffffff; }
    html[data-ui="modern"] body.admin-layout-shell .ds-help__panel a { color: #eef2f8; }
    {{-- Kill switch confirmation: its warning and safe notes are light boxes in the classic skin. --}}
    html[data-ui="modern"] body.admin-layout-shell .brand-modal-note { background: rgba(255, 255, 255, .08); border-color: rgba(255, 255, 255, .22); box-shadow: inset 3px 0 0 #fb7185; color: #ffd1d8; }
    html[data-ui="modern"] body.admin-layout-shell .brand-modal-note-safe { background: rgba(255, 255, 255, .08); border-color: rgba(255, 255, 255, .22); box-shadow: inset 3px 0 0 #34d399; color: #d4f7e6; }
</style>
