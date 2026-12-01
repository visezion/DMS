@props(['title', 'description' => null])
@php
    $viewer = auth()->user();
    $tabs = [
        ['label' => 'Rooms now', 'route' => 'admin.classroom.index', 'patterns' => ['admin.classroom.index', 'admin.classroom.room*'], 'perm' => null],
        ['label' => 'Timetable', 'route' => 'admin.classroom.timetable', 'patterns' => ['admin.classroom.timetable*'], 'perm' => 'view'],
        ['label' => 'Rooms and PCs', 'route' => 'admin.classroom.rooms', 'patterns' => ['admin.classroom.rooms*'], 'perm' => 'view'],
        ['label' => 'Lab profiles', 'route' => 'admin.classroom.profiles', 'patterns' => ['admin.classroom.profiles*'], 'perm' => 'view'],
        ['label' => 'Usage', 'route' => 'admin.classroom.usage', 'patterns' => ['admin.classroom.usage*'], 'perm' => 'view'],
    ];
    $canRead = $viewer && ($viewer->hasPermission('classroom.view') || $viewer->hasPermission('classroom.manage'));
    $classroomError = session('classroom_error');
    $classroomStatus = session('status');
@endphp
<x-admin-layout :title="$title.' - Classrooms'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-classroom-page>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">Classrooms and labs</p>
            <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
            @if ($description)
                <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
            @endif
            <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Classroom sections">
                @foreach ($tabs as $tab)
                    @continue($tab['perm'] === 'view' && ! $canRead)
                    @php $active = request()->routeIs(...$tab['patterns']); @endphp
                    <a href="{{ route($tab['route']) }}" class="pr-tab {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif><span>{{ $tab['label'] }}</span></a>
                @endforeach
            </nav>
        </section>
        @if (is_array($classroomError) && ! empty($classroomError['message']))
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-classroom-error data-error-code="{{ $classroomError['code'] ?? '' }}"><p class="font-semibold">{{ $classroomError['message'] }}</p></section>
        @endif
        @if (is_string($classroomStatus) && $classroomStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-classroom-status>{{ $classroomStatus }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
