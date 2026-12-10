<?php

namespace App\Http\Controllers\Web\Access;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    use AuthorizesAdminAccess;

    public function updateUser(Request $request, int $userId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $user = User::query()->findOrFail($userId);
        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:255'],
            'login_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'new_password' => ['nullable', 'string', 'confirmed', Password::min(12)->letters()->numbers()],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['uuid', 'exists:roles,id'],
            'is_active' => ['nullable', 'boolean'],
            'edited_user_id' => ['nullable', 'integer'],
        ]);

        $requestedRoleIds = collect($data['role_ids'] ?? [])->values();
        $roleQuery = Role::query()->whereIn('id', $requestedRoleIds);
        if ($user->tenant_id === null) {
            $roleQuery->whereNull('tenant_id');
        } else {
            $roleQuery->where('tenant_id', $user->tenant_id);
        }
        $roleIds = $roleQuery->pluck('id')->values();
        if ($requestedRoleIds->count() !== $roleIds->count()) {
            return back()->withErrors(['role_ids' => 'One or more selected roles are outside the user scope.'])->withInput();
        }

        $updatedIsActive = (bool) ($data['is_active'] ?? false);
        if ((int) ($request->user()?->id ?? 0) === (int) $user->id && ! $updatedIsActive) {
            return back()->withErrors(['display_name' => 'You cannot deactivate your own account.'])->withInput();
        }

        $requestedRoleSlugs = Role::query()
            ->whereIn('id', $roleIds)
            ->pluck('slug')
            ->map(fn ($slug) => (string) $slug)
            ->all();
        $removingPlatformSuperAdmin = $user->tenant_id === null
            && $user->roles()->where('slug', 'super-admin')->exists()
            && (! in_array('super-admin', $requestedRoleSlugs, true) || ! $updatedIsActive);
        if ($removingPlatformSuperAdmin && ! $this->hasOtherPlatformSuperAdmin($user->id)) {
            return back()->withErrors(['role_ids' => 'At least one active platform super-admin must remain assigned.'])->withInput();
        }

        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => (bool) $user->is_active,
            'role_ids' => $user->roles()->pluck('roles.id')->toArray(),
        ];

        $updates = [
            'name' => trim((string) $data['display_name']),
            'email' => strtolower((string) $data['login_email']),
            'is_active' => $updatedIsActive,
        ];
        if (filled($data['new_password'] ?? null)) {
            $updates['password'] = $data['new_password'];
        }

        $user->update($updates);
        $user->roles()->sync($roleIds->all());
        $user->refresh();

        $after = [
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => (bool) $user->is_active,
            'role_ids' => $user->roles()->pluck('roles.id')->toArray(),
        ];

        $auditLogger->log('user.update.web', 'user', (string) $user->id, $before, $after, $request->user()?->id);

        return redirect()->route('admin.access.users')->with('status', 'User updated.');
    }

    public function assignUserRoles(Request $request, int $userId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['uuid', 'exists:roles,id'],
        ]);

        $user = User::query()->findOrFail($userId);
        $requestedRoleIds = collect($data['role_ids'] ?? [])->values();
        $roleQuery = Role::query()->whereIn('id', $requestedRoleIds);
        if ($user->tenant_id === null) {
            $roleQuery->whereNull('tenant_id');
        } else {
            $roleQuery->where('tenant_id', $user->tenant_id);
        }
        $roleIds = $roleQuery->pluck('id')->values();
        if ($requestedRoleIds->count() !== $roleIds->count()) {
            return back()->withErrors(['role_ids' => 'One or more selected roles are outside the user scope.'])->withInput();
        }

        $requestedRoleSlugs = Role::query()
            ->whereIn('id', $roleIds)
            ->pluck('slug')
            ->map(fn ($slug) => (string) $slug)
            ->all();
        $removingPlatformSuperAdmin = $user->tenant_id === null
            && ! in_array('super-admin', $requestedRoleSlugs, true)
            && $user->roles()->where('slug', 'super-admin')->exists();
        if ($removingPlatformSuperAdmin && ! $this->hasOtherPlatformSuperAdmin($user->id)) {
            return back()->withErrors(['role_ids' => 'At least one platform super-admin must remain assigned.'])->withInput();
        }

        $before = $user->roles()->pluck('roles.id')->toArray();
        $user->roles()->sync($roleIds->all());
        $after = $user->roles()->pluck('roles.id')->toArray();

        $auditLogger->log('user.roles.assign.web', 'user', (string) $user->id, [
            'role_ids' => $before,
        ], [
            'role_ids' => $after,
        ], $request->user()?->id);

        return redirect()->route('admin.access.users')->with('status', 'User roles updated.');
    }

    public function deleteUser(Request $request, int $userId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $user = User::query()->with('roles')->findOrFail($userId);
        if ((int) ($request->user()?->id ?? 0) === (int) $user->id) {
            return back()->withErrors(['display_name' => 'You cannot delete your own account.']);
        }

        $isPlatformSuperAdmin = $user->tenant_id === null
            && $user->roles->contains(fn ($role) => (string) $role->slug === 'super-admin');
        if ($isPlatformSuperAdmin && ! $this->hasOtherPlatformSuperAdmin($user->id)) {
            return back()->withErrors(['role_ids' => 'At least one active platform super-admin must remain assigned.']);
        }

        $before = $user->toArray();
        $before['role_ids'] = $user->roles->pluck('id')->toArray();

        DB::table('role_user')->where('user_id', $user->id)->delete();
        $user->delete();

        $auditLogger->log('user.delete.web', 'user', (string) $userId, $before, null, $request->user()?->id);

        return redirect()->route('admin.access.users')->with('status', 'User deleted.');
    }

    public function createStaffUser(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();
        $tenantId = app(TenantContext::class)->tenantId();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->letters()->numbers()],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['uuid', 'exists:roles,id'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $requestedRoleIds = collect($data['role_ids'] ?? [])->values();
        $roleQuery = Role::query()->whereIn('id', $requestedRoleIds);
        if ($tenantId === null) {
            $roleQuery->whereNull('tenant_id');
        } else {
            $roleQuery->where('tenant_id', $tenantId);
        }
        $roleIds = $roleQuery->pluck('id')->values();
        if ($requestedRoleIds->count() !== $roleIds->count()) {
            return back()->withErrors(['role_ids' => 'One or more roles are outside the active tenant scope.'])->withInput();
        }

        $user = User::query()->create([
            'name' => $data['name'],
            'email' => strtolower((string) $data['email']),
            'password' => $data['password'],
            'tenant_id' => $tenantId,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        $user->roles()->sync($roleIds->all());

        $auditLogger->log('user.create.staff.web', 'user', (string) $user->id, null, [
            'email' => $user->email,
            'is_active' => $user->is_active,
            'role_ids' => $roleIds->all(),
        ], $request->user()?->id);

        return redirect()->route('admin.access.users')->with('status', $roleIds->isEmpty()
            ? 'Staff account created without a role: it can sign in but sees nothing until you give it a role.'
            : 'Staff account created and roles assigned.');
    }

    private function hasOtherPlatformSuperAdmin(int $excludedUserId): bool
    {
        return DB::table('users')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->whereNull('users.tenant_id')
            ->where('roles.slug', 'super-admin')
            ->where('users.id', '!=', $excludedUserId)
            ->exists();
    }
}
