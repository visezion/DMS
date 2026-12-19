{{--
    Modern view, Import from URL: a guided form. A large title with three steps (link, download and check, create) that follow the
    import's real state, and the page's own forms dressed as inset-grouped lists. Included at the top of
    admin/packages/import-url.blade.php, so it reads that view's data ($import, $status, $facts). The forms, routes, field names,
    the status polling and the confirmations are the classic page's.
--}}
@php
    $swiStep = $import === null ? 1 : (in_array($status, ['queued', 'downloading', 'failed'], true) ? 2 : 3);
    $swiFailed = $status === 'failed';
@endphp

<header class="mu-only swi-top" data-mu-desk="software-import">
    <a class="swi-back" href="{{ route('admin.packages') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to packages</span></a>
    <h2>Import from URL</h2>
    <p class="swi-sub"><span>Paste an installer's download link</span></p>
    <ol class="swi-steps" aria-label="{{ \App\Support\Admin\UiText::t('Steps') }}">
        <li class="{{ $swiStep > 1 ? 'is-done' : 'is-on' }}" @if ($swiStep === 1) aria-current="step" @endif><span class="swi-steps__n" aria-hidden="true">@if ($swiStep > 1)<x-icon name="check" :size="13" />@else 1 @endif</span><span>Download URL</span></li>
        <li class="{{ $swiStep > 2 ? 'is-done' : ($swiStep === 2 ? ($swiFailed ? 'is-bad' : 'is-on is-live') : '') }}" @if ($swiStep === 2) aria-current="step" @endif><span class="swi-steps__n" aria-hidden="true">@if ($swiStep > 2)<x-icon name="check" :size="13" />@elseif ($swiFailed)<x-icon name="x" :size="13" />@else 2 @endif</span><span>Download and check</span></li>
        <li class="{{ $swiStep === 3 ? 'is-on' : '' }}" @if ($swiStep === 3) aria-current="step" @endif><span class="swi-steps__n" aria-hidden="true">3</span><span>Create package</span></li>
    </ol>
</header>

