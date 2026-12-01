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
@endphp
<div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
    <h3 class="font-semibold">{{ $title }}</h3>
    @isset($description)<p class="text-xs text-slate-600 mt-1">{{ $description }}</p>@endisset
    <nav class="mt-3 flex flex-wrap gap-2 text-xs" aria-label="Directory sections">
        @foreach($tabs as [$key, $label, $route])
            <a href="{{ route($route) }}" class="rounded px-3 py-1.5 {{ request()->routeIs($route.'*') ? 'bg-skyline text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if($errors->has('directory'))
        <p class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" data-directory-error>{{ $errors->first('directory') }}</p>
    @endif
</div>
