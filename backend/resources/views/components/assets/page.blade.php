@props(['title', 'description' => null, 'help' => null])
<x-admin-layout :title="$title.' - Assets'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-assets-page>
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="boxes" eyebrow="Assets and lifecycle" />
        @include('admin.assets.partials.nav')
        @if (session('status'))
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-flash-status>{{ session('status') }}</section>
        @endif
        {{-- Only the errors the page does not show under a field itself. --}}
        @php $slotHtml = (string) $slot; $summary = array_values(array_filter(array_unique($errors->all()), fn ($m) => ! str_contains($slotHtml, 'data-field-error>'.e((string) $m).'<'))); @endphp
        @if ($summary !== [])
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-flash-errors>@foreach ($summary as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
