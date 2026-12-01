@props(['title', 'description' => null])
@php
    $tabs = [
        ['label' => 'Overview', 'route' => 'admin.network.index', 'patterns' => ['admin.network.index']],
        ['label' => 'Subnets', 'route' => 'admin.network.subnets', 'patterns' => ['admin.network.subnets*']],
        ['label' => 'Unknown devices', 'route' => 'admin.network.unknown', 'patterns' => ['admin.network.unknown']],
        ['label' => 'Switches and ports', 'route' => 'admin.network.switches', 'patterns' => ['admin.network.switches*']],
        ['label' => 'Find an address', 'route' => 'admin.network.search', 'patterns' => ['admin.network.search']],
        ['label' => 'Settings', 'route' => 'admin.network.settings', 'patterns' => ['admin.network.settings']],
    ];
    $networkError = session('network_error');
    $networkStatus = session('status');
@endphp
<x-admin-layout :title="$title.' - Network'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-network-page>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Network</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)
                <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
            @endif
            <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Network sections">
                @foreach ($tabs as $tab)
                    @php $active = request()->routeIs(...$tab['patterns']); @endphp
                    <a href="{{ route($tab['route']) }}" class="pr-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif><span>{{ $tab['label'] }}</span></a>
                @endforeach
            </nav>
        </section>
        @if (is_string($networkError) && $networkError !== '')
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-network-error><p class="font-semibold">{{ $networkError }}</p></section>
        @endif
        @if (is_string($networkStatus) && $networkStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-network-status>{{ $networkStatus }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
