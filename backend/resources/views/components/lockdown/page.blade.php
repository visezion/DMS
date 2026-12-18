@props(['title', 'description' => null, 'help' => null])
@php
    $tabs = [
        ['label' => 'Overview', 'route' => 'admin.lockdown.index', 'patterns' => ['admin.lockdown.index', 'admin.lockdown.apps*']],
        ['label' => 'Policies', 'route' => 'admin.lockdown.policies', 'patterns' => ['admin.lockdown.policies*', 'admin.lockdown.approvals*']],
    ];
@endphp
<x-admin-layout :title="$title.' - Application control'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-lockdown-page>
        <div data-gl-classic><x-ui.page-header :title="$title" :description="$description" :help="$help" icon="app-window" eyebrow="Application control" /></div>
        <div data-gl-classic><x-ui.tabs label="Application control sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" /></div>
        @include('admin.lockdown.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
