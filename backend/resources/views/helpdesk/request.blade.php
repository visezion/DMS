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
        body { font-family: system-ui, Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
        main { max-width: 560px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 24px; }
        label { display: block; font-size: 14px; margin-top: 12px; }
        input, textarea { width: 100%; box-sizing: border-box; padding: 8px; border: 1px solid #94a3b8; border-radius: 6px; font: inherit; margin-top: 4px; }
        button { margin-top: 16px; padding: 10px 18px; border: 0; border-radius: 6px; background: var(--brand-primary-strong, #0f4c81); color: var(--brand-primary-on-strong, #fff); font: inherit; cursor: pointer; }
        .ok { background: #ecfdf5; border: 1px solid #6ee7b7; padding: 12px; border-radius: 8px; }
        .err { color: #b91c1c; font-size: 13px; }
        .trap { position: absolute; left: -10000px; top: auto; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); opacity: 0; pointer-events: none; }
    </style>
</head>
<body>
<main>
    @include('partials.brand-mark')
    <h1>Request help</h1>
    @if ($done)
        <p class="ok" data-received>Thank you. Your request was received and the help desk will contact you at the e-mail address you gave.</p>
    @else
        <p>Describe the problem or what you need. Do not include passwords.</p>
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
        @foreach ($errors->all() as $message)<p class="err">{{ $message }}</p>@endforeach
        <button type="submit">Send request</button>
    </form>
    @endunless
</main>
</body>
</html>
