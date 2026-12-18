<?php

namespace App\Http\Controllers\Web\Access;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AccessPagesController extends Controller
{
    use AuthorizesAdminAccess;

    public function access(): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        return redirect()->route('admin.access.users');
    }

    public function accessUsers(): View
    {
        $this->ensureSuperAdminAccess();

        return view('admin.access.users', $this->accessViewData());
    }

    public function accessCreateUser(): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        return redirect()->route('admin.access.users');
    }

    public function accessRoles(): View
    {
        $this->ensureSuperAdminAccess();

        return view('admin.access.roles', $this->accessViewData());
    }

    public function accessPermissions(): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        return redirect()->route('admin.access.roles');
    }

    private function accessViewData(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();
        $tenantScopedMode = ! (bool) config('dms.standalone_mode', true);

        $roles = Role::query()
            ->with('permissions')
            ->withCount('users')
            ->orderByRaw("CASE WHEN slug = 'super-admin' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();
        $permissions = Permission::query()->orderBy('slug')->get(['id', 'slug', 'name', 'description']);
        $users = User::query()
            ->with(['roles.permissions'])
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'name', 'email', 'is_active', 'mfa_enabled']);

        $staffAssignableRoles = $roles
            ->filter(function (Role $role) use ($tenantId) {
                if ($tenantId === null) {
                    return $role->tenant_id === null;
                }

                return (string) $role->tenant_id === (string) $tenantId;
            })
            ->values();

        return [
            'roles' => $roles,
            'permissions' => $permissions,
            'users' => $users,
            'staffAssignableRoles' => $staffAssignableRoles,
            'accessTenantId' => $tenantId,
            'tenantScopedMode' => $tenantScopedMode,
            'accessSummary' => [
                'roles_total' => (int) $roles->count(),
                'permissions_total' => (int) $permissions->count(),
                'users_total' => (int) $users->count(),
                'users_active' => (int) $users->where('is_active', true)->count(),
            ],
        ];
    }
}
