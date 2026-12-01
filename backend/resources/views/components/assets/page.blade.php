@props(['title', 'description' => null])
<x-admin-layout :title="$title.' - Assets'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-assets-page>
        @include('admin.assets.partials.nav')
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Assets and lifecycle</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)<p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>@endif
        </section>
        @include('admin.helpdesk.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
