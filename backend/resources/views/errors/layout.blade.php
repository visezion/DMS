<!doctype html>
@php
    // An address no route matches never reaches the locale middleware: take the language from its cookie.
    $errorLocale = app()->getLocale();
    $cookieLocale = (string) request()->cookies->get(\App\Http\Middleware\SetPreferredLocale::COOKIE, '');
    if (request()->route() === null && $cookieLocale !== '' && \App\Support\LocaleManager::isSupported($cookieLocale)) {
        $errorLocale = \App\Support\LocaleManager::normalize($cookieLocale);
    }
@endphp
<html lang="{{ str_replace('_', '-', $errorLocale) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ \App\Support\Branding::title($code.' '.$heading) }}</title>
    {{-- Self-contained on purpose: no Vite, no session, no database requirement (Branding falls back to defaults when the database is down). --}}
    @include('partials.branding-head')
    @include('partials.theme-init')
    <style>
        :root { color-scheme: light dark; --bg:#f4f6f9; --card:#fff; --ink:#0f172a; --muted:#475569; --line:#dfe5ee; }
        /* The theme chosen in the dashboard (localStorage dms-theme-preference) wins; without it the system setting decides. */
        @media (prefers-color-scheme: dark) { html:not([data-theme]) { --bg:#0b1220; --card:#111c2d; --ink:#e2eaf4; --muted:#b3c0d2; --line:#2a3a52; } }
        html[data-theme="dark"] { --bg:#0b1220; --card:#111c2d; --ink:#e2eaf4; --muted:#b3c0d2; --line:#2a3a52; }
        html[data-theme="light"] { --bg:#f4f6f9; --card:#fff; --ink:#0f172a; --muted:#475569; --line:#dfe5ee; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:16px; font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif; background:var(--bg); color:var(--ink); }
        main { width:100%; max-width:30rem; background:var(--card); border:1px solid var(--line); border-radius:var(--brand-radius-lg,12px); padding:28px 24px; }
        .badge { display:flex; align-items:center; justify-content:center; width:56px; height:56px; margin:20px 0 0; border-radius:16px; background:color-mix(in srgb, var(--brand-primary-strong,#0369a1) 12%, transparent); color:var(--brand-primary-strong,#0369a1); box-shadow:inset 0 0 0 1px color-mix(in srgb, var(--brand-primary-strong,#0369a1) 25%, transparent); }
        html[data-theme="dark"] .badge, html[data-theme="dark"] .code { color:var(--brand-primary-on-dark,#38bdf8); }
        @media (prefers-color-scheme: dark) { html:not([data-theme]) .badge, html:not([data-theme]) .code { color:var(--brand-primary-on-dark,#38bdf8); } }
        .code { margin:14px 0 0; font-size:.8rem; font-weight:700; letter-spacing:.08em; color:var(--brand-primary-strong,#0369a1); }
        h1 { font-size:1.4rem; margin:4px 0 8px; }
        .actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:8px; }
        a.btn.ghost { background:transparent; color:var(--ink); border:1px solid var(--line); }
        p { color:var(--muted); margin:0 0 12px; }
        a.btn { display:inline-block; margin-top:8px; padding:10px 18px; border-radius:8px; background:var(--brand-primary-strong,#0369a1); color:var(--brand-primary-on-strong,#fff); font-weight:600; text-decoration:none; }
        a.btn:focus-visible { outline:2px solid var(--brand-primary-strong,#0369a1); outline-offset:2px; }
    </style>
</head>
<body>
<main>
    @include('partials.brand-mark')
    @php $errorIcon = ['403' => 'lock-keyhole', '404' => 'search', '409' => 'triangle-alert', '419' => 'clock', '429' => 'clock', '500' => 'siren', '503' => 'wrench'][(string) $code] ?? 'info'; @endphp
    <span class="badge"><x-icon :name="$errorIcon" :size="28" /></span>
    <p class="code" data-error-code>{{ $code }}</p>
    <h1>{{ $heading }}</h1>
    <p>{{ $message }}</p>
    @isset($detail)
        @if(trim((string) $detail) !== '')<p data-error-detail>{{ $detail }}</p>@endif
    @endisset
    <div class="actions">
        <a class="btn" href="{{ url('/') }}">Go to the start page</a>
        <a class="btn ghost" href="{{ url('/') }}" onclick="if (window.history.length !== 1) { window.history.back(); return false; }">Go back</a>
    </div>
</main>
</body>
</html>
