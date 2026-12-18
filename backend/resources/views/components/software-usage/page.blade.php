@props(['title', 'description' => null, 'days' => 30, 'periodRoute' => 'admin.software-usage.index', 'periodParams' => [], 'showPeriod' => true, 'docTitle' => null, 'dataTitle' => false])
@php
    $tabs = [
        ['label' => 'Licensed programs', 'route' => 'admin.software-usage.index', 'patterns' => ['admin.software-usage.index', 'admin.software-usage.show', 'admin.software-usage.create', 'admin.software-usage.edit']],
        ['label' => 'All programs', 'route' => 'admin.software-usage.all', 'patterns' => ['admin.software-usage.all']],
    ];
    $flash = session('status');
@endphp
<x-admin-layout :title="($docTitle ?? $title).' - Software usage'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-software-usage-page>
        <x-ui.page-header :title="$title" :description="$description" icon="activity" eyebrow="Software usage" :dataTitle="$dataTitle" />
        <x-ui.tabs label="Software usage sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route'], ['days' => $days]), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        @if ($showPeriod)
            <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="Period" data-period data-su-period-classic>
                <span class="text-slate-600">Period:</span>
                @foreach (\App\Services\SoftwareUsage\SoftwareUsageReport::PERIODS as $p)
                    <a href="{{ route($periodRoute, $periodParams + ['days' => $p]) }}" data-period-link="{{ $p }}" @if ($p === (int) $days) aria-current="true" @endif
                        class="rounded-full border px-3 py-1 {{ $p === (int) $days ? 'border-sky-600 bg-sky-50 font-semibold text-sky-900' : 'border-slate-300 text-slate-700' }}"><span>Last</span> <span>{{ $p }}</span> <span>days</span></a>
                @endforeach
            </nav>
        @endif
        @if (is_string($flash) && $flash !== '')
            <x-ui.alert tone="success" data-software-usage-status>{{ $flash }}</x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert tone="danger" data-error-summary>
                @foreach ($errors->messages() as $messages)
                    @foreach ($messages as $message)<p>{{ $message }}</p>@endforeach
                @endforeach
            </x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
