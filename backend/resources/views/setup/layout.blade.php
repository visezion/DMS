<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ \App\Support\Branding::title('Setup') }}</title>
    @include('partials.branding-head')
    <style>
        :root { color-scheme: light dark; --bg:#f1f5f9; --card:#fff; --ink:#0f172a; --muted:#475569; --line:#cbd5e1; --soft:#f8fafc; --brand:var(--brand-primary-strong,#0369a1); --on-brand:var(--brand-primary-on-strong,#fff); --bad:#b91c1c; --ok:#047857; }
        @media (prefers-color-scheme: dark) { :root { --bg:#0f172a; --card:#1e293b; --ink:#f1f5f9; --muted:#94a3b8; --line:#475569; --soft:#172033; --brand:var(--brand-primary-on-dark,#38bdf8); --on-brand:var(--brand-primary-on-on-dark,#0b1220); --bad:#fca5a5; --ok:#6ee7b7; } }
        * { box-sizing: border-box; }
        body { margin:0; font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif; background:var(--bg); color:var(--ink); }
        main { max-width:680px; margin:0 auto; padding:24px 16px 64px; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:24px; box-shadow:0 1px 2px rgba(15,23,42,.05), 0 10px 24px -14px rgba(15,23,42,.25); }
        h1 { font-size:1.45rem; margin:0 0 4px; } h2 { font-size:1.15rem; margin:0 0 8px; display:flex; align-items:center; gap:10px; }
        h2 .ico { display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border-radius:10px; flex:none; color:var(--brand); background:color-mix(in srgb, var(--brand) 14%, transparent); }
        p, li { color:var(--muted); } label { display:block; font-weight:600; margin:14px 0 4px; }
        input[type=text], input[type=email], input[type=password], select, textarea { width:100%; padding:9px 10px; border:1px solid var(--line); border-radius:8px; background:transparent; color:var(--ink); font:inherit; }
        input:focus-visible, select:focus-visible, textarea:focus-visible, button:focus-visible, a:focus-visible { outline:2px solid var(--brand); outline-offset:2px; }
        textarea { min-height:90px; font-family:ui-monospace,Consolas,monospace; font-size:13px; }
        button { margin-top:18px; padding:10px 20px; border:0; border-radius:8px; background:var(--brand); color:var(--on-brand); font:inherit; font-weight:600; cursor:pointer; }
        button.secondary { background:transparent; color:var(--brand); border:1px solid var(--brand); }
        .head { display:flex; align-items:center; gap:12px; margin:0 0 6px; }
        .progress { height:6px; border-radius:999px; background:var(--line); overflow:hidden; margin:14px 0 12px; } .progress > span { display:block; height:100%; background:var(--brand); border-radius:999px; }
        .steps { display:flex; gap:6px; flex-wrap:wrap; margin:0 0 16px; padding:0; list-style:none; }
        .steps li { display:inline-flex; align-items:center; gap:6px; font-size:12px; padding:3px 10px 3px 4px; border-radius:999px; border:1px solid var(--line); }
        .steps li .n { display:inline-flex; align-items:center; justify-content:center; width:20px; height:20px; border-radius:999px; background:var(--soft); border:1px solid var(--line); font-size:11px; font-weight:700; }
        .steps li.now { background:var(--brand); color:var(--on-brand); border-color:var(--brand); } .steps li.now .n { background:transparent; border-color:currentColor; }
        .steps li.done { color:var(--ok); } .steps li.done .n { background:var(--ok); border-color:var(--ok); color:var(--card); }
        .err { color:var(--bad); font-weight:600; border:1px solid var(--bad); border-radius:10px; padding:10px 12px; margin:0 0 14px; } .mono { font-family:ui-monospace,Consolas,monospace; word-break:break-all; font-size:13px; }
        .note { border-left:4px solid var(--brand); background:var(--soft); border-radius:0 8px 8px 0; padding:8px 12px; margin:12px 0; }
        .choice { border:1px solid var(--line); border-radius:12px; padding:12px 14px; margin:10px 0; background:var(--soft); }
        .choice:has(input[type=radio]:checked) { border-color:var(--brand); box-shadow:0 0 0 1px var(--brand); background:color-mix(in srgb, var(--brand) 7%, var(--card)); }
        .choice label { margin:0; display:flex; gap:8px; align-items:flex-start; font-weight:600; } .choice p { margin:4px 0 0 26px; font-size:13px; }
        @media (max-width:520px) { .card { padding:16px; } .choice p { margin-left:0; } }
    </style>
</head>
<body>
<main>
    @include('partials.brand-mark')
    <h1>{{ \App\Support\Branding::get()['name'] }} first-run setup</h1>
    <p>This page only exists until setup is finished.</p>
    @isset($steps)
        @php
            $stepCount = max(1, count($steps));
            $stepIndex = (int) array_search($step, $steps, true);
            $stepPercent = (int) round((($stepIndex + 1) / $stepCount) * 100);
        @endphp
        <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $stepPercent }}" aria-label="Setup progress"><span style="width: {{ $stepPercent }}%"></span></div>
        <ol class="steps">
            @foreach ($steps as $s)
                @php $isDone = ! ($s === $step) && ($progress[$s] ?? false); @endphp
                <li class="{{ $s === $step ? 'now' : ($isDone ? 'done' : '') }}"@if ($s === $step) aria-current="step"@endif><span class="n" aria-hidden="true">@if ($isDone)<x-icon name="check" :size="12" />@else<span translate="no">{{ $loop->iteration }}</span>@endif</span><span>{{ ucfirst($s === 'urls' ? 'Server address' : ($s === 'pki' ? 'Certificates' : $s)) }}</span></li>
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
