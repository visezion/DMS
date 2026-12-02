@props(['title', 'description' => null, 'help' => null])
<x-admin-layout :title="$title.' - Assets'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-assets-page>
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="boxes" eyebrow="Assets and lifecycle" />
        @include('admin.assets.partials.nav')
        @include('admin.helpdesk.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
