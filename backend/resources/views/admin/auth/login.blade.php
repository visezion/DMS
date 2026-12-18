<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    $brandData = \App\Support\Branding::get();
    $brandName = $brandData['name'];
    $brandTagline = $brandData['tagline'];
    $brandLogo = $brandData['logo_url'];
    $UiText = \App\Support\Admin\UiText::class;
    $puzzleRequired = (bool) (session('puzzle_required') ?? ($puzzleRequired ?? false));
    $captchaImage = (string) (session('captcha_image') ?? ($captchaImage ?? ''));
    $loginInvalid = $errors->any() ? 'true' : 'false';
@endphp
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="color-scheme" content="dark" />
    <title>{{ \App\Support\Branding::title('Sign in') }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.branding-head')
    @include('admin.auth.partials.lockscreen')
</head>
<body class="ls admin-auth-login">
    <div class="ag-wall" aria-hidden="true"><div class="ag-wall__picture"></div></div>
    <div class="ls-shade" aria-hidden="true"></div>

    <main class="ls-stage">
        {{-- The lock screen: greeting, time and date over the wallpaper (decorative; the browser fills it in the page language). --}}
        <section class="ls-time" aria-hidden="true">
            <p class="ls-greet">
                <span data-ls-greet="morning" hidden>Good morning</span>
                <span data-ls-greet="afternoon" hidden>Good afternoon</span>
                <span data-ls-greet="evening" hidden>Good evening</span>
            </p>
            <span class="ls-clock" data-ls-time translate="no"></span>
            <span class="ls-date" data-ls-date translate="no"></span>
            <span class="ls-place">
                @if ($brandLogo !== '')
                    <img src="{{ $brandLogo }}" alt="" class="ls-place__logo">
                @endif
                <span class="ls-place__name" translate="no">{{ $brandName }}</span>
            </span>
        </section>

        {{-- The sign-in sheet: dark glass over the right side of the wallpaper. --}}
        <section class="ls-sheet" aria-labelledby="login-title">
            <header class="ls-brand ls-in" style="--i: 0">
                @if ($brandLogo !== '')
                    <img src="{{ $brandLogo }}" alt="{{ $brandName }}" class="ls-brand__img">
                @else
                    <span class="ls-brand__mark" aria-label="Brand logo" role="img">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 5 6v6c0 4.5 3 7.7 7 9 4-1.3 7-4.5 7-9V6l-7-3Z"/><path d="m9 12 2 2 4-4"/></svg>
                    </span>
                @endif
                <div class="ls-brand__text">
                    <h1 id="login-title" class="ls-brand__name" translate="no">{{ $brandName }}</h1>
                    @if ($brandTagline !== '')
                        <p class="ls-brand__tag">{{ $brandTagline }}</p>
                    @endif
                </div>
            </header>

            <div class="ls-intro ls-in" style="--i: 1">
                <h2 class="ls-heading">Sign in</h2>
                <p class="ls-lead">Use your administrator account to continue.</p>
            </div>

            @if (session('status'))
                <div class="ls-alert ls-alert--ok" role="status" data-login-status><x-icon name="circle-check" :size="16" /><span>{{ session('status') }}</span></div>
            @endif
            @if ($errors->any())
                <div id="login-error" class="ls-alert ls-alert--error" role="alert" aria-live="assertive" data-login-error><x-icon name="circle-x" :size="16" /><span>{{ $errors->first() }}</span></div>
            @endif

            <form id="login-form" class="ls-form" method="POST" action="{{ route('admin.login.submit') }}" autocomplete="off">
                @csrf
                <div class="ls-field ls-in" style="--i: 2">
                    <input id="login-email" name="email" type="email" required value="{{ old('email') }}" placeholder=" " autocomplete="off" autocapitalize="off" spellcheck="false" aria-invalid="{{ $loginInvalid }}" @if ($errors->any()) aria-describedby="login-error" @endif class="ls-input" />
                    <label for="login-email">Email</label>
                    <svg class="ls-field__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg>
                </div>

                <div class="ls-in" style="--i: 3">
                    <div class="ls-field">
                        <input id="login-password" name="password" type="password" required placeholder=" " autocomplete="new-password" aria-invalid="{{ $loginInvalid }}" aria-describedby="login-caps @if ($errors->any()) login-error @endif" class="ls-input ls-input--end" />
                        <label for="login-password">Password</label>
                        <svg class="ls-field__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                        <button type="button" id="toggle-password" class="ls-eye" aria-label="{{ $UiText::t('Show password') }}" aria-pressed="false" data-label-show="{{ $UiText::t('Show password') }}" data-label-hide="{{ $UiText::t('Hide password') }}">
                            <svg class="ls-eye__open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="ls-eye__shut" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 6.1A10.6 10.6 0 0 1 12 6c6.5 0 10 6 10 6a17 17 0 0 1-3.2 3.8M6.6 6.6C3.8 8.4 2 12 2 12s3.5 6 10 6a10 10 0 0 0 4.4-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                        </button>
                    </div>
                    <p id="login-caps" class="ls-caps" hidden><x-icon name="triangle-alert" :size="14" /> <span>Caps Lock is on</span></p>
                </div>

                @if ($puzzleRequired)
                    <div class="ls-check ls-in" style="--i: 4">
                        <p class="ls-check__title"><x-icon name="shield-check" :size="15" /> <span>Security Captcha</span></p>
                        <div class="ls-check__row">
                            <img id="captcha-image" src="{{ $captchaImage }}" alt="Captcha" width="260" height="74" />
                            <button type="button" id="captcha-refresh" class="ls-round" aria-label="{{ $UiText::t('Refresh') }}" title="{{ $UiText::t('Refresh') }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/></svg>
                            </button>
                        </div>
                        <div class="ls-field">
                            <input id="captcha-answer" name="captcha_answer" type="text" required placeholder=" " autocomplete="off" class="ls-input ls-input--code" />
                            <label for="captcha-answer">Enter captcha text</label>
                            <svg class="ls-field__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M7 3h10v18H7z"/></svg>
                        </div>
                        <input type="text" name="company_website" id="company-website" tabindex="-1" autocomplete="off" class="ls-trap" aria-hidden="true">
                        <p class="ls-hint">Type the characters shown in the image (not case-sensitive). Refresh shows a new one.</p>
                    </div>
                @endif

                <div class="ls-in" style="--i: {{ $puzzleRequired ? 5 : 4 }}">
                    <button id="login-submit" type="submit" class="ls-go" data-label-busy="{{ $UiText::t('Signing In...') }}">
                        <span class="ls-go__label" data-ls-go-label>Sign In</span>
                        <span class="ls-go__arrow" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
                        <span class="ls-go__spin" aria-hidden="true"></span>
                    </button>
                </div>
                @include('admin.directory.partials.sso-buttons')

                @if (($signupEnabled ?? false) === true)
                    <p class="ls-signup ls-in" style="--i: 6">
                        <span>Need an organization account?</span>
                        <a href="{{ route('admin.signup') }}">Sign up</a>
                    </p>
                @endif
            </form>

            <footer class="ls-foot ls-in" style="--i: 7">
                <p class="ls-note"><x-icon name="shield-check" :size="14" /><span>Authorized administrators only. All login activity is audited.</span></p>
                <form method="POST" action="{{ route('admin.login.language') }}" class="ls-lang" data-login-language aria-label="{{ __('ui.locale.label') }}">
                    @csrf
                    <x-icon name="globe" :size="14" />
                    <span class="sr-only">{{ __('ui.locale.label') }}</span>
                    @foreach (\App\Support\LocaleManager::supported() as $localeCode => $localeLabel)
                        <button type="submit" name="locale" value="{{ $localeCode }}" translate="no" lang="{{ $localeCode }}" @if (app()->getLocale() === $localeCode) aria-current="true" @endif>{{ $localeLabel }}</button>
                    @endforeach
                </form>
            </footer>
        </section>
    </main>

    <script>
        (function () {
            const root = document.documentElement;
            const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

            // Time, date and a greeting for the time of day, in the page language.
            const time = document.querySelector('[data-ls-time]');
            const date = document.querySelector('[data-ls-date]');
            const greets = document.querySelectorAll('[data-ls-greet]');
            let timeFormat = null, dateFormat = null;
            try {
                timeFormat = new Intl.DateTimeFormat(root.lang || undefined, { hour: 'numeric', minute: '2-digit' });
                dateFormat = new Intl.DateTimeFormat(root.lang || undefined, { weekday: 'long', month: 'long', day: 'numeric' });
            } catch (e) { /* the clock stays empty */ }
            const tick = function () {
                const now = new Date();
                if (timeFormat && time) time.textContent = timeFormat.format(now);
                if (dateFormat && date) date.textContent = dateFormat.format(now);
                const h = now.getHours();
                const part = h >= 5 && h < 12 ? 'morning' : (h >= 12 && h < 18 ? 'afternoon' : 'evening');
                greets.forEach(function (g) { g.hidden = g.getAttribute('data-ls-greet') !== part; });
            };
            tick();
            setInterval(tick, 5000);

            // The wallpaper moves a little with the pointer, like a window over a deeper scene.
            const wall = document.querySelector('.ag-wall');
            if (wall && !reduce && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
                let raf = 0;
                document.addEventListener('pointermove', function (e) {
                    if (raf) return;
                    raf = requestAnimationFrame(function () {
                        raf = 0;
                        wall.style.setProperty('--ag-px', ((e.clientX / window.innerWidth - .5) * -18).toFixed(1) + 'px');
                        wall.style.setProperty('--ag-py', ((e.clientY / window.innerHeight - .5) * -12).toFixed(1) + 'px');
                    });
                }, { passive: true });
            }

            const form = document.getElementById('login-form');
            const submit = document.getElementById('login-submit');
            const passwordInput = document.getElementById('login-password');
            const togglePassword = document.getElementById('toggle-password');
            const caps = document.getElementById('login-caps');
            const captchaRefresh = document.getElementById('captcha-refresh');
            const captchaImage = document.getElementById('captcha-image');
            const captchaAnswer = document.getElementById('captcha-answer');
            if (!form || !submit) return;

            if (passwordInput && togglePassword) {
                togglePassword.addEventListener('click', function () {
                    const show = passwordInput.type === 'password';
                    passwordInput.type = show ? 'text' : 'password';
                    togglePassword.setAttribute('aria-pressed', show ? 'true' : 'false');
                    togglePassword.setAttribute('aria-label', togglePassword.getAttribute(show ? 'data-label-hide' : 'data-label-show'));
                    passwordInput.focus();
                });
            }
            // Caps Lock warning while typing the password.
            if (passwordInput && caps) {
                const check = function (e) { if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock'); };
                passwordInput.addEventListener('keydown', check);
                passwordInput.addEventListener('keyup', check);
                passwordInput.addEventListener('blur', function () { caps.hidden = true; });
            }

            if (captchaAnswer) {
                captchaAnswer.addEventListener('input', function () { this.value = (this.value || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase(); });
            }
            if (captchaRefresh && captchaImage) {
                captchaRefresh.addEventListener('click', async function () {
                    captchaRefresh.disabled = true;
                    captchaRefresh.classList.add('is-turning');
                    try {
                        const response = await fetch(@json(route('admin.login.captcha.refresh')), { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                        const data = await response.json();
                        if (data && data.ok && typeof data.captcha_image === 'string') {
                            captchaImage.src = data.captcha_image;
                            if (captchaAnswer) { captchaAnswer.value = ''; captchaAnswer.focus(); }
                        }
                    } catch (e) {
                        // The old picture stays; the person can try again.
                    } finally {
                        captchaRefresh.disabled = false;
                        setTimeout(function () { captchaRefresh.classList.remove('is-turning'); }, 500);
                    }
                });
            }

            // Signing in: the button turns into a spinner and the sheet dims while the session is created.
            form.addEventListener('submit', function () {
                submit.disabled = true;
                submit.classList.add('is-busy');
                const label = submit.querySelector('[data-ls-go-label]');
                if (label) label.textContent = submit.getAttribute('data-label-busy');
                document.body.classList.add('ls-busy');
            });
        })();
    </script>
</body>
</html>
