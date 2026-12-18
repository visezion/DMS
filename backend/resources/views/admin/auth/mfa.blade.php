<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    $brandData = \App\Support\Branding::get();
    $brandName = $brandData['name'];
    $brandTagline = $brandData['tagline'];
    $brandLogo = $brandData['logo_url'];
    $brandPrimary = $brandData['primary'];
@endphp
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{{ \App\Support\Branding::title('Verify sign-in') }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.branding-head')
    @include('admin.auth.partials.glass')
</head>
<body class="ag admin-auth-mfa">
    <div class="ag-wall" aria-hidden="true"><div class="ag-wall__picture"></div></div>

    <main class="ag-stage">
        @include('admin.auth.partials.glass-clock')

        <section class="ag-panel" aria-labelledby="mfa-title">
            <div class="ag-head ag-in" style="--i: 0">
                <div class="ag-brand">
                    @if($brandLogo !== '')
                        <img src="{{ $brandLogo }}" alt="{{ $brandName }}" class="ag-logo-img">
                    @else
                        <span class="ag-logo" aria-label="Brand logo" role="img">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 3 5 6v6c0 4.5 3 7.7 7 9 4-1.3 7-4.5 7-9V6l-7-3Z"/>
                                <path d="m9 12 2 2 4-4"/>
                            </svg>
                        </span>
                    @endif
                    <div>
                        <h1 id="mfa-title" class="ag-eyebrow">Multi-Factor Authentication</h1>
                    </div>
                </div>
                <x-theme-select
                    id="mfa-theme-select"
                    wrapper-class="items-end gap-1.5 text-right"
                    label-class="text-[10px] uppercase tracking-[0.18em]"
                    select-class="text-xs"
                />
            </div>
            @if($brandTagline !== '')
                <p class="ag-sub ag-in" style="--i: 1">{{ $brandTagline }}</p>
            @endif
            <div class="ag-mfa-info ag-in" style="--i: 1">
                <span><x-icon name="shield-check" :size="20" /></span>
                <p>Enter the 6-digit code from your authenticator app (or a recovery code) for <span class="font-semibold" translate="no" style="font-weight: 650">{{ $email }}</span>.</p>
            </div>

            @if($errors->any())
                <div id="mfa-error" class="ag-alert ag-alert--error" role="alert" aria-live="assertive" data-auth-error><x-icon name="circle-x" :size="16" /><span>{{ $errors->first() }}</span></div>
            @endif

            <form id="mfa-form" class="ag-form" method="POST" action="{{ route('admin.login.mfa.verify') }}" autocomplete="off">
                @csrf
                <div class="ag-in" style="--i: 2">
                    <label class="ag-label" for="mfa-code">Authentication Code</label>
                    <div class="ag-wrap">
                        <input id="mfa-code" name="code" inputmode="text" autocomplete="one-time-code" maxlength="16" required aria-invalid="{{ $errors->any() ? 'true' : 'false' }}" @if($errors->any()) aria-describedby="mfa-error" @endif class="ag-input ag-input--code" />
                    </div>
                </div>
                <div class="ag-in" style="--i: 3">
                    <button id="mfa-submit" type="submit" class="ag-btn ag-btn--main">Verify</button>
                </div>
            </form>

            @if(($hasPasskey ?? false) === true)
                @include('admin.directory.partials.webauthn-login')
            @endif

            <form class="ag-in" style="margin-top: .8em; --i: 5" method="POST" action="{{ route('admin.login.mfa.cancel') }}">
                @csrf
                <button type="submit" class="ag-btn ag-btn--ghost">Cancel</button>
            </form>
        </section>
    </main>

    <script>
        (function () {
            const codeInput = document.getElementById('mfa-code');
            const form = document.getElementById('mfa-form');
            const submit = document.getElementById('mfa-submit');
            if (codeInput) {
                codeInput.addEventListener('input', function () {
                    this.value = this.value.replace(/[^0-9A-Za-z-]/g, '').slice(0, 16); // 6-digit code or a recovery code like abcde-fghij
                });
                setTimeout(() => codeInput.focus(), 120);
            }
            if (form && submit) {
                form.addEventListener('submit', function () {
                    submit.disabled = true;
                    submit.classList.add('opacity-70', 'cursor-not-allowed');
                    submit.textContent = 'Verifying...';
                });
            }
        })();
    </script>
</body>
</html>
