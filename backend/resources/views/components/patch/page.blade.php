@props(['title', 'description' => null, 'help' => null])
@php
    $tabs = [
        ['label' => 'Overview', 'route' => 'admin.patch.index', 'patterns' => ['admin.patch.index', 'admin.patch.devices*']],
        ['label' => 'Updates', 'route' => 'admin.patch.updates', 'patterns' => ['admin.patch.updates*']],
        ['label' => 'Rings', 'route' => 'admin.patch.rings', 'patterns' => ['admin.patch.rings*']],
        ['label' => 'Patch runs', 'route' => 'admin.patch.runs', 'patterns' => ['admin.patch.runs*']],
    ];
    $patchError = session('patch_error');
    $patchStatus = session('status');
@endphp
<x-admin-layout :title="$title.' - Updates'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-patch-page>
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="refresh-cw" eyebrow="Updates" />
        <x-ui.tabs label="Updates sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        @if (is_array($patchError) && ! empty($patchError['message']))
            <x-ui.alert tone="danger" data-patch-error data-error-code="{{ $patchError['code'] ?? '' }}"><p class="font-semibold">{{ $patchError['message'] }}</p></x-ui.alert>
        @endif
        @if (is_string($patchStatus) && $patchStatus !== '')
            <x-ui.alert tone="success" data-patch-status>{{ $patchStatus }}</x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert tone="danger">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
