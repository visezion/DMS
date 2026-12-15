<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ \App\Support\Branding::title('Request help') }}</title>
    @include('partials.branding-head')
    <style>
        :root { color-scheme: light dark; --bg: #f1f5f9; --card: #fff; --text: #0f172a; --muted: #475569; --line: #cbd5e1; --field: #fff; --ok-bg: #ecfdf5; --ok-bd: #6ee7b7; --ok-fg: #065f46; --err-bg: #fef2f2; --err-bd: #fca5a5; --err-fg: #991b1b; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0f172a; --card: #1e293b; --text: #f1f5f9; --muted: #cbd5e1; --line: #475569; --field: #0f172a; --ok-bg: #064e3b; --ok-bd: #059669; --ok-fg: #d1fae5; --err-bg: #450a0a; --err-bd: #b91c1c; --err-fg: #fecaca; } }
        * { box-sizing: border-box; }
        body { font-family: system-ui, Arial, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 24px 16px; min-height: 100vh; }
        main { max-width: 560px; margin: 0 auto; background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 28px; box-shadow: 0 1px 2px rgba(0,0,0,.06), 0 8px 24px rgba(0,0,0,.06); }
        h1 { font-size: 1.5rem; margin: 12px 0 4px; }
        .lead { color: var(--muted); margin: 0 0 8px; }
        label { display: block; font-size: 14px; font-weight: 600; margin-top: 16px; }
        input, textarea { width: 100%; padding: 10px; border: 1px solid var(--line); border-radius: 8px; font: inherit; font-weight: 400; margin-top: 6px; background: var(--field); color: var(--text); }
        input:focus, textarea:focus { outline: 2px solid var(--brand-primary-strong, #0f4c81); outline-offset: 1px; }
        button { margin-top: 20px; padding: 11px 20px; border: 0; border-radius: 8px; background: var(--brand-primary-strong, #0f4c81); color: var(--brand-primary-on-strong, #fff); font: inherit; font-weight: 600; cursor: pointer; width: 100%; }
        .ok { background: var(--ok-bg); border: 1px solid var(--ok-bd); color: var(--ok-fg); padding: 14px; border-radius: 10px; display: flex; gap: 10px; align-items: flex-start; }
        .err { background: var(--err-bg); border: 1px solid var(--err-bd); color: var(--err-fg); font-size: 14px; padding: 10px 12px; border-radius: 8px; margin: 12px 0 0; display: flex; gap: 8px; align-items: flex-start; }
        .note { display: flex; gap: 8px; align-items: center; color: var(--muted); font-size: 13px; margin-top: 16px; }
        .trap { position: absolute; left: -10000px; top: auto; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); opacity: 0; pointer-events: none; }
    </style>
</head>
<body>
<main>
    @include('partials.brand-mark')
    <h1>Request help</h1>
    @if ($done)
        <p class="ok" data-received role="status"><x-icon name="circle-check" :size="20" /><span>Thank you. Your request was received and the help desk will contact you at the e-mail address you gave.</span></p>
    @else
        <p class="lead">Describe the problem or what you need. Do not include passwords.</p>
    @endif
    @unless ($done)
    <form method="post" action="{{ route('helpdesk.request.submit', ['token' => $token]) }}" data-request-form>
        @csrf
        <input type="hidden" name="stamp" value="{{ $stamp }}">
        <label>Your name<input name="name" required maxlength="190" value="{{ old('name') }}" autocomplete="name"></label>
        <label>Your e-mail address<input type="email" name="email" required maxlength="255" value="{{ old('email') }}" autocomplete="email"></label>
        <label>Subject<input name="subject" required maxlength="255" value="{{ old('subject') }}"></label>
        <label>What is the problem?<textarea name="description" rows="6" required maxlength="5000">{{ old('description') }}</textarea></label>
        <div class="trap" aria-hidden="true"><label>Leave this empty<input name="website" tabindex="-1" autocomplete="off"></label></div>
        @foreach ($errors->all() as $message)<p class="err" role="alert"><x-icon name="circle-x" :size="16" /><span>{{ $message }}</span></p>@endforeach
        <button type="submit">Send request</button>
        <p class="note"><x-icon name="lock" :size="14" /><span>Your details are only used to answer your request.</span></p>
    </form>
    @endunless
</main>
</body>
</html>
