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
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-patch-error data-error-code="{{ $patchError['code'] ?? '' }}"><p class="font-semibold">{{ $patchError['message'] }}</p></section>
        @endif
        @if (is_string($patchStatus) && $patchStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-patch-status>{{ $patchStatus }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
