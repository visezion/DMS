<?php

namespace App\Http\Controllers\Web\Access;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\AuditLogger;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    use AuthorizesAdminAccess;

    public function createRole(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();
        $tenantId = app(TenantContext::class)->tenantId();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9._-]+$/'],
            'description' => ['nullable', 'string', 'max:2000'],
            'permission_ids' => ['nullable', 'array'],
            'permission_ids.*' => ['uuid', 'exists:permissions,id'],
        ], [], ['name' => trans('validation.labels.field_role_name'), 'slug' => trans('validation.labels.field_role_slug'), 'description' => trans('validation.labels.field_description')]);
        $slug = Str::lower(trim((string) $data['slug']));

        $existsQuery = Role::query()->where('slug', $slug);
        if ($tenantId === null) {
            $existsQuery->whereNull('tenant_id');
        } else {
            $existsQuery->where('tenant_id', $tenantId);
        }
        $exists = $existsQuery->exists();
        if ($exists) {
            return back()->withErrors(['slug' => 'Role slug already exists.'])->withInput();
        }

        $role = Role::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => trim((string) $data['name']),
            'slug' => $slug,
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
        ]);

        $role->permissions()->sync($data['permission_ids'] ?? []);

        $auditLogger->log('role.create.web', 'role', $role->id, null, [
            'name' => $role->name,
            'slug' => $role->slug,
            'permission_count' => count($data['permission_ids'] ?? []),
        ], $request->user()?->id);

        return redirect()->route('admin.access.roles')->with('status', 'Role created.');
    }

    public function updateRolePermissions(Request $request, string $roleId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'permission_ids' => ['nullable', 'array'],
            'permission_ids.*' => ['uuid', 'exists:permissions,id'],
        ]);

        $role = Role::query()->findOrFail($roleId);
        if ($role->slug === 'super-admin') {
            return back()->withErrors(['access' => 'super-admin permissions are fixed and cannot be edited here.']);
        }

        $before = $role->permissions()->pluck('permissions.id')->toArray();
        $role->permissions()->sync($data['permission_ids'] ?? []);
        $after = $role->permissions()->pluck('permissions.id')->toArray();

        $auditLogger->log('role.permissions.update.web', 'role', $role->id, [
            'permission_ids' => $before,
        ], [
            'permission_ids' => $after,
        ], $request->user()?->id);

        return redirect()->route('admin.access.roles')->with('status', 'Role permissions updated.');
    }

    public function deleteRole(Request $request, string $roleId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $role = Role::query()->findOrFail($roleId);
        if ($role->slug === 'super-admin') {
            return back()->withErrors(['access' => 'super-admin role cannot be deleted.']);
        }

        $before = $role->toArray();
        $role->permissions()->detach();
        \DB::table('role_user')->where('role_id', $role->id)->delete();
        $role->delete();

        $auditLogger->log('role.delete.web', 'role', $roleId, $before, null, $request->user()?->id);

        return redirect()->route('admin.access.roles')->with('status', 'Role deleted.');
    }
}
