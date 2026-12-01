@props(['title', 'description' => null])
@php
    $tabs = [
        ['label' => 'Sessions', 'route' => 'admin.remote.sessions', 'patterns' => ['admin.remote.sessions*']],
        ['label' => 'Computer links', 'route' => 'admin.remote.links', 'patterns' => ['admin.remote.links*']],
        ['label' => 'Rules per group', 'route' => 'admin.remote.rules', 'patterns' => ['admin.remote.rules*']],
    ];
@endphp
<x-admin-layout :title="$title.' - Remote support'" :heading="$title">
    <div class="space-y-5" data-remote-page>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500">Remote support</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)<p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>@endif
            <nav class="mt-4 flex flex-wrap gap-2" aria-label="Remote support sections">
                @foreach ($tabs as $tab)
                    @php $active = request()->routeIs(...$tab['patterns']); @endphp
                    <a href="{{ route($tab['route']) }}" class="rounded-lg border px-3 py-1.5 text-sm {{ $active ? 'border-slate-800 bg-slate-800 text-white' : 'border-slate-300 text-slate-700 hover:bg-slate-50' }}" @if ($active) aria-current="page" @endif>{{ $tab['label'] }}</a>
                @endforeach
                <a href="{{ route('admin.integrations.index') }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50">Set up MeshCentral, Guacamole or RustDesk</a>
            </nav>
            <p class="mt-3 text-xs text-slate-500">DMS does not include MeshCentral, Guacamole or RustDesk. You install them yourself; DMS only connects to them, asks for the reason, asks the person at the computer where the rule says so, and keeps the record. Session links expire and are never stored.</p>
        </section>
        @if (session('remote_error'))<section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-remote-error>{{ session('remote_error') }}</section>@endif
        @if (session('status'))<section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status">{{ session('status') }}</section>@endif
        @if ($errors->any())<section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</section>@endif
        {{ $slot }}
    </div>
</x-admin-layout>
