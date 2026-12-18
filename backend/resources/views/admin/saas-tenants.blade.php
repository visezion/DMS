<x-admin-layout title="SaaS Tenants" heading="SaaS Tenant Administration">
    @php
        $tenantMap = collect($tenants ?? [])->keyBy('id');
        $activeTenant = $activeTenantId ? $tenantMap->get($activeTenantId) : null;
    @endphp

    <x-ui.page-header title="SaaS tenants" description="Create and switch tenants" help="Create tenants and choose which tenant scope the platform super-admin works in." icon="building-2">
        <x-ui.button variant="secondary" icon="layout-dashboard" :href="route('admin.saas.dashboard')">Back To SaaS Dashboard</x-ui.button>
    </x-ui.page-header>

    {{-- Modern view only: the departures board header (partials/modern-desk/saas-tenants); the tenants card below becomes the board itself. --}}
    @include('partials.modern-desk.saas-tenants')

    <div class="grid gap-4 xl:grid-cols-3" data-bd-top>
        <x-ui.hero data-bd-context :tone="$activeTenant ? 'success' : 'accent'" icon="building-2" title="Platform Context" text="Choose which tenant scope the platform super-admin operates under in daily admin pages." class="xl:col-span-2">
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

        <x-ui.card data-bd-create title="Create Tenant" icon="plus">
            <form method="POST" action="{{ route('admin.saas.tenants.create') }}" class="space-y-3">
                @csrf
                <div class="ds-field">
                    <label class="ds-label">Tenant Name</label>
                    <input name="name" value="{{ old('name') }}" required class="ds-input" placeholder="Acme Corporation">
                </div>
                <div class="ds-field">
                    <label class="ds-label">Slug</label>
                    <input name="slug" value="{{ old('slug') }}" class="ds-input" placeholder="acme-corp">
                </div>
                <div class="ds-field">
                    <label class="ds-label">Status</label>
                    <select name="status" class="ds-select">
                        <option value="active" @selected(old('status', 'active') === 'active')>active</option>
                        <option value="inactive" @selected(old('status') === 'inactive')>inactive</option>
                    </select>
                </div>
                <x-ui.button type="submit" variant="primary" icon="plus" class="w-full">Create Tenant</x-ui.button>
            </form>
        </x-ui.card>
    </div>

    <x-ui.card data-bd-board title="Tenants" icon="building-2" flush>
        @if (count($tenants ?? []) === 0)
            <x-ui.empty title="No tenants found." text="Use the form above to create the first tenant." icon="building-2" />
        @else
        <div class="ds-table-wrap">
            <table class="ds-table" data-bd-table>
                <thead>
                    <tr>
                        <th>Tenant</th>
                        <th>Status</th>
                        <th>Usage</th>
                        <th>Context</th>
                        <th>Manage</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($tenants ?? []) as $tenant)
                        <tr id="tenant-{{ $tenant->id }}" data-bd-row data-bd-state="{{ $tenant->status === 'active' ? 'active' : 'hold' }}" style="--bd-r: {{ min($loop->index, 14) }}">
                            <td class="align-top" data-bd-c="tenant">
                                {{-- Modern view only: the name on split-flap tiles (the real name below stays for screen readers). --}}
                                <span class="mu-only mu-bd-flap" aria-hidden="true" translate="no">@foreach(mb_str_split(mb_strtoupper(\Illuminate\Support\Str::limit((string) $tenant->name, 18, ''))) as $bdK => $bdCh)<i style="--c: {{ $bdK }}">{{ trim($bdCh) }}</i>@endforeach</span>
                                <p class="font-medium" translate="no" data-bd-plain>{{ $tenant->name }}</p>
                                <p class="font-mono text-xs" style="color:var(--ds-muted)" translate="no">{{ $tenant->slug }}</p>
                                <p class="text-xs" style="color:var(--ds-muted)">ID: <span translate="no">{{ $tenant->id }}</span></p>
                            </td>
                            <td class="align-top" data-bd-c="status">
                                @php
                                    // The state word in the user's language, upper-cased the Turkish way (i becomes İ) for the tiles.
                                    $bdStatus = \App\Support\Admin\UiText::t((string) $tenant->status);
                                    $bdStatus = mb_strtoupper(app()->getLocale() === 'tr' ? strtr($bdStatus, ['i' => 'İ', 'ı' => 'I']) : $bdStatus);
                                @endphp
                                <span class="mu-only mu-bd-flap mu-bd-flap--status" aria-hidden="true" translate="no">@foreach(mb_str_split($bdStatus) as $bdK => $bdCh)<i style="--c: {{ $bdK }}">{{ trim($bdCh) }}</i>@endforeach</span>
                                <x-ui.badge data-bd-plain :tone="$tenant->status === 'active' ? 'success' : 'warning'" :icon="$tenant->status === 'active' ? 'circle-check' : 'pause'">{{ $tenant->status }}</x-ui.badge>
                            </td>
                            <td class="align-top text-xs" data-bd-c="usage">
                                <p>Users: <span class="font-semibold">{{ (int) $tenant->users_count }}</span></p>
                                <p>Devices: <span class="font-semibold">{{ (int) $tenant->devices_count }}</span></p>
                                <p>Policies: <span class="font-semibold">{{ (int) $tenant->policies_count }}</span></p>
                                <p>Jobs: <span class="font-semibold">{{ (int) $tenant->jobs_count }}</span></p>
                            </td>
                            <td class="align-top" data-bd-c="context">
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
                            </td>
                            <td class="align-top" data-bd-c="manage">
                                <form method="POST" action="{{ route('admin.saas.tenants.update', $tenant->id) }}" class="space-y-2">
                                    @csrf
                                    @method('PATCH')
                                    <input name="name" value="{{ old('name', $tenant->name) }}" class="ds-input" placeholder="Tenant name">
                                    <input name="slug" value="{{ old('slug', $tenant->slug) }}" class="ds-input font-mono" placeholder="tenant-slug">
                                    <select name="status" class="ds-select">
                                        <option value="active" @selected($tenant->status === 'active')>active</option>
                                        <option value="inactive" @selected($tenant->status !== 'active')>inactive</option>
                                    </select>
                                    <x-ui.button type="submit" variant="secondary" size="sm" icon="check" class="w-full">Save</x-ui.button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-ui.card>

    <x-ui.card data-bd-assign title="User To Tenant Assignment" description="Assign users to a tenant or keep them in platform scope. When changed, roles from other tenant scopes are removed automatically." icon="users" flush>
        @if (count($users ?? []) === 0)
            <x-ui.empty title="No users found." icon="users" />
        @else
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Current Scope</th>
                        <th>Assign</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($users ?? []) as $user)
                        <tr>
                            <td class="align-top">
                                <p class="font-medium" translate="no">{{ $user->name }}</p>
                                <p class="text-xs" style="color:var(--ds-muted)" translate="no">{{ $user->email }}</p>
                                <x-ui.badge :tone="$user->is_active ? 'success' : 'danger'" :icon="$user->is_active ? 'circle-check' : 'circle-x'">{{ $user->is_active ? 'active' : 'inactive' }}</x-ui.badge>
                            </td>
                            <td class="align-top">
                                @php($scopeTenant = $user->tenant_id ? $tenantMap->get($user->tenant_id) : null)
                                @if($scopeTenant)
                                    <x-ui.badge tone="success" icon="building-2"><span translate="no">{{ $scopeTenant->name }}</span></x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral" icon="globe">platform</x-ui.badge>
                                @endif
                            </td>
                            <td class="align-top">
                                <form method="POST" action="{{ route('admin.saas.users.tenant.assign') }}" class="flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $user->id }}">
                                    <select name="tenant_id" class="ds-select" style="min-width:12rem;width:auto">
                                        <option value="">platform</option>
                                        @foreach(($tenants ?? []) as $tenant)
                                            <option value="{{ $tenant->id }}" translate="no" @selected($user->tenant_id === $tenant->id)>
                                                {{ $tenant->name }} ({{ $tenant->slug }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-ui.button type="submit" variant="secondary" size="sm">Update</x-ui.button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-ui.card>
</x-admin-layout>
