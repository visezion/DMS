@php
    $assetTabs = [
        ['label' => 'Overview', 'url' => route('admin.assets'), 'active' => request()->routeIs('admin.assets')],
        ['label' => 'Hardware inventory', 'url' => route('admin.assets.hardware'), 'active' => request()->routeIs('admin.assets.hardware')],
        ['label' => 'Software inventory', 'url' => route('admin.assets.software'), 'active' => request()->routeIs('admin.assets.software')],
        ['label' => 'Client management', 'url' => route('admin.assets.clients'), 'active' => request()->routeIs('admin.assets.clients')],
    ];
    if (auth()->user()?->hasPermission('assets.view')) {
        foreach ([['admin.assets.register*', 'admin.assets.register', 'Asset register'], ['admin.assets.licences', 'admin.assets.licences', 'Software licences'], ['admin.assets.planning', 'admin.assets.planning', 'Replacement planning'], ['admin.assets.reports', 'admin.assets.reports', 'Reports']] as [$pattern, $route, $label]) {
            $assetTabs[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs($pattern)];
        }
    }
@endphp
<x-ui.tabs label="Asset management sections" :items="$assetTabs" />
