{{--
    Modern view, Records and help > Documentation: a docs reader. It restyles and enhances the markup admin/docs.blade.php already renders
    (the .dk grid, its table of contents, the .dk-section articles); it adds no content and reads no data. Left: the table of contents with
    folding groups, a read mark per section and the current one lit. Middle: the article in calm glass panels that fade in while you scroll,
    a reading progress bar, copy-link buttons on headings and Previous / Next at the end of every section. Right: "On this page", the topics
    of the section you are reading with the current one lit. Search is a palette (/ or Ctrl+K, arrows, Enter, Esc) over every section with
    the matches marked in the result and in the article. Everything is scoped to the modern view; the classic page is untouched.
    The words the script needs are rendered in the hidden [data-dkm-host] block so they are translated with the page.
--}}
<div class="mu-only dkm-host" data-dkm-host>
    <div class="dkm-progress" data-dkm-bar aria-hidden="true"><span></span></div>

    <div class="dkm-pal" data-dkm-pal hidden>
        <div class="dkm-pal__box" role="dialog" aria-modal="true" aria-label="Search the docs">
            <label class="dkm-pal__field">
                <x-icon name="search" :size="18" />
                <span class="sr-only">Search the docs</span>
                <input type="search" data-dkm-input placeholder="Search the handbook" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" aria-controls="dkm-list" aria-autocomplete="list">
                <kbd translate="no">Esc</kbd>
            </label>
            <p class="dkm-pal__stat" data-dkm-stat aria-live="polite"></p>
            <ul class="dkm-pal__list" id="dkm-list" role="listbox" data-dkm-list></ul>
            <div class="dkm-pal__keys">
                <span><kbd translate="no">&uarr;</kbd><kbd translate="no">&darr;</kbd> <span>to navigate</span></span>
                <span><kbd translate="no">Enter</kbd> <span>to open</span></span>
                <span><kbd translate="no">Esc</kbd> <span>to close</span></span>
            </div>
        </div>
    </div>

    <div class="dkm-toast" data-dkm-toast role="status" aria-live="polite"></div>

    <div hidden data-dkm-words>
        <span data-k="Documentation">Documentation</span>
        <span data-k="Operator handbook">Operator handbook</span>
        <span data-k="Search the docs">Search the docs</span>
        <span data-k="sections">sections</span>
        <span data-k="topics">topics</span>
        <span data-k="min read">min read</span>
        <span data-k="to search">to search</span>
        <span data-k="Previous">Previous</span>
        <span data-k="Next">Next</span>
        <span data-k="On this page">On this page</span>
        <span data-k="read">read</span>
        <span data-k="Copy link">Copy link</span>
        <span data-k="Copy link to this section">Copy link to this section</span>
        <span data-k="Link copied">Link copied</span>
        <span data-k="Back to top">Back to top</span>
        <span data-k="Jump to a section">Jump to a section</span>
        <span data-k="Nothing found">Nothing found</span>
        <span data-k="Try a shorter word or another spelling.">Try a shorter word or another spelling.</span>
        <span data-k="results">results</span>
        <span data-k="No sub-topics in this section.">No sub-topics in this section.</span>
        <span data-k="Start of the handbook">Start of the handbook</span>
    </div>
</div>

