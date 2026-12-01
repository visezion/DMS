@props(['title', 'description' => null])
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
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Updates</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)
                <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
            @endif
            <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Updates sections">
                @foreach ($tabs as $tab)
                    @php $active = request()->routeIs(...$tab['patterns']); @endphp
                    <a href="{{ route($tab['route']) }}" class="pr-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif><span>{{ $tab['label'] }}</span></a>
                @endforeach
            </nav>
        </section>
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
