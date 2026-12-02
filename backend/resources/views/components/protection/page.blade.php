@props(['title', 'description' => null, 'help' => null, 'eyebrow' => 'Workstation Protection'])
<x-admin-layout :title="$title.' - Workstation Protection'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5">
        @include('admin.protection.partials.header')
        @include('admin.protection.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
