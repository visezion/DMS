# Modules and controller map

Status: 2026-12-01. Result of splitting the former `AdminConsoleController` (about 10,500 lines, 252 methods) into area
controllers, domain services and two small shared traits, plus the first module-boundary rules (Deptrac).
This was a behaviour-preserving refactor: every route name, URL, middleware, permission check, validation rule,
response, flash message, redirect and view name is unchanged. Method bodies were moved verbatim; the only edits are
the call sites of helpers that moved to a service (`$this->helper(...)` became `app(Service::class)->helper(...)`).

See `docs/strategy/research/01-backend-architecture-security.md` (the finding) and
`docs/strategy/research/07-platform-architecture.md` section 3.3 (the target module map).

## 1. Layout

```
app/Http/Controllers/Web/<Area>/<Name>Controller.php   thin web controllers, one per area
app/Services/<Domain>/...                              logic shared by more than one controller
app/Support/Admin/ReadsControlPlaneSettings.php        trait: settingInt/Bool/Array/String, saveSettingArray
app/Support/Admin/AuthorizesAdminAccess.php            trait: ensureSuperAdminAccess, ensurePlatformAdminAccess, isSuperAdminUser
app/Support/UploadFileName.php                         safeUploadFileName
deptrac.yaml / deptrac.baseline.yaml                   boundary rules and the frozen list of existing violations
```

Rules of thumb used for the split:
- A private helper used by exactly one controller moved into that controller.
- A helper used by several controllers moved into a service named after its domain (no catch-all helper class).
- The two traits hold only cross-cutting controller concerns (reading a control-plane setting, "must be super admin"
  checks that `abort(403)`); they are used by controllers and by the services that read settings.
- Nothing is injected through constructors yet: services are resolved with `app(...)` at the call site, exactly where
  the old `$this->helper()` call was, which kept the diff mechanical. Constructor injection is the next step.

## 2. Controllers

