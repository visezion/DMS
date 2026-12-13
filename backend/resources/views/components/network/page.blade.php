@props(['title', 'description' => null, 'help' => null])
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
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="network" eyebrow="Network" />
        <x-ui.tabs label="Network sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        @if (is_string($networkError) && $networkError !== '')
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-network-error><p class="font-semibold">{{ $networkError }}</p></section>
        @endif
        @if (is_string($networkStatus) && $networkStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-network-status>{{ $networkStatus }}</section>
        @endif
        {{-- Only the errors the page does not show under a field itself. --}}
        @php $slotHtml = (string) $slot; $summary = array_values(array_filter(array_unique($errors->all()), fn ($m) => ! str_contains($slotHtml, 'data-field-error>'.e((string) $m).'<'))); @endphp
        @if ($summary !== [])
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($summary as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
