@props(['title', 'description' => null, 'help' => null])
@php
    $viewer = auth()->user();
    $tabs = [
        ['label' => 'Rooms now', 'route' => 'admin.classroom.index', 'patterns' => ['admin.classroom.index', 'admin.classroom.room*'], 'perm' => null],
        ['label' => 'Calendar', 'route' => 'admin.classroom.calendar', 'patterns' => ['admin.classroom.calendar*'], 'perm' => 'view'],
        ['label' => 'Timetable', 'route' => 'admin.classroom.timetable', 'patterns' => ['admin.classroom.timetable*'], 'perm' => 'view'],
        ['label' => 'Rooms and PCs', 'route' => 'admin.classroom.rooms', 'patterns' => ['admin.classroom.rooms*'], 'perm' => 'view'],
        ['label' => 'Lab profiles', 'route' => 'admin.classroom.profiles', 'patterns' => ['admin.classroom.profiles*'], 'perm' => 'view'],
        ['label' => 'Usage', 'route' => 'admin.classroom.usage', 'patterns' => ['admin.classroom.usage*'], 'perm' => 'view'],
    ];
    $canRead = $viewer && ($viewer->hasPermission('classroom.view') || $viewer->hasPermission('classroom.manage'));
    $classroomError = session('classroom_error');
    $classroomStatus = session('status');
    $classroomOffline = (int) session('classroom_note', 0);
@endphp
<x-admin-layout :title="$title.' - Classrooms'" :heading="$title">
    @include('admin.protection.partials.theme')
    <div class="protection-shell space-y-5" data-classroom-page>
        <x-ui.page-header :title="$title" :description="$description" :help="$help" icon="graduation-cap" eyebrow="Classrooms and labs" />
        <x-ui.tabs label="Classroom sections" :items="collect($tabs)->reject(fn ($t) => $t['perm'] === 'view' && ! $canRead)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->values()->all()" />
        @if (is_array($classroomError) && ! empty($classroomError['message']))
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-classroom-error data-error-code="{{ $classroomError['code'] ?? '' }}"><p class="font-semibold">{{ $classroomError['message'] }}</p></section>
        @endif
        @if (is_string($classroomStatus) && $classroomStatus !== '')
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-classroom-status>{{ $classroomStatus }}</section>
        @endif
        @if ($classroomOffline > 0)
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" role="status" data-classroom-offline>{{ $classroomOffline }} PC(s) are offline. The command is queued and applies only if they come back online soon.</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
