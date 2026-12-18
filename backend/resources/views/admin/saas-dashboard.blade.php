<x-admin-layout title="SaaS Dashboard" heading="SaaS SuperAdmin Dashboard">
    @php
        $tenantMap = collect($tenants ?? [])->keyBy('id');
        $activeTenant = $activeTenantId ? $tenantMap->get($activeTenantId) : null;
        $failedJobs = (int) ($summary['jobs_failed'] ?? 0);
    @endphp

    <x-ui.page-header title="SaaS dashboard" description="Totals across tenants" help="Platform-wide totals across tenants, users, devices and jobs." icon="layout-dashboard">
        <x-ui.button variant="primary" icon="building-2" :href="route('admin.saas.tenants')">Open Tenant Management</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero data-sk-context :tone="$activeTenant ? 'success' : 'accent'" icon="building-2" title="Platform Context" text="Scope daily admin operations to a tenant or clear scope for platform-wide actions.">
        <div class="flex flex-wrap items-center gap-3">
            @if($activeTenant)
                <x-ui.badge tone="success" icon="building-2">Active Tenant: <span translate="no">{{ $activeTenant->name }} ({{ $activeTenant->slug }})</span></x-ui.badge>
            @else
                <x-ui.badge tone="neutral" icon="globe">Active Scope: Platform (no tenant filter)</x-ui.badge>
            @endif
            <form method="POST" action="{{ route('admin.saas.tenants.switch.platform') }}">
                @csrf
                <x-ui.button type="submit" variant="secondary" size="sm" icon="globe">Switch To Platform Scope</x-ui.button>
            </form>
        </div>
    </x-ui.hero>

    {{-- Modern view only: the tenant skyline (partials/modern-desk/saas-dashboard); it hides the classic number cards and the fleet table below. --}}
    @include('partials.modern-desk.saas-dashboard')

    <section class="ds-stats" data-sk-classic>
        <x-ui.stat label="Tenants" :value="(int) ($summary['tenants_total'] ?? 0)" :hint="'Active '.(int) ($summary['tenants_active'] ?? 0).' / Inactive '.(int) ($summary['tenants_inactive'] ?? 0)" icon="building-2" />
        <x-ui.stat label="Users" :value="(int) ($summary['users_total'] ?? 0)" :hint="'Platform accounts: '.(int) ($summary['platform_users'] ?? 0)" icon="users" />
        <x-ui.stat label="Devices" :value="(int) ($summary['devices_total'] ?? 0)" :hint="'Online now: '.(int) ($summary['devices_online'] ?? 0)" icon="monitor" />
        <x-ui.stat label="Jobs" :value="(int) ($summary['jobs_total'] ?? 0)" :hint="'Active queue: '.(int) ($summary['jobs_active'] ?? 0)" icon="list-checks" />
        <x-ui.stat label="Failed Jobs" :value="$failedJobs" hint="Review retries and delivery posture." icon="circle-x" :tone="$failedJobs > 0 ? 'danger' : null" />
    </section>

    <x-ui.card data-sk-classic title="Tenant Fleet Monitor" description="Cross-tenant view for operations, health, and quick scope switching." icon="building-2" flush>
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" :href="route('admin.saas.tenants')">Advanced tenant management</x-ui.button>
        </x-slot:actions>
        @if (count($tenants ?? []) === 0)
            <x-ui.empty title="No tenants found." text="Create the first tenant to separate one organization from another." icon="building-2">
                <x-ui.button variant="primary" icon="plus" :href="route('admin.saas.tenants')">Open Tenant Management</x-ui.button>
            </x-ui.empty>
        @else
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>Tenant</th>
                        <th>Status</th>
                        <th>Users / Devices</th>
                        <th>Jobs</th>
                        <th>Last Audit Event</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($tenants ?? []) as $tenant)
                        @php($lastAuditAt = $tenant->last_audit_at ? \Illuminate\Support\Carbon::parse($tenant->last_audit_at) : null)
                        <tr id="tenant-{{ $tenant->id }}">
                            <td class="align-top">
                                <p class="font-medium" translate="no">{{ $tenant->name }}</p>
                                <p class="font-mono text-xs" style="color:var(--ds-muted)" translate="no">{{ $tenant->slug }}</p>
                                <p class="text-xs" style="color:var(--ds-muted)" translate="no">{{ $tenant->id }}</p>
                            </td>
                            <td class="align-top"><x-ui.badge :tone="$tenant->status === 'active' ? 'success' : 'warning'" :icon="$tenant->status === 'active' ? 'circle-check' : 'pause'">{{ $tenant->status }}</x-ui.badge></td>
                            <td class="align-top text-xs">
                                <p>Users: <span class="font-semibold">{{ (int) $tenant->users_count }}</span></p>
                                <p>Devices: <span class="font-semibold">{{ (int) $tenant->devices_count }}</span></p>
                                <p>Online: <span class="font-semibold">{{ (int) $tenant->online_devices_count }}</span></p>
                            </td>
                            <td class="align-top text-xs">
                                <p>Total: <span class="font-semibold">{{ (int) $tenant->jobs_total_count }}</span></p>
                                <p>Active: <span class="font-semibold">{{ (int) $tenant->jobs_active_count }}</span></p>
                                <p>Failed: <span class="font-semibold {{ (int) $tenant->jobs_failed_count > 0 ? 'text-rose-700' : '' }}">{{ (int) $tenant->jobs_failed_count }}</span></p>
                            </td>
                            <td class="align-top text-xs">
                                @if($lastAuditAt)
                                    <p>{{ $lastAuditAt->diffForHumans() }}</p>
                                    <p style="color:var(--ds-muted)">{{ $lastAuditAt->format('Y-m-d H:i:s') }}</p>
                                @else
                                    <p style="color:var(--ds-muted)">No events</p>
                                @endif
                            </td>
                            <td class="align-top">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if($activeTenantId === $tenant->id)
                                        <x-ui.badge tone="info" icon="circle-check">active context</x-ui.badge>
                                    @elseif($tenant->status !== 'active')
                                        <x-ui.badge tone="neutral" icon="pause">inactive tenant</x-ui.badge>
                                    @else
                                        <form method="POST" action="{{ route('admin.saas.tenants.switch', $tenant->id) }}">
                                            @csrf
                                            <x-ui.button type="submit" variant="secondary" size="sm">Switch Context</x-ui.button>
                                        </form>
                                    @endif
                                    <x-ui.button variant="ghost" size="sm" :href="route('admin.saas.tenants').'#tenant-'.$tenant->id">Manage</x-ui.button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-ui.card>
</x-admin-layout>
