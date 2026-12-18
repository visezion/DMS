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
        {{-- Modern view: the topology node strip replaces the page header and the section tabs. --}}
        @include('partials.modern-desk.network-kit')
        <div class="space-y-5" data-net-classic>
            <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="network" eyebrow="Network" />
            <x-ui.tabs label="Network sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        </div>
        @if (is_string($networkError) && $networkError !== '')
            <x-ui.alert tone="danger" data-network-error><p class="font-semibold">{{ $networkError }}</p></x-ui.alert>
        @endif
        @if (is_string($networkStatus) && $networkStatus !== '')
            <x-ui.alert tone="success" data-network-status>{{ $networkStatus }}</x-ui.alert>
        @endif
        {{-- Only the errors the page does not show under a field itself. --}}
        @php $slotHtml = (string) $slot; $summary = array_values(array_filter(array_unique($errors->all()), fn ($m) => ! str_contains($slotHtml, 'data-field-error>'.e((string) $m).'<'))); @endphp
        @if ($summary !== [])
            <x-ui.alert tone="danger">@foreach ($summary as $message)<p>{{ $message }}</p>@endforeach</x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
