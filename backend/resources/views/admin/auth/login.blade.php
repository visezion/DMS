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
    <title>{{ \App\Support\Branding::title('Sign in') }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.branding-head')
    @include('admin.auth.partials.glass')
</head>
<body class="ag admin-auth-login">
    <div class="ag-wall" aria-hidden="true"></div>

    <main class="ag-stage">
        @include('admin.auth.partials.glass-clock')

        <section class="ag-panel" aria-labelledby="login-title">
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
                        <p class="ag-eyebrow">Admin Login</p>
                        <h1 id="login-title" class="ag-title">{{ $brandName }}</h1>
                    </div>
                </div>
                <x-theme-select
                    id="login-theme-select"
                    wrapper-class="items-end gap-1.5 text-right"
                    label-class="text-[10px] uppercase tracking-[0.18em]"
                    select-class="text-xs"
                />
            </div>
            @if($brandTagline !== '')
                <p class="ag-sub ag-in" style="--i: 1">{{ $brandTagline }}</p>
            @endif


            @if(session('status'))
                <div class="ag-alert ag-alert--ok" role="status" data-login-status><x-icon name="circle-check" :size="16" /><span>{{ session('status') }}</span></div>
            @endif
            @if($errors->any())
                <div id="login-error" class="ag-alert ag-alert--error" role="alert" aria-live="assertive" data-login-error><x-icon name="circle-x" :size="16" /><span>{{ $errors->first() }}</span></div>
            @endif

            <form id="login-form" class="ag-form" method="POST" action="{{ route('admin.login.submit') }}" autocomplete="off">
                @csrf
                @php
                    $puzzleRequired = (bool) (session('puzzle_required') ?? ($puzzleRequired ?? false));
                    $puzzleQuestion = (string) (session('puzzle_question') ?? ($puzzleQuestion ?? ''));
                    $captchaImage = (string) (session('captcha_image') ?? ($captchaImage ?? ''));
                    $loginInvalid = $errors->any() ? 'true' : 'false';
                @endphp
                <div class="ag-in" style="--i: 2">
                    <label class="ag-label" for="login-email">Email</label>
                    <div class="ag-wrap">
                        <span class="ag-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg>
                        </span>
                        <input id="login-email" name="email" type="email" required value="{{ old('email') }}" autocomplete="off" autocapitalize="off" spellcheck="false" aria-invalid="{{ $loginInvalid }}" @if($errors->any()) aria-describedby="login-error" @endif class="ag-input" />
                    </div>
                </div>
                <div class="ag-in" style="--i: 3">
                    <label class="ag-label" for="login-password">Password</label>
                    <div class="ag-wrap">
                        <span class="ag-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                        </span>
                        <input id="login-password" name="password" type="password" required autocomplete="new-password" aria-invalid="{{ $loginInvalid }}" @if($errors->any()) aria-describedby="login-error" @endif class="ag-input ag-input--end" />
                        <button type="button" id="toggle-password" class="ag-toggle" aria-label="Show password">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>
                @if($puzzleRequired)
                    <div class="ag-in" style="--i: 4">
                        <label class="ag-label" for="captcha-answer">Security Captcha</label>
                        <div class="ag-captcha">
                            <div class="ag-captcha-row">
                                <img id="captcha-image" src="{{ $captchaImage }}" alt="Captcha" width="260" height="74" />
                                <button type="button" id="captcha-refresh" class="ag-btn ag-btn--sm">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" width="14" height="14"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>
                                    Refresh
                                </button>
                            </div>
                        </div>
                        <div class="ag-wrap" style="margin-top: .7em">
                            <span class="ag-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M7 3h10v18H7z"/></svg>
                            </span>
                            <input id="captcha-answer" name="captcha_answer" type="text" required autocomplete="off" class="ag-input" placeholder="Enter captcha text" />
                        </div>
                        <input type="text" name="company_website" id="company-website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
                        <p class="ag-hint">Type the characters shown in the image (not case-sensitive). Refresh shows a new one.</p>
                    </div>
                @endif
                <div class="ag-in" style="--i: {{ $puzzleRequired ? 5 : 4 }}">
                    <button id="login-submit" type="submit" class="ag-btn ag-btn--main">Sign In</button>
                </div>
                @include('admin.directory.partials.sso-buttons')

                @if(($signupEnabled ?? false) === true)
                    <p class="ag-text ag-in" style="--i: 6">
                        <span>Need an organization account?</span>
                        <a href="{{ route('admin.signup') }}" class="ag-link">Sign up</a>
                    </p>
                @endif
                <p class="ag-note ag-in" style="--i: 7"><x-icon name="shield-check" :size="14" /><span>Authorized administrators only. All login activity is audited.</span></p>
            </form>

            <form method="POST" action="{{ route('admin.login.language') }}" class="ag-lang ag-in" style="--i: 8" data-login-language aria-label="{{ __('ui.locale.label') }}">
                @csrf
                <span>{{ __('ui.locale.label') }}</span>
                @foreach(\App\Support\LocaleManager::supported() as $localeCode => $localeLabel)
                    <button type="submit" name="locale" value="{{ $localeCode }}" translate="no" lang="{{ $localeCode }}" @if(app()->getLocale() === $localeCode) aria-current="true" @endif>{{ $localeLabel }}</button>
                @endforeach
            </form>
        </section>
    </main>

    <div id="login-progress-modal" class="ag-modal hidden" role="alertdialog" aria-live="polite" aria-labelledby="login-progress-title">
        <div class="ag-modal-card">
            <div class="ag-spinner"></div>
            <div>
                <p id="login-progress-title" style="font-weight: 650">Signing in...</p>
                <p style="font-size: .85em; opacity: .85; margin-top: .25em">Please wait while your session is being created.</p>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const form = document.getElementById('login-form');
            const submit = document.getElementById('login-submit');
            const modal = document.getElementById('login-progress-modal');
            const passwordInput = document.getElementById('login-password');
            const togglePassword = document.getElementById('toggle-password');
            const puzzleRequired = @json($puzzleRequired ?? false);
            const captchaRefresh = document.getElementById('captcha-refresh');
            const captchaImage = document.getElementById('captcha-image');
            const captchaAnswer = document.getElementById('captcha-answer');
            if (!form || !submit || !modal) return;

            if (passwordInput && togglePassword) {
                togglePassword.addEventListener('click', function () {
                    const isPassword = passwordInput.type === 'password';
                    passwordInput.type = isPassword ? 'text' : 'password';
                    togglePassword.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
                });
            }

            if (puzzleRequired) {
                if (captchaAnswer) {
                    captchaAnswer.addEventListener('input', function () {
                        this.value = (this.value || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
                    });
                }
                if (captchaRefresh && captchaImage) {
                    captchaRefresh.addEventListener('click', async function () {
                        try {
                            captchaRefresh.disabled = true;
                            const response = await fetch(@json(route('admin.login.captcha.refresh')), {
                                method: 'GET',
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                credentials: 'same-origin'
                            });
                            const data = await response.json();
                            if (data && data.ok && typeof data.captcha_image === 'string') {
                                captchaImage.src = data.captcha_image;
                                if (captchaAnswer) {
                                    captchaAnswer.value = '';
                                    captchaAnswer.focus();
                                }
                            }
                        } catch (e) {
                            // no-op
                        } finally {
                            captchaRefresh.disabled = false;
                        }
                    });
                }
            }

            form.addEventListener('submit', function () {
                modal.classList.remove('hidden');
                submit.disabled = true;
                submit.classList.add('opacity-70', 'cursor-not-allowed');
                submit.textContent = 'Signing In...';
            });
        })();
    </script>
</body>
</html>
