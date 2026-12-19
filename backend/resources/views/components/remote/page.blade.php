@props(['title', 'description' => null, 'help' => null])
@php
    $tabs = [
        ['label' => 'Sessions', 'route' => 'admin.remote.sessions', 'patterns' => ['admin.remote.sessions*']],
        ['label' => 'Computer links', 'route' => 'admin.remote.links', 'patterns' => ['admin.remote.links*']],
        ['label' => 'Rules per group', 'route' => 'admin.remote.rules', 'patterns' => ['admin.remote.rules*']],
    ];
@endphp
<x-admin-layout :title="$title.' - Remote support'" :heading="$title">
    <div class="space-y-5" data-remote-page>
        {{-- Modern view: the switchboard segmented control replaces the page header and the section tabs. --}}
        @include('partials.modern-desk.remote-kit', ['rmTabs' => $tabs])
        <div class="space-y-5" data-rm-classic>
            <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="monitor-up" eyebrow="Remote support">
                <x-ui.button variant="secondary" icon="plug" :href="route('admin.integrations.index')">Set up MeshCentral, Guacamole or RustDesk</x-ui.button>
            </x-ui.page-header>
            <x-ui.tabs label="Remote support sections" :items="collect($tabs)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->all()" />
        </div>
        <div data-rm-info><x-ui.alert tone="info">DMS does not include MeshCentral, Guacamole or RustDesk. You install them yourself; DMS only connects to them, asks for the reason, asks the person at the computer where the rule says so, and keeps the record. Session links expire and are never stored.</x-ui.alert></div>
        @if (session('remote_error'))<section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-remote-error>{{ session('remote_error') }}</section>@endif
        @if (session('status'))<section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status">{{ session('status') }}</section>@endif
        @if ($errors->any())<section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</section>@endif
        {{ $slot }}
        {{-- Modern view: the same note as a collapsible one at the end of the page (the long info alert above is hidden there). --}}
        @include('partials.modern-desk.remote-note')
    </div>
</x-admin-layout>
