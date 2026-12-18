{{--
    Modern view, Remote support: "Switchboard". Shared by the remote pages (included once by components/remote/page.blade.php): the segmented control that
    replaces the section tabs, and the CSS of the call log, the call screen with its step timeline, the pairing list and the rules sheets.
    Black-and-white liquid glass; only status marks carry color. Modern view only (.mu-only); the classic header and tabs are hidden by data-rm-classic.
--}}
<nav class="mu-only rm-seg" aria-label="Remote support sections" data-mu-remote>
    @foreach ($rmTabs as $rmT)
        @php $rmOn = request()->routeIs(...$rmT['patterns']); @endphp
        <a href="{{ route($rmT['route']) }}" @if ($rmOn) class="is-on" aria-current="page" @endif>{{ $rmT['label'] }}</a>
    @endforeach
</nav>

<style>
    html[data-ui="modern"] [data-rm-classic] { display: none !important; }
    html[data-ui="modern"] [data-remote-page] { gap: 18px; }
    html[data-ui="modern"] .mu-only.rm-seg { display: flex !important; width: max-content; max-width: 100%; margin: 0 auto 2px; padding: 4px; gap: 2px; border-radius: 999px; overflow-x: auto; scrollbar-width: none; font-family: var(--lg-font);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: rm-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .rm-seg a { flex: none; padding: 8px 20px; border-radius: 999px; font-size: 14px; font-weight: 600; letter-spacing: -.01em; color: var(--lg-text-2); text-decoration: none; transition: background .3s var(--lg-spring), color .2s ease, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .rm-seg a:hover { color: var(--lg-text); }
    html[data-ui="modern"] .rm-seg a:active { transform: scale(.96); }
    html[data-ui="modern"] .rm-seg a.is-on { background: #f5f5f7; color: var(--lg-on-light); box-shadow: 0 4px 14px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .rm-seg a:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    html[data-ui="modern"] .mu-only.rm-root { display: grid !important; gap: 18px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .rm-root :is(h2, h3, p, ul, ol) { margin: 0; }
    html[data-ui="modern"] .rm-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; animation: rm-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .rm-head h2 { font-size: clamp(1.9rem, 1.3rem + 1.8vw, 2.6rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.04; }
    html[data-ui="modern"] .rm-head p { margin-top: 6px; color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"] .rm-eyebrow { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .rm-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .rm-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .rm-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: var(--lg-control); font-size: 12px; font-weight: 600; color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .rm-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .rm-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .rm-chip[data-tone="warn"] i { background: var(--lg-warn); }
    html[data-ui="modern"] .rm-chip[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .rm-capsule { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; padding: 0 15px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13px/1 var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .rm-capsule:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .rm-capsule:active { transform: scale(.97); }
    html[data-ui="modern"] .rm-capsule[data-primary] { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .rm-capsule:focus-visible, html[data-ui="modern"] .rm-filter button:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .rm-filter { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 4px; border-radius: 999px; background: rgba(0, 0, 0, .22); }
    html[data-ui="modern"] .rm-filter button { padding: 6px 14px; border-radius: 999px; border: 0; background: transparent; color: var(--lg-text-2); font: 600 13px var(--lg-font); cursor: pointer; transition: background .25s var(--lg-spring), color .2s ease; }
    html[data-ui="modern"] .rm-filter button[aria-pressed="true"] { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .rm-empty { display: grid; justify-items: center; gap: 10px; padding: 36px 20px; text-align: center; }
    html[data-ui="modern"] .rm-empty h3 { font-size: 20px; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .rm-empty p { color: var(--lg-text-2); font-size: 14px; }

    {{-- Live calls --}}
    html[data-ui="modern"] .rm-cap { font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); padding: 0 6px; }
    html[data-ui="modern"] .rm-live { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; list-style: none; padding: 0; }
    html[data-ui="modern"] .rm-call { display: grid; gap: 10px; padding: 16px 18px; color: inherit; text-decoration: none; transition: transform .35s var(--lg-spring); animation: rm-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms); }
    html[data-ui="modern"] a.rm-call:hover { transform: translateY(-3px); }
    html[data-ui="modern"] a.rm-call:active { transform: scale(.97); }
    html[data-ui="modern"] a.rm-call:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"] .rm-call__top { display: flex; align-items: center; gap: 12px; min-width: 0; }
    html[data-ui="modern"] .rm-call strong { display: block; font-size: 16px; font-weight: 650; letter-spacing: -.015em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .rm-call small { display: block; color: var(--lg-text-2); font-size: 12.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .rm-glyph { position: relative; display: grid; place-items: center; flex: none; width: 44px; height: 44px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .rm-glyph[data-s="active"]::after { content: ""; position: absolute; inset: -5px; border-radius: 50%; border: 2px solid var(--lg-ok); animation: rm-ping 1.8s ease-out infinite; }
    html[data-ui="modern"] .rm-glyph[data-s="active"] { border-color: var(--lg-ok); }
    html[data-ui="modern"] .rm-glyph[data-s="wait"] { border-color: var(--lg-warn); }
    html[data-ui="modern"] .rm-glyph[data-s="bad"] { border-color: var(--lg-bad); }

    {{-- Call log --}}
    html[data-ui="modern"] .rm-day { display: grid; gap: 6px; }
    html[data-ui="modern"] .rm-log { list-style: none; padding: 0; overflow: hidden; }
    html[data-ui="modern"] .rm-log > li > a { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 13px 18px; color: inherit; text-decoration: none; transition: background .2s ease; }
    html[data-ui="modern"] .rm-log > li + li > a { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .rm-log > li > a:hover { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .rm-log > li > a:focus-visible { outline: 2px solid #fff; outline-offset: -3px; }
    html[data-ui="modern"] .rm-log > li { animation: rm-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 25ms); }
    html[data-ui="modern"] .rm-log strong { font-size: 15.5px; font-weight: 650; letter-spacing: -.01em; }
    html[data-ui="modern"] .rm-log .rm-sub { display: block; margin-top: 2px; font-size: 13px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .rm-side { display: grid; gap: 4px; justify-items: end; font-size: 12.5px; color: var(--lg-text-2); text-align: right; }

    {{-- Call screen (one session) --}}
    html[data-ui="modern"] .rm-screen { display: grid; justify-items: center; gap: 10px; padding: 30px 22px 24px; text-align: center; animation: rm-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .rm-screen .rm-glyph { width: 84px; height: 84px; margin-bottom: 4px; }
    html[data-ui="modern"] .rm-screen h2 { font-size: clamp(1.7rem, 1.2rem + 1.4vw, 2.3rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.06; }
    html[data-ui="modern"] .rm-screen p { color: var(--lg-text-2); font-size: 14.5px; max-width: 60ch; }
    html[data-ui="modern"] .rm-steps { list-style: none; padding: 6px 4px 0; width: min(780px, 100%); display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 0; text-align: center; }
    html[data-ui="modern"] .rm-steps li { position: relative; display: grid; justify-items: center; gap: 6px; padding-top: 4px; font-size: 12.5px; color: var(--lg-text-2); animation: rm-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms + .2s); }
    html[data-ui="modern"] .rm-steps li::before { content: ""; position: absolute; top: 17px; left: -50%; width: 100%; height: 2px; background: rgba(255, 255, 255, .18); z-index: 0; }
    html[data-ui="modern"] .rm-steps li:first-child::before { display: none; }
    html[data-ui="modern"] .rm-steps li[data-s="done"]::before, html[data-ui="modern"] .rm-steps li[data-s="current"]::before { background: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .rm-steps b { position: relative; z-index: 1; display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: rgba(40, 40, 46, .9); border: 1px solid var(--lg-border); font-size: 12px; color: var(--lg-text-2); }
    html[data-ui="modern"] .rm-steps li[data-s="done"] b { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .rm-steps li[data-s="current"] b { border-color: var(--lg-warn); color: var(--lg-warn); animation: rm-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"] .rm-steps li[data-s="bad"] b { border-color: var(--lg-bad); color: var(--lg-bad); }
    html[data-ui="modern"] .rm-steps strong { font-size: 13px; font-weight: 650; color: var(--lg-text); }
    html[data-ui="modern"] .rm-steps span { overflow-wrap: anywhere; }

    {{-- Pairing list (computer links) --}}
    html[data-ui="modern"] .rm-pairs { list-style: none; padding: 0; overflow: hidden; }
    html[data-ui="modern"] .rm-pairs > li { display: grid; grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 14px 18px; animation: rm-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms); }
    html[data-ui="modern"] .rm-pairs > li + li { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .rm-pairs .rm-end { min-width: 0; }
    html[data-ui="modern"] .rm-pairs .rm-end strong { display: block; font-size: 15px; font-weight: 650; overflow-wrap: anywhere; }
    html[data-ui="modern"] .rm-pairs .rm-end strong a { color: var(--lg-text); text-decoration: none; }
    html[data-ui="modern"] .rm-pairs .rm-end strong a:hover { text-decoration: underline; }
    html[data-ui="modern"] .rm-pairs .rm-end small { color: var(--lg-text-2); font-size: 12.5px; }
    html[data-ui="modern"] .rm-pairs .rm-wire { display: grid; justify-items: center; gap: 4px; color: var(--lg-text-3); font-size: 11.5px; min-width: 70px; }
    html[data-ui="modern"] .rm-pairs .rm-wire::before { content: ""; width: 100%; height: 2px; background: rgba(255, 255, 255, .3); order: 2; }
    html[data-ui="modern"] .rm-pairs li[data-s="confirmed"] .rm-wire::before { background: var(--lg-ok); }
    html[data-ui="modern"] .rm-pairs .rm-acts { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
    html[data-ui="modern"] .rm-pairs .rm-acts form { margin: 0; }

    {{-- Rules: the classic forms as grouped glass rows --}}
    html[data-ui="modern"] [data-remote-rules] [data-rule-row] { padding: 16px 4px; }
    html[data-ui="modern"] [data-remote-rules] > .ds-card__header { display: none; }

    @keyframes rm-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes rm-ping { 0% { opacity: .9; transform: scale(.92); } 100% { opacity: 0; transform: scale(1.35); } }
    @keyframes rm-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(251, 191, 36, .4); } 50% { box-shadow: 0 0 0 6px rgba(251, 191, 36, 0); } }
    @media (max-width: 720px) {
        html[data-ui="modern"] .rm-log > li > a { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .rm-side { grid-column: 1 / -1; justify-items: start; text-align: left; }
        html[data-ui="modern"] .rm-pairs > li { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .rm-pairs .rm-wire { display: none; }
        html[data-ui="modern"] .rm-pairs .rm-acts { justify-content: flex-start; }
        html[data-ui="modern"] .rm-steps { grid-template-columns: minmax(0, 1fr); text-align: left; gap: 10px; }
        html[data-ui="modern"] .rm-steps li { grid-template-columns: auto minmax(0, 1fr); justify-items: start; align-items: center; column-gap: 10px; }
        html[data-ui="modern"] .rm-steps li::before { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.rm-seg, .rm-head, .rm-call, .rm-log > li, .rm-screen, .rm-steps li, .rm-steps b, .rm-pairs > li, .rm-glyph::after) { animation: none !important; }
        html[data-ui="modern"] :is(.rm-seg a, .rm-capsule, .rm-call, .rm-filter button) { transition: none !important; }
    }
</style>
