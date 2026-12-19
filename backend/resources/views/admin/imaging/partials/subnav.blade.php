@php
    $imagingTabs = [];
    foreach ([['Images', 'admin.imaging.index', ['admin.imaging.index', 'admin.imaging.show', 'admin.imaging.deploy*']], ['Deployments', 'admin.imaging.deployments', ['admin.imaging.deployments*']], ['Group images', 'admin.imaging.assignments', ['admin.imaging.assignments']], ['USB kits', 'admin.imaging.kits', ['admin.imaging.kits']], ['Sealed agent', 'admin.imaging.sealed', ['admin.imaging.sealed*']], ['Boot environments', 'admin.imaging.boot', ['admin.imaging.boot']], ['Driver packs', 'admin.imaging.drivers', ['admin.imaging.drivers']], ['Readiness', 'admin.imaging.readiness', ['admin.imaging.readiness']]] as [$label, $route, $active]) {
        $imagingTabs[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs(...$active)];
    }
@endphp
@include('admin.imaging.partials.modern-style')
@include('admin.imaging.partials.modern-kit')
{{-- Modern view: the head is a glass lens with a disc mark (the classic header and tabs are hidden there; the tabs live in the window sidebar). --}}
<header class="mu-only mi-head mu-lg" data-img-head>
    <span class="mi-head__disc" aria-hidden="true"></span>
    <div class="mi-head__text">
        <p class="mi-head__eyebrow">Imaging</p>
        <h1 class="mi-head__title">{{ $title }}@if (! empty($titleHost)) <span translate="no">{{ $titleHost }}</span>@endif</h1>
        @if (! empty($description))<p class="mi-head__desc">{{ $description }}</p>@endif
    </div>
</header>
<div data-img-classic>@if (! empty($titleHost))<x-ui.page-header :title="$titleHost" :data-title="true" :eyebrow="$title" :description="$description ?? null" :icon="$icon ?? 'hard-drive'" />@else<x-ui.page-header :title="$title" :description="$description ?? null" :icon="$icon ?? 'hard-drive'" />@endif</div>
<x-ui.tabs label="Imaging sections" :items="$imagingTabs" />
@if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
@if ($errors->any())<x-ui.alert tone="danger" data-imaging-error>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
