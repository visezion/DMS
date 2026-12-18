<?php

use App\Http\Controllers\Web\AdminAuthController;
use App\Http\Controllers\Web\AdminAutonomousResponseController;
use App\Http\Controllers\Web\Access\AccessPagesController;
use App\Http\Controllers\Web\Access\RoleController;
use App\Http\Controllers\Web\Access\UserController;
use App\Http\Controllers\Web\Agent\AgentController;
use App\Http\Controllers\Web\Agent\AgentDeliveryController;
use App\Http\Controllers\Web\Agent\AgentReleaseController;
use App\Http\Controllers\Web\Audit\AuditController;
use App\Http\Controllers\Web\Dashboard\DashboardController;
use App\Http\Controllers\Web\Devices\AssetInventoryController;
use App\Http\Controllers\Web\Devices\DeviceController;
use App\Http\Controllers\Web\Docs\DocsController;
use App\Http\Controllers\Web\GettingStartedController;
use App\Http\Controllers\Web\Groups\GroupController;
use App\Http\Controllers\Web\Jobs\JobController;
use App\Http\Controllers\Web\Notes\NoteController;
use App\Http\Controllers\Web\Packages\PackageController;
use App\Http\Controllers\Web\Policies\PolicyCatalogController;
use App\Http\Controllers\Web\Policies\PolicyController;
use App\Http\Controllers\Web\Policies\PrivilegedExecutionController;
use App\Http\Controllers\Web\Profile\ProfileController;
use App\Http\Controllers\Web\Saas\TenantController;
use App\Http\Controllers\Web\Security\HardeningController;
use App\Http\Controllers\Web\Security\OpsController;
use App\Http\Controllers\Web\Settings\BrandingController;
use App\Http\Controllers\Web\Settings\SettingsController;
use App\Http\Controllers\Web\AdminEndpointIntelligenceController;
use App\Http\Controllers\Web\Protection\ProtectionActionController;
use App\Http\Controllers\Web\Protection\ProtectionDeviceController;
use App\Http\Controllers\Web\Protection\ProtectionEventController;
use App\Http\Controllers\Web\Protection\ProtectionOverviewController;
use App\Http\Controllers\Web\Protection\ProtectionPolicyController;
use App\Http\Controllers\Web\Protection\ProtectionRecoveryController;
use App\Http\Controllers\Web\Protection\ProtectionReleaseController;
use App\Http\Controllers\Web\Protection\ProtectionScheduleController;
use App\Http\Controllers\Web\Protection\ProtectionSettingsController;
use Illuminate\Support\Facades\Route;

$standaloneMode = (bool) config('dms.standalone_mode', true);

Route::view('/', 'welcome');
Route::get('/uploads/{kind}/{file}', [\App\Http\Controllers\Web\UploadedAssetController::class, 'show'])->where('file', '[A-Za-z0-9][A-Za-z0-9._-]*')->name('uploads.show');
Route::get('/login', function () {
    return redirect()->route('admin.login');
})->name('login');

Route::middleware('guest')->group(function () use ($standaloneMode) {
    if (! $standaloneMode) {
        Route::get('/admin/signup', [AdminAuthController::class, 'registerForm'])->name('admin.signup');
        Route::post('/admin/signup', [AdminAuthController::class, 'register'])->middleware('throttle:self-signup')->name('admin.signup.submit');
    }
    Route::get('/admin/login', [AdminAuthController::class, 'loginForm'])->name('admin.login');
    Route::post('/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login')->name('admin.login.submit');
    Route::post('/admin/login/language', [AdminAuthController::class, 'guestLocale'])->name('admin.login.language');
    Route::get('/admin/login/captcha-refresh', [AdminAuthController::class, 'refreshCaptcha'])->name('admin.login.captcha.refresh');
    Route::get('/admin/login/mfa', [AdminAuthController::class, 'mfaForm'])->name('admin.login.mfa.form');
    Route::post('/admin/login/mfa', [AdminAuthController::class, 'verifyMfa'])->middleware('throttle:admin-login')->name('admin.login.mfa.verify');
    Route::post('/admin/login/mfa/cancel', [AdminAuthController::class, 'cancelMfa'])->name('admin.login.mfa.cancel');
});

