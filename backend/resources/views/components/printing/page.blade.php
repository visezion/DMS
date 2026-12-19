@props(['title', 'description' => null, 'linkErrors' => false, 'inlineErrors' => []])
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
    $printingSettings = app(\App\Services\Printing\PrintingSettings::class);
    $papercutAuthority = $printingSettings->printerAuthority() === 'papercut_print_deploy';
    // The overview has its own notice; the settings page is where printing is turned on.
    $printingOff = ! request()->routeIs('admin.printing.index', 'admin.printing.settings*') && ! $printingSettings->enabled();
    $canManagePrinting = auth()->user()?->hasPermission('printing.manage') === true;
@endphp
<x-admin-layout :title="$title.' - Printing'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-printing-page>
        <x-ui.page-header :title="$title" :description="$description" icon="printer" eyebrow="Printing" />
        {{-- Modern view: the sections are the rail of the Print Room (below); the classic tab row is hidden there. It sits in a details element so the layout script that moves the first tab strip of a page into the app bar leaves it alone. --}}
        <details open data-pr-classic class="pr-classic-tabs"><summary style="display:none" aria-hidden="true"></summary><x-ui.tabs label="Printing sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" /></details>
        @include('partials.modern-desk.printing-room', ['prTabs' => $tabs, 'prOn' => $printingSettings->enabled(), 'prPapercut' => $papercutAuthority])
        @if ($printingOff)
            <x-ui.alert tone="warning" data-printing-off>
                Printing is turned off: nothing is sent to PCs until you turn it on.
                @if ($canManagePrinting) <a class="underline" href="{{ route('admin.printing.settings') }}">Turn it on in Settings</a>. @endif
            </x-ui.alert>
        @endif
        @if (! request()->routeIs('admin.printing.index') && $papercutAuthority)
            <x-ui.alert tone="info" data-papercut-authority>
                <p>PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</p>
                @if (request()->routeIs('admin.printing.printers*'))<p class="mt-1" data-papercut-authority-note>The forms on this page to add and edit printers are not used in this mode: PCs do not get the printers you add here.</p>@endif
                @if (request()->routeIs('admin.printing.profiles*'))<p class="mt-1" data-papercut-authority-note>The printers of a print profile are not used in this mode: only its PaperCut client settings are sent to PCs.</p>@endif
            </x-ui.alert>
        @endif
        @if (is_string($printingError) && $printingError !== '')
            <x-ui.alert tone="danger" data-printing-error><p class="font-semibold">{{ $printingError }}</p>@if (is_array(session('printing_error_detail')) && session('printing_error_detail') !== [])<ul class="mt-1 list-disc pl-5">@foreach (session('printing_error_detail') as $detail)<li>{{ $detail }}</li>@endforeach</ul>@endif</x-ui.alert>
        @endif
        @if (is_string($printingStatus) && $printingStatus !== '')
            <x-ui.alert tone="success" data-printing-status>{{ $printingStatus }}</x-ui.alert>
        @endif
        @php $summaryErrors = collect($errors->messages())->except($inlineErrors); @endphp
        @if ($summaryErrors->isNotEmpty())
            <x-ui.alert tone="danger" data-error-summary>
                @foreach ($summaryErrors as $field => $messages)
                    @foreach ($messages as $message)
                        @if ($linkErrors)<p><a class="underline" href="#field-{{ explode('.', (string) $field)[0] }}" data-error-link>{{ $message }}</a></p>@else<p>{{ $message }}</p>@endif
                    @endforeach
                @endforeach
            </x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
