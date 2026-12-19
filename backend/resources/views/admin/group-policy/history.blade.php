<x-admin-layout title="Group Policy history" heading="Group Policy">
    <div class="space-y-5" data-gpo-history-page>
        @include('admin.group-policy.partials.subnav', ['title' => 'Group Policy history', 'description' => 'Every change made from DMS', 'icon' => 'history'])
        @include('partials.modern-desk.gpo-history', ['changes' => $changes, 'actors' => $actors])
        <div data-gl-classic>
        @include('admin.group-policy.partials.history-table', ['changes' => $changes, 'actors' => $actors])
        </div>
        {{ $changes->links() }}
    </div>
</x-admin-layout>
