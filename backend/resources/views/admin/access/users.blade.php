<x-admin-layout title="Access Control" heading="Access Control">
    @include('admin.access.partials.subnav', [
        'active' => 'users',
        'showStats' => false,
        'title' => 'Users',
        'description' => 'Staff accounts and roles',
        'help' => 'Create staff accounts from a popup and manage role assignments in gallery view.',
    ])

    @php
        $userCollection = collect($users ?? []);
        $platformUsers = $userCollection->whereNull('tenant_id')->count();
        $tenantUsers = $userCollection->whereNotNull('tenant_id')->count();
        // Without scopes (the standalone default) every card says "Global", so the counters split by role instead of by a scope that is not shown.
        $usersWithoutRole = $userCollection->filter(fn ($user) => $user->roles->isEmpty())->count();
        $activeUsers = $userCollection->where('is_active', true)->count();
        $inactiveUsers = $userCollection->where('is_active', false)->count();
        $superAdminUsers = $userCollection->filter(
            fn ($user) => $user->roles->contains(fn ($role) => (string) $role->slug === 'super-admin')
        )->count();
        $selectedRoleIds = collect(old('role_ids', []))->map(fn ($id) => (string) $id)->all();
        $createUserErrorKeys = ['name', 'email', 'password', 'password_confirmation'];
        if (old('name') !== null || old('email') !== null) {
            $createUserErrorKeys[] = 'role_ids';
        }
        $shouldOpenCreateModal = old('name') !== null
            || old('email') !== null
            || $errors->hasAny($createUserErrorKeys);
        $createUserErrors = collect($createUserErrorKeys)
            ->flatMap(fn ($key) => $errors->get($key))
            ->unique()
            ->values();
        $editingUserId = (string) old('edited_user_id', '');
        $shouldShowUserEditErrors = $editingUserId !== '';
        $userEditErrorKeys = ['display_name', 'login_email', 'new_password', 'new_password_confirmation', 'role_ids'];
        $userEditErrors = collect($userEditErrorKeys)
            ->flatMap(fn ($key) => $errors->get($key))
            ->unique()
            ->values();
    @endphp

    {{-- Modern view only: the badge wall header (partials/modern-desk/access-users); it hides the classic hero and the gallery tools below. --}}
    @include('partials.modern-desk.access-users')

    <x-ui.hero data-ub-classic :tone="$usersWithoutRole > 0 ? 'warning' : 'accent'" icon="users" eyebrow="User overview" title="Admin users" text="Everyone who can sign in to this dashboard, and the roles they hold.">
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <x-ui.stat label="Total Users" :value="$userCollection->count()" icon="users" />
            <x-ui.stat label="Active" :value="$activeUsers" icon="user-check" />
            <x-ui.stat label="Inactive" :value="$inactiveUsers" icon="user-x" :tone="$inactiveUsers > 0 ? 'warning' : null" />
            @if($tenantScopedMode)
                <x-ui.stat label="Platform Users" :value="$platformUsers" icon="layers" />
            @else
                <x-ui.stat label="Users without a role" :value="$usersWithoutRole" icon="user-x" :tone="$usersWithoutRole > 0 ? 'warning' : null" />
            @endif
            <x-ui.stat label="Super Admins" :value="$superAdminUsers" icon="shield-check" />
        </div>
        <x-slot:aside>
            <div class="flex flex-wrap items-center gap-2 lg:justify-end">
                <x-ui.button variant="primary" icon="plus" id="open-access-user-modal">Add User</x-ui.button>
                <x-ui.button icon="shield-check" :href="route('admin.access.roles')">Open Roles</x-ui.button>
            </div>
        </x-slot:aside>
    </x-ui.hero>

    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-ub-wall>
        @if($shouldShowUserEditErrors && $userEditErrors->isNotEmpty())
            <div class="mb-4 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                <p class="font-medium">User update could not be saved.</p>
                <ul class="mt-2 space-y-1 text-xs">
                    @foreach($userEditErrors as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="mb-3 grid gap-2 lg:grid-cols-[auto,1fr,auto] lg:items-center" data-ub-bar>
            <h3 class="font-semibold">User Gallery</h3>
            <p class="text-xs text-slate-500">Open a card to edit the user profile, status, password, and roles.</p>
            <div class="flex items-center justify-end gap-2">
                <button
                    type="button"
                    id="access-users-gallery-toggle"
                    class="inline-flex items-center gap-2 rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white"
                    aria-pressed="true"
                >
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-4 w-4" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1.5"></rect>
                        <rect x="14" y="3" width="7" height="7" rx="1.5"></rect>
                        <rect x="3" y="14" width="7" height="7" rx="1.5"></rect>
                        <rect x="14" y="14" width="7" height="7" rx="1.5"></rect>
                    </svg>
                    <span>Gallery</span>
                </button>
                <button
                    type="button"
                    id="access-users-table-toggle"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700"
                    aria-pressed="false"
                >
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-4 w-4" aria-hidden="true">
                        <path d="M4 6h16"></path>
                        <path d="M4 12h16"></path>
                        <path d="M4 18h16"></path>
                    </svg>
                    <span>Table</span>
                </button>
            </div>
        </div>

        <p class="mb-3 text-xs text-slate-500" data-ub-bar><span>Showing</span> {{ $userCollection->count() }} <span>{{ $userCollection->count() === 1 ? 'user' : 'users' }}</span> @if($tenantScopedMode)| <span>Tenant users</span> {{ $tenantUsers }}@else| <span>Users without a role</span> {{ $usersWithoutRole }}@endif</p>

        <div id="access-users-gallery-view" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4" data-ub-grid>
            @forelse(($users ?? []) as $user)
                @php
                    $userRoleIds = $user->roles->pluck('id')->map(fn ($id) => (string) $id)->all();
                    $assignableRoles = collect($roles ?? [])->filter(function ($role) use ($user) {
                        if ($user->tenant_id === null) {
                            return $role->tenant_id === null;
                        }

                        return (string) $role->tenant_id === (string) $user->tenant_id;
                    })->values();
                    $userInitial = strtoupper(substr(trim((string) $user->name), 0, 1) ?: 'U');
                    $userHasSuperAdmin = $user->roles->contains(fn ($role) => (string) $role->slug === 'super-admin');
                    $statusClass = $user->is_active
                        ? 'bg-emerald-100 text-emerald-700'
                        : 'bg-slate-100 text-slate-700';
                    $isEditingUser = $editingUserId === (string) $user->id;
                    $editDisplayName = $isEditingUser ? old('display_name', $user->name) : $user->name;
                    $editLoginEmail = $isEditingUser ? old('login_email', $user->email) : $user->email;
                    $editRoleIds = $isEditingUser
                        ? collect(old('role_ids', []))->map(fn ($id) => (string) $id)->all()
                        : $userRoleIds;
                    $editIsActive = $isEditingUser ? old('is_active') !== null : (bool) $user->is_active;
                    $isCurrentUser = (int) auth()->id() === (int) $user->id;
                @endphp
                <article id="access-user-card-{{ $user->id }}" class="rounded-xl border border-slate-200 bg-slate-50/50 p-3" data-ub data-ub-on="{{ $user->is_active ? 1 : 0 }}" @if($isCurrentUser) data-ub-self @endif style="--ub-h: {{ crc32((string) $user->id) % 360 }}">
                    {{-- Modern view only: badge decoration (glare that follows the pointer, hologram stripe, MFA light, barcode from the account id). --}}
                    <span class="mu-only mu-ub-glare" aria-hidden="true"></span>
                    <span class="mu-only mu-ub-holo" aria-hidden="true"></span>
                    <span class="mu-only mu-ub-mfa" data-on="{{ $user->mfa_enabled ? 1 : 0 }}"><i aria-hidden="true"></i> <span>{{ $user->mfa_enabled ? 'MFA on' : 'MFA off' }}</span></span>
                    <div class="flex items-start justify-between gap-2" data-ub-id>
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-sky-50 text-xs font-semibold text-sky-700" data-ub-avatar translate="no">
                                    {{ $userInitial }}
                                </span>
                                <div class="min-w-0" data-ub-who>
                                    <h4 class="truncate text-sm font-semibold text-slate-900" translate="no">{{ $user->name }}</h4>
                                    <p class="truncate text-[11px] text-slate-500" translate="no">{{ $user->email }}</p>
                                </div>
                            </div>
                        </div>
                        <x-ui.badge data-ub-status :tone="$user->is_active ? 'success' : 'neutral'" :label="$user->is_active ? 'active' : 'inactive'" />
                    </div>

                    <div class="mt-2 grid grid-cols-2 gap-1.5 text-[11px]" data-ub-facts>
                        <div class="rounded-md border border-slate-200 bg-white px-2 py-1">
                            <p class="text-slate-500">Scope</p>
                            <p class="font-medium text-slate-700">
                                @if($tenantScopedMode)
                                    {{ $user->tenant_id ? 'Tenant' : 'Platform' }}
                                @else
                                    Global
                                @endif
                            </p>
                        </div>
                        <div class="rounded-md border border-slate-200 bg-white px-2 py-1">
                            <p class="text-slate-500">Roles</p>
                            <p class="font-medium text-slate-700">{{ $user->roles->count() }}</p>
                        </div>
                    </div>

                    <div class="mt-2 flex flex-wrap gap-1.5" data-ub-roles>
                        @forelse($user->roles as $role)
                            <span class="rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px] text-slate-700" translate="no">
                                {{ $role->name }}
                            </span>
                        @empty
                            <span class="text-[11px] text-slate-500">No roles assigned</span>
                        @endforelse
                    @if($userHasSuperAdmin)
                        <x-ui.badge tone="danger" label="super-admin" icon="shield-check" />
                    @endif
                    </div>

                    <div class="mt-2 flex items-center justify-between gap-2" data-ub-foot>
                        <p class="text-[11px] text-slate-500">
                            {{ $isCurrentUser ? 'Current session account.' : 'Edit details or remove this account.' }}
                        </p>
                        @if(!$isCurrentUser)
                            <form method="POST" action="{{ route('admin.access.users.delete', $user->id) }}" onsubmit="return confirm('Delete user &quot;{{ $user->email }}&quot;? This removes their access immediately.');">
                                @csrf
                                @method('DELETE')
                                <x-ui.button type="submit" variant="danger" size="sm" icon="trash-2">Delete User</x-ui.button>
                            </form>
                        @endif
                    </div>

                    <details class="mt-2 rounded-md border border-slate-200 bg-white" data-ub-edit {{ $isEditingUser ? 'open' : '' }}>
                        <summary class="cursor-pointer px-2 py-1.5 text-[11px] font-medium text-slate-600">Edit User</summary>
                        <form method="POST" action="{{ route('admin.access.users.update', $user->id) }}" class="grid gap-3 border-t border-slate-200 px-2 py-2">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="edited_user_id" value="{{ $user->id }}">

                            <div class="grid gap-2 md:grid-cols-2">
                                <div class="md:col-span-2">
                                    <label class="text-[11px] font-medium uppercase tracking-[0.16em] text-slate-500">Name</label>
                                    <input
                                        type="text"
                                        name="display_name"
                                        value="{{ $editDisplayName }}"
                                        class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                        required
                                    />
                                </div>
                                <div class="md:col-span-2">
                                    <label class="text-[11px] font-medium uppercase tracking-[0.16em] text-slate-500">Email</label>
                                    <input
                                        type="email"
                                        name="login_email"
                                        value="{{ $editLoginEmail }}"
                                        class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                        required
                                    />
                                </div>
                                <div>
                                    <label class="text-[11px] font-medium uppercase tracking-[0.16em] text-slate-500">New Password</label>
                                    <input
                                        type="password"
                                        name="new_password"
                                        placeholder="Leave blank to keep current"
                                        class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    />
                                </div>
                                <div>
                                    <label class="text-[11px] font-medium uppercase tracking-[0.16em] text-slate-500">Confirm Password</label>
                                    <input
                                        type="password"
                                        name="new_password_confirmation"
                                        placeholder="Repeat new password"
                                        class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    />
                                </div>
                            </div>

                            <label class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] font-medium text-slate-700">
                                <input type="checkbox" name="is_active" value="1" @checked($editIsActive) class="rounded border-slate-300">
                                Active account
                            </label>

                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-[11px] font-medium uppercase tracking-[0.16em] text-slate-500">Roles</p>
                                    <span class="text-[11px] text-slate-500">Uncheck roles to remove access.</span>
                                </div>
                            @forelse($assignableRoles as $role)
                                <label class="flex items-start gap-2 rounded-md border border-slate-200 bg-slate-50 px-2 py-1.5 text-[11px] text-slate-700">
                                    <input type="checkbox" name="role_ids[]" value="{{ $role->id }}" @checked(in_array((string) $role->id, $editRoleIds, true)) class="mt-0.5 rounded border-slate-300">
                                    <span class="min-w-0">
                                        <span class="block font-medium text-slate-900" translate="no">{{ $role->name }}</span>
                                        <span translate="no" class="block font-mono text-[10px] text-slate-500">{{ $role->slug }}</span>
                                    </span>
                                </label>
                            @empty
                                <p class="rounded-md border border-dashed border-slate-200 bg-slate-50 px-2 py-2 text-[11px] text-slate-500">No roles are assignable in this user scope.</p>
                            @endforelse
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] text-slate-500">Save profile, access state, and role changes together.</span>
                                <x-ui.button type="submit" variant="primary" size="sm" icon="check">Save User</x-ui.button>
                            </div>
                        </form>
                    </details>
                    @php
                        // Barcode bars come from a hash of the account id and email (decoration only, reveals nothing).
                        $ubSeed = md5((string) $user->id).md5((string) $user->email);
                        $ubBars = [];
                        $ubX = 0;
                        for ($ubI = 0; $ubI < 26; $ubI++) {
                            $ubW = 1 + (hexdec($ubSeed[$ubI]) % 4);
                            if ($ubI % 2 === 0) {
                                $ubBars[] = [$ubX, $ubW * 0.9];
                            }
                            $ubX += $ubW * 1.1;
                        }
                    @endphp
                    <svg class="mu-only mu-ub-code" viewBox="0 0 80 22" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                        @foreach($ubBars as $ubBar)<rect x="{{ $ubBar[0] }}" y="0" width="{{ $ubBar[1] }}" height="22"></rect>@endforeach
                    </svg>
                </article>
            @empty
                <x-ui.empty class="col-span-full" icon="users" title="No users found" text="Use Add User to create your first admin account.">
                    <x-ui.button variant="primary" icon="plus" data-open-access-user-modal>Add User</x-ui.button>
                </x-ui.empty>
            @endforelse
        </div>

        <div id="access-users-table-view" class="hidden ds-table-wrap" data-ub-table>
            <div class="overflow-x-auto">
                <table class="ds-table">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">User</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">Email</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">Status</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">Scope</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">Roles</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-slate-500">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse(($users ?? []) as $user)
                            @php
                                $tableUserHasSuperAdmin = $user->roles->contains(fn ($role) => (string) $role->slug === 'super-admin');
                            @endphp
                            <tr class="align-top">
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-3">
                                        <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-sky-50 text-xs font-semibold text-sky-700">
                                            {{ strtoupper(substr(trim((string) $user->name), 0, 1) ?: 'U') }}
                                        </span>
                                        <span class="font-medium text-slate-900" translate="no">{{ $user->name }}</span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-slate-600">{{ $user->email }}</td>
                                <td class="px-4 py-3">
                                    <x-ui.badge :tone="$user->is_active ? 'success' : 'neutral'" :label="$user->is_active ? 'active' : 'inactive'" />
                                </td>
                                <td class="px-4 py-3 text-slate-600">
                                    @if($tenantScopedMode)
                                        {{ $user->tenant_id ? 'Tenant' : 'Platform' }}
                                    @else
                                        Global
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap gap-1.5">
                                        @forelse($user->roles as $role)
                                            <span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] text-slate-700" translate="no">
                                                {{ $role->name }}
                                            </span>
                                        @empty
                                            <span class="text-[11px] text-slate-500">No roles assigned</span>
                                        @endforelse
                                        @if($tableUserHasSuperAdmin)
                                            <x-ui.badge tone="danger" label="super-admin" icon="shield-check" />
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap gap-2">
                                        <button
                                            type="button"
                                            data-access-user-card-target="{{ $user->id }}"
                                            class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                                        >
                                            Edit
                                        </button>
                                        @if((int) auth()->id() !== (int) $user->id)
                                            <form method="POST" action="{{ route('admin.access.users.delete', $user->id) }}" onsubmit="return confirm('Delete user &quot;{{ $user->email }}&quot;? This removes their access immediately.');">
                                                @csrf
                                                @method('DELETE')
                                                <x-ui.button type="submit" variant="danger" size="sm" icon="trash-2">Delete</x-ui.button>
                                            </form>
                                        @else
                                            <span class="rounded-md border border-slate-200 bg-slate-50 px-3 py-1.5 text-[11px] text-slate-500">Current session</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-2">
                                    <x-ui.empty icon="users" title="No users found" text="Use Add User to create your first admin account." />
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <div id="access-user-modal" class="{{ $shouldOpenCreateModal ? '' : 'hidden' }} fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4 py-6 backdrop-blur-sm">
        <div class="absolute inset-0" data-access-user-modal-close></div>

        <div class="relative z-10 w-full max-w-3xl overflow-hidden rounded-3xl border border-slate-200 bg-white p-6 shadow-[0_30px_80px_rgba(15,23,42,0.24)]">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-[11px] uppercase tracking-[0.22em] text-slate-500">Create User</p>
                    <h3 class="mt-1 text-2xl font-semibold text-slate-900">Add a staff account</h3>
                    <p class="mt-2 text-sm leading-6 text-slate-600">
                        Create the account, choose active status, and assign roles before closing the popup.
                    </p>
                </div>
                <button type="button" data-access-user-modal-close class="rounded-full border border-slate-200 bg-white p-2 text-slate-500 hover:text-slate-900" aria-label="Close create user modal">
                    <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path d="M6 6l12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </div>

            @if($createUserErrors->isNotEmpty())
                <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                    <p class="font-medium">User could not be created.</p>
                    <ul class="mt-2 space-y-1 text-xs">
                        @foreach($createUserErrors as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.access.users.create') }}" class="mt-5 space-y-5" id="access-create-user-form">
                @csrf
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <label class="text-xs uppercase tracking-[0.18em] text-slate-500">Full Name</label>
                        <input name="name" value="{{ old('name') }}" placeholder="Full name" class="mt-1.5 w-full rounded-2xl border border-slate-300 px-4 py-3" required />
                    </div>
                    <div class="md:col-span-2">
                        <label class="text-xs uppercase tracking-[0.18em] text-slate-500">Email</label>
                        <input name="email" type="email" value="{{ old('email') }}" placeholder="staff@company.local" class="mt-1.5 w-full rounded-2xl border border-slate-300 px-4 py-3" required />
                    </div>
                    <div>
                        <label class="text-xs uppercase tracking-[0.18em] text-slate-500">Password</label>
                        <input name="password" type="password" placeholder="12+ characters" class="mt-1.5 w-full rounded-2xl border border-slate-300 px-4 py-3" required aria-describedby="access-password-hint" />
                        <p id="access-password-hint" class="mt-1 text-xs text-slate-500">At least 12 characters, with letters and numbers.</p>
                    </div>
                    <div>
                        <label class="text-xs uppercase tracking-[0.18em] text-slate-500">Confirm Password</label>
                        <input name="password_confirmation" type="password" placeholder="Repeat password" class="mt-1.5 w-full rounded-2xl border border-slate-300 px-4 py-3" required />
                    </div>
                </div>

                <label class="inline-flex items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', '1')) class="rounded border-slate-300">
                    Active account
                </label>

                <div class="rounded-3xl border border-slate-200 bg-slate-50/70 p-4">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Roles</p>
                            <p class="mt-1 text-sm text-slate-600">Choose one or more roles for this user.</p>
                        </div>
                        <span class="rounded-full border border-slate-200 bg-white px-3 py-1 text-xs text-slate-600">{{ count($selectedRoleIds) }} selected</span>
                    </div>
                    <div class="mt-4 grid gap-3 md:grid-cols-2">
                        @forelse($staffAssignableRoles as $role)
                            <label class="flex items-start gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm">
                                <input type="checkbox" name="role_ids[]" value="{{ $role->id }}" @checked(in_array((string) $role->id, $selectedRoleIds, true)) class="mt-0.5 rounded border-slate-300">
                                <span class="min-w-0">
                                    <span class="block font-medium text-slate-900" translate="no">{{ $role->name }}</span>
                                    <span translate="no" class="block font-mono text-[11px] text-slate-500">{{ $role->slug }}</span>
                                    @if(!empty($role->description))
                                        <span translate="no" class="mt-1 block text-xs text-slate-500">{{ $role->description }}</span>
                                    @endif
                                </span>
                            </label>
                        @empty
                            @if(collect($roles ?? [])->isNotEmpty() && collect($roles ?? [])->every(fn ($r) => (string) $r->slug === 'super-admin'))
                                <p class="text-sm text-slate-500 md:col-span-2" data-only-super-admin>Only the protected Super admin role exists. Create a role first under Roles.</p>
                            @else
                                <p class="text-sm text-slate-500">No roles are available in the current scope.</p>
                            @endif
                        @endforelse
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-2">
                    <x-ui.button data-access-user-modal-close>Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="primary" icon="plus">Create User</x-ui.button>
                </div>
            </form>
        </div>
    </div>

    <script>
        (function () {
            const modal = document.getElementById('access-user-modal');
            const openButtons = Array.from(document.querySelectorAll('#open-access-user-modal, [data-open-access-user-modal]'));
            const closeButtons = Array.from(document.querySelectorAll('[data-access-user-modal-close]'));
            const galleryView = document.getElementById('access-users-gallery-view');
            const tableView = document.getElementById('access-users-table-view');
            const galleryToggle = document.getElementById('access-users-gallery-toggle');
            const tableToggle = document.getElementById('access-users-table-toggle');
            const cardEditButtons = Array.from(document.querySelectorAll('[data-access-user-card-target]'));
            const viewStorageKey = 'dms-access-users-view';

            function setModalState(open) {
                if (!modal) {
                    return;
                }

                modal.classList.toggle('hidden', !open);
                document.body.style.overflow = open ? 'hidden' : '';
            }

            function setView(viewName) {
                const useTable = viewName === 'table';

                if (galleryView) {
                    galleryView.classList.toggle('hidden', useTable);
                }

                if (tableView) {
                    tableView.classList.toggle('hidden', !useTable);
                }

                if (galleryToggle) {
                    galleryToggle.className = useTable
                        ? 'inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700'
                        : 'inline-flex items-center gap-2 rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white';
                    galleryToggle.setAttribute('aria-pressed', useTable ? 'false' : 'true');
                }

                if (tableToggle) {
                    tableToggle.className = useTable
                        ? 'inline-flex items-center gap-2 rounded-lg bg-ink px-3 py-1.5 text-xs font-medium text-white'
                        : 'inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700';
                    tableToggle.setAttribute('aria-pressed', useTable ? 'true' : 'false');
                }

                try {
                    localStorage.setItem(viewStorageKey, useTable ? 'table' : 'gallery');
                } catch (error) {
                }
            }

            openButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    setModalState(true);
                });
            });

            closeButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    setModalState(false);
                });
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                    setModalState(false);
                }
            });

            galleryToggle?.addEventListener('click', function () {
                setView('gallery');
            });

            tableToggle?.addEventListener('click', function () {
                setView('table');
            });

            cardEditButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    const userId = button.getAttribute('data-access-user-card-target');
                    const card = userId ? document.getElementById('access-user-card-' + userId) : null;

                    setView('gallery');

                    if (card) {
                        const details = card.querySelector('details');
                        if (details) {
                            details.setAttribute('open', 'open');
                        }

                        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            });

            if (modal) {
                setModalState(!modal.classList.contains('hidden'));
            }

            let savedView = 'gallery';
            try {
                savedView = localStorage.getItem(viewStorageKey) || 'gallery';
            } catch (error) {
            }
            setView(savedView === 'table' ? 'table' : 'gallery');

            @if($shouldShowUserEditErrors && $editingUserId !== '')
                setView('gallery');
                const editedUserCard = document.getElementById('access-user-card-{{ $editingUserId }}');
                if (editedUserCard) {
                    editedUserCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            @endif
        })();
    </script>
</x-admin-layout>