<style>
    {{-- Tokens --}}
    html[data-ui="modern"] .dk { --dkm-line: rgba(255, 255, 255, .14); --dkm-line-top: rgba(255, 255, 255, .3); --dkm-soft: rgba(255, 255, 255, .06); --dkm-text: rgba(255, 255, 255, .9); --dkm-mute: rgba(255, 255, 255, .66); --dkm-ease: cubic-bezier(.2, .8, .2, 1); color: var(--dkm-text); }
    html[data-ui="modern"] .mu-only.dkm-host { display: block !important; }
    html[data-ui="modern"] { scroll-behavior: smooth; }

    {{-- Layout: contents | article | on this page --}}
    html[data-ui="modern"] .dk { grid-template-columns: minmax(0, 1fr); gap: 18px; }
    @media (min-width: 1024px) { html[data-ui="modern"] .dk { grid-template-columns: 15.5rem minmax(0, 1fr); gap: 26px; } }
    @media (min-width: 1380px) { html[data-ui="modern"] .dk { grid-template-columns: 16.5rem minmax(0, 1fr) 14.5rem; gap: 30px; } }
    html[data-ui="modern"] .dk-content { font-size: 15.5px; line-height: 1.75; color: var(--dkm-text); max-width: none; }

    {{-- Reading progress: a hairline at the top of the screen --}}
    html[data-ui="modern"] .dkm-progress { position: fixed; z-index: 90; top: 0; left: 0; right: 0; height: 3px; pointer-events: none; background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .dkm-progress span { display: block; height: 100%; transform-origin: 0 50%; transform: scaleX(0); background: linear-gradient(90deg, rgba(255, 255, 255, .35), #fff); box-shadow: 0 0 12px rgba(255, 255, 255, .7); border-radius: 0 3px 3px 0; }

    {{-- Left: the table of contents --}}
    @media (min-width: 1024px) { html[data-ui="modern"] .dk-nav { top: 94px; max-height: calc(100vh - 110px); padding: 4px 6px 12px 0; scrollbar-width: thin; scrollbar-color: rgba(255, 255, 255, .25) transparent; } }
    html[data-ui="modern"] .dk-nav summary { padding: 11px 16px; border-radius: 99px; border: 1px solid var(--dkm-line); border-top-color: var(--dkm-line-top); background: var(--mu-panel-fill); color: #fff; font-size: 14px; }
    html[data-ui="modern"] .dk-nav details[open] > summary { margin-bottom: 4px; }
    html[data-ui="modern"] .dk-search { margin-bottom: 10px; display: block; }
    html[data-ui="modern"] .dk-search input { height: 42px; padding: 0 44px 0 40px; border-radius: 99px; border: 1px solid var(--dkm-line); border-top-color: var(--dkm-line-top); background: var(--mu-panel-fill); color: #fff; font-size: 13.5px; outline: none; cursor: pointer; transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .dk-search input::placeholder { color: var(--dkm-mute); }
    html[data-ui="modern"] .dk-search:hover input { background: rgba(255, 255, 255, .1); border-color: rgba(255, 255, 255, .34); }
    html[data-ui="modern"] .dk-search svg { left: 15px; color: var(--dkm-mute); }
    html[data-ui="modern"] .dk-search .dkm-slash { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); pointer-events: none; }
    html[data-ui="modern"] .dk-nav [data-docs-count] { display: none; }
    html[data-ui="modern"] .dk-nav-group { display: flex; align-items: center; gap: 7px; margin: 14px 0 4px; padding: 5px 8px; border-radius: 10px; color: rgba(255, 255, 255, .82); font-size: 11.5px; letter-spacing: .1em; cursor: pointer; user-select: none; transition: background .2s; }
    html[data-ui="modern"] .dk-nav-group:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .dk-nav-group:focus-visible { outline: 2px solid rgba(255, 255, 255, .6); outline-offset: 1px; }
    html[data-ui="modern"] .dk-nav-group > .ds-icon { margin: 0; vertical-align: 0; flex: none; }
    html[data-ui="modern"] .dk-nav-group .dkm-count { margin-left: auto; padding: 0 7px; border-radius: 99px; background: rgba(255, 255, 255, .1); font-size: 10.5px; letter-spacing: 0; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .dk-nav-group::after { content: ""; flex: none; width: 7px; height: 7px; border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor; transform: translateY(-2px) rotate(45deg); transition: transform .25s var(--dkm-ease); }
    html[data-ui="modern"] .dk-nav-group.dkm-folded::after { transform: translateX(-1px) rotate(-45deg); }
    html[data-ui="modern"] .dk-nav a { position: relative; display: block; margin: 1px 0 1px 12px; padding: 6px 28px 6px 14px; border-left: 1.5px solid rgba(255, 255, 255, .14); border-radius: 0 10px 10px 0; font-size: 13.5px; line-height: 1.35; color: var(--dkm-mute); transition: color .2s, background .2s, border-color .2s, padding .2s; }
    html[data-ui="modern"] .dk-nav a:hover { color: #fff; background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .dk-nav a[aria-current="true"] { color: #fff; font-weight: 600; border-left-color: #fff; background: linear-gradient(90deg, rgba(255, 255, 255, .17), rgba(255, 255, 255, .03)); box-shadow: inset 2px 0 0 #fff; padding-left: 17px; }
    html[data-ui="modern"] .dk-nav a.dkm-gone { display: none; }
    html[data-ui="modern"] .dk-nav a.dkm-read::after { content: ""; position: absolute; right: 11px; top: 50%; width: 5px; height: 9px; margin-top: -6px; border-right: 1.6px solid rgba(255, 255, 255, .5); border-bottom: 1.6px solid rgba(255, 255, 255, .5); transform: rotate(45deg); }

    {{-- Hero: a compact head, the search button, the four quick tiles and three numbers --}}
    html[data-ui="modern"] body.admin-layout-shell .dk-content .ds-hero[data-docs-start] { position: relative; overflow: hidden; margin-bottom: 18px !important; padding: 22px 24px 20px; border-radius: 24px !important; background: var(--mu-panel-fill) !important; box-shadow: 0 16px 40px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .16) !important; }
    html[data-ui="modern"] body.admin-layout-shell .dk-content .ds-hero[data-docs-start]::before, html[data-ui="modern"] .dk-content .ds-hero[data-docs-start]::after { display: none; }
    html[data-ui="modern"] .dk-content .ds-hero[data-docs-start] .ds-hero__grid { display: block; }
    html[data-ui="modern"] .dk-content .ds-hero[data-docs-start] .ds-hero__grid > :not(.min-w-0) { display: none; }
    html[data-ui="modern"] .dkm-hero-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px 24px; margin-bottom: 4px; }
    html[data-ui="modern"] .dkm-hero-head p { margin: 0 0 4px; font-size: 11.5px; letter-spacing: .12em; text-transform: uppercase; color: var(--dkm-mute); font-weight: 600; }
    html[data-ui="modern"] .dkm-hero-head h2 { margin: 0; color: #fff; font-size: clamp(1.9rem, 3vw, 2.7rem); font-weight: 700; letter-spacing: -.025em; line-height: 1.05; }
    html[data-ui="modern"] .dkm-hero-search { display: inline-flex; align-items: center; gap: 10px; min-width: min(100%, 17rem); height: 44px; padding: 0 14px 0 16px; border-radius: 99px; color: rgba(255, 255, 255, .8); font-size: 14px; cursor: pointer; border: 1px solid rgba(255, 255, 255, .26); border-top-color: rgba(255, 255, 255, .5); background: rgba(255, 255, 255, .1); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22); transition: transform .2s var(--dkm-ease), background .2s; }
    html[data-ui="modern"] .dkm-hero-search:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .dkm-hero-search kbd { margin-left: auto; }
    html[data-ui="modern"] .dk-content .ds-hero[data-docs-start] p.text-sm { margin: 10px 0 0; color: var(--dkm-mute); font-size: 14px; }
    html[data-ui="modern"] .dk-start { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); gap: 10px; margin-top: 14px; }
    html[data-ui="modern"] .dk-content a.dk-start-card > span { min-width: 0; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dk-content a.dk-start-card { position: relative; align-items: center; gap: 11px; padding: 13px 38px 13px 13px; border-radius: 16px; border: 1px solid var(--dkm-line); border-top-color: var(--dkm-line-top); background: rgba(255, 255, 255, .06); color: #fff; text-decoration: none; font-size: 14px; line-height: 1.3; transition: transform .25s var(--dkm-ease), background .2s, border-color .2s; }
    html[data-ui="modern"] .dk-content a.dk-start-card:hover { transform: translateY(-3px); background: rgba(255, 255, 255, .13); border-color: rgba(255, 255, 255, .42); box-shadow: 0 14px 30px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .dk-content a.dk-start-card > .ds-icon { padding: 8px; border-radius: 12px; background: rgba(255, 255, 255, .12); color: #fff; }
    html[data-ui="modern"] .dk-content a.dk-start-card::after { content: ""; position: absolute; right: 15px; top: 50%; width: 8px; height: 8px; margin-top: -4px; border-top: 1.6px solid rgba(255, 255, 255, .6); border-right: 1.6px solid rgba(255, 255, 255, .6); transform: rotate(45deg); transition: transform .25s var(--dkm-ease); }
    html[data-ui="modern"] .dk-content a.dk-start-card:hover::after { transform: translateX(3px) rotate(45deg); }
    html[data-ui="modern"] .dkm-stats { list-style: none; display: flex; flex-wrap: wrap; gap: 8px; margin: 14px 0 0; padding: 0; }
    html[data-ui="modern"] .dkm-stats li { display: inline-flex; align-items: center; gap: 6px; margin: 0; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; color: var(--dkm-mute); border: 1px solid var(--dkm-line); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .dkm-stats strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .dk-content > .ds-alert { margin-bottom: 18px; padding: 10px 16px; border-radius: 16px; font-size: 13.5px; line-height: 1.55; color: var(--dkm-mute); }
    html[data-ui="modern"] kbd.dkm-key, html[data-ui="modern"] .dkm-pal kbd, html[data-ui="modern"] .dk-search kbd, html[data-ui="modern"] .dkm-hero-search kbd { display: inline-flex; align-items: center; justify-content: center; min-width: 22px; height: 22px; padding: 0 6px; border-radius: 7px; font-family: var(--ds-mono, ui-monospace, monospace); font-size: 11.5px; color: #fff; border: 1px solid rgba(255, 255, 255, .28); border-bottom-width: 2px; background: rgba(255, 255, 255, .1); text-shadow: none; }

    {{-- The article: calm glass panels that fade in as they scroll into view --}}
    html[data-ui="modern"] .dk-section { position: relative; scroll-margin-top: 6.5rem; margin-bottom: 20px; padding: 30px 36px 26px; border-radius: 26px; border: 1px solid var(--dkm-line); border-top-color: var(--dkm-line-top); background: var(--mu-panel-fill); box-shadow: 0 18px 44px rgba(0, 0, 0, .2), inset 0 1px 0 rgba(255, 255, 255, .12); }
    @media (max-width: 640px) { html[data-ui="modern"] .dk-section { padding: 20px 16px 18px; border-radius: 20px; } }
    html[data-ui="modern"] .dk.dkm-js .dk-section { opacity: 0; transform: translateY(22px); transition: opacity .6s var(--dkm-ease), transform .6s var(--dkm-ease); }
    html[data-ui="modern"] .dk.dkm-js .dk-section.dkm-in { opacity: 1; transform: none; }
    html[data-ui="modern"] .dk-section .dk-tile, html[data-ui="modern"] .dk-section .dk-steps > li, html[data-ui="modern"] .dk-section details.dk-details { background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .dk-section > .dk-eyebrow { display: inline-flex; align-items: center; gap: 9px; margin: 0 0 12px; padding: 4px 13px 4px 5px; border-radius: 99px; border: 1px solid var(--dkm-line); background: rgba(255, 255, 255, .07); color: rgba(255, 255, 255, .82); font-size: 11px; letter-spacing: .1em; }
    html[data-ui="modern"] .dk-section > .dk-eyebrow[data-n]::before { content: attr(data-n); display: grid; place-items: center; min-width: 24px; height: 22px; padding: 0 5px; border-radius: 99px; background: rgba(255, 255, 255, .16); color: #fff; letter-spacing: 0; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .dk-eyebrow .dkm-time { text-transform: none; letter-spacing: 0; font-weight: 500; color: var(--dkm-mute); padding-left: 9px; border-left: 1px solid var(--dkm-line); }
    html[data-ui="modern"] .dk-section h2 { margin: 0 0 10px; color: #fff; font-size: clamp(1.55rem, 2.3vw, 2.05rem); font-weight: 700; letter-spacing: -.025em; line-height: 1.18; }
    html[data-ui="modern"] .dk-section h3 { margin: 30px 0 8px; padding-top: 18px; border-top: 1px solid rgba(255, 255, 255, .09); color: #fff; font-size: 1.14rem; font-weight: 650; letter-spacing: -.01em; scroll-margin-top: 6.5rem; }
    html[data-ui="modern"] .dk-section :is(h2, h3) { display: block; }
    html[data-ui="modern"] .dk-section h2 + h3, html[data-ui="modern"] .dk-lead + h3 { margin-top: 20px; }
    html[data-ui="modern"] .dk-lead { margin: 0 0 18px; font-size: 16.5px; line-height: 1.7; color: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .dk-content p, html[data-ui="modern"] .dk-content li { overflow-wrap: anywhere; }
    html[data-ui="modern"] .dk-content ul.dk-list { padding-left: 1.3rem; }
    html[data-ui="modern"] .dk-content ul.dk-list li::marker { color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .dk-content a:not(.dk-anchor):not(.dk-start-card):not(.dkm-pg) { color: #fff; text-decoration: underline; text-decoration-color: rgba(255, 255, 255, .4); text-underline-offset: 3px; transition: text-decoration-color .2s; }
    html[data-ui="modern"] .dk-content a:not(.dk-anchor):not(.dk-start-card):not(.dkm-pg):hover { text-decoration-color: #fff; }
    html[data-ui="modern"] .dk-content code { padding: 1px 6px; border-radius: 7px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .28); color: #fff; }
    html[data-ui="modern"] .dk-path { border-color: rgba(255, 255, 255, .2); background: rgba(0, 0, 0, .22); color: rgba(255, 255, 255, .82); }
    html[data-ui="modern"] .dk-label, html[data-ui="modern"] .dk-muted, html[data-ui="modern"] .dk-tile .dk-muted { color: var(--dkm-mute); }
    html[data-ui="modern"] .dk-tile { border-radius: 16px; border-color: var(--dkm-line); padding: 14px 16px; transition: transform .25s var(--dkm-ease), background .2s; }
    html[data-ui="modern"] .dk-tile:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .dk-tile .dk-tile-title { color: #fff; }
    html[data-ui="modern"] .dk-steps > li { border-radius: 16px; border-color: var(--dkm-line); padding: 12px 16px 12px 54px; }
    html[data-ui="modern"] .dk-steps > li::before { left: 14px; top: 12px; width: 28px; height: 28px; background: rgba(255, 255, 255, .16); color: #fff; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .dk-code { border-radius: 14px; border-color: rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .34); }
    html[data-ui="modern"] .dk-code pre { color: #f2f5f9; text-shadow: none; }
    html[data-ui="modern"] .dk-code button { border-radius: 9px; border-color: rgba(255, 255, 255, .24); background: rgba(255, 255, 255, .1); color: #fff; transition: background .2s; }
    html[data-ui="modern"] .dk-code button:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .dk-content details.dk-details { border-radius: 16px; border-color: var(--dkm-line); }
    html[data-ui="modern"] .dk-content details.dk-details > summary { color: #fff; }
    html[data-ui="modern"] .dk-content pre.dk-raw { background: rgba(0, 0, 0, .3); color: #f2f5f9; }
    html[data-ui="modern"] .dk-table-wrap { border-radius: 14px; border-color: var(--dkm-line); background: rgba(0, 0, 0, .12); }
    html[data-ui="modern"] .dk-table-wrap th { background: rgba(255, 255, 255, .08); color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .dk-table-wrap th, html[data-ui="modern"] .dk-table-wrap td { border-bottom-color: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .dk-figure img { border-radius: 14px; border-color: var(--dkm-line); box-shadow: 0 14px 34px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .dk-figure figcaption { color: var(--dkm-mute); }
    html[data-ui="modern"] .dk-callout.ds-alert, html[data-ui="modern"] .dk-content .ds-alert { border-radius: 16px; }
    html[data-ui="modern"] .dk-log .doc-card { border-radius: 16px; border-color: var(--dkm-line); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .dk-vt-player video { border-radius: 16px; }
    html[data-ui="modern"] .dk-vt-list { border-radius: 16px; border-color: var(--dkm-line); background: rgba(0, 0, 0, .18); }
    html[data-ui="modern"] .dk-vt-item { border-radius: 12px; color: #fff; }
    html[data-ui="modern"] .dk-vt-item:hover:not(:disabled) { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .dk-vt-item[aria-current="true"] { background: rgba(255, 255, 255, .15); border-color: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .dk-vt-num { background: rgba(255, 255, 255, .12); color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .dk-vt-item[aria-current="true"] .dk-vt-num { background: #fff; color: #11141b; text-shadow: none; }
    html[data-ui="modern"] .dk-empty { border-radius: 18px; border-color: rgba(255, 255, 255, .24); color: var(--dkm-mute); }
    html[data-ui="modern"] .dk-top { margin: 4px 0 24px; text-align: center; }

    {{-- Copy-link buttons on headings --}}
    html[data-ui="modern"] .dk-anchor { margin-left: 4px; padding: 5px; border-radius: 9px; color: rgba(255, 255, 255, .7); transition: opacity .2s, background .2s; }
    html[data-ui="modern"] .dk-anchor:hover { background: rgba(255, 255, 255, .16); color: #fff; }
    html[data-ui="modern"] .dk-anchor:focus-visible { outline: 2px solid rgba(255, 255, 255, .7); }

    {{-- Previous / Next at the end of a section --}}
    html[data-ui="modern"] .dkm-pager { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 28px; padding-top: 20px; border-top: 1px solid rgba(255, 255, 255, .1); }
    @media (max-width: 560px) { html[data-ui="modern"] .dkm-pager { grid-template-columns: minmax(0, 1fr); } }
    html[data-ui="modern"] .dkm-pg { display: grid; gap: 2px; min-width: 0; padding: 12px 16px; border-radius: 16px; border: 1px solid var(--dkm-line); background: rgba(255, 255, 255, .05); color: #fff !important; text-decoration: none !important; transition: transform .25s var(--dkm-ease), background .2s, border-color .2s; }
    html[data-ui="modern"] .dkm-pg:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .12); border-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .dkm-pg--next { text-align: right; grid-column: 2; }
    html[data-ui="modern"] .dkm-pg--prev { grid-column: 1; }
    @media (max-width: 560px) { html[data-ui="modern"] .dkm-pg--next, html[data-ui="modern"] .dkm-pg--prev { grid-column: 1; } }
    html[data-ui="modern"] .dkm-pg small { font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: var(--dkm-mute); }
    html[data-ui="modern"] .dkm-pg strong { font-size: 14.5px; font-weight: 650; line-height: 1.35; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dkm-pg--prev small::before { content: "\2190  "; }
    html[data-ui="modern"] .dkm-pg--next small::after { content: "  \2192"; }

    {{-- Right: on this page --}}
    html[data-ui="modern"] .dkm-outline { display: none; }
    @media (min-width: 1380px) {
        html[data-ui="modern"] .dkm-outline { display: block; position: sticky; top: 94px; align-self: start; max-height: calc(100vh - 110px); overflow-y: auto; scrollbar-width: none; padding: 2px 0 12px; }
    }
    html[data-ui="modern"] .dkm-o-ring { display: flex; align-items: center; gap: 12px; padding: 12px 14px; margin-bottom: 14px; border-radius: 18px; border: 1px solid var(--dkm-line); border-top-color: var(--dkm-line-top); background: var(--mu-panel-fill); }
    html[data-ui="modern"] .dkm-o-dial { flex: none; width: 46px; height: 46px; border-radius: 50%; display: grid; place-items: center; background: conic-gradient(#fff calc(var(--p, 0) * 1%), rgba(255, 255, 255, .14) 0); }
    html[data-ui="modern"] .dkm-o-dial span { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; background: rgba(20, 22, 30, .82); color: #fff; font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; text-shadow: none; }
    html[data-ui="modern"] .dkm-o-ring p { margin: 0; font-size: 12.5px; line-height: 1.35; color: var(--dkm-mute); }
    html[data-ui="modern"] .dkm-o-ring p strong { display: block; color: #fff; font-size: 13px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dkm-o-title { margin: 0 0 8px 4px; font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--dkm-mute); font-weight: 600; }
    html[data-ui="modern"] .dkm-o-list { list-style: none; margin: 0; padding: 0 0 0 2px; border-left: 1px solid rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .dkm-o-list li { margin: 0; }
    html[data-ui="modern"] .dkm-o-list a { display: block; margin-left: -1px; padding: 5px 10px 5px 14px; border-left: 2px solid transparent; font-size: 13px; line-height: 1.4; color: var(--dkm-mute); text-decoration: none; transition: color .2s, border-color .2s, background .2s; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dkm-o-list a:hover { color: #fff; background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .dkm-o-list a[aria-current="true"] { color: #fff; font-weight: 600; border-left-color: #fff; background: linear-gradient(90deg, rgba(255, 255, 255, .13), transparent); }
    html[data-ui="modern"] .dkm-o-none { margin: 0 0 0 4px; font-size: 13px; color: var(--dkm-mute); }
    html[data-ui="modern"] .dkm-o-actions { display: grid; gap: 6px; margin-top: 16px; }
    html[data-ui="modern"] .dkm-o-actions button { display: flex; align-items: center; gap: 8px; padding: 8px 13px; border-radius: 99px; border: 1px solid var(--dkm-line); background: rgba(255, 255, 255, .05); color: rgba(255, 255, 255, .85); font-size: 12.5px; cursor: pointer; transition: background .2s, color .2s; }
    html[data-ui="modern"] .dkm-o-actions button:hover { background: rgba(255, 255, 255, .13); color: #fff; }

    {{-- Search palette --}}
    html[data-ui="modern"] .dkm-pal { position: fixed; inset: 0; z-index: 2000; display: flex; justify-content: center; align-items: flex-start; padding: 11vh 16px 16px; background: rgba(4, 6, 12, .5); -webkit-backdrop-filter: blur(7px); backdrop-filter: blur(7px); animation: dkm-fade .2s ease-out; }
    html[data-ui="modern"] .dkm-pal[hidden] { display: none; }
    html[data-ui="modern"] .dkm-pal__box { width: min(46rem, 100%); max-height: 76vh; display: flex; flex-direction: column; border-radius: 24px; border: 1px solid rgba(255, 255, 255, .22); border-top-color: rgba(255, 255, 255, .4); background: var(--mu-solid); -webkit-backdrop-filter: blur(28px) saturate(140%); backdrop-filter: blur(28px) saturate(140%); box-shadow: 0 40px 100px rgba(0, 0, 0, .6), inset 0 1px 0 rgba(255, 255, 255, .16); overflow: hidden; color: #fff; animation: dkm-pop .3s cubic-bezier(.2, 1.1, .3, 1); }
    html[data-ui="modern"] .dkm-pal__field { display: flex; align-items: center; gap: 12px; margin: 0; padding: 0 20px; height: 62px; border-bottom: 1px solid rgba(255, 255, 255, .12); color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .dkm-pal__field input { flex: 1; min-width: 0; height: 100%; border: 0; outline: 0; background: transparent; color: #fff; font-size: 17px; text-shadow: none; box-shadow: none; }
    html[data-ui="modern"] .dkm-pal__field input:focus, html[data-ui="modern"] .dkm-pal__field input:focus-visible { outline: 0; box-shadow: none; border: 0; background: transparent; }
    html[data-ui="modern"] .dkm-pal__field input::placeholder { color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .dkm-pal__field input::-webkit-search-cancel-button { display: none; }
    html[data-ui="modern"] .dkm-pal__stat { margin: 0; padding: 10px 22px 4px; font-size: 11.5px; letter-spacing: .1em; text-transform: uppercase; color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .dkm-pal__list { list-style: none; margin: 0; padding: 4px 10px 10px; overflow-y: auto; flex: 1; scrollbar-width: thin; scrollbar-color: rgba(255, 255, 255, .25) transparent; }
    html[data-ui="modern"] .dkm-r { display: grid; gap: 3px; margin: 0; padding: 10px 14px; border-radius: 14px; cursor: pointer; border: 1px solid transparent; }
    html[data-ui="modern"] .dkm-r[aria-selected="true"] { background: rgba(255, 255, 255, .13); border-color: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .dkm-r__top { display: flex; align-items: center; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .dkm-r__kind { flex: none; padding: 1px 9px; border-radius: 99px; font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .75); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .dkm-r__title { min-width: 0; font-size: 15px; font-weight: 650; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dkm-r__path { font-size: 12.5px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .dkm-r__snip { font-size: 13px; line-height: 1.5; color: rgba(255, 255, 255, .7); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
    html[data-ui="modern"] .dkm-pal mark, html[data-ui="modern"] mark.dkm-hit { padding: 0 2px; border-radius: 4px; background: rgba(255, 255, 255, .3); color: #fff; box-shadow: 0 0 0 1px rgba(255, 255, 255, .25); text-shadow: none; }
    html[data-ui="modern"] mark.dkm-hit { animation: dkm-hit 1.6s ease-out; }
    html[data-ui="modern"] .dkm-none { padding: 26px 18px 30px; text-align: center; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .dkm-none strong { display: block; color: #fff; font-size: 16px; margin-bottom: 4px; }
    html[data-ui="modern"] .dkm-pal__keys { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 10px 20px; border-top: 1px solid rgba(255, 255, 255, .12); font-size: 12px; color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .dkm-pal__keys > span { display: inline-flex; align-items: center; gap: 5px; }
    html[data-ui="modern"] .dkm-toast { position: fixed; z-index: 2100; left: 50%; bottom: 28px; transform: translate(-50%, 20px); opacity: 0; pointer-events: none; padding: 9px 18px; border-radius: 99px; border: 1px solid rgba(255, 255, 255, .26); background: var(--mu-solid); -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px); color: #fff; font-size: 13px; transition: opacity .25s, transform .3s var(--dkm-ease); }
    html[data-ui="modern"] .dkm-toast.dkm-show { opacity: 1; transform: translate(-50%, 0); }
    @keyframes dkm-fade { from { opacity: 0; } }
    @keyframes dkm-pop { from { opacity: 0; transform: translateY(-14px) scale(.97); } }
    @keyframes dkm-hit { from { background: rgba(255, 255, 255, .8); color: #11141b; } }

    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] { scroll-behavior: auto; }
        html[data-ui="modern"] .dk.dkm-js .dk-section { opacity: 1; transform: none; transition: none; }
        html[data-ui="modern"] .dkm-pal, html[data-ui="modern"] .dkm-pal__box, html[data-ui="modern"] mark.dkm-hit { animation: none; }
        html[data-ui="modern"] .dkm-toast, html[data-ui="modern"] .dk-tile, html[data-ui="modern"] .dkm-pg, html[data-ui="modern"] .dk-start-card, html[data-ui="modern"] .dkm-hero-search { transition: none; }
    }
    @media print {
        html[data-ui="modern"] .dk.dkm-js .dk-section { opacity: 1; transform: none; }
        html[data-ui="modern"] .dkm-outline, html[data-ui="modern"] .dkm-pager, html[data-ui="modern"] .dkm-progress, html[data-ui="modern"] .dkm-pal { display: none; }
    }
</style>

<script>
    (function () {
        if (document.documentElement.dataset.ui !== 'modern') { return; }
        var root = document.querySelector('[data-docs-root]');
        var host = document.querySelector('[data-dkm-host]');
        if (!root || !host) { return; }
        var content = root.querySelector('[data-docs-content]');
        var nav = root.querySelector('[data-docs-nav]');
        var sections = [].slice.call(root.querySelectorAll('[data-docs-section]'));
        var links = [].slice.call(root.querySelectorAll('[data-docs-link]'));
        var groups = [].slice.call(root.querySelectorAll('[data-docs-group]'));
        var wide = window.matchMedia('(min-width: 1024px)');
        var ICON_LINK = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>';
        var ICON_SEARCH = '<svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>';

        function t(k) { var e = host.querySelector('[data-k="' + k + '"]'); return e ? e.textContent.replace(/\s+/g, ' ').trim() : k; }
        function mk(tag, cls, text) { var n = document.createElement(tag); if (cls) { n.className = cls; } if (text != null) { n.textContent = text; } return n; }
        function esc(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
        function labelOf(h) {
            var s = '';
            [].forEach.call(h.childNodes, function (n) {
                if (n.nodeType === 3) { s += n.textContent; } else if (n.nodeType === 1 && !n.matches('button, svg, .dk-muted, .doc-kbd, [role="status"]')) { s += n.textContent; }
            });
            return s.replace(/\s+/g, ' ').trim();
        }
        var toastTimer = 0;
        function toast(msg) {
            var el = host.querySelector('[data-dkm-toast]');
            el.textContent = msg; el.classList.add('dkm-show');
            clearTimeout(toastTimer); toastTimer = setTimeout(function () { el.classList.remove('dkm-show'); }, 1600);
        }
        function copy(text, done) {
            function ok() { toast(done); }
            function fallback() {
                var ta = document.createElement('textarea'); ta.value = text; ta.style.cssText = 'position:fixed;opacity:0';
                document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); ok(); } catch (e) {}
                document.body.removeChild(ta);
            }
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(ok, fallback); } else { fallback(); }
        }
        function linkTo(id) { history.replaceState(null, '', '#' + id); return location.href; }

        // Sections in table-of-contents order, with their group, number and reading time.
        var byId = {};
        sections.forEach(function (s) { byId[s.id] = s; });
        var groupOf = {};
        (function () {
            var g = '';
            [].forEach.call(nav.querySelectorAll('[data-docs-group], [data-docs-link]'), function (n) {
                if (n.hasAttribute('data-docs-group')) { g = n.textContent.replace(/\s+/g, ' ').trim(); } else { groupOf[n.getAttribute('data-docs-link')] = g; }
            });
        })();
        var order = links.map(function (a) { return byId[a.getAttribute('data-docs-link')]; }).filter(Boolean);
        var meta = {}, totalMin = 0, topicCount = 0;
        order.forEach(function (s, i) {
            var h2 = s.querySelector('h2');
            var words = (s.textContent || '').trim().split(/\s+/).length;
            var min = Math.max(1, Math.round(words / 220));
            totalMin += min;
            meta[s.id] = { el: s, n: i + 1, title: h2 ? labelOf(h2) : s.id, group: groupOf[s.id] || '', txt: (s.textContent || '').replace(/\s+/g, ' ').trim(), subs: [], min: min };
            var eb = s.querySelector(':scope > .dk-eyebrow');
            if (eb) {
                eb.setAttribute('data-n', (i + 1 < 10 ? '0' : '') + (i + 1));
                var tm = mk('span', 'dkm-time'); tm.innerHTML = '<strong></strong> <span></span>';
                tm.firstChild.textContent = min; tm.lastChild.textContent = t('min read'); eb.appendChild(tm);
            }
        });

        // Copy-link buttons: the page already has them on sections and on the headings that have an id; add the rest, and give every topic an id.
        function anchor(h, id) {
            var b = mk('button', 'dk-anchor'); b.type = 'button'; b.innerHTML = ICON_LINK;
            b.setAttribute('aria-label', t('Copy link to this section')); b.title = t('Copy link');
            b.addEventListener('click', function () { copy(linkTo(id), t('Link copied')); });
            h.appendChild(b);
        }
        order.forEach(function (s) {
            var k = 0;
            [].forEach.call(s.querySelectorAll('h3'), function (h) {
                if (h.closest('.dk-vt-list')) { return; }
                var inDetails = !!h.closest('details');
                if (!h.id) { h.id = 'dkm-' + s.id + '-' + (++k); if (!inDetails && !h.querySelector('.dk-anchor')) { anchor(h, h.id); } }
                var title = labelOf(h);
                if (!title) { return; }
                meta[s.id].subs.push({ el: h, id: h.id, title: title, listed: !inDetails });
                if (!inDetails) { topicCount++; }
            });
        });
        // The page's own handler flashes a text next to the heading; the toast replaces it, so drop its duplicate words.
        root.addEventListener('click', function (e) { var b = e.target.closest && e.target.closest('.dk-anchor'); if (b) { [].forEach.call(b.parentNode.querySelectorAll('[role="status"]'), function (n) { n.parentNode.removeChild(n); }); toast(t('Link copied')); } }, true);

        // Hero: a compact head with the search button, and three numbers.
        var hero = root.querySelector('[data-docs-start]');
        var heroInner = hero && hero.querySelector('.min-w-0');
        var palBtn = null;
        if (heroInner) {
            var head = mk('div', 'dkm-hero-head'), hl = mk('div');
            hl.appendChild(mk('p', '', t('Documentation'))); hl.appendChild(mk('h2', '', t('Operator handbook')));
            palBtn = mk('button', 'dkm-hero-search'); palBtn.type = 'button';
            palBtn.innerHTML = ICON_SEARCH + '<span></span><kbd translate="no">/</kbd>'; palBtn.querySelector('span').textContent = t('Search the docs');
            head.appendChild(hl); head.appendChild(palBtn);
            heroInner.insertBefore(head, heroInner.firstChild);
            var stats = mk('ul', 'dkm-stats');
            [[order.length, t('sections')], [topicCount, t('topics')], [totalMin, t('min read')]].forEach(function (p) {
                var li = mk('li'); li.appendChild(mk('strong', '', String(p[0]))); li.appendChild(document.createTextNode(' ')); li.appendChild(mk('span', '', p[1])); stats.appendChild(li);
            });
            heroInner.appendChild(stats);
        }

        // Left: folding groups; the search box opens the palette.
        groups.forEach(function (g) {
            var items = [], n = g.nextElementSibling;
            while (n && n.tagName === 'A') { items.push(n); n = n.nextElementSibling; }
            g.setAttribute('role', 'button'); g.setAttribute('tabindex', '0'); g.setAttribute('aria-expanded', 'true');
            g.appendChild(mk('span', 'dkm-count', String(items.length)));
            function fold(on) { g.classList.toggle('dkm-folded', on); g.setAttribute('aria-expanded', on ? 'false' : 'true'); items.forEach(function (a) { a.classList.toggle('dkm-gone', on); }); }
            g.addEventListener('click', function () { fold(!g.classList.contains('dkm-folded')); });
            g.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fold(!g.classList.contains('dkm-folded')); } });
            g.dkmFold = fold; g.dkmItems = items;
        });
        var navInput = root.querySelector('[data-docs-search]');
        if (navInput) {
            var slash = mk('kbd', 'dkm-slash', '/'); slash.setAttribute('translate', 'no'); navInput.parentNode.appendChild(slash);
        }

        // Right: on this page.
        var outline = mk('aside', 'dkm-outline'); outline.setAttribute('aria-label', t('On this page'));
        outline.innerHTML = '<div class="dkm-o-ring"><div class="dkm-o-dial"><span data-o-pct>0%</span></div><p><strong data-o-sec></strong><span data-o-read></span></p></div><p class="dkm-o-title"></p><ul class="dkm-o-list"></ul><p class="dkm-o-none" hidden></p><div class="dkm-o-actions"><button type="button" data-o-copy></button><button type="button" data-o-top></button></div>';
        outline.querySelector('.dkm-o-title').textContent = t('On this page');
        outline.querySelector('.dkm-o-none').textContent = t('No sub-topics in this section.');
        outline.querySelector('[data-o-copy]').textContent = t('Copy link');
        outline.querySelector('[data-o-top]').textContent = t('Back to top');
        root.appendChild(outline);
        var oPct = outline.querySelector('[data-o-pct]'), oSec = outline.querySelector('[data-o-sec]'), oRead = outline.querySelector('[data-o-read]'), oList = outline.querySelector('.dkm-o-list'), oNone = outline.querySelector('.dkm-o-none'), oDial = outline.querySelector('.dkm-o-dial');
        outline.querySelector('[data-o-copy]').addEventListener('click', function () { copy(linkTo(current ? current.el.id : (location.hash || '#').slice(1)), t('Link copied')); });
        outline.querySelector('[data-o-top]').addEventListener('click', function () { window.scrollTo({ top: 0, behavior: 'smooth' }); });

        // Previous / Next at the end of each section.
        order.forEach(function (s, i) {
            var pager = mk('nav', 'dkm-pager');
            [[order[i - 1], 'prev', 'Previous'], [order[i + 1], 'next', 'Next']].forEach(function (p) {
                if (!p[0]) { return; }
                var a = mk('a', 'dkm-pg dkm-pg--' + p[1]); a.href = '#' + p[0].id;
                a.appendChild(mk('small', '', t(p[2]))); a.appendChild(mk('strong', '', meta[p[0].id].title));
                pager.appendChild(a);
            });
            if (pager.children.length) { s.appendChild(pager); }
        });

        // Scroll state: progress, the current section and topic, read marks, section reveal.
        var bar = host.querySelector('[data-dkm-bar] span');
        var current = null, currentSub = null, ticking = false;
        var readKey = 'dms.docs.read', read = {};
        try { (JSON.parse(localStorage.getItem(readKey) || '[]') || []).forEach(function (id) { read[id] = 1; }); } catch (e) {}
        links.forEach(function (a) { if (read[a.getAttribute('data-docs-link')]) { a.classList.add('dkm-read'); } });
        function saveRead() { try { localStorage.setItem(readKey, JSON.stringify(Object.keys(read))); } catch (e) {} }

        // The page's own scroll-spy also sets aria-current; this one wins, so put it back whenever the other changes it.
        function markLinks() {
            links.forEach(function (a) {
                var on = !!current && a.getAttribute('data-docs-link') === current.id;
                if (on !== (a.getAttribute('aria-current') === 'true')) { if (on) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); } }
            });
        }
        if ('MutationObserver' in window) { new MutationObserver(markLinks).observe(nav, { attributes: true, attributeFilter: ['aria-current'], subtree: true }); }
        function setCurrent(s) {
            current = s; currentSub = null;
            markLinks();
            oList.innerHTML = '';
            var m = s ? meta[s.id] : null;
            oSec.textContent = m ? m.title : t('Start of the handbook');
            oRead.textContent = m ? ' ' + m.n + ' / ' + order.length : '';
            var subs = m ? m.subs.filter(function (x) { return x.listed; }).slice(0, 18) : [];
            subs.forEach(function (x) { var li = mk('li'), a = mk('a', '', x.title); a.href = '#' + x.id; a.setAttribute('data-sub', x.id); li.appendChild(a); oList.appendChild(li); });
            oNone.hidden = !m || subs.length > 0;
            oList.hidden = subs.length === 0;
            if (s) {
                var a = root.querySelector('[data-docs-link="' + s.id + '"]');
                if (a) {
                    var g = a.previousElementSibling; while (g && !g.hasAttribute('data-docs-group')) { g = g.previousElementSibling; }
                    if (g && g.classList.contains('dkm-folded')) { g.dkmFold(false); }
                    if (wide.matches) {
                        var nr = nav.getBoundingClientRect(), lr = a.getBoundingClientRect();
                        if (lr.top < nr.top + 50 || lr.bottom > nr.bottom - 30) { nav.scrollTop += lr.top - nr.top - nr.height / 3; }
                    }
                }
            }
        }
        function update() {
            ticking = false;
            var vh = window.innerHeight;
            var cr = content.getBoundingClientRect();
            var p = Math.max(0, Math.min(1, -cr.top / Math.max(1, cr.height - vh)));
            bar.style.transform = 'scaleX(' + p.toFixed(4) + ')';
            oPct.textContent = Math.round(p * 100) + '%';
            oDial.style.setProperty('--p', (p * 100).toFixed(1));
            var cur = null, changed = false;
            sections.forEach(function (s) {
                if (s.hidden) { return; }
                var r = s.getBoundingClientRect();
                if (r.top <= 170 && r.bottom > 170) { cur = s; }
                if (r.bottom < vh * 0.55 && !read[s.id]) {
                    read[s.id] = 1; changed = true;
                    var l = root.querySelector('[data-docs-link="' + s.id + '"]'); if (l) { l.classList.add('dkm-read'); }
                }
            });
            if (changed) { saveRead(); }
            if (cur !== current && (cur || window.scrollY < 200)) { setCurrent(cur && meta[cur.id] ? cur : null); }
            if (current && meta[current.id]) {
                var sub = null;
                meta[current.id].subs.forEach(function (x) { if (x.listed && x.el.getBoundingClientRect().top <= 180) { sub = x; } });
                var sid = sub ? sub.id : null;
                if (sid !== currentSub) {
                    currentSub = sid;
                    [].forEach.call(oList.querySelectorAll('a'), function (a) { if (a.getAttribute('data-sub') === sid) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); } });
                }
            }
        }
        function tick() { if (!ticking) { ticking = true; requestAnimationFrame(update); } }
        window.addEventListener('scroll', tick, { passive: true });
        window.addEventListener('resize', tick);

        if ('IntersectionObserver' in window) {
            root.classList.add('dkm-js');
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('dkm-in'); io.unobserve(e.target); } });
            }, { rootMargin: '0px 0px -6% 0px', threshold: 0 });
            sections.forEach(function (s) { io.observe(s); });
        }
        setCurrent(null);
        update();

        // Search palette over every section.
        var pal = host.querySelector('[data-dkm-pal]'), pin = pal.querySelector('[data-dkm-input]'), plist = pal.querySelector('[data-dkm-list]'), pstat = pal.querySelector('[data-dkm-stat]');
        var results = [], active = 0, returnTo = null, words = [], hitTimer = 0;

        function fill(node, text, re) {
            if (!re) { node.textContent = text; return; }
            text.split(re).forEach(function (part, i) {
                if (i % 2 === 1) { var m = document.createElement('mark'); m.textContent = part; node.appendChild(m); } else if (part) { node.appendChild(document.createTextNode(part)); }
            });
        }
        function wordsRe(ws) { return ws.length ? new RegExp('(' + ws.map(esc).join('|') + ')', 'ig') : null; }
        function snippet(txt, ws) {
            if (!ws.length) { return ''; }
            var i = txt.search(new RegExp(esc(ws[0]), 'i'));
            if (i < 0) { return ''; }
            var a = Math.max(0, i - 55), b = Math.min(txt.length, i + 120);
            return (a > 0 ? '… ' : '') + txt.slice(a, b) + (b < txt.length ? ' …' : '');
        }
        function search(q) {
            words = q.trim().split(/\s+/).filter(Boolean).slice(0, 6);
            var out = [];
            if (!words.length) {
                order.slice(0, 9).forEach(function (s) { out.push({ m: meta[s.id], sub: null, score: 0, snip: '' }); });
                return out;
            }
            var tests = words.map(function (w) { return new RegExp(esc(w), 'i'); });
            var all = words.map(function (w) { return new RegExp(esc(w), 'ig'); });
            order.forEach(function (s) {
                var m = meta[s.id];
                if (!tests.every(function (r) { return r.test(m.txt); })) { return; }
                var score = 0;
                tests.forEach(function (r, i) { if (r.test(m.title)) { score += 40; } var c = m.txt.match(all[i]); score += Math.min(c ? c.length : 0, 25); });
                out.push({ m: m, sub: null, score: score, snip: snippet(m.txt, words) });
                m.subs.forEach(function (x) {
                    if (tests.every(function (r) { return r.test(x.title); })) { out.push({ m: m, sub: x, score: score + 30, snip: '' }); }
                });
            });
            out.sort(function (a, b) { return b.score - a.score; });
            return out.slice(0, 40);
        }
        function render() {
            var q = pin.value;
            results = search(q); active = 0;
            plist.innerHTML = '';
            pstat.textContent = words.length ? results.length + ' ' + t('results') : t('Jump to a section');
            if (!results.length) {
                var none = mk('li', 'dkm-none'); none.appendChild(mk('strong', '', t('Nothing found'))); none.appendChild(mk('span', '', t('Try a shorter word or another spelling.'))); plist.appendChild(none);
                return;
            }
            var re = wordsRe(words);
            results.forEach(function (r, i) {
                var li = mk('li', 'dkm-r'); li.id = 'dkm-opt-' + i; li.setAttribute('role', 'option'); li.setAttribute('aria-selected', i === 0 ? 'true' : 'false'); li.setAttribute('data-i', i);
                var top = mk('div', 'dkm-r__top');
                top.appendChild(mk('span', 'dkm-r__kind', r.m.group || ''));
                var ti = mk('span', 'dkm-r__title'); fill(ti, r.sub ? r.sub.title : r.m.title, re); top.appendChild(ti);
                li.appendChild(top);
                if (r.sub) { li.appendChild(mk('span', 'dkm-r__path', r.m.title)); }
                if (r.snip) { var sn = mk('span', 'dkm-r__snip'); fill(sn, r.snip, re); li.appendChild(sn); }
                plist.appendChild(li);
            });
            pin.setAttribute('aria-activedescendant', 'dkm-opt-0');
        }
        function select(i, scroll) {
            var items = plist.querySelectorAll('.dkm-r');
            if (!items.length) { return; }
            active = (i + items.length) % items.length;
            [].forEach.call(items, function (n, k) { n.setAttribute('aria-selected', k === active ? 'true' : 'false'); });
            pin.setAttribute('aria-activedescendant', items[active].id);
            if (scroll) { items[active].scrollIntoView({ block: 'nearest' }); }
        }
        function openPal() {
            if (!pal.hidden) { return; }
            returnTo = document.activeElement;
            pal.hidden = false; render();
            setTimeout(function () { pin.focus(); pin.select(); }, 0);
        }
        function closePal() {
            if (pal.hidden) { return; }
            pal.hidden = true;
            if (returnTo && returnTo !== navInput && returnTo.focus) { try { returnTo.focus({ preventScroll: true }); } catch (e) {} } else if (document.activeElement && document.activeElement.blur) { document.activeElement.blur(); }
        }
        function clearHits() {
            clearTimeout(hitTimer);
            [].forEach.call(document.querySelectorAll('mark.dkm-hit'), function (m) { var p = m.parentNode; p.replaceChild(document.createTextNode(m.textContent), m); p.normalize(); });
        }
        function markIn(el, ws) {
            clearHits();
            var re = wordsRe(ws); if (!re) { return; }
            var test = new RegExp(re.source, 'i'), nodes = [], total = 0;
            var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, { acceptNode: function (n) {
                var p = n.parentNode;
                if (!p || p.closest('script, style, mark, button, textarea, .dkm-pager, [data-tutorial-list]')) { return NodeFilter.FILTER_REJECT; }
                return test.test(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
            } });
            while (walker.nextNode() && nodes.length < 120) { nodes.push(walker.currentNode); }
            nodes.forEach(function (n) {
                var frag = document.createDocumentFragment();
                n.nodeValue.split(re).forEach(function (part, i) {
                    if (i % 2 === 1) { var m = document.createElement('mark'); m.className = 'dkm-hit'; m.textContent = part; frag.appendChild(m); total++; } else if (part) { frag.appendChild(document.createTextNode(part)); }
                });
                n.parentNode.replaceChild(frag, n);
            });
            hitTimer = setTimeout(clearHits, 15000);
        }
        function go(r) {
            var target = r.sub ? r.sub.el : r.m.el, ws = words.slice();
            closePal();
            var d = target.closest('details'); while (d) { d.open = true; d = d.parentNode && d.parentNode.closest ? d.parentNode.closest('details') : null; }
            r.m.el.classList.add('dkm-in');
            history.replaceState(null, '', '#' + (r.sub ? r.sub.id : r.m.el.id));
            markIn(r.m.el, ws);
            target.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        }

        pin.addEventListener('input', render);
        pal.addEventListener('click', function (e) {
            if (e.target === pal) { closePal(); return; }
            var li = e.target.closest('.dkm-r'); if (li) { go(results[parseInt(li.getAttribute('data-i'), 10)]); }
        });
        plist.addEventListener('mousemove', function (e) { var li = e.target.closest('.dkm-r'); if (li) { var i = parseInt(li.getAttribute('data-i'), 10); if (i !== active) { select(i, false); } } });
        pal.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); select(active + 1, true); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); select(active - 1, true); }
            else if (e.key === 'Enter') { e.preventDefault(); if (results[active]) { go(results[active]); } }
            else if (e.key === 'Escape') { e.preventDefault(); closePal(); }
            else if (e.key === 'Tab') { e.preventDefault(); pin.focus(); }
        });
        // Capture phase: on this page Ctrl+K (and /) open the docs search only, not also the global command palette.
        window.addEventListener('keydown', function (e) {
            if (document.documentElement.getAttribute('data-ui') !== 'modern') { return; }
            if (e.key === 'Escape' && pal.hidden) { clearHits(); return; }
            var tg = e.target, typing = tg && (tg.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(tg.tagName));
            if ((e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) || ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (e.key === 'k' || e.key === 'K'))) { e.preventDefault(); e.stopImmediatePropagation(); openPal(); }
        }, true);
        if (navInput) { navInput.addEventListener('focus', function () { navInput.blur(); openPal(); }); navInput.addEventListener('click', openPal); }
        if (palBtn) { palBtn.addEventListener('click', openPal); }
    })();
</script>
