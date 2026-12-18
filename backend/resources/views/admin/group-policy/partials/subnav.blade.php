@php
    $gpoTabs = [];
    foreach ([['Group Policy objects', 'admin.gpo.index', ['admin.gpo.index', 'admin.gpo.show']], ['Organization', 'admin.gpo.containers', ['admin.gpo.containers']], ['Settings list', 'admin.gpo.catalog', ['admin.gpo.catalog']], ['WMI filters', 'admin.gpo.wmi', ['admin.gpo.wmi']], ['History', 'admin.gpo.history', ['admin.gpo.history']], ['Domain connection', 'admin.gpo.setup', ['admin.gpo.setup']]] as [$label, $route, $active]) {
        if ($route === 'admin.gpo.setup' && ! auth()->user()?->hasPermission('gpo.manage')) {
            continue;
        }
        $gpoTabs[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs(...$active)];
    }
@endphp
@include('partials.modern-desk.gpo-head', ['title' => $title, 'description' => $description ?? null, 'gpoTabs' => $gpoTabs])
<div data-gl-classic><x-ui.page-header :title="$title" :description="$description ?? null" :icon="$icon ?? 'scroll-text'" /></div>
<div data-gl-classic><x-ui.tabs label="Group Policy sections" :items="$gpoTabs" /></div>
@if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
@if (session('warning'))<x-ui.alert tone="warning">{{ session('warning') }}</x-ui.alert>@endif
@if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
@include('admin.group-policy.partials.management-banner')
@if (! empty($readError))<x-ui.alert tone="danger" data-gpo-read-error>{{ $readError }}</x-ui.alert>@endif
