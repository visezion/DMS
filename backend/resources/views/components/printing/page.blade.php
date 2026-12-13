@props(['title', 'description' => null])
@php
    $tabs = [
        ['label' => 'Overview', 'route' => 'admin.printing.index', 'patterns' => ['admin.printing.index']],
        ['label' => 'Printers', 'route' => 'admin.printing.printers.index', 'patterns' => ['admin.printing.printers*']],
        ['label' => 'Print profiles', 'route' => 'admin.printing.profiles.index', 'patterns' => ['admin.printing.profiles*']],
        ['label' => 'Print servers', 'route' => 'admin.printing.servers', 'patterns' => ['admin.printing.servers']],
        ['label' => 'PaperCut client', 'route' => 'admin.printing.papercut-client', 'patterns' => ['admin.printing.papercut-client*']],
        ['label' => 'Settings', 'route' => 'admin.printing.settings', 'patterns' => ['admin.printing.settings*']],
    ];
    $printingError = session('printing_error');
    $printingStatus = session('status');
@endphp
<x-admin-layout :title="$title.' - Printing'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-printing-page>
        <x-ui.page-header :title="$title" :description="$description" icon="printer" eyebrow="Printing" />
        <x-ui.tabs label="Printing sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        @if (! request()->routeIs('admin.printing.index') && app(\App\Services\Printing\PrintingSettings::class)->printerAuthority() === 'papercut_print_deploy')
            <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-papercut-authority>PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</section>
        @endif
        @if (is_string($printingError) && $printingError !== '')
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-printing-error><p class="font-semibold">{{ $printingError }}</p></section>
        @endif
        @if (is_string($printingStatus) && $printingStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-printing-status>{{ $printingStatus }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