<style>
    html[data-ui="modern"] .swi-page > .ds-page-header { display: none !important; }
    html[data-ui="modern"] .swi-page { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; max-width: 880px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .swi-page > :not([hidden]) { margin: 0 !important; }
    html[data-ui="modern"] .swi-page > * { animation: swi-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .swi-page > :nth-child(n+3) { animation-delay: .07s; }
    html[data-ui="modern"] .swi-page > :nth-child(n+4) { animation-delay: .14s; }
    @keyframes swi-rise { from { opacity: 0; transform: translateY(16px); } }

    html[data-ui="modern"] .mu-only.swi-top { display: grid !important; justify-items: start; gap: 6px; }
    html[data-ui="modern"] .swi-back { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px 6px 10px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swi-back:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .swi-back:active { transform: scale(.97); }
    html[data-ui="modern"] .swi-back:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .swi-top h2 { margin: 8px 0 0; font-size: clamp(2.4rem, 4vw, 3.6rem); font-weight: 800; letter-spacing: -.04em; line-height: 1; color: var(--lg-text); }
    html[data-ui="modern"] .swi-sub { margin: 0; font-size: 15px; color: var(--lg-text-2); }

    {{-- Three steps as a row of capsules joined by a line; the open one is the light lens, a failed one is red. --}}
    html[data-ui="modern"] .swi-steps { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 14px 0 0; padding: 0; list-style: none; }
    html[data-ui="modern"] .swi-steps li { position: relative; display: inline-flex; align-items: center; gap: 9px; padding: 5px 16px 5px 6px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text-3); background: var(--lg-control); transition: background .4s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .swi-steps li:not(:last-child)::after { content: ""; position: absolute; left: 100%; top: 50%; width: 8px; height: 1px; background: var(--lg-sep); }
    html[data-ui="modern"] .swi-steps__n { display: grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; font-size: 12px; font-weight: 800; color: var(--lg-text-2); background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .swi-steps li.is-on { color: var(--lg-on-light); background: var(--lg-control-on); }
    html[data-ui="modern"] .swi-steps li.is-on .swi-steps__n { color: var(--lg-control-on); background: var(--lg-on-light); }
    html[data-ui="modern"] .swi-steps li.is-live .swi-steps__n { animation: swi-pulse 1.6s ease-out infinite; }
    @keyframes swi-pulse { 0% { box-shadow: 0 0 0 0 rgba(11, 11, 15, .5); } 100% { box-shadow: 0 0 0 9px rgba(11, 11, 15, 0); } }
    html[data-ui="modern"] .swi-steps li.is-done { color: var(--lg-text); }
    html[data-ui="modern"] .swi-steps li.is-done .swi-steps__n { color: var(--lg-on-light); background: var(--lg-ok); }
    html[data-ui="modern"] .swi-steps li.is-bad { color: var(--lg-bad); background: rgba(251, 113, 133, .14); }
    html[data-ui="modern"] .swi-steps li.is-bad .swi-steps__n { color: var(--lg-on-light); background: var(--lg-bad); }

    {{-- Colors the page sets with utility classes, as the glass palette. --}}
    html[data-ui="modern"] .swi-page :is(.text-slate-900, .text-slate-800, .text-slate-700) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .swi-page :is(.text-slate-600, .text-slate-500) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swi-page .text-red-700 { color: var(--lg-bad) !important; }

    {{-- Alerts. --}}
    html[data-ui="modern"] .swi-page > p.rounded { display: flex; align-items: center; gap: 10px; padding: 12px 18px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-md) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); color: var(--lg-text) !important; }
    html[data-ui="modern"] .swi-page > p.rounded::before { content: ""; flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); }
    html[data-ui="modern"] .swi-page > p.border-red-300::before { background: var(--lg-bad); }

    {{-- Sheets: the link form, the check card and the create form. --}}
    html[data-ui="modern"] .swi-page > :is(form, section).rounded-2xl { position: relative; isolation: isolate; padding: 24px 26px !important; border: 1px solid var(--lg-border) !important; border-radius: var(--lg-r-xl) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swi-page > :is(form, section).rounded-2xl::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .swi-page h3 { font-size: 1.4rem; font-weight: 750; letter-spacing: -.025em; color: var(--lg-text) !important; }
    html[data-ui="modern"] .swi-page label.uppercase, html[data-ui="modern"] .swi-page label.text-xs { font-size: 11.5px; font-weight: 600; letter-spacing: .07em; color: var(--lg-text-3) !important; }

    {{-- The link: a large pill field with its button. --}}
    html[data-ui="modern"] .swi-page [data-import-start] #imp-url { height: 54px; margin-top: 8px; padding: 0 22px !important; font-size: 15.5px !important; border-radius: 99px !important; }
    html[data-ui="modern"] .swi-page [data-import-start] > p:first-of-type { font-size: 14.5px; line-height: 1.55; }
    html[data-ui="modern"] .swi-page [data-import-start] button { margin-top: 16px; }

    {{-- The create form: an inset-grouped list, one row per field. --}}
    html[data-ui="modern"] .swi-page .swi-group { display: grid; grid-template-columns: minmax(0, 1fr); gap: 0 !important; margin-top: 14px; border-radius: var(--lg-r-md); overflow: hidden; background: rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .swi-page .swi-group > div { display: grid; grid-template-columns: minmax(150px, 220px) minmax(0, 1fr); align-items: center; gap: 4px 16px; padding: 8px 16px; grid-column: auto !important; }
    html[data-ui="modern"] .swi-page .swi-group > div + div { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .swi-page .swi-group > div > p { grid-column: 2; margin: 0 0 6px !important; }
    html[data-ui="modern"] .swi-page .swi-group label { margin: 0; }
    html[data-ui="modern"] .swi-page .swi-group :is(input, select) { margin: 0 !important; height: 40px; }
    html[data-ui="modern"] .swi-page .swi-group :is(input, select) { border-radius: 12px !important; background: rgba(255, 255, 255, .06) !important; }

    {{-- Fields (all of them). --}}
    html[data-ui="modern"] .swi-page :is(input, select) { border: 1px solid var(--lg-border) !important; border-radius: 14px; background: rgba(0, 0, 0, .26) !important; color: var(--lg-text) !important; padding: 8px 14px !important; transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .swi-page :is(input, select)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .swi-page :is(input, select):focus { outline: 0; border-color: rgba(255, 255, 255, .6) !important; background: rgba(0, 0, 0, .34) !important; }
    html[data-ui="modern"] .swi-page select option { color: #111; }
    html[data-ui="modern"] .swi-page code { padding: 1px 7px; border-radius: 8px; color: var(--lg-text); background: rgba(0, 0, 0, .28); }

    {{-- Buttons. --}}
    html[data-ui="modern"] .swi-page button { font: inherit; cursor: pointer; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .swi-page button:active { transform: scale(.97); }
    html[data-ui="modern"] .swi-page :is(button, a):focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] body.admin-layout-shell .swi-page button.bg-ink { border: 0 !important; border-radius: 99px !important; background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; font-weight: 650; padding: 11px 26px; }
    html[data-ui="modern"] body.admin-layout-shell .swi-page button.bg-ink:hover { background: #fff !important; }
    html[data-ui="modern"] body.admin-layout-shell .swi-page button.bg-white, html[data-ui="modern"] body.admin-layout-shell .swi-page a.bg-white { border: 0 !important; border-radius: 99px !important; background: var(--lg-control) !important; color: var(--lg-text) !important; font-weight: 600; padding: 10px 22px; text-decoration: none; }
    html[data-ui="modern"] body.admin-layout-shell .swi-page button.bg-white:hover, html[data-ui="modern"] body.admin-layout-shell .swi-page a.bg-white:hover { background: rgba(255, 255, 255, .24) !important; }
    html[data-ui="modern"] .swi-page > form:not(.rounded-2xl) { justify-self: start; }

    {{-- Download in progress: a shimmer bar; failed: red; checked: the file card. --}}
    html[data-ui="modern"] .swi-page [data-import-status="queued"], html[data-ui="modern"] .swi-page [data-import-status="downloading"] { overflow: hidden; }
    html[data-ui="modern"] .swi-page [data-import-status="queued"]::after, html[data-ui="modern"] .swi-page [data-import-status="downloading"]::after { content: ""; display: block; height: 6px; margin-top: 18px; border-radius: 99px; background: linear-gradient(90deg, var(--lg-control) 0 30%, rgba(255, 255, 255, .7) 50%, var(--lg-control) 70% 100%) 0 0 / 300% 100%; animation: swi-shimmer 1.6s linear infinite; }
    @keyframes swi-shimmer { to { background-position: -300% 0; } }
    html[data-ui="modern"] .swi-page [data-import-status] > p.font-semibold { font-size: 1.25rem; font-weight: 750; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] .swi-page [data-import-status] { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .swi-page [data-import-status="failed"] { border-color: rgba(251, 113, 133, .4) !important; }
    html[data-ui="modern"] .swi-page [data-import-status="failed"] > p.font-semibold { color: var(--lg-bad); }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] > p.font-semibold { display: flex; align-items: center; gap: 10px; color: var(--lg-ok); }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] > p.font-semibold::before { content: ""; width: 10px; height: 10px; border-radius: 50%; background: var(--lg-ok); }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dl { margin-top: 14px; padding: 6px 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); font-size: 13.5px !important; gap: 0 !important; }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dl > div { padding: 10px 0; }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dl { grid-template-columns: minmax(0, 1fr) !important; }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dl > div + div { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dt { color: var(--lg-text-3); font-weight: 600 !important; }
    html[data-ui="modern"] .swi-page [data-import-status="ready"] dd { color: var(--lg-text); }

    @media (max-width: 760px) {
        html[data-ui="modern"] .swi-page > :is(form, section).rounded-2xl { padding: 16px !important; }
        html[data-ui="modern"] .swi-page .swi-group > div { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .swi-page .swi-group > div > p { grid-column: 1; }
        html[data-ui="modern"] .swi-steps li:not(:last-child)::after { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .swi-page, html[data-ui="modern"] .swi-page *, html[data-ui="modern"] .swi-page *::after, html[data-ui="modern"] .swi-steps * { animation: none !important; transition: none !important; }
    }
</style>
