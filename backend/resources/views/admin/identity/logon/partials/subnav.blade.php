@php
    $tabs = [
        ['Authentication activity', 'admin.identity.logon.activity'],
        ['Service', 'admin.identity.logon.service'],
        ['Settings', 'admin.identity.logon.settings'],
        ['Account lifecycle', 'admin.identity.logon.lifecycle'],
        ['Role rules', 'admin.identity.logon.roles'],
    ];
    $logonTabItems = [];
    foreach ($tabs as [$label, $route]) {
        $logonTabItems[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs($route.'*')];
    }
@endphp
<div data-dir-classic><x-ui.page-header :title="$title" :description="$description ?? null" :icon="$icon ?? 'key-round'" /></div>
<x-ui.tabs label="Windows sign-in sections" :items="$logonTabItems" />
@if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
@if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
