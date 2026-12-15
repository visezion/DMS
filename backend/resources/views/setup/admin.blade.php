@extends('setup.layout')
@section('content')
    <h2><span class="ico"><x-icon name="user-cog" :size="18" /></span>2. First administrator</h2>
    @if ($recoveryCodes)
        <p class="note"><strong>MFA is on.</strong> Save these recovery codes now. Each works once if you lose your phone. They are not shown again.</p>
        <p class="mono">@foreach ($recoveryCodes as $code){{ $code }}<br>@endforeach</p>
        <form method="GET" action="{{ route('setup.step', ['step' => 'urls']) }}"><button type="submit">I saved them, continue</button></form>
    @elseif ($mfa)
        <p>Account <strong>{{ $admin->email }}</strong> created. Multi-factor authentication is mandatory: scan this QR code with an authenticator app (Microsoft Authenticator, Google Authenticator, Aegis, 1Password, ...) and type the 6-digit code it shows.</p>
        <div class="qr" style="margin:.8rem 0;padding:.5rem;background:#fff;display:inline-block;border:1px solid #d6dbe1;border-radius:.5rem">{!! \App\Support\QrCode::svg($mfa['uri']) !!}</div>
        <p>Cannot scan it? Type this key in the app instead: <span class="mono">{{ $mfa['secret'] }}</span></p>
        <p>Or open this link on the phone: <span class="mono">{{ $mfa['uri'] }}</span></p>
        <form method="POST" action="{{ route('setup.admin.mfa') }}" autocomplete="off">
            @csrf
            <label for="code">6-digit code</label>
            <input id="code" type="text" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" required autofocus>
            <button type="submit">Confirm and enable MFA</button>
        </form>
        <form method="POST" action="{{ route('setup.admin.mfa-reset') }}">@csrf<button class="secondary" type="submit">Generate a new key</button></form>
    @elseif ($admin)
        <p>The administrator <strong>{{ $admin->email }}</strong> exists and MFA is enabled.</p>
        <form method="GET" action="{{ route('setup.step', ['step' => 'urls']) }}"><button type="submit">Continue</button></form>
    @else
        <p>Choose a strong password (at least {{ \App\Services\Setup\InitialSetupService::MIN_PASSWORD_LENGTH }} characters; a passphrase works well). There is no default account.</p>
        <form method="POST" action="{{ route('setup.admin.save') }}" autocomplete="off">
            @csrf
            <label for="aname">Name</label>
            <input id="aname" type="text" name="name" required maxlength="120" value="{{ old('name') }}">
            <label for="email">E-mail (used to sign in)</label>
            <input id="email" type="email" name="email" required maxlength="190" value="{{ old('email') }}">
            <label for="password">Password</label>
            <input id="password" type="password" name="password" required minlength="{{ \App\Services\Setup\InitialSetupService::MIN_PASSWORD_LENGTH }}" autocomplete="new-password">
            <label for="password_confirmation">Repeat password</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
            <button type="submit">Create administrator</button>
        </form>
    @endif
@endsection
