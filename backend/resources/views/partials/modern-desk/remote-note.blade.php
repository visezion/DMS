{{--
    Modern view, Remote support: the note "DMS does not include MeshCentral, Guacamole or RustDesk ..." that the classic pages show as a long info alert
    between the section tabs and the page title. In the modern view that alert is hidden (data-rm-info) and the same words sit here, collapsed, at the end
    of the page, so they no longer push the title down. Included once by components/remote/page.blade.php. Modern view only (.mu-only).
--}}
<details class="mu-only rm-note" data-mu-remote-note>
    <summary><x-icon name="plug" :size="16" /><span>About the remote tools</span><x-icon name="chevron-down" :size="16" class="rm-note__chev" /></summary>
    <p>DMS does not include MeshCentral, Guacamole or RustDesk. You install them yourself; DMS only connects to them, asks for the reason, asks the person at the computer where the rule says so, and keeps the record. Session links expire and are never stored.</p>
    <a class="rm-capsule" href="{{ route('admin.integrations.index') }}"><x-icon name="plug" :size="15" /><span>Set up MeshCentral, Guacamole or RustDesk</span></a>
</details>

@once
<style>
    html[data-ui="modern"] [data-rm-info] { display: none !important; }
    html[data-ui="modern"] .mu-only.rm-note { display: grid !important; gap: 10px; padding: 4px 18px; border-radius: var(--lg-r-lg); color: var(--lg-text); font-family: var(--lg-font);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .rm-note summary { display: flex; align-items: center; gap: 10px; min-height: 44px; list-style: none; cursor: pointer; font-size: 14px; font-weight: 650; color: var(--lg-text-2); }
    html[data-ui="modern"] .rm-note summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .rm-note summary:focus-visible { outline: 2px solid #fff; outline-offset: 2px; border-radius: 8px; }
    html[data-ui="modern"] .rm-note summary .rm-note__chev { margin-left: auto; transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .rm-note[open] summary .rm-note__chev { transform: rotate(180deg); }
    html[data-ui="modern"] .rm-note[open] { padding-bottom: 16px; }
    html[data-ui="modern"] .rm-note > p { margin: 0; max-width: 78ch; font-size: 14px; line-height: 1.55; color: var(--lg-text-2); }
    html[data-ui="modern"] .rm-note > a { justify-self: start; }
    html[data-ui="modern"] .rm-note[open] > p, html[data-ui="modern"] .rm-note[open] > a { animation: rm-note-rise .35s var(--lg-spring) backwards; }
    @keyframes rm-note-rise { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .rm-note[open] > * { animation: none !important; }
        html[data-ui="modern"] .rm-note summary .rm-note__chev { transition: none; }
    }
</style>
@endonce
