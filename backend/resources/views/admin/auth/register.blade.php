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
</head>
<body
    class="min-h-screen text-slate-900 flex items-center justify-center p-6 admin-auth-register"
>
    <div class="w-full max-w-2xl rounded-2xl border border-slate-200 bg-white p-7 shadow-sm">
        <div class="flex items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                @if($brandLogo !== '')
                    <img src="{{ $brandLogo }}" alt="{{ $brandName }}" class="h-10 w-auto max-w-[10rem] rounded-lg border border-slate-200 bg-white object-contain px-2 py-1">
                @else
                    <div class="h-10 w-10 rounded-full border border-slate-200 bg-white flex items-center justify-center text-slate-700" aria-label="Brand logo">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="w-6 h-6">
                            <path d="M12 3 5 6v6c0 4.5 3 7.7 7 9 4-1.3 7-4.5 7-9V6l-7-3Z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>
                    </div>
                @endif
                <div>
                    <p class="text-xs uppercase tracking-[0.25em] text-slate-500">Create Organization</p>
                    <h1 class="text-xl font-bold">{{ $brandName }}</h1>
                    <p class="text-xs text-slate-500">{{ $brandTagline }}</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <x-theme-select
                    id="register-theme-select"
                    wrapper-class="items-end gap-1.5 text-right"
                    label-class="text-[10px] uppercase tracking-[0.18em] text-slate-500"
                    select-class="min-w-[7rem] text-xs"
                />
                <a href="{{ route('admin.login') }}" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Back To Login
                </a>
            </div>
        </div>

        @if($errors->any())
            <div class="mt-4 flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert" data-auth-error><x-icon name="circle-x" :size="16" class="mt-0.5 shrink-0" /><span>{{ $errors->first() }}</span></div>
        @endif

        <form class="mt-6 space-y-5" method="POST" action="{{ route('admin.signup.submit') }}" autocomplete="off">
            @csrf
            <section class="rounded-xl border border-slate-200 p-4">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-slate-900"><x-icon name="building-2" :size="16" /><span>Organization</span></h2>
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Organization Name</label>
                        <input name="organization_name" value="{{ old('organization_name') }}" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:outline-none" placeholder="Acme Corporation">
                    </div>
                    <div class="md:col-span-2">
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Organization Slug (optional)</label>
                        <input name="organization_slug" value="{{ old('organization_slug') }}" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-mono focus:border-slate-400 focus:outline-none" placeholder="acme-corp">
                        <p class="mt-1 text-[11px] text-slate-500">Used for tenant identity. If empty, it will be generated from organization name.</p>
                    </div>
                </div>
            </section>

            <section class="rounded-xl border border-slate-200 p-4">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-slate-900"><x-icon name="user-cog" :size="16" /><span>Administrator Account</span></h2>
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Full Name</label>
                        <input name="name" value="{{ old('name') }}" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:outline-none" placeholder="Jane Doe">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Email</label>
                        <input name="email" type="email" value="{{ old('email') }}" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:outline-none" placeholder="admin@acme.com">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Password</label>
                        <input name="password" type="password" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:outline-none" placeholder="At least 8 characters">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs uppercase tracking-wide text-slate-500">Confirm Password</label>
                        <input name="password_confirmation" type="password" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-400 focus:outline-none" placeholder="Repeat password">
                    </div>
                </div>
            </section>

            <div class="flex items-center justify-between gap-3">
                <p class="flex items-center gap-1.5 text-xs text-slate-500"><x-icon name="shield-check" :size="14" class="shrink-0" /><span>You will be created as tenant super-admin and signed in immediately.</span></p>
                <button type="submit" class="rounded-lg px-4 py-2 text-sm font-semibold text-white hover:opacity-95 auth-brand-btn">
                    Create Organization
                </button>
            </div>
        </form>
    </div>
</body>
</html>
