@props(['title', 'description' => null, 'help' => null])
<x-admin-layout :title="$title.' - Assets'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-assets-page>
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="boxes" eyebrow="Assets and lifecycle" />
        @include('admin.assets.partials.nav')
        @if (session('status'))
            <x-ui.alert tone="success" data-flash-status>{{ session('status') }}</x-ui.alert>
        @endif
        {{-- Only the errors the page does not show under a field itself. --}}
        @php $slotHtml = (string) $slot; $summary = array_values(array_filter(array_unique($errors->all()), fn ($m) => ! str_contains($slotHtml, 'data-field-error>'.e((string) $m).'<'))); @endphp
        @if ($summary !== [])
            <x-ui.alert tone="danger" data-flash-errors>@foreach ($summary as $message)<p>{{ $message }}</p>@endforeach</x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
