@props(['title', 'description' => null, 'linkErrors' => false])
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
        <x-ui.tabs label="Printing sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        @if ($printingOff)
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-printing-off>
                Printing is turned off: nothing is sent to PCs until you turn it on.
                @if ($canManagePrinting) <a class="underline" href="{{ route('admin.printing.settings') }}">Turn it on in Settings</a>. @endif
            </section>
        @endif
        @if (! request()->routeIs('admin.printing.index') && $papercutAuthority)
            <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-papercut-authority>
                <p>PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</p>
                @if (request()->routeIs('admin.printing.printers*'))<p class="mt-1" data-papercut-authority-note>The forms on this page to add and edit printers are not used in this mode: PCs do not get the printers you add here.</p>@endif
                @if (request()->routeIs('admin.printing.profiles*'))<p class="mt-1" data-papercut-authority-note>The printers of a print profile are not used in this mode: only its PaperCut client settings are sent to PCs.</p>@endif
            </section>
        @endif
        @if (is_string($printingError) && $printingError !== '')
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-printing-error><p class="font-semibold">{{ $printingError }}</p></section>
        @endif
        @if (is_string($printingStatus) && $printingStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-printing-status>{{ $printingStatus }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-error-summary>
                @foreach ($errors->messages() as $field => $messages)
                    @foreach ($messages as $message)
                        @if ($linkErrors)<p><a class="underline" href="#field-{{ explode('.', (string) $field)[0] }}" data-error-link>{{ $message }}</a></p>@else<p>{{ $message }}</p>@endif
                    @endforeach
                @endforeach
            </section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
