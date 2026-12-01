<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ \App\Support\Branding::title('Setup') }}</title>
    @include('partials.branding-head')
    <style>
        :root { color-scheme: light dark; --bg:#f1f5f9; --card:#fff; --ink:#0f172a; --muted:#475569; --line:#cbd5e1; --brand:var(--brand-primary-strong,#0369a1); --on-brand:var(--brand-primary-on-strong,#fff); --bad:#b91c1c; --ok:#047857; }
        @media (prefers-color-scheme: dark) { :root { --bg:#0f172a; --card:#1e293b; --ink:#f1f5f9; --muted:#94a3b8; --line:#475569; --brand:var(--brand-primary-on-dark,#38bdf8); --on-brand:var(--brand-primary-on-on-dark,#0b1220); --bad:#fca5a5; --ok:#6ee7b7; } }
        * { box-sizing: border-box; }
        body { margin:0; font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif; background:var(--bg); color:var(--ink); }
        main { max-width:640px; margin:0 auto; padding:24px 16px 64px; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:20px; }
        h1 { font-size:1.35rem; margin:0 0 4px; } h2 { font-size:1.1rem; margin:0 0 8px; }
        p, li { color:var(--muted); } label { display:block; font-weight:600; margin:14px 0 4px; }
        input[type=text], input[type=email], input[type=password], select, textarea { width:100%; padding:9px 10px; border:1px solid var(--line); border-radius:8px; background:transparent; color:var(--ink); font:inherit; }
        textarea { min-height:90px; font-family:ui-monospace,Consolas,monospace; font-size:13px; }
        button { margin-top:18px; padding:10px 18px; border:0; border-radius:8px; background:var(--brand); color:var(--on-brand); font:inherit; font-weight:600; cursor:pointer; }
        button.secondary { background:transparent; color:var(--brand); border:1px solid var(--brand); }
        .steps { display:flex; gap:6px; flex-wrap:wrap; margin:0 0 16px; padding:0; list-style:none; }
        .steps li { font-size:12px; padding:3px 10px; border-radius:999px; border:1px solid var(--line); }
        .steps li.now { background:var(--brand); color:var(--on-brand); border-color:var(--brand); } .steps li.done { color:var(--ok); }
        .err { color:var(--bad); font-weight:600; } .mono { font-family:ui-monospace,Consolas,monospace; word-break:break-all; font-size:13px; }
        .note { border-left:4px solid var(--brand); padding:6px 12px; margin:12px 0; } .choice { border:1px solid var(--line); border-radius:10px; padding:10px 12px; margin:10px 0; }
        .choice label { margin:0; display:flex; gap:8px; align-items:flex-start; font-weight:600; } .choice p { margin:4px 0 0 26px; font-size:13px; }
    </style>
</head>
<body>
<main>
    @include('partials.brand-mark')
    <h1>{{ \App\Support\Branding::get()['name'] }} first-run setup</h1>
    <p>This page only exists until setup is finished.</p>
    @isset($steps)
        <ol class="steps">
            @foreach ($steps as $s)
                <li class="{{ $s === $step ? 'now' : (($progress[$s] ?? false) ? 'done' : '') }}">{{ ucfirst($s === 'urls' ? 'Server address' : ($s === 'pki' ? 'Certificates' : $s)) }}</li>
            @endforeach
        </ol>
    @endisset
    <div class="card">
        @if ($errors->any())<p class="err" role="alert">{{ $errors->first() }}</p>@endif
        @yield('content')
    </div>
</main>
</body>
</html>
