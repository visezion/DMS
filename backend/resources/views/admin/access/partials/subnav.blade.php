@php
    $summary = $accessSummary ?? [
        'roles_total' => collect($roles ?? [])->count(),
        'users_total' => collect($users ?? [])->count(),
        'users_active' => collect($users ?? [])->where('is_active', true)->count(),
    ];
    $activeSection = $active ?? 'users';
    $scopeLabel = $tenantScopedMode
        ? ($accessTenantId ? 'Tenant Scope' : 'Platform Scope')
        : 'Standalone';
    $tabs = [
        ['id' => 'users', 'label' => 'Users', 'route' => 'admin.access.users'],
        ['id' => 'roles', 'label' => 'Roles', 'route' => 'admin.access.roles'],
    ];
@endphp

<x-ui.page-header :title="$title" :description="$description" :help="$help ?? null" icon="user-cog">
    <x-ui.badge tone="neutral" :label="$scopeLabel" icon="layers" />
</x-ui.page-header>

@if ($showStats ?? true)
<section class="ds-stats">
    <x-ui.stat label="Users" :value="$summary['users_total']" icon="users" />
    <x-ui.stat label="Active" :value="$summary['users_active']" icon="user-check" />
    <x-ui.stat label="Roles" :value="$summary['roles_total']" icon="shield-check" />
</section>
@endif

<x-ui.tabs label="Access Control sections" :items="collect($tabs)->map(fn ($tab) => [
    'label' => $tab['label'],
    'url' => route($tab['route']),
    'active' => $activeSection === $tab['id'],
    'icon' => $tab['id'] === 'users' ? 'users' : 'shield-check',
])->all()" />
