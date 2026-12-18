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
    <title>{{ \App\Support\Branding::title('Sign up') }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.branding-head')
    @include('admin.auth.partials.glass')
</head>
<body class="ag admin-auth-register">
    <div class="ag-wall" aria-hidden="true"><div class="ag-wall__picture"></div></div>

    <main class="ag-stage">
        <section class="ag-panel ag-panel--wide" aria-labelledby="register-title">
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
                        <p class="ag-eyebrow">Create Organization</p>
                        <h1 id="register-title" class="ag-title">{{ $brandName }}</h1>
                        <p class="ag-sub" style="margin-top: .2em">{{ $brandTagline }}</p>
                    </div>
                </div>
                <div class="ag-head-actions">
                    <x-theme-select
                        id="register-theme-select"
                        wrapper-class="items-end gap-1.5 text-right"
                        label-class="text-[10px] uppercase tracking-[0.18em]"
                        select-class="text-xs"
                    />
                    <a href="{{ route('admin.login') }}" class="ag-btn ag-btn--sm">Back To Login</a>
                </div>
            </div>

            @if($errors->any())
                <div id="register-error" class="ag-alert ag-alert--error" role="alert" aria-live="assertive" data-auth-error><x-icon name="circle-x" :size="16" /><span>{{ $errors->first() }}</span></div>
            @endif

            <form class="ag-form" style="gap: 1.1em" method="POST" action="{{ route('admin.signup.submit') }}" autocomplete="off">
                @csrf
                <section class="ag-box ag-in" style="--i: 1">
                    <h2 class="ag-box-title"><x-icon name="building-2" :size="16" /><span>Organization</span></h2>
                    <div class="ag-grid">
                        <div>
                            <label class="ag-label" for="reg-organization-name">Organization Name</label>
                            <div class="ag-wrap"><input id="reg-organization-name" name="organization_name" value="{{ old('organization_name') }}" required class="ag-input ag-input--plain" placeholder="Acme Corporation"></div>
                        </div>
                        <div>
                            <label class="ag-label" for="reg-organization-slug">Organization Slug (optional)</label>
                            <div class="ag-wrap"><input id="reg-organization-slug" name="organization_slug" value="{{ old('organization_slug') }}" class="ag-input ag-input--plain" style="font-family: ui-monospace, 'Cascadia Mono', Consolas, monospace" placeholder="acme-corp"></div>
                            <p class="ag-hint">Used for tenant identity. If empty, it will be generated from organization name.</p>
                        </div>
                    </div>
                </section>

                <section class="ag-box ag-in" style="--i: 2">
                    <h2 class="ag-box-title"><x-icon name="user-cog" :size="16" /><span>Administrator Account</span></h2>
                    <div class="ag-grid ag-grid--2">
                        <div>
                            <label class="ag-label" for="reg-name">Full Name</label>
                            <div class="ag-wrap"><input id="reg-name" name="name" value="{{ old('name') }}" required class="ag-input ag-input--plain" placeholder="Jane Doe"></div>
                        </div>
                        <div>
                            <label class="ag-label" for="reg-email">Email</label>
                            <div class="ag-wrap"><input id="reg-email" name="email" type="email" value="{{ old('email') }}" required class="ag-input ag-input--plain" placeholder="admin@acme.com"></div>
                        </div>
                        <div>
                            <label class="ag-label" for="reg-password">Password</label>
                            <div class="ag-wrap"><input id="reg-password" name="password" type="password" required class="ag-input ag-input--plain" placeholder="At least 8 characters"></div>
                        </div>
                        <div>
                            <label class="ag-label" for="reg-password-confirmation">Confirm Password</label>
                            <div class="ag-wrap"><input id="reg-password-confirmation" name="password_confirmation" type="password" required class="ag-input ag-input--plain" placeholder="Repeat password"></div>
                        </div>
                    </div>
                </section>

                <div class="ag-footer ag-in" style="--i: 3">
                    <p class="ag-note"><x-icon name="shield-check" :size="14" /><span>You will be created as tenant super-admin and signed in immediately.</span></p>
                    <button type="submit" class="ag-btn ag-btn--main">Create Organization</button>
                </div>
            </form>
        </section>
    </main>
</body>
</html>
