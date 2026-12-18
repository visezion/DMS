@php
    $tabs = [
        ['directory.index', 'Overview', 'admin.directory.index'],
        ['directory.users.index', 'People', 'admin.directory.users.index'],
        ['directory.groups.index', 'Groups', 'admin.directory.groups.index'],
        ['directory.computers.index', 'Computers', 'admin.directory.computers.index'],
        ['directory.sources.index', 'Sources & sign-in', 'admin.directory.sources.index'],
        ['directory.laps.index', 'Local admin passwords', 'admin.directory.laps.index'],
        ['directory.access.index', 'Temporary admin rights', 'admin.directory.access.index'],
    ];
    $dirTabItems = [];
    foreach ($tabs as [$key, $label, $route]) {
        $dirTabItems[] = ['label' => $label, 'url' => route($route), 'active' => request()->routeIs($route === 'admin.directory.index' ? $route : preg_replace('/\.index$/', '.*', $route))];
    }
@endphp
<div data-dir-classic><x-ui.page-header :title="$title" :description="$description ?? null" :help="$help ?? null" :icon="$icon ?? 'contact'" /></div>
<x-ui.tabs label="Directory sections" :items="$dirTabItems" />
@if($errors->has('directory'))
    <x-ui.alert tone="danger"><span data-directory-error>{{ $errors->first('directory') }}</span></x-ui.alert>
@endif
