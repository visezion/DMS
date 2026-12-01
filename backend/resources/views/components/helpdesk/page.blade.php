@props(['title', 'description' => null])
@php
    $u = auth()->user();
    $tabs = [
        ['Tickets', 'admin.helpdesk.index', ['admin.helpdesk.index', 'admin.helpdesk.show', 'admin.helpdesk.create'], 'helpdesk.view'],
        ['Knowledge base', 'admin.helpdesk.kb', ['admin.helpdesk.kb*'], 'helpdesk.view'],
        ['Reports', 'admin.helpdesk.reports', ['admin.helpdesk.reports'], 'helpdesk.view'],
        ['Settings', 'admin.helpdesk.settings', ['admin.helpdesk.settings'], 'helpdesk.manage'],
    ];
@endphp
<x-admin-layout :title="$title.' - Helpdesk'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-helpdesk-page>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Helpdesk</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)<p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>@endif
            <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Helpdesk sections">
                @foreach ($tabs as [$label, $route, $patterns, $perm])
                    @if ($u && $u->hasPermission($perm))
                        @php $active = request()->routeIs(...$patterns); @endphp
                        <a href="{{ route($route) }}" class="pr-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif><span>{{ $label }}</span></a>
                    @endif
                @endforeach
            </nav>
        </section>
        @include('admin.helpdesk.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