Route::middleware('auth')->prefix('admin')->name('admin.')->whereUuid('deviceId')->group(function () use ($standaloneMode) {
    Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');

    Route::get('/', [DashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/overview/export', [DashboardController::class, 'exportReport'])->name('dashboard.export');
    // The Command Center page was removed: its board is the modern Overview and its Fleet orbit is on the Groups page. Old bookmarks land on the Overview.
    Route::redirect('/command-center', '/admin');

    Route::get('/devices', [DeviceController::class, 'devices'])->middleware('permission:devices.read')->name('devices');
    Route::get('/assets', [AssetInventoryController::class, 'assetsOverview'])->middleware('permission:devices.read')->name('assets');
    Route::get('/assets/hardware', [AssetInventoryController::class, 'assetsHardwareInventory'])->middleware('permission:devices.read')->name('assets.hardware');
    Route::get('/assets/software', [AssetInventoryController::class, 'assetsSoftwareInventory'])->middleware('permission:devices.read')->name('assets.software');
    Route::get('/assets/clients', [AssetInventoryController::class, 'assetsClientManagement'])->middleware('permission:devices.read')->name('assets.clients');
    Route::get('/enroll-devices', [DeviceController::class, 'enrollDevices'])->middleware('permission:devices.write')->name('enroll-devices');
    Route::get('/devices/{deviceId}', [DeviceController::class, 'deviceDetail'])->middleware('permission:devices.read')->name('devices.show');
    Route::get('/devices/{deviceId}/live', [DeviceController::class, 'deviceDetailLive'])->middleware('permission:devices.read')->name('devices.live');
    Route::patch('/devices/{deviceId}', [DeviceController::class, 'updateDevice'])->middleware('permission:devices.write')->name('devices.update');
    Route::delete('/devices/{deviceId}', [DeviceController::class, 'deleteDevice'])->middleware('permission:devices.write')->name('devices.delete');
    Route::post('/devices/{deviceId}/force-delete', [DeviceController::class, 'forceDeleteDevice'])->middleware('permission:devices.write')->name('devices.force-delete');
    Route::delete('/devices/{deviceId}/policy-assignments/{assignmentId}', [DeviceController::class, 'removeDevicePolicyAssignment'])->middleware('permission:devices.write')->name('devices.policies.remove');
    Route::post('/devices/{deviceId}/packages/uninstall', [DeviceController::class, 'uninstallDevicePackage'])->middleware('permission:devices.write')->name('devices.packages.uninstall');
    Route::post('/devices/{deviceId}/agent/uninstall', [DeviceController::class, 'uninstallDeviceAgent'])->middleware('permission:devices.write')->name('devices.agent.uninstall');
    Route::get('/devices/{deviceId}/remove-from-dms', [\App\Http\Controllers\Web\Devices\DeviceDecommissionController::class, 'review'])->middleware('permission:devices.decommission')->name('devices.decommission.review');
    Route::post('/devices/{deviceId}/remove-from-dms', [\App\Http\Controllers\Web\Devices\DeviceDecommissionController::class, 'start'])->middleware(['permission:devices.decommission', 'throttle:10,1'])->name('devices.decommission.start');
    Route::get('/devices/{deviceId}/remove-from-dms/{runId}', [\App\Http\Controllers\Web\Devices\DeviceDecommissionController::class, 'show'])->middleware('permission:devices.decommission')->name('devices.decommission.show');
    Route::post('/devices/{deviceId}/remove-from-dms/{runId}/{action}', [\App\Http\Controllers\Web\Devices\DeviceDecommissionController::class, 'act'])->middleware('permission:devices.decommission')->where('action', 'retry|skip|cancel')->name('devices.decommission.act');
    Route::post('/devices/{deviceId}/reboot', [DeviceController::class, 'rebootDevice'])->middleware('permission:devices.write')->name('devices.reboot');
    Route::post('/devices/{deviceId}/reenroll', [DeviceController::class, 'reenrollDevice'])->middleware('permission:devices.write')->name('devices.reenroll');
    Route::post('/devices/enrollment-token', [DeviceController::class, 'createEnrollmentToken'])->middleware('permission:devices.write')->name('devices.enrollment-token');

    Route::get('/groups', [GroupController::class, 'groups'])->middleware('permission:groups.read')->name('groups');
    Route::get('/groups/create', [GroupController::class, 'groupsCreate'])->middleware('permission:groups.write')->name('groups.create-page');
    Route::get('/groups/{groupId}', [GroupController::class, 'groupDetail'])->middleware('permission:groups.read')->name('groups.show');
    Route::post('/groups', [GroupController::class, 'createGroup'])->middleware('permission:groups.write')->name('groups.create');
    Route::delete('/groups/{groupId}', [GroupController::class, 'deleteGroup'])->middleware('permission:groups.write')->name('groups.delete');
    Route::post('/groups/bulk-assign', [GroupController::class, 'bulkAssignGroupMembers'])->middleware('permission:groups.write')->name('groups.bulk-assign');
    Route::post('/groups/{groupId}/members', [GroupController::class, 'addGroupMember'])->middleware('permission:groups.write')->name('groups.members.add');
    Route::post('/groups/{groupId}/dynamic-rule', [GroupController::class, 'saveDynamicRule'])->middleware(['permission:groups.write', 'throttle:20,1'])->name('groups.dynamic.save');
    Route::post('/groups/{groupId}/dynamic-sync', [GroupController::class, 'syncDynamic'])->middleware(['permission:groups.write', 'throttle:10,1'])->name('groups.dynamic.sync');
    Route::delete('/groups/{groupId}/members/{deviceId}', [GroupController::class, 'removeGroupMember'])->middleware('permission:groups.write')->name('groups.members.remove');
    Route::post('/groups/{groupId}/kiosk-lockdown', [GroupController::class, 'applyGroupKioskLockdown'])->middleware('permission:groups.write')->name('groups.kiosk-lockdown');
    Route::post('/groups/{groupId}/policy-assignments', [GroupController::class, 'addGroupPolicyAssignment'])->middleware('permission:groups.write')->name('groups.policies.add');
    Route::delete('/groups/{groupId}/policy-assignments/{assignmentId}', [GroupController::class, 'removeGroupPolicyAssignment'])->middleware('permission:groups.write')->name('groups.policies.remove');
    Route::post('/groups/{groupId}/package-assignments', [GroupController::class, 'addGroupPackageAssignment'])->middleware('permission:groups.write')->name('groups.packages.add');
    Route::delete('/groups/{groupId}/package-assignments/{jobId}', [GroupController::class, 'removeGroupPackageAssignment'])->middleware('permission:groups.write')->name('groups.packages.remove');

    Route::get('/packages', [PackageController::class, 'packages'])->middleware('permission:packages.read')->name('packages');
    Route::get('/packages/icon/windows-store', [PackageController::class, 'packageWindowsStoreIcon'])->middleware('permission:packages.read')->name('packages.icon.windows-store');
    Route::post('/packages/hash-from-uri', [PackageController::class, 'packageSha256FromUri'])->middleware('permission:packages.write')->name('packages.hash-from-uri');
    // Before /packages/{packageId}: "catalog" and "import-url" are not package ids.
    Route::get('/packages/catalog', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'catalog'])->middleware('permission:packages.read')->name('packages.catalog');
    Route::post('/packages/catalog/add', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'add'])->middleware('permission:packages.write')->name('packages.catalog.add');
    Route::post('/packages/catalog/winget', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'addWinget'])->middleware('permission:packages.write')->name('packages.catalog.winget');
    Route::post('/packages/catalog/winget-index', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'refreshWingetIndex'])->middleware(['permission:packages.write', 'throttle:6,10'])->name('packages.catalog.winget-index');
    Route::get('/packages/import-url', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'importForm'])->middleware('permission:packages.write')->name('packages.import.form');
    Route::post('/packages/import-url', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'importStart'])->middleware(['permission:packages.write', 'throttle:10,1'])->name('packages.import.start');
    Route::get('/packages/import-url/{importId}/status', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'importStatus'])->middleware('permission:packages.write')->name('packages.import.status');
    Route::post('/packages/import-url/{importId}/confirm', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'importConfirm'])->middleware('permission:packages.write')->name('packages.import.confirm');
    Route::post('/packages/import-url/{importId}/discard', [\App\Http\Controllers\Web\Packages\AppCatalogController::class, 'importDiscard'])->middleware('permission:packages.write')->name('packages.import.discard');
    Route::get('/packages/{packageId}', [PackageController::class, 'packageDetail'])->middleware('permission:packages.read')->name('packages.show');
    Route::post('/packages', [PackageController::class, 'createPackage'])->middleware('permission:packages.write')->name('packages.create');
    Route::post('/packages/{packageId}/versions', [PackageController::class, 'createPackageVersion'])->middleware('permission:packages.write')->name('packages.versions.create');
    Route::delete('/packages/{packageId}', [PackageController::class, 'deletePackage'])->middleware('permission:packages.write')->name('packages.delete');
    Route::delete('/packages/{packageId}/versions/{versionId}', [PackageController::class, 'deletePackageVersion'])->middleware('permission:packages.write')->name('packages.versions.delete');
    Route::post('/packages/versions/{versionId}/deploy', [PackageController::class, 'deployPackageVersion'])->middleware('permission:packages.write')->name('packages.versions.deploy');

    Route::get('/policies', [PolicyController::class, 'policies'])->middleware('permission:policies.read')->name('policies');
    Route::get('/policy-categories', [PolicyCatalogController::class, 'policyCategoriesPage'])->middleware('permission:policies.read')->name('policy-categories');
    Route::get('/policies/{policyId}', [PolicyController::class, 'policyDetail'])->middleware('permission:policies.read')->name('policies.show');
    Route::post('/policies', [PolicyController::class, 'createPolicy'])->middleware('permission:policies.write')->name('policies.create');
    Route::get('/catalog', [PolicyCatalogController::class, 'catalog'])->middleware('permission:policies.read')->name('catalog');
    Route::post('/policies/catalog', [PolicyCatalogController::class, 'createPolicyCatalogPreset'])->middleware('permission:policies.write')->name('policies.catalog.create');
    Route::patch('/policies/catalog/{catalogKey}', [PolicyCatalogController::class, 'updatePolicyCatalogPreset'])->middleware('permission:policies.write')->name('policies.catalog.update');
    Route::delete('/policies/catalog/{catalogKey}', [PolicyCatalogController::class, 'deletePolicyCatalogPreset'])->middleware('permission:policies.write')->name('policies.catalog.delete');
    Route::post('/policies/categories', [PolicyCatalogController::class, 'createPolicyCategory'])->middleware('permission:policies.write')->name('policies.categories.create');
    Route::patch('/policies/categories', [PolicyCatalogController::class, 'updatePolicyCategory'])->middleware('permission:policies.write')->name('policies.categories.update');
    Route::delete('/policies/categories', [PolicyCatalogController::class, 'deletePolicyCategory'])->middleware('permission:policies.write')->name('policies.categories.delete');
    Route::patch('/policies/{policyId}', [PolicyController::class, 'updatePolicy'])->middleware('permission:policies.write')->name('policies.update');
    Route::delete('/policies/{policyId}', [PolicyController::class, 'deletePolicy'])->middleware('permission:policies.write')->name('policies.delete');
    Route::post('/policies/{policyId}/versions', [PolicyController::class, 'createPolicyVersion'])->middleware('permission:policies.write')->name('policies.versions.create');
    Route::patch('/policies/{policyId}/versions/{versionId}', [PolicyController::class, 'updatePolicyVersion'])->middleware('permission:policies.write')->name('policies.versions.update');
    Route::delete('/policies/{policyId}/versions/{versionId}', [PolicyController::class, 'deletePolicyVersion'])->middleware('permission:policies.write')->name('policies.versions.delete');
    Route::post('/policies/{policyId}/versions/{versionId}/assignments', [PolicyController::class, 'assignPolicyVersion'])->middleware('permission:policies.write')->name('policies.versions.assignments.create');
    Route::delete('/policies/{policyId}/versions/{versionId}/assignments/{assignmentId}', [PolicyController::class, 'deletePolicyAssignment'])->middleware('permission:policies.write')->name('policies.versions.assignments.delete');
    Route::delete('/policies/{policyId}/versions/{versionId}/user-assignments/{assignmentId}', [PolicyController::class, 'deleteUserPolicyAssignment'])->middleware('permission:policies.write')->name('policies.versions.user-assignments.delete');
    Route::post('/policies/{policyId}/versions/{versionId}/privileged/request', [PrivilegedExecutionController::class, 'request'])->middleware(['permission:policies.write', 'permission:policies.privileged_execute'])->name('policies.versions.privileged.request');
    Route::post('/policies/{policyId}/versions/{versionId}/privileged/approve', [PrivilegedExecutionController::class, 'approve'])->middleware('permission:policies.privileged_execute')->name('policies.versions.privileged.approve');
    Route::post('/policies/{policyId}/versions/{versionId}/privileged/reject', [PrivilegedExecutionController::class, 'reject'])->middleware('permission:policies.privileged_execute')->name('policies.versions.privileged.reject');
    Route::post('/policies/{policyId}/versions/{versionId}/privileged/cancel', [PrivilegedExecutionController::class, 'cancel'])->middleware('permission:policies.privileged_execute')->name('policies.versions.privileged.cancel');

    Route::get('/jobs', [JobController::class, 'jobs'])->middleware('permission:jobs.read')->name('jobs');
    Route::get('/jobs/{jobId}', [JobController::class, 'jobDetail'])->middleware('permission:jobs.read')->name('jobs.show');
    Route::post('/jobs', [JobController::class, 'createJob'])->middleware('permission:jobs.write')->name('jobs.create');
    Route::post('/jobs/{jobId}/rerun', [JobController::class, 'rerunJob'])->middleware('permission:jobs.write')->name('jobs.rerun');
    Route::post('/jobs/{jobId}/request-approval', [JobController::class, 'requestApproval'])->middleware(['permission:jobs.write', 'permission:policies.privileged_execute', 'throttle:10,1'])->name('jobs.approval.request');
    Route::post('/jobs/{jobId}/decide', [JobController::class, 'decideApproval'])->middleware(['permission:policies.privileged_execute', 'throttle:10,1'])->name('jobs.approval.decide');
    Route::post('/job-runs/{runId}/rerun', [JobController::class, 'rerunJobRun'])->middleware('permission:jobs.write')->name('job-runs.rerun');
    Route::post('/jobs/store-clear', [JobController::class, 'storeAndClearJobs'])->middleware('permission:jobs.write')->name('jobs.store-clear');
    Route::post('/ops/settings', [OpsController::class, 'updateOps'])->middleware('permission:jobs.write')->name('ops.update');
    Route::post('/ops/kill-switch', [OpsController::class, 'toggleKillSwitch'])->middleware('permission:jobs.write')->name('ops.kill-switch');
    Route::post('/ops/rotate-signing-key', [OpsController::class, 'rotateSigningKey'])->middleware('permission:platform.admin')->name('ops.rotate-key');

    // Signed set_agent_policy (run_command enablement, download origins, package signatures, inventory schedule).
    Route::post('/agent-policies', [\App\Http\Controllers\Web\AgentPolicyController::class, 'store'])->middleware('permission:jobs.write')->name('agent-policies.store');
    Route::post('/agent-policies/{policyId}/publish', [\App\Http\Controllers\Web\AgentPolicyController::class, 'publish'])->middleware('permission:jobs.write')->name('agent-policies.publish');
    Route::post('/agent-policies/{policyId}/approve', [\App\Http\Controllers\Web\AgentPolicyController::class, 'approve'])->middleware('permission:remediation.approve')->name('agent-policies.approve');
    Route::post('/agent-policies/{policyId}/reject', [\App\Http\Controllers\Web\AgentPolicyController::class, 'reject'])->middleware('permission:remediation.approve')->name('agent-policies.reject');

    Route::middleware('permission:jobs.write')->group(function () {
        Route::get('/agent', [AgentController::class, 'agent'])->name('agent');
        Route::post('/agent/releases', [AgentReleaseController::class, 'uploadAgentRelease'])->middleware('permission:platform.admin')->name('agent.releases.upload');
        Route::post('/agent/releases/autobuild', [AgentReleaseController::class, 'autoBuildAgentRelease'])->middleware('permission:platform.admin')->name('agent.releases.autobuild');
        Route::post('/agent/releases/{releaseId}/activate', [AgentReleaseController::class, 'activateAgentRelease'])->name('agent.releases.activate');
        Route::delete('/agent/releases/{releaseId}', [AgentReleaseController::class, 'deleteAgentRelease'])->name('agent.releases.delete');
        Route::post('/agent/releases/generate', [AgentReleaseController::class, 'generateAgentInstaller'])->name('agent.releases.generate');
        Route::post('/agent/releases/generate-json', [AgentReleaseController::class, 'generateAgentInstallerJson'])->name('agent.releases.generate-json');
        Route::post('/agent/push-update', [AgentController::class, 'pushAgentUpdate'])->name('agent.push-update');
        Route::post('/agent/test-connectivity', [AgentController::class, 'testAgentApiConnectivity'])->name('agent.test-connectivity');
        Route::get('/agent/backend/status', [AgentController::class, 'agentBackendServerStatus'])->name('agent.backend.status');
    });
    Route::get('/getting-started', [GettingStartedController::class, 'index'])->name('getting-started');
    Route::get('/getting-started/go/{step}', [GettingStartedController::class, 'go'])->where('step', '[a-z_]+')->name('getting-started.go');
    Route::post('/getting-started/banner', [GettingStartedController::class, 'banner'])->name('getting-started.banner');
    Route::post('/getting-started/leave', [GettingStartedController::class, 'leave'])->name('getting-started.leave');
    Route::post('/getting-started/steps/{step}/skip', [GettingStartedController::class, 'skip'])->where('step', '[a-z_]+')->middleware('permission:settings.manage')->name('getting-started.skip');
    Route::post('/getting-started/steps/{step}/unskip', [GettingStartedController::class, 'unskip'])->where('step', '[a-z_]+')->middleware('permission:settings.manage')->name('getting-started.unskip');
    Route::post('/getting-started/production', [GettingStartedController::class, 'production'])->middleware('permission:settings.manage')->name('getting-started.production');
    Route::get('/docs', [DocsController::class, 'docs'])->name('docs');
    Route::get('/docs/videos/{video}', [DocsController::class, 'video'])->where('video', '[0-9]{2}-[a-z0-9-]{1,60}')->name('docs.video');
    Route::get('/notes', [NoteController::class, 'notes'])->name('notes');
    Route::post('/notes', [NoteController::class, 'createNote'])->name('notes.create');
    Route::patch('/notes/{noteId}', [NoteController::class, 'updateNote'])->name('notes.update');
    Route::delete('/notes/{noteId}', [NoteController::class, 'deleteNote'])->name('notes.delete');
    Route::get('/profile', [ProfileController::class, 'profile'])->name('profile');
    Route::post('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::post('/locale', [ProfileController::class, 'updateLocale'])->name('locale.update');
    Route::post('/profile/mfa/setup', [ProfileController::class, 'setupProfileMfa'])->name('profile.mfa.setup');
    Route::post('/profile/mfa/enable', [ProfileController::class, 'enableProfileMfa'])->name('profile.mfa.enable');
    Route::post('/profile/mfa/disable', [ProfileController::class, 'disableProfileMfa'])->name('profile.mfa.disable');
    Route::get('/settings', [SettingsController::class, 'settings'])->name('settings');
    Route::get('/security-hardening', [HardeningController::class, 'securityCommandCenter'])->name('security-hardening');
    Route::redirect('/security-command-center', '/admin/security-hardening')->name('security-command-center');
    Route::get('/settings/branding', [BrandingController::class, 'branding'])->name('settings.branding');
    Route::post('/settings/branding', [BrandingController::class, 'updateBranding'])->name('settings.branding.update');
    Route::post('/settings/endpoint-intelligence', [SettingsController::class, 'updateEndpointIntelligence'])->name('settings.endpoint-intelligence');
    Route::post('/settings/auth-policy', [SettingsController::class, 'updateAuthPolicy'])->name('settings.auth-policy');
    Route::post('/settings/https-app-url', [SettingsController::class, 'updateHttpsAppUrl'])->middleware('permission:platform.admin')->name('settings.https-app-url');
    Route::post('/settings/environment-posture', [SettingsController::class, 'updateEnvironmentPosture'])->middleware('permission:platform.admin')->name('settings.environment-posture');
    Route::get('/access', [AccessPagesController::class, 'access'])->middleware('permission:access.read')->name('access');
    Route::get('/access/users', [AccessPagesController::class, 'accessUsers'])->middleware('permission:access.read')->name('access.users');
    Route::get('/access/users/new', [AccessPagesController::class, 'accessCreateUser'])->middleware('permission:access.write')->name('access.users.new');
    Route::get('/access/roles', [AccessPagesController::class, 'accessRoles'])->middleware('permission:access.read')->name('access.roles');
    Route::get('/access/permissions', [AccessPagesController::class, 'accessPermissions'])->middleware('permission:access.read')->name('access.permissions');

    if (! $standaloneMode) {
        Route::get('/saas/dashboard', [TenantController::class, 'saasDashboard'])->name('saas.dashboard');
        Route::get('/saas/tenants', [TenantController::class, 'saasTenants'])->name('saas.tenants');
        Route::post('/saas/tenants', [TenantController::class, 'createTenant'])->name('saas.tenants.create');
        Route::patch('/saas/tenants/{tenantId}', [TenantController::class, 'updateTenant'])->name('saas.tenants.update');
        Route::post('/saas/tenants/{tenantId}/switch', [TenantController::class, 'switchTenantContext'])->name('saas.tenants.switch');
        Route::post('/saas/tenants/switch/platform', [TenantController::class, 'clearTenantContext'])->name('saas.tenants.switch.platform');
        Route::post('/saas/users/tenant', [TenantController::class, 'assignUserTenant'])->name('saas.users.tenant.assign');
    }

    Route::post('/access/users', [UserController::class, 'createStaffUser'])->middleware('permission:access.write')->name('access.users.create');
    Route::post('/access/roles', [RoleController::class, 'createRole'])->middleware('permission:access.write')->name('access.roles.create');
    Route::patch('/access/roles/{roleId}/permissions', [RoleController::class, 'updateRolePermissions'])->middleware('permission:access.write')->name('access.roles.permissions.update');
    Route::delete('/access/roles/{roleId}', [RoleController::class, 'deleteRole'])->middleware('permission:access.write')->name('access.roles.delete');
    Route::patch('/access/users/{userId}', [UserController::class, 'updateUser'])->middleware('permission:access.write')->name('access.users.update');
    Route::patch('/access/users/{userId}/roles', [UserController::class, 'assignUserRoles'])->middleware('permission:access.write')->name('access.users.roles.update');
    Route::delete('/access/users/{userId}', [UserController::class, 'deleteUser'])->middleware('permission:access.write')->name('access.users.delete');
    Route::get('/audit', [AuditController::class, 'audit'])->middleware('permission:audit.read')->name('audit');

    Route::get('/search', \App\Http\Controllers\Web\GlobalSearchController::class)->middleware('throttle:60,1')->name('search');
    // /admin/intelligence has no page of its own: it opens the first intelligence page the sidebar offers this person.
    Route::get('/intelligence', function (\Illuminate\Http\Request $request) {
        foreach ([
            'health.read' => 'admin.intelligence.health', 'risk.read' => 'admin.intelligence.risk', 'incidents.read' => 'admin.intelligence.incidents',
            'assistant.use' => 'admin.intelligence.assistant', 'remediation.read' => 'admin.intelligence.remediation',
            'autonomy.manage' => 'admin.intelligence.autonomy', 'autonomous.read' => 'admin.intelligence.autonomous.decisions',
        ] as $permission => $route) {
            if ($request->user()?->hasPermission($permission)) {
                return redirect()->route($route);
            }
        }

        return redirect()->route('admin.dashboard');
    })->name('intelligence.index');
    Route::get('/intelligence/health', [AdminEndpointIntelligenceController::class, 'fleetHealthOverview'])->middleware('permission:health.read')->name('intelligence.health');
    Route::get('/intelligence/health/devices/{deviceId}', [AdminEndpointIntelligenceController::class, 'deviceHealthDetail'])->middleware('permission:health.read')->name('intelligence.health.device');
    Route::get('/intelligence/telemetry/devices/{deviceId}', [AdminEndpointIntelligenceController::class, 'telemetryDetail'])->middleware('permission:health.read')->name('intelligence.telemetry.device');
    Route::get('/intelligence/risk', [AdminEndpointIntelligenceController::class, 'riskDashboard'])->middleware('permission:risk.read')->name('intelligence.risk');
    Route::get('/intelligence/incidents', [AdminEndpointIntelligenceController::class, 'incidentExplorer'])->middleware('permission:incidents.read')->name('intelligence.incidents');
    Route::get('/intelligence/incidents/{incidentId}/timeline', [AdminEndpointIntelligenceController::class, 'incidentTimeline'])->middleware('permission:incidents.read')->name('intelligence.incidents.timeline');
    Route::get('/intelligence/assistant', [AdminEndpointIntelligenceController::class, 'assistant'])->middleware('permission:assistant.use')->name('intelligence.assistant');
    Route::post('/intelligence/assistant/ask', [AdminEndpointIntelligenceController::class, 'askAssistant'])
        ->middleware('permission:assistant.use')
        ->name('intelligence.assistant.ask');
    Route::get('/intelligence/remediation', [AdminEndpointIntelligenceController::class, 'remediationQueue'])->middleware('permission:remediation.read')->name('intelligence.remediation');
    Route::post('/intelligence/remediation/plans/{planId}/validate', [AdminEndpointIntelligenceController::class, 'validateRemediationPlan'])
        ->middleware('permission:remediation.plan')
        ->name('intelligence.remediation.plans.validate');
    Route::post('/intelligence/remediation/plans/{planId}/approve', [AdminEndpointIntelligenceController::class, 'approveRemediationPlan'])
        ->middleware('permission:remediation.approve')
        ->name('intelligence.remediation.plans.approve');
    Route::post('/intelligence/remediation/plans/{planId}/execute', [AdminEndpointIntelligenceController::class, 'executeRemediationPlan'])
        ->middleware('permission:remediation.execute')
        ->name('intelligence.remediation.plans.execute');
    Route::post('/intelligence/remediation/actions/{actionId}/rollback', [AdminEndpointIntelligenceController::class, 'rollbackRemediationAction'])
        ->middleware('permission:remediation.execute')
        ->name('intelligence.remediation.actions.rollback');
    Route::get('/intelligence/approvals', [AdminEndpointIntelligenceController::class, 'approvalCenter'])->middleware('permission:remediation.approve')->name('intelligence.approvals');
    Route::post('/intelligence/approvals/{approvalId}/approve', [AdminEndpointIntelligenceController::class, 'approveRequest'])
        ->middleware('permission:remediation.approve')
        ->name('intelligence.approvals.approve');
    Route::post('/intelligence/approvals/{approvalId}/reject', [AdminEndpointIntelligenceController::class, 'rejectRequest'])
        ->middleware('permission:remediation.approve')
        ->name('intelligence.approvals.reject');
    Route::get('/intelligence/actions', [AdminEndpointIntelligenceController::class, 'actionHistory'])->middleware('permission:remediation.read')->name('intelligence.actions');
    Route::get('/intelligence/autonomy', [AdminEndpointIntelligenceController::class, 'autonomySettings'])->middleware('permission:autonomy.manage')->name('intelligence.autonomy');
    Route::post('/intelligence/autonomy/policies', [AdminEndpointIntelligenceController::class, 'saveAutonomyPolicy'])
        ->middleware('permission:autonomy.manage')
        ->name('intelligence.autonomy.policies.save');
    Route::get('/intelligence/autonomous/decisions', [AdminAutonomousResponseController::class, 'decisions'])->middleware('permission:autonomous.read')->name('intelligence.autonomous.decisions');
    Route::get('/intelligence/autonomous/decisions/{decisionId}', [AdminAutonomousResponseController::class, 'showDecision'])->middleware('permission:autonomous.read')->name('intelligence.autonomous.decisions.show');
    Route::get('/intelligence/autonomous/policies', [AdminAutonomousResponseController::class, 'policies'])->middleware('permission:autonomous.read')->name('intelligence.autonomous.policies');
    Route::post('/intelligence/autonomous/policies', [AdminAutonomousResponseController::class, 'storePolicy'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.policies.store');
    Route::patch('/intelligence/autonomous/policies/{policyId}', [AdminAutonomousResponseController::class, 'updatePolicy'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.policies.update');
    Route::get('/intelligence/autonomous/mappings', [AdminAutonomousResponseController::class, 'mappings'])->middleware('permission:autonomous.read')->name('intelligence.autonomous.mappings');
    Route::post('/intelligence/autonomous/mappings', [AdminAutonomousResponseController::class, 'storeMapping'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.mappings.store');
    Route::patch('/intelligence/autonomous/mappings/{mappingId}', [AdminAutonomousResponseController::class, 'updateMapping'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.mappings.update');
    Route::get('/intelligence/autonomous/catalog', [AdminAutonomousResponseController::class, 'catalog'])->middleware('permission:autonomous.read')->name('intelligence.autonomous.catalog');
    Route::get('/intelligence/autonomous/simulate', [AdminAutonomousResponseController::class, 'simulate'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.simulate');
    Route::post('/intelligence/autonomous/simulate', [AdminAutonomousResponseController::class, 'simulateEvaluate'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.simulate.run');
    Route::post('/intelligence/autonomous/evaluate', [AdminAutonomousResponseController::class, 'evaluate'])->middleware('permission:autonomous.manage')->name('intelligence.autonomous.evaluate');
    Route::post('/intelligence/autonomous/decisions/{decisionId}/approve', [AdminAutonomousResponseController::class, 'approve'])->middleware('permission:autonomous.approve')->name('intelligence.autonomous.decisions.approve');
    Route::post('/intelligence/autonomous/decisions/{decisionId}/reject', [AdminAutonomousResponseController::class, 'reject'])->middleware('permission:autonomous.approve')->name('intelligence.autonomous.decisions.reject');
    Route::post('/intelligence/autonomous/decisions/{decisionId}/execute', [AdminAutonomousResponseController::class, 'execute'])->middleware('permission:autonomous.execute')->name('intelligence.autonomous.decisions.execute');
    Route::post('/intelligence/autonomous/decisions/{decisionId}/rollback', [AdminAutonomousResponseController::class, 'rollback'])->middleware('permission:autonomous.execute')->name('intelligence.autonomous.decisions.rollback');
    Route::redirect('/intelligence/tuning', '/admin/intelligence/autonomy', 301); // Engine tuning page removed: it showed hardcoded proposals and no tuning is implemented.
    Route::get('/intelligence/executive/{deviceId}', [AdminEndpointIntelligenceController::class, 'executiveSummary'])->middleware('permission:health.read')->name('intelligence.executive');

    // Workstation Protection (DMS Freeze). Every route carries its slug. Pages need protection.view; the routes that
    // submit several kinds of action (actions.*, commands.cancel, approvals.*) also check ProtectionActionCatalog::permission()
    // for the action in the controller.
    Route::prefix('/protection')->name('protection.')->group(function () {
        Route::get('/', [ProtectionOverviewController::class, 'overview'])->middleware('permission:protection.view')->name('overview');
        Route::get('/reports', [ProtectionOverviewController::class, 'reports'])->middleware('permission:protection.view')->name('reports');

        Route::get('/devices', [ProtectionDeviceController::class, 'devices'])->middleware('permission:protection.view')->name('devices');
        Route::get('/devices/{deviceId}', [ProtectionDeviceController::class, 'deviceDetail'])->middleware('permission:protection.view')->name('devices.show');
        Route::get('/devices/{deviceId}/native', [ProtectionDeviceController::class, 'native'])->middleware('permission:protection.view')->name('devices.native');
        Route::get('/groups', [ProtectionDeviceController::class, 'groups'])->middleware('permission:protection.view')->name('groups');
        Route::get('/groups/{groupId}', [ProtectionDeviceController::class, 'groupDetail'])->middleware('permission:protection.view')->name('groups.show');
        Route::get('/volumes', [ProtectionDeviceController::class, 'volumes'])->middleware('permission:protection.view')->name('volumes');
        Route::get('/persistent-storage', [ProtectionDeviceController::class, 'storage'])->middleware('permission:protection.view')->name('storage');

        Route::get('/policies', [ProtectionPolicyController::class, 'index'])->middleware('permission:protection.view')->name('policies');
        Route::post('/policies/validate', [ProtectionPolicyController::class, 'validateConfig'])->middleware('permission:protection.manage')->name('policies.validate');

        Route::post('/actions', [ProtectionActionController::class, 'start'])->middleware('permission:protection.view')->name('actions.start');
        Route::get('/actions/review/{token}', [ProtectionActionController::class, 'review'])->middleware('permission:protection.view')->where('token', '[A-Za-z0-9]{40}')->name('actions.review');
        Route::post('/actions/review/{token}', [ProtectionActionController::class, 'confirm'])->middleware('permission:protection.view')->where('token', '[A-Za-z0-9]{40}')->name('actions.confirm');
        Route::get('/batches/{batchId}', [ProtectionActionController::class, 'batch'])->middleware('permission:protection.view')->name('batches.show');
        Route::post('/commands/{commandId}/cancel', [ProtectionActionController::class, 'cancel'])->middleware('permission:protection.view')->name('commands.cancel');
        Route::post('/approvals/{approvalId}/approve', [ProtectionActionController::class, 'approve'])->middleware('permission:protection.view')->name('approvals.approve');
        Route::post('/approvals/{approvalId}/reject', [ProtectionActionController::class, 'reject'])->middleware('permission:protection.view')->name('approvals.reject');

        Route::get('/schedules', [ProtectionScheduleController::class, 'index'])->middleware('permission:protection.view')->name('schedules');
        Route::get('/schedules/create', [ProtectionScheduleController::class, 'create'])->middleware('permission:protection.manage')->name('schedules.create');
        Route::post('/schedules', [ProtectionScheduleController::class, 'store'])->middleware('permission:protection.manage')->name('schedules.store');
        // POST from the create form, PUT when the edit form (which spoofs PUT) asks for a preview.
        Route::match(['post', 'put'], '/schedules/preview', [ProtectionScheduleController::class, 'preview'])->middleware('permission:protection.manage')->name('schedules.preview');
        Route::get('/schedules/{scheduleId}', [ProtectionScheduleController::class, 'show'])->middleware('permission:protection.view')->name('schedules.show');
        Route::get('/schedules/{scheduleId}/edit', [ProtectionScheduleController::class, 'edit'])->middleware('permission:protection.manage')->name('schedules.edit');
        Route::put('/schedules/{scheduleId}', [ProtectionScheduleController::class, 'update'])->middleware('permission:protection.manage')->name('schedules.update');
        Route::post('/schedules/{scheduleId}/toggle', [ProtectionScheduleController::class, 'toggle'])->middleware('permission:protection.manage')->name('schedules.toggle');
        Route::delete('/schedules/{scheduleId}', [ProtectionScheduleController::class, 'destroy'])->middleware('permission:protection.manage')->name('schedules.destroy');
        Route::post('/blackouts', [ProtectionScheduleController::class, 'storeBlackout'])->middleware('permission:protection.manage')->name('blackouts.store');
        Route::put('/blackouts/{blackoutId}', [ProtectionScheduleController::class, 'updateBlackout'])->middleware('permission:protection.manage')->name('blackouts.update');
        Route::delete('/blackouts/{blackoutId}', [ProtectionScheduleController::class, 'destroyBlackout'])->middleware('permission:protection.manage')->name('blackouts.destroy');

        Route::get('/events', [ProtectionEventController::class, 'index'])->middleware('permission:protection.view')->name('events');

        Route::get('/recovery', [ProtectionRecoveryController::class, 'index'])->middleware('permission:protection.view')->name('recovery');
        Route::post('/recovery/response', [ProtectionRecoveryController::class, 'respond'])->middleware(['permission:protection.recovery', 'throttle:protection-recovery'])->name('recovery.respond');
        Route::post('/devices/{deviceId}/recovery-key/forget', [ProtectionRecoveryController::class, 'forgetKey'])->middleware('permission:protection.recovery')->name('devices.recovery-key.forget');

        Route::get('/releases', [ProtectionReleaseController::class, 'index'])->middleware('permission:protection.view')->name('releases');
        Route::get('/readiness', [\App\Http\Controllers\Web\Protection\ProtectionReadinessController::class, 'index'])->middleware('permission:protection.view')->name('readiness');
        Route::post('/releases', [ProtectionReleaseController::class, 'store'])->middleware('permission:protection.releases')->name('releases.store');
        Route::post('/releases/build', [ProtectionReleaseController::class, 'build'])->middleware(['permission:protection.releases', 'throttle:6,10'])->name('releases.build');
        Route::get('/releases/build-status', [ProtectionReleaseController::class, 'buildStatus'])->middleware('permission:protection.view')->name('releases.build-status');
        Route::patch('/releases/{releaseId}', [ProtectionReleaseController::class, 'update'])->middleware('permission:protection.releases')->name('releases.update');
        Route::post('/releases/{releaseId}/activate', [ProtectionReleaseController::class, 'activate'])->middleware('permission:protection.releases')->name('releases.activate');
        Route::post('/releases/{releaseId}/retire', [ProtectionReleaseController::class, 'retire'])->middleware('permission:protection.releases')->name('releases.retire');
        Route::delete('/releases/{releaseId}', [ProtectionReleaseController::class, 'destroy'])->middleware('permission:protection.releases')->name('releases.destroy');

        Route::get('/settings', [ProtectionSettingsController::class, 'index'])->middleware('permission:protection.view')->name('settings');
        Route::post('/settings', [ProtectionSettingsController::class, 'update'])->middleware('permission:protection.manage')->name('settings.update');
        Route::post('/settings/local-password', [ProtectionSettingsController::class, 'setPassword'])->middleware(['permission:protection.manage', 'throttle:protection-secret'])->name('settings.password');
        Route::delete('/settings/local-password', [ProtectionSettingsController::class, 'clearPassword'])->middleware('permission:protection.manage')->name('settings.password.clear');
    });
});

// Prometheus metrics for operators: off (404) unless DMS_METRICS_TOKEN is set; bearer token, counts and timestamps only.
Route::get('/metrics', \App\Http\Controllers\Ops\MetricsController::class)->middleware('throttle:60,1')->name('ops.metrics');

Route::get('/agent/releases/{releaseId}/download', [AgentDeliveryController::class, 'downloadAgentRelease'])
    ->middleware('signed')
    ->name('agent.release.download');
Route::get('/agent/releases/{releaseId}/install-script', [AgentDeliveryController::class, 'agentInstallScript'])
    ->middleware('signed')
    ->name('agent.release.script');
Route::get('/agent/releases/{releaseId}/install-launcher', [AgentDeliveryController::class, 'agentInstallLauncher'])
    ->middleware('signed')
    ->name('agent.release.launcher');
Route::get('/packages/files/{packageFileId}/download', [PackageController::class, 'downloadPackageFile'])
    ->middleware('signed:relative')
    ->name('package.file.download');
Route::get('/packages/files/{packageFileId}/download-public', [PackageController::class, 'downloadPackageFilePublic'])
    ->name('package.file.download.public');

// First-run setup wizard, public root CA and Settings > Certificates & trust (docs/strategy/SETUP_AND_PKI.md).
require __DIR__.'/setup.php';

require __DIR__.'/integrations.php';

// Identity & access: directory, LDAP/OIDC sources, passkeys, local-admin passwords, temporary admin (docs/strategy/IDENTITY.md).
require __DIR__.'/directory.php';
// Windows sign-in: settings, built-in service, authentication activity (docs/strategy/IDENTITY_LOGON_CONTRACT.md).
require __DIR__.'/identity-logon.php';
require __DIR__.'/group-policy.php';
// Imaging: golden Windows images, boot environments and driver packs.
require __DIR__.'/imaging.php';

// Lockdown: application control and device control (docs/strategy/APP_CONTROL_LOCKDOWN.md).
require __DIR__.'/lockdown.php';
require __DIR__.'/patch.php';

// Remote support: MeshCentral / Guacamole / RustDesk sessions with consent and audit (docs/strategy/REMOTE_SUPPORT.md).
require __DIR__.'/remote.php';

// Assets & lifecycle register and the ITSM-lite helpdesk (docs/strategy/ASSETS_AND_HELPDESK.md).
require __DIR__.'/assets.php';
require __DIR__.'/helpdesk.php';
require __DIR__.'/classroom.php';

// Branch relays: registry, enrolment, heartbeat, admin page (docs/strategy/AGENT_GATEWAY.md section 7).
require __DIR__.'/relays.php';

// Network visibility: subnets, devices seen on the network, switches and ports (docs/strategy/NETWORK.md).
require __DIR__.'/network.php';

// Power schedules: wake PCs before the working day, shut them down after it.
require __DIR__.'/power.php';

// Printing: printers deployed to PCs by the agent, print servers, settings (docs/strategy/PRINTING.md).
require __DIR__.'/printing.php';

// Diagnose this PC and the health check (self-test after an upgrade).
require __DIR__.'/diagnostics.php';
// Software usage: which licensed programs are used, on how many PCs, for how long (docs/SOFTWARE_USAGE.md).
require __DIR__.'/software-usage.php';

// Automation: workflows, runs, approvals, AI helpers (docs/strategy/AUTOMATION_AND_AI.md).
require __DIR__.'/automation.php';

// Settings hub: one page listing every settings screen of every module (SettingsCatalog).
require __DIR__.'/settings-hub.php';

// Backup and disaster recovery: server self-backup, configuration history, endpoint file backup (docs/strategy/BACKUP_AND_DR.md).
require __DIR__.'/backup.php';
