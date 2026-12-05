<?php

namespace App\Http\Controllers\Web\Saas;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantController extends Controller
{
    use AuthorizesAdminAccess;

    public function saasDashboard(Request $request): View
    {
        $this->ensurePlatformSuperAdminAccess();

        $activeTenantId = $request->session()->get('active_tenant_id');
        if (! is_string($activeTenantId) || trim($activeTenantId) === '') {
            $activeTenantId = null;
        }

        $tenants = Tenant::query()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'status', 'created_at']);

        $onlineThreshold = now()->subMinutes(2);
        $activeJobStates = ['queued', 'pending', 'acked', 'running'];

        $usersByTenant = DB::table('users')
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $devicesByTenant = DB::table('devices')
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $onlineDevicesByTenant = DB::table('devices')
            ->whereNotNull('tenant_id')
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', $onlineThreshold)
            ->whereNotIn('status', ['pending', 'quarantined'])
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $policiesByTenant = DB::table('policies')
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $activeJobsByTenant = DB::table('jobs')
            ->whereNotNull('tenant_id')
            ->whereIn('status', $activeJobStates)
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $failedJobsByTenant = DB::table('jobs')
            ->whereNotNull('tenant_id')
            ->where('status', 'failed')
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $totalJobsByTenant = DB::table('jobs')
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, count(*) as total')
            ->groupBy('tenant_id')
            ->pluck('total', 'tenant_id');
        $lastAuditByTenant = DB::table('audit_logs')
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, max(created_at) as last_event_at')
            ->groupBy('tenant_id')
            ->pluck('last_event_at', 'tenant_id');

        $tenantRows = $tenants->map(function (Tenant $tenant) use (
            $usersByTenant,
            $devicesByTenant,
            $onlineDevicesByTenant,
            $policiesByTenant,
            $activeJobsByTenant,
            $failedJobsByTenant,
            $totalJobsByTenant,
            $lastAuditByTenant
        ) {
            $tenantId = (string) $tenant->id;

            $tenant->setAttribute('users_count', (int) ($usersByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('devices_count', (int) ($devicesByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('online_devices_count', (int) ($onlineDevicesByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('policies_count', (int) ($policiesByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('jobs_total_count', (int) ($totalJobsByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('jobs_active_count', (int) ($activeJobsByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('jobs_failed_count', (int) ($failedJobsByTenant[$tenantId] ?? 0));
            $tenant->setAttribute('last_audit_at', $lastAuditByTenant[$tenantId] ?? null);

            return $tenant;
        })->values();

        $summary = [
            'tenants_total' => (int) $tenantRows->count(),
            'tenants_active' => (int) $tenantRows->where('status', 'active')->count(),
            'tenants_inactive' => (int) $tenantRows->where('status', '!=', 'active')->count(),
            'users_total' => (int) $tenantRows->sum('users_count'),
            'platform_users' => (int) DB::table('users')->whereNull('tenant_id')->count(),
            'devices_total' => (int) $tenantRows->sum('devices_count'),
            'devices_online' => (int) $tenantRows->sum('online_devices_count'),
            'jobs_total' => (int) $tenantRows->sum('jobs_total_count'),
            'jobs_active' => (int) $tenantRows->sum('jobs_active_count'),
            'jobs_failed' => (int) $tenantRows->sum('jobs_failed_count'),
        ];

        return view('admin.saas-dashboard', [
            'activeTenantId' => $activeTenantId,
            'summary' => $summary,
            'tenants' => $tenantRows,
        ]);
    }

    public function saasTenants(Request $request): View
    {
        $this->ensurePlatformSuperAdminAccess();

        $activeTenantId = $request->session()->get('active_tenant_id');
        if (! is_string($activeTenantId) || trim($activeTenantId) === '') {
            $activeTenantId = null;
        }

        return view('admin.saas-tenants', [
            'activeTenantId' => $activeTenantId,
            // Platform-wide organisation overview: counts span every tenant by design (platform.admin page).
            'tenants' => Tenancy::runAsPlatform(fn () => Tenant::query()
                ->withCount(['users', 'devices', 'policies', 'jobs'])
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderBy('name')
                ->get()),
            'users' => User::query()
                ->withoutGlobalScope('tenant')
                ->orderBy('name')
                ->get(['id', 'tenant_id', 'name', 'email', 'is_active']),
        ]);
    }

    public function createTenant(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensurePlatformSuperAdminAccess();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $slugCandidate = trim((string) ($data['slug'] ?? $data['name']));
        $slug = Str::slug($slugCandidate);
        if ($slug === '') {
            return back()->withErrors(['slug' => 'Tenant slug is invalid.'])->withInput();
        }
        if (Tenant::query()->where('slug', $slug)->exists()) {
            return back()->withErrors(['slug' => 'Tenant slug already exists.'])->withInput();
        }

        $tenant = Tenant::query()->create([
            'id' => (string) Str::uuid(),
            'name' => trim((string) $data['name']),
            'slug' => $slug,
            'status' => $data['status'],
            'settings' => [],
        ]);

        $auditLogger->log('tenant.create.web', 'tenant', $tenant->id, null, [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->status,
        ], $request->user()?->id);

        return back()->with('status', 'Tenant created.');
    }

    public function updateTenant(Request $request, string $tenantId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensurePlatformSuperAdminAccess();

        $tenant = Tenant::query()->findOrFail($tenantId);
        $before = $tenant->toArray();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $slug = Str::slug(trim((string) $data['slug']));
        if ($slug === '') {
            return back()->withErrors(['slug' => 'Tenant slug is invalid.'])->withInput();
        }

        $slugExists = Tenant::query()
            ->where('slug', $slug)
            ->where('id', '!=', $tenant->id)
            ->exists();
        if ($slugExists) {
            return back()->withErrors(['slug' => 'Tenant slug already exists.'])->withInput();
        }

        $tenant->update([
            'name' => trim((string) $data['name']),
            'slug' => $slug,
            'status' => $data['status'],
        ]);

        if ($tenant->status !== 'active' && $request->session()->get('active_tenant_id') === $tenant->id) {
            $request->session()->forget('active_tenant_id');
        }

        $auditLogger->log('tenant.update.web', 'tenant', $tenant->id, $before, $tenant->fresh()?->toArray(), $request->user()?->id);

        return back()->with('status', 'Tenant updated.');
    }

    public function switchTenantContext(Request $request, string $tenantId, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensurePlatformSuperAdminAccess();

        $tenant = Tenant::query()
            ->where('id', $tenantId)
            ->where('status', 'active')
            ->firstOrFail();

        $previous = $request->session()->get('active_tenant_id');
        $request->session()->put('active_tenant_id', $tenant->id);
        $request->session()->forget('platform_all_tenants');

        // A platform operator entering an organisation is always audited (recorded in that organisation's log).
        Tenancy::runForTenant($tenant, fn () => $auditLogger->log('tenant.context.switch', 'tenant', (string) $tenant->id, [
            'previous' => is_string($previous) ? $previous : null,
        ], ['tenant_id' => $tenant->id, 'via' => 'web'], $request->user()?->id));

        return back()->with('status', 'Active tenant switched to '.$tenant->name.'.');
    }

    /**
     * Explicit, audited "all organisations" mode for platform administrators. Without it (and without a selected
     * tenant) a platform user has no tenant context and tenant-scoped pages are refused (fail closed).
     */
    public function clearTenantContext(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensurePlatformSuperAdminAccess();
        $previous = $request->session()->get('active_tenant_id');
        $request->session()->forget('active_tenant_id');
        $request->session()->put('platform_all_tenants', true);

        Tenancy::runAsPlatform(fn () => $auditLogger->log('tenant.context.all', 'tenant', 'all', [
            'previous' => is_string($previous) ? $previous : null,
        ], ['mode' => 'all_organisations', 'via' => 'web'], $request->user()?->id));

        return back()->with('status', 'All-organisations mode is on (audited). Switch to an organisation to work inside it.');
    }

    public function assignUserTenant(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensurePlatformSuperAdminAccess();

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'tenant_id' => ['nullable', 'uuid', Rule::exists('tenants', 'id')],
        ]);

        $user = User::query()->withoutGlobalScope('tenant')->findOrFail((int) $data['user_id']);
        $tenantId = $data['tenant_id'] ?? null;

        if ($user->id === $request->user()?->id && $tenantId !== null) {
            return back()->withErrors(['tenant_id' => 'You cannot move your own platform account into a tenant.']);
        }

        $before = ['tenant_id' => $user->tenant_id];
        $user->forceFill(['tenant_id' => $tenantId])->save();

        $allowedRoleIdsQuery = Role::query()->withoutGlobalScope('tenant');
        if ($tenantId === null) {
            $allowedRoleIdsQuery->whereNull('tenant_id');
        } else {
            $allowedRoleIdsQuery->where('tenant_id', $tenantId);
        }
        $allowedRoleIds = $allowedRoleIdsQuery->pluck('id');

        if ($allowedRoleIds->isEmpty()) {
            DB::table('role_user')->where('user_id', $user->id)->delete();
        } else {
            DB::table('role_user')
                ->where('user_id', $user->id)
                ->whereNotIn('role_id', $allowedRoleIds->all())
                ->delete();
        }

        $auditLogger->log('user.tenant.assign.web', 'user', (string) $user->id, $before, [
            'tenant_id' => $tenantId,
            'kept_role_ids' => $allowedRoleIds->values()->all(),
        ], $request->user()?->id);

        return back()->with('status', 'User tenant assignment updated.');
    }

    private function ensurePlatformSuperAdminAccess(): void
    {
        $this->ensureSuperAdminAccess();
        $user = auth()->user();
        if ($user === null) {
            abort(403, 'Only platform super-admin can manage SaaS tenants.');
        }

        if (empty($user->tenant_id)) {
            return;
        }

        $hasPlatformSuperAdmin = DB::table('users')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->whereNull('users.tenant_id')
            ->where('roles.slug', 'super-admin')
            ->exists();

        abort_if($hasPlatformSuperAdmin, 403, 'Only platform super-admin can manage SaaS tenants.');
    }
}