| Controller (namespace `App\Http\Controllers\Web\`) | Routes it serves |
| --- | --- |
| `Dashboard\DashboardController` | `/admin` overview |
| `Devices\DeviceController` | devices list and detail, live panel, update/delete/force-delete, reboot, re-enrol, agent/package uninstall, enrolment token, remove policy assignment |
| `Devices\AssetInventoryController` | `/admin/assets`, hardware, software, clients |
| `Groups\GroupController` | groups CRUD, membership, group policy and package assignments, kiosk lockdown |
| `Packages\PackageController` | packages and versions, deploy, file download (signed and public), Windows Store icon, hash from URI |
| `Policies\PolicyController` | policies, versions, assignments |
| `Policies\PolicyCatalogController` | policy catalog presets, categories, catalog page |
| `Jobs\JobController` | jobs list/detail/create, re-run, store-and-clear |
| `Agent\AgentController` | agent page, local backend start/status, connectivity test, push update |
| `Agent\AgentReleaseController` | release upload, auto-build, activate, delete, installer generation |
| `Agent\AgentDeliveryController` | release download, install script, install launcher (signed URLs) |
| `Access\AccessPagesController` | access hub, users, roles and permissions pages |
| `Access\UserController` | create staff user, update user, assign roles, delete user |
| `Access\RoleController` | create role, role permissions, delete role |
| `Saas\TenantController` | SaaS dashboard, tenants, tenant switching, assign user tenant |
| `Settings\SettingsController` | settings page, endpoint intelligence, auth policy, HTTPS app URL, environment posture |
| `Settings\BrandingController` | branding page and update |
| `Security\HardeningController` | security hardening command center |
| `Security\OpsController` | ops settings, kill switch, signing-key rotation |
| `Profile\ProfileController` | profile, locale, profile MFA |
| `Audit\AuditController` | audit log |
| `Docs\DocsController` | docs hub, getting started |
| `Notes\NoteController` | admin notes |

`AdminConsoleController` is deleted. `routes/web.php` now references the controllers above; route names, URLs and
middleware are untouched. `tests/Feature/Architecture/RouteActionsResolveTest.php` fails if any route points at a
missing class or a missing/non-public method, or if the god controller comes back.

## 3. Services extracted (shared helpers)

| Service | Used by | Holds |
| --- | --- | --- |
| `Services\Policies\PolicyRuleValidator` | policies, catalog, groups | every `validate*RuleConfig`, reboot-restore profile constants and aliases |
| `Services\Policies\PolicyRemovalRuleBuilder` | devices, groups, policies, catalog | removal-profile building, rule signatures, backfill/upsert/delete of removal profiles |
| `Services\Policies\PolicyDispatchService` | devices, groups, policies, jobs | queueing apply/reconcile jobs, payload normalisation for dispatch, reboot-restore compat script, policy assignment creation |
| `Services\Policies\PolicyCatalogService` | groups, policies, catalog, settings | `policyCatalog()` presets and `policyCategories()` |
| `Services\Packages\PackageUninstallService` | devices, groups, packages | queue uninstall jobs, installed-version lookups |
| `Services\Packages\PackageDeliveryService` | groups, packages, agent | absolute/download URLs, config-file push args, detection rules, artifact storage path, local-host check |
| `Services\Packages\RemoteArtifactService` | packages, agent, `dms:hash-packages` | remote SHA-256 with redirect and SSRF guard |
| `Services\Packages\WindowsStoreIconResolver` | packages | Windows Store icon lookup and scoring |
| `Services\Agent\AgentReleaseLinkService` | agent controllers | signed release URLs, tenant route value, launcher script |
| `Services\Devices\AgentUninstallAuthorization` | devices, jobs | agent-uninstall authorisation payload |
| `Services\Assets\SoftwareInventorySummaryService` | assets | software inventory roll-up |
| `Support\UploadFileName` | packages, agent releases | `safeUploadFileName` |

Callers outside the controllers were moved to the services: `dms:hash-packages` (`HashPackagesCommand`) and four
tests that reached private controller methods by reflection.

## 4. Where each old method went

Counts: 252 methods and 2 constants before; 252 methods and 2 constants after (123 routed actions, 129 helpers).
Namespaces: `Web\...` is `App\Http\Controllers\Web\...`; other entries are fully qualified.

#### `Web\Access\AccessPagesController` (6 members)

- Actions: `access`, `accessUsers`, `accessCreateUser`, `accessRoles`, `accessPermissions`
- Helpers: `accessViewData`

#### `Web\Access\RoleController` (3 members)

- Actions: `createRole`, `updateRolePermissions`, `deleteRole`

#### `Web\Access\UserController` (5 members)

- Actions: `updateUser`, `assignUserRoles`, `deleteUser`, `createStaffUser`
- Helpers: `hasOtherPlatformSuperAdmin`

#### `Web\Agent\AgentController` (10 members)

- Actions: `agent`, `startAgentBackendServer`, `agentBackendServerStatus`, `testAgentApiConnectivity`, `pushAgentUpdate`
- Helpers: `agentBackendStatusData`, `resolveAgentBackendWorkdir`, `agentBackendWorkdirCandidates`, `defaultAgentBackendWrapperStartCommand`, `defaultAgentBackendStartCommand`

#### `Web\Agent\AgentDeliveryController` (5 members)

- Actions: `downloadAgentRelease`, `agentInstallScript`, `agentInstallLauncher`
- Helpers: `signedRelease`, `assertSignedReleaseTenantScope`

#### `Web\Agent\AgentReleaseController` (10 members)

- Actions: `uploadAgentRelease`, `autoBuildAgentRelease`, `activateAgentRelease`, `deleteAgentRelease`, `generateAgentInstaller`, `generateAgentInstallerJson`
- Helpers: `buildAgentInstallerBundle`, `cleanupAgentRepoArtifacts`, `resolveAgentBuildRepoRoot`, `deleteDirectoryRecursive`

#### `Web\Audit\AuditController` (1 members)

- Actions: `audit`

#### `Web\Dashboard\DashboardController` (2 members)

- Actions: `dashboard`
- Helpers: `deviceAuthWarning`

#### `Web\Devices\AssetInventoryController` (4 members)

- Actions: `assetsOverview`, `assetsHardwareInventory`, `assetsSoftwareInventory`, `assetsClientManagement`

#### `Web\Devices\DeviceController` (17 members)

- Actions: `devices`, `enrollDevices`, `deviceDetail`, `removeDevicePolicyAssignment`, `deviceDetailLive`, `updateDevice`, `reenrollDevice`, `deleteDevice`, `forceDeleteDevice`, `createEnrollmentToken`, `uninstallDevicePackage`, `uninstallDeviceAgent`, `rebootDevice`
- Helpers: `workstationProtectionCard`, `normalizeRuntimeDiagnostics`, `queueDeleteCleanupForDevice`, `purgeDeviceRecordForAdmin`

#### `Web\Docs\DocsController` (3 members)

- Actions: `docs`, `gettingStarted`
- Helpers: `readDocFile`

#### `Web\Groups\GroupController` (18 members)

- Actions: `groups`, `groupsCreate`, `groupDetail`, `createGroup`, `deleteGroup`, `bulkAssignGroupMembers`, `addGroupMember`, `removeGroupMember`, `removeGroupPolicyAssignment`, `addGroupPolicyAssignment`, `applyGroupKioskLockdown`, `addGroupPackageAssignment`, `removeGroupPackageAssignment`
- Helpers: `queueGroupPackageUninstallsForDevice`, `kioskLockdownPresetMatrix`, `ensureCatalogPresetPolicyVersion`, `normalizeConfigForComparison`, `backfillGroupAssignmentsForDevice`

#### `Web\Jobs\JobController` (12 members)

- Actions: `jobs`, `createJob`, `rerunJob`, `rerunJobRun`, `jobDetail`, `storeAndClearJobs`
- Helpers: `normalizePayloadForRerun`, `cloneJobWithRuns`, `targetExistsInTenant`, `protectionRerunRefusal`, `reconcileJobsWithRuns`, `jobSummaryCounts`

#### `Web\Notes\NoteController` (4 members)

- Actions: `notes`, `createNote`, `updateNote`, `deleteNote`

#### `Web\Packages\PackageController` (13 members)

- Actions: `packages`, `packageDetail`, `createPackage`, `createPackageVersion`, `deletePackageVersion`, `deletePackage`, `deployPackageVersion`, `downloadPackageFile`, `downloadPackageFilePublic`, `packageWindowsStoreIcon`, `packageSha256FromUri`
- Helpers: `deletePackageDeploymentData`, `deletePackageArtifactForFile`

#### `Web\Policies\PolicyCatalogController` (11 members)

- Actions: `createPolicyCatalogPreset`, `deletePolicyCatalogPreset`, `updatePolicyCatalogPreset`, `createPolicyCategory`, `updatePolicyCategory`, `deletePolicyCategory`, `policyCategoriesPage`, `catalog`
- Helpers: `resolveCatalogRemoveRules`, `replaceCustomCatalogCategory`, `buildPolicyCategoryStats`

#### `Web\Policies\PolicyController` (14 members)

- Actions: `policies`, `policyDetail`, `createPolicy`, `updatePolicy`, `deletePolicy`, `createPolicyVersion`, `updatePolicyVersion`, `deletePolicyVersion`, `assignPolicyVersion`, `deletePolicyAssignment`
- Helpers: `resolveApplyRuleFromRequestData`, `buildUwfRuleConfigFromRequestData`, `parseMultilineListInput`, `resolveRemoveRulesFromRequestData`

#### `Web\Profile\ProfileController` (7 members)

- Actions: `profile`, `updateProfile`, `updateLocale`, `setupProfileMfa`, `enableProfileMfa`, `disableProfileMfa`
- Helpers: `normalizeAvatarPath`

#### `Web\Saas\TenantController` (8 members)

- Actions: `saasDashboard`, `saasTenants`, `createTenant`, `updateTenant`, `switchTenantContext`, `clearTenantContext`, `assignUserTenant`
- Helpers: `ensurePlatformSuperAdminAccess`

#### `Web\Security\HardeningController` (1 members)

- Actions: `securityCommandCenter`

#### `Web\Security\OpsController` (3 members)

- Actions: `updateOps`, `toggleKillSwitch`, `rotateSigningKey`

#### `Web\Settings\BrandingController` (4 members)

- Actions: `branding`, `updateBranding`
- Helpers: `brandingDefaults`, `brandingSettings`

#### `Web\Settings\SettingsController` (5 members)

- Actions: `settings`, `updateEndpointIntelligence`, `updateAuthPolicy`, `updateHttpsAppUrl`, `updateEnvironmentPosture`

#### `App\Services\Agent\AgentReleaseLinkService` (3 members)

- Helpers: `buildSignedUrl`, `releaseTenantRouteValue`, `buildAgentInstallLauncherScript`

#### `App\Services\Assets\SoftwareInventorySummaryService` (2 members)

- Helpers: `collectSoftwareInventorySummary`, `inventoryNameMatchesManagedPackage`

#### `App\Services\Devices\AgentUninstallAuthorization` (1 members)

- Helpers: `buildAgentUninstallAuthorizationPayload`

#### `App\Services\Packages\PackageDeliveryService` (7 members)

- Helpers: `buildAbsoluteUrl`, `resolvePackageArtifactDownloadUrl`, `buildConfigFilePushPowerShellArgs`, `resolveConfigDeployTargetPath`, `normalizeDetectionRule`, `resolvePackageArtifactStoragePath`, `isLocalOnlyHost`

#### `App\Services\Packages\PackageUninstallService` (5 members)

- Helpers: `queueUninstallForDeviceAndVersion`, `buildInferredExeUninstallCommand`, `queueUninstallForInstalledDevices`, `installedDeviceIdsForPackageVersion`, `installedPackageVersionIdsForDevice`

#### `App\Services\Packages\RemoteArtifactService` (3 members)

- Helpers: `computeRemoteArtifactSha256`, `resolveRedirectLocation`, `assertRemoteArtifactUrlIsAllowed`

#### `App\Services\Packages\WindowsStoreIconResolver` (3 members)

- Helpers: `resolveWindowsStoreIcon`, `pickWindowsStoreIconFromImages`, `scoreWindowsStoreTitleMatch`

#### `App\Services\Policies\PolicyCatalogService` (2 members)

- Helpers: `policyCatalog`, `policyCategories`

#### `App\Services\Policies\PolicyDispatchService` (11 members)

- Helpers: `queuePolicyReconcileForTarget`, `queuePolicyReconcileForDevice`, `queueApplyPolicyJob`, `normalizePolicyRuleForDispatch`, `normalizeScheduledTaskConfigForDispatch`, `normalizeRebootRestoreModeConfigForDispatch`, `hasActionableRebootRestoreConfig`, `buildRebootRestoreCompatManifestFromProfile`, `buildRebootRestoreCompatScript`, `createPolicyAssignment`, `groupDeviceIdsInTenant`

#### `App\Services\Policies\PolicyRemovalRuleBuilder` (21 members)

- Helpers: `queuePolicyRemovalProfileForDevice`, `buildPolicyRemovalRulesForDevice`, `deriveRemovalRulesFromPolicyVersion`, `registryRuleSignature`, `scheduledTaskRuleSignature`, `timeRuleSignature`, `windowsUpdateRuleSignature`, `isScheduledTaskMarkedAbsent`, `commandRuleSignature`, `networkSelectorSignature`, `copyNetworkSelectorConfig`, `localGroupRuleSignature`, `uwfRuleSignature`, `isUwfMarkedAbsent`, `buildUwfRemovalCommandRule`, `isLocalGroupMarkedAbsent`, `buildRemovalRulesForPolicyRule`, `policyRemovalRulesForVersion`, `backfillPolicyRemovalProfiles`, `upsertPolicyRemovalProfile`, `deletePolicyRemovalProfile`

#### `App\Services\Policies\PolicyRuleValidator` (21 members)

- Helpers: `validateRuleConfig`, `validateBaselineProfileRuleConfig`, `isRebootRestoreProfile`, `validateRebootRestoreModeRuleConfig`, `validateUwfRuleConfig`, `isValidUwfRebootCommand`, `validateCommandRuleConfig`, `validateRegistryRuleConfig`, `validateFirewallRuleConfig`, `validateDnsRuleConfig`, `validateNetworkAdapterRuleConfig`, `validateTimeRuleConfig`, `validateNetworkSelectorConfig`, `isValidIpv4Address`, `validateBitlockerRuleConfig`, `validateLocalGroupRuleConfig`, `validateWindowsUpdateRuleConfig`, `isValidHttpUrl`, `validateScheduledTaskRuleConfig`, `REBOOT_RESTORE_PROFILES`, `REBOOT_RESTORE_PROFILE_ALIASES`

#### `App\Support\Admin\AuthorizesAdminAccess` (3 members)

- Helpers: `ensurePlatformAdminAccess`, `ensureSuperAdminAccess`, `isSuperAdminUser`

#### `App\Support\Admin\ReadsControlPlaneSettings` (5 members)

- Helpers: `settingInt`, `settingBool`, `settingArray`, `settingString`, `saveSettingArray`

#### `App\Support\UploadFileName` (1 members)

- Helpers: `safeUploadFileName`

## 5. Module boundaries (Deptrac)

`deptrac.yaml` (Deptrac is MIT licensed) defines these layers over `app/`:

- one layer per web area (`WebDashboard`, `WebDevices`, `WebGroups`, `WebPackages`, `WebPolicies`, `WebJobs`, `WebAgent`,
  `WebAccess`, `WebSettings`, `WebSecurity`, `WebProfile`, `WebSaas`, `WebDocs`, `WebNotes`, `WebAudit`);
- `HttpModules` (all other code under `app/Http`: module controllers such as Lockdown/Network/Protection, API, middleware, requests);
- `Services`, `Support`, `Models`;
- `Glue` (Console, Providers, Jobs, Listeners, Events, Observers, Policies, Notifications, Mail, Rules, Exceptions, View, Casts), which may see everything.

Rules: an area controller may use `Services`, `Support`, `Models` and `HttpModules`, never another area controller;
`HttpModules` uses `Services`/`Support`/`Models` only; `Services` uses `Support`/`Models` only (so services never reach up
into HTTP code); `Support` and `Models` may use each other. Violations that already existed are frozen in
`deptrac.baseline.yaml`, so CI fails only on new ones. When you fix a baselined dependency, regenerate the baseline.

Run it:

```
composer require --dev deptrac/deptrac          # once, if it is not in composer.json yet
vendor/bin/deptrac analyse --config-file=deptrac.yaml --no-progress
vendor/bin/deptrac analyse --config-file=deptrac.yaml --formatter=baseline --output=deptrac.baseline.yaml   # refresh baseline
```

CI runs it in the `Module boundaries (Deptrac)` job of `.github/workflows/backend.yml` (installed with `composer global require deptrac/deptrac:^2.0`, so composer.json and composer.lock are untouched).

Status when this was written: Deptrac could not be installed on the development machine (composer fails with a TLS certificate error
reaching packagist), so it has not been run here. `deptrac.baseline.yaml` was generated by a script that applies the same layers and
rules to the parsed `app/` code (15 existing `Support` -> `Services` dependencies; there are no area-to-area controller dependencies).
If the first CI run reports a difference, regenerate the baseline with the command above, review the diff and commit it.

## 6. Next steps

- Constructor-inject the services into the controllers (today they are resolved with `app()`), then turn the two traits into injected classes.
- Move each area into `app/Modules/<Name>` with `Contracts/Models/Services/Http` as in research/07 section 3.3, one module at a time, tightening the Deptrac rules as each module closes.
- Extract Form Requests for the inline `$request->validate(...)` calls (kept inline in this pass to preserve behaviour).
