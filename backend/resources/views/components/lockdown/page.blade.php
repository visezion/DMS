@props(['title', 'description' => null])
@php
    $tabs = [
        ['label' => 'Overview', 'route' => 'admin.lockdown.index', 'patterns' => ['admin.lockdown.index', 'admin.lockdown.apps*']],
        ['label' => 'Policies', 'route' => 'admin.lockdown.policies', 'patterns' => ['admin.lockdown.policies*', 'admin.lockdown.approvals*']],
    ];
@endphp
<x-admin-layout :title="$title.' - Application control'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-lockdown-page>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex min-w-0 items-start gap-4">
                <span class="pr-header__icon flex h-12 w-12 shrink-0 items-center justify-center" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-7 w-7"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><path d="M12 14v2"/></svg>
                </span>
                <div class="min-w-0">
                    <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Application control</p>
                    <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
                    @if ($description)
                        <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
                    @endif
                </div>
            </div>
            <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Application control sections">
                @foreach ($tabs as $tab)
                    @php $active = request()->routeIs(...$tab['patterns']); @endphp
                    <a href="{{ route($tab['route']) }}" class="pr-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif><span>{{ $tab['label'] }}</span></a>
                @endforeach
            </nav>
        </section>
        @include('admin.lockdown.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
