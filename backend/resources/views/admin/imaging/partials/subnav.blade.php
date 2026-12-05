@php
    $imagingTabs = [];
    foreach ([['Images', 'admin.imaging.index', ['admin.imaging.index', 'admin.imaging.show']], ['Boot environments', 'admin.imaging.boot', ['admin.imaging.boot']], ['Driver packs', 'admin.imaging.drivers', ['admin.imaging.drivers']]] as [$label, $route, $active]) {
        $imagingTabs[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs(...$active)];
    }
@endphp
<x-ui.page-header :title="$title" :description="$description ?? null" :icon="$icon ?? 'hard-drive'" />
<x-ui.tabs label="Imaging sections" :items="$imagingTabs" />
@if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
@if ($errors->any())<x-ui.alert tone="danger" data-imaging-error>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
