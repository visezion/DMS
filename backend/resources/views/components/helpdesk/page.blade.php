@props(['title', 'description' => null, 'help' => null, 'titleIsData' => false])
@php
    // A title that is typed data (a ticket subject, an article title) is never translated.
    $headerTitle = $titleIsData ? new \Illuminate\Support\HtmlString('<span translate="no">'.e($title).'</span>') : $title;
    $u = auth()->user();
    $tabs = [
        ['Tickets', 'admin.helpdesk.index', ['admin.helpdesk.index', 'admin.helpdesk.show', 'admin.helpdesk.create'], 'helpdesk.view'],
        ['Knowledge base', 'admin.helpdesk.kb', ['admin.helpdesk.kb*'], 'helpdesk.view'],
        ['Reports', 'admin.helpdesk.reports', ['admin.helpdesk.reports'], 'helpdesk.view'],
        ['Settings', 'admin.helpdesk.settings', ['admin.helpdesk.settings'], 'helpdesk.manage'],
    ];
@endphp
<x-admin-layout :title="$title.' - Helpdesk'" :heading="$title" :title-is-data="$titleIsData">
    @include('admin.protection.partials.theme')
    @include('partials.modern-desk.lg-forms')
    <div class="protection-shell space-y-5 {{ request()->routeIs('admin.helpdesk.index') ? '' : 'lg-app hd-app' }}" data-helpdesk-page>
        <x-ui.page-header :title="$headerTitle" :description="$description" :help="$help" icon="life-buoy" eyebrow="Helpdesk" />
        <x-ui.tabs label="Helpdesk sections" :items="collect($tabs)->filter(fn ($t) => $u && $u->hasPermission($t[3]))->map(fn ($t) => ['label' => $t[0], 'url' => route($t[1]), 'active' => request()->routeIs(...$t[2])])->values()->all()" />
        @include('admin.helpdesk.partials.flash')
        {{ $slot }}
    </div>
</x-admin-layout>
