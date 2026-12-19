@props(['title', 'description' => null, 'help' => null, 'titleIsData' => false])
@php
    // A title that is typed data (a room name) is never translated.
    $headerTitle = $titleIsData ? new \Illuminate\Support\HtmlString('<span translate="no">'.e($title).'</span>') : $title;
    $viewer = auth()->user();
    $tabs = [
        ['label' => 'Rooms now', 'route' => 'admin.classroom.index', 'patterns' => ['admin.classroom.index', 'admin.classroom.room*'], 'perm' => null],
        ['label' => 'Calendar', 'route' => 'admin.classroom.calendar', 'patterns' => ['admin.classroom.calendar*'], 'perm' => 'view'],
        ['label' => 'Bookings', 'route' => 'admin.classroom.timetable', 'patterns' => ['admin.classroom.timetable*'], 'perm' => 'view'],
        ['label' => 'Rooms and PCs', 'route' => 'admin.classroom.rooms', 'patterns' => ['admin.classroom.rooms*'], 'perm' => 'view'],
        ['label' => 'Room profiles', 'route' => 'admin.classroom.profiles', 'patterns' => ['admin.classroom.profiles*'], 'perm' => 'view'],
        ['label' => 'Usage', 'route' => 'admin.classroom.usage', 'patterns' => ['admin.classroom.usage*'], 'perm' => 'view'],
    ];
    $canRead = $viewer && ($viewer->hasPermission('classroom.view') || $viewer->hasPermission('classroom.manage'));
    $classroomError = session('classroom_error');
    $classroomStatus = session('status');
    $classroomOffline = (int) session('classroom_note', 0);
@endphp
<x-admin-layout :title="$title.' - Rooms'" :heading="$title" :title-is-data="$titleIsData">
    @include('admin.protection.partials.theme')
    @include('partials.modern-desk.lg-forms')
    <div class="protection-shell space-y-5 {{ request()->routeIs('admin.classroom.index') ? '' : 'lg-app cr-app' }}" data-classroom-page>
        <x-ui.page-header :title="$headerTitle" :description="$description" :help="$help" icon="graduation-cap" eyebrow="Rooms" />
        <x-ui.tabs label="Room sections" :items="collect($tabs)->reject(fn ($t) => $t['perm'] === 'view' && ! $canRead)->map(fn ($t) => ['label' => $t['label'], 'url' => route($t['route']), 'active' => request()->routeIs(...$t['patterns'])])->values()->all()" />
        @if (is_array($classroomError) && ! empty($classroomError['message']))
            <x-ui.alert tone="danger" data-classroom-error data-error-code="{{ $classroomError['code'] ?? '' }}"><p class="font-semibold">{{ $classroomError['message'] }}</p></x-ui.alert>
        @endif
        @if (is_string($classroomStatus) && $classroomStatus !== '')
            <x-ui.alert tone="success" data-classroom-status>{{ $classroomStatus }}</x-ui.alert>
        @endif
        @if ($classroomOffline > 0)
            <x-ui.alert tone="warning" data-classroom-offline>{{ (int) $classroomOffline === 1 ? '1 PC is offline. The command is queued and applies only if it comes back online soon.' : $classroomOffline.' PCs are offline. The command is queued and applies only if they come back online soon.' }}</x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert tone="danger">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</x-ui.alert>
        @endif
        {{ $slot }}
    </div>
</x-admin-layout>
