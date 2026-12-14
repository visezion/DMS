<?php

use App\Http\Controllers\Api\V1\Admin\AuditAdminController;
use App\Http\Controllers\Api\V1\Admin\ApprovalController;
use App\Http\Controllers\Api\V1\Admin\AssistantController;
use App\Http\Controllers\Api\V1\Admin\AutonomousResponseController;
use App\Http\Controllers\Api\V1\Admin\AutonomyPolicyController;
use App\Http\Controllers\Api\V1\Admin\DeviceAdminController;
use App\Http\Controllers\Api\V1\Admin\HealthController;
use App\Http\Controllers\Api\V1\Admin\GroupAdminController;
use App\Http\Controllers\Api\V1\Admin\IncidentController;
use App\Http\Controllers\Api\V1\Admin\JobAdminController;
use App\Http\Controllers\Api\V1\Admin\PackageAdminController;
use App\Http\Controllers\Api\V1\Admin\PolicyAdminController;
use App\Http\Controllers\Api\V1\Admin\RemediationController;
use App\Http\Controllers\Api\V1\Admin\RiskController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DeviceBehaviorLogController;
use App\Http\Controllers\Api\V1\DeviceCheckinController;
use App\Http\Controllers\Api\V1\EnrollmentController;
use App\Http\Controllers\Api\V1\KeysetController;
use App\Http\Controllers\Api\V1\PackageController;
use App\Http\Controllers\Api\V1\Protection\CommandController as ProtectionCommandController;
use App\Http\Controllers\Api\V1\Protection\DeviceController as ProtectionDeviceController;
use App\Http\Controllers\Api\V1\Protection\EventController as ProtectionEventController;
use App\Http\Controllers\Api\V1\Protection\OverviewController as ProtectionOverviewController;
use App\Http\Controllers\Api\V1\Protection\PolicyController as ProtectionPolicyController;
use App\Http\Controllers\Api\V1\Protection\RecoveryController as ProtectionRecoveryController;
use App\Http\Controllers\Api\V1\Protection\ReleaseController as ProtectionReleaseController;
use App\Http\Controllers\Api\V1\Protection\ScheduleController as ProtectionScheduleController;
use App\Http\Controllers\Api\V1\Protection\SettingsController as ProtectionSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');

    Route::post('/device/enroll', [EnrollmentController::class, 'enroll'])->middleware('throttle:device-enroll');
    Route::post('/device/heartbeat', [DeviceCheckinController::class, 'heartbeat'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/checkin', [DeviceCheckinController::class, 'checkin'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/behavior-log', [DeviceBehaviorLogController::class, 'store'])->middleware(['device.auth', 'throttle:300,1']);
    // Software usage: the agent's per-program usage per day (no user names); cumulative totals, replaced per PC, day and path.
    Route::post('/device/usage-report', [\App\Http\Controllers\Api\V1\DeviceUsageReportController::class, 'store'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/pki/certificate', [\App\Http\Controllers\Api\V1\DevicePkiController::class, 'issue'])->middleware(['throttle:device-api', 'device.auth']);
    Route::get('/device/keyset', [KeysetController::class, 'index'])->middleware('throttle:device-api');
    Route::get('/device/policies', [DeviceCheckinController::class, 'policies'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/job-ack', [DeviceCheckinController::class, 'jobAck'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/job-result', [DeviceCheckinController::class, 'jobResult'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/compliance-report', [DeviceCheckinController::class, 'complianceReport'])->middleware(['throttle:device-api', 'device.auth']);
    Route::post('/device/signed-in-users', [DeviceCheckinController::class, 'signedInUsers'])->middleware(['throttle:device-api', 'device.auth']);
    Route::get('/device/packages/{packageVersionId}/download-meta', [PackageController::class, 'downloadMeta'])->middleware(['throttle:device-api', 'device.auth']);

    // Imaging: library files for an agent (image, WinPE, drivers), authorised by a relative signed URL bound to one deployment or kit.
    Route::get('/imaging/files/{file}/download', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'download'])
        ->middleware(['signed:relative', 'throttle:120,1'])
        ->whereUuid('file')
        ->name('imaging.file.download');
    // Imaging device endpoints (device-authenticated): personalization, runner result, capture upload, kit domain join.
    Route::middleware(['throttle:device-api', 'device.auth'])->prefix('device/imaging')->group(function () {
        Route::get('/deployments/{deployment}/personalize', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'personalize'])->whereUuid('deployment');
        Route::post('/report', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'report']);
        Route::post('/deployments/{deployment}/capture', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'captureStart'])->whereUuid('deployment');
        Route::post('/domain-join', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'domainJoin']);
        Route::post('/seal', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'seal']);
    });
    // Capture chunks: up to 64 MB each, many per file, so their own limit.
    Route::put('/device/imaging/deployments/{deployment}/capture', [\App\Http\Controllers\Api\V1\Imaging\ImagingDeviceController::class, 'captureChunk'])
        ->middleware(['throttle:600,1', 'device.auth'])->whereUuid('deployment');

    // Workstation Protection engine artifact: authorised by a relative signed URL carried in the install job.
    Route::get('/protection/engine-releases/{releaseId}/download', [ProtectionReleaseController::class, 'download'])
        ->middleware('signed:relative')
        ->name('protection.engine.release.download');

    // Windows sign-in (docs/strategy/IDENTITY_LOGON_CONTRACT.md). The built-in service calls these over loopback with its local token
    // (the config includes directory account secrets); the package download is authorised by the relative signed URL of the install job.
    Route::middleware(['throttle:identity-service-api', 'identity.service'])->prefix('identity')->group(function () {
        Route::get('/service/config', [\App\Http\Controllers\Api\V1\Identity\ServiceController::class, 'config']);
        Route::post('/service/register-key', [\App\Http\Controllers\Api\V1\Identity\ServiceController::class, 'registerKey'])->name('identity.service.register-key');
        Route::post('/service/health',[\App\Http\Controllers\Api\V1\Identity\ServiceController::class, 'health']);
        Route::post('/logon-events', [\App\Http\Controllers\Api\V1\Identity\LogonEventController::class, 'store']);
    });
    Route::get('/identity/logon-packages/{packageId}/download', [\App\Http\Controllers\Api\V1\Identity\ServiceController::class, 'download'])
        ->middleware('signed:relative')
        ->name('identity.logon.package.download');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
        Route::post('/auth/tokens', [AuthController::class, 'createApiToken'])->middleware('throttle:admin-login');

        Route::prefix('/admin')->group(function () {
            Route::get('/devices', [DeviceAdminController::class, 'index'])->middleware('permission:devices.read');
            Route::get('/devices/{id}', [DeviceAdminController::class, 'show'])->middleware('permission:devices.read');
            Route::patch('/devices/{id}', [DeviceAdminController::class, 'update'])->middleware('permission:devices.write');
            Route::post('/enrollment-tokens', [DeviceAdminController::class, 'createEnrollmentToken'])->middleware('permission:devices.write');

            Route::get('/groups', [GroupAdminController::class, 'index'])->middleware('permission:groups.read');
            Route::post('/groups', [GroupAdminController::class, 'store'])->middleware('permission:groups.write');

            Route::get('/packages', [PackageAdminController::class, 'index'])->middleware('permission:packages.read');
            Route::post('/packages', [PackageAdminController::class, 'store'])->middleware('permission:packages.write');
            Route::post('/packages/{packageId}/versions', [PackageAdminController::class, 'addVersion'])->middleware('permission:packages.write');

            Route::get('/policies', [PolicyAdminController::class, 'index'])->middleware('permission:policies.read');
            Route::post('/policies', [PolicyAdminController::class, 'store'])->middleware('permission:policies.write');
            Route::post('/policies/{policyId}/versions', [PolicyAdminController::class, 'createVersion'])->middleware('permission:policies.write');

            Route::get('/jobs', [JobAdminController::class, 'index'])->middleware('permission:jobs.read');
            Route::post('/jobs', [JobAdminController::class, 'store'])->middleware('permission:jobs.write');
            Route::post('/jobs/{jobId}/decide', [JobAdminController::class, 'decide'])->middleware(['permission:policies.privileged_execute', 'throttle:10,1']);

            Route::get('/audit-logs', [AuditAdminController::class, 'index'])->middleware('permission:audit.read');

            Route::get('/health/devices/{deviceId}/summary', [HealthController::class, 'summary'])->middleware('permission:health.read');
            Route::get('/health/devices/{deviceId}/trend', [HealthController::class, 'trend'])->middleware('permission:health.read');
            Route::get('/health/unhealthy', [HealthController::class, 'unhealthy'])->middleware('permission:health.read');
            Route::get('/health/devices/{deviceId}/compare', [HealthController::class, 'compare'])->middleware('permission:health.read');
            Route::get('/health/devices/{deviceId}/telemetry', [HealthController::class, 'telemetry'])->middleware('permission:health.read');

            Route::get('/risk/devices/{deviceId}', [RiskController::class, 'device'])->middleware('permission:risk.read');
            Route::get('/risk/findings', [RiskController::class, 'findings'])->middleware('permission:risk.read');
            Route::post('/risk/findings/{findingId}/suppress', [RiskController::class, 'suppress'])->middleware('permission:risk.write');
            Route::post('/risk/findings/{findingId}/review', [RiskController::class, 'review'])->middleware('permission:risk.write');
            Route::post('/risk/findings/{findingId}/escalate', [RiskController::class, 'escalate'])->middleware('permission:risk.write');

            Route::get('/incidents', [IncidentController::class, 'index'])->middleware('permission:incidents.read');
            Route::get('/incidents/{incidentId}', [IncidentController::class, 'show'])->middleware('permission:incidents.read');
            Route::get('/incidents/{incidentId}/timeline', [IncidentController::class, 'timeline'])->middleware('permission:incidents.read');
            Route::get('/devices/{deviceId}/timeline', [IncidentController::class, 'deviceTimeline'])->middleware('permission:incidents.read');

            Route::post('/assistant/ask', [AssistantController::class, 'ask'])->middleware('permission:assistant.use');
            Route::get('/assistant/sessions/{sessionId}', [AssistantController::class, 'history'])->middleware('permission:assistant.use');
            Route::get('/assistant/messages/{messageId}/evidence', [AssistantController::class, 'evidence'])->middleware('permission:assistant.use');
            Route::post('/assistant/recommendations/{recommendationId}/convert', [AssistantController::class, 'convertRecommendation'])->middleware('permission:assistant.convert');

            Route::get('/remediation/plans', [RemediationController::class, 'index'])->middleware('permission:remediation.read');
            Route::post('/remediation/recommendations/{recommendationId}/plans', [RemediationController::class, 'createFromRecommendation'])->middleware('permission:remediation.plan');
            Route::post('/remediation/plans/{planId}/validate', [RemediationController::class, 'validatePlan'])->middleware('permission:remediation.plan');
            Route::post('/remediation/plans/{planId}/approve', [RemediationController::class, 'approve'])->middleware('permission:remediation.approve');
            Route::post('/remediation/plans/{planId}/execute', [RemediationController::class, 'execute'])->middleware('permission:remediation.execute');
            Route::post('/remediation/actions/{actionId}/rollback', [RemediationController::class, 'rollback'])->middleware('permission:remediation.execute');

            Route::get('/approvals', [ApprovalController::class, 'index'])->middleware('permission:remediation.approve');
            Route::post('/approvals/{approvalId}/approve', [ApprovalController::class, 'approve'])->middleware('permission:remediation.approve');
            Route::post('/approvals/{approvalId}/reject', [ApprovalController::class, 'reject'])->middleware('permission:remediation.approve');

            Route::get('/autonomy/policies', [AutonomyPolicyController::class, 'index'])->middleware('permission:autonomy.manage');
            Route::post('/autonomy/policies', [AutonomyPolicyController::class, 'upsert'])->middleware('permission:autonomy.manage');

            Route::get('/autonomous-response/dashboard', [AutonomousResponseController::class, 'dashboard'])->middleware('permission:autonomous.read');
            Route::get('/autonomous-response/policies', [AutonomousResponseController::class, 'policyIndex'])->middleware('permission:autonomous.read');
            Route::post('/autonomous-response/policies', [AutonomousResponseController::class, 'policyStore'])->middleware('permission:autonomous.manage');
            Route::patch('/autonomous-response/policies/{policyId}', [AutonomousResponseController::class, 'policyUpdate'])->middleware('permission:autonomous.manage');
            Route::delete('/autonomous-response/policies/{policyId}', [AutonomousResponseController::class, 'policyDelete'])->middleware('permission:autonomous.manage');
            Route::get('/autonomous-response/mappings', [AutonomousResponseController::class, 'mappingIndex'])->middleware('permission:autonomous.read');
            Route::post('/autonomous-response/mappings', [AutonomousResponseController::class, 'mappingStore'])->middleware('permission:autonomous.manage');
            Route::patch('/autonomous-response/mappings/{mappingId}', [AutonomousResponseController::class, 'mappingUpdate'])->middleware('permission:autonomous.manage');
            Route::delete('/autonomous-response/mappings/{mappingId}', [AutonomousResponseController::class, 'mappingDelete'])->middleware('permission:autonomous.manage');
            Route::get('/autonomous-response/catalog', [AutonomousResponseController::class, 'catalogIndex'])->middleware('permission:autonomous.read');
            Route::get('/autonomous-response/decisions', [AutonomousResponseController::class, 'decisions'])->middleware('permission:autonomous.read');
            Route::get('/autonomous-response/decisions/{decisionId}', [AutonomousResponseController::class, 'showDecision'])->middleware('permission:autonomous.read');
            Route::post('/autonomous-response/evaluate', [AutonomousResponseController::class, 'evaluate'])->middleware('permission:autonomous.manage');
            Route::post('/autonomous-response/simulate', [AutonomousResponseController::class, 'simulate'])->middleware('permission:autonomous.manage');
            Route::post('/autonomous-response/decisions/{decisionId}/approve', [AutonomousResponseController::class, 'approve'])->middleware('permission:autonomous.approve');
            Route::post('/autonomous-response/decisions/{decisionId}/reject', [AutonomousResponseController::class, 'reject'])->middleware('permission:autonomous.approve');
            Route::post('/autonomous-response/decisions/{decisionId}/execute', [AutonomousResponseController::class, 'execute'])->middleware('permission:autonomous.execute');
            Route::post('/autonomous-response/decisions/{decisionId}/rollback', [AutonomousResponseController::class, 'rollback'])->middleware('permission:autonomous.execute');
        });

        // Workstation Protection (DMS Freeze). Permissions: protection.view / .operate / .manage / .recovery / .releases.
        Route::prefix('/protection')->group(function () {
            Route::get('/overview', [ProtectionOverviewController::class, 'show'])->middleware('permission:protection.view');
            Route::get('/reports/summary', [ProtectionOverviewController::class, 'report'])->middleware('permission:protection.view');

            Route::get('/devices', [ProtectionDeviceController::class, 'index'])->middleware('permission:protection.view');
            Route::get('/devices/{deviceId}', [ProtectionDeviceController::class, 'show'])->middleware('permission:protection.view');
            Route::get('/groups', [ProtectionDeviceController::class, 'groups'])->middleware('permission:protection.view');
            Route::get('/groups/{groupId}/devices', [ProtectionDeviceController::class, 'groupDevices'])->middleware('permission:protection.view');
            Route::get('/volumes', [ProtectionDeviceController::class, 'volumes'])->middleware('permission:protection.view');
            Route::get('/volumes/totals', [ProtectionDeviceController::class, 'volumeTotals'])->middleware('permission:protection.view');
            Route::get('/persistent-spaces', [ProtectionDeviceController::class, 'persistentSpaces'])->middleware('permission:protection.view');

            Route::get('/events', [ProtectionEventController::class, 'index'])->middleware('permission:protection.view');
            Route::get('/events/types', [ProtectionEventController::class, 'types'])->middleware('permission:protection.view');
            Route::get('/events/trend', [ProtectionEventController::class, 'trend'])->middleware('permission:protection.view');

            Route::get('/policies', [ProtectionPolicyController::class, 'index'])->middleware('permission:protection.view');
            Route::post('/policies/validate', [ProtectionPolicyController::class, 'validateConfig'])->middleware('permission:protection.manage');

            // Commands: the permission depends on the action, so the controller enforces it.
            Route::get('/commands', [ProtectionCommandController::class, 'index'])->middleware('permission:protection.view');
            Route::get('/commands/catalog', [ProtectionCommandController::class, 'catalog'])->middleware('permission:protection.view');
            Route::get('/commands/{commandId}', [ProtectionCommandController::class, 'show'])->middleware('permission:protection.view');
            Route::get('/command-batches/{batchId}', [ProtectionCommandController::class, 'batch'])->middleware('permission:protection.view');
            Route::post('/commands', [ProtectionCommandController::class, 'store']);
            Route::post('/commands/{commandId}/cancel', [ProtectionCommandController::class, 'cancel']);
            Route::post('/approvals/{approvalId}/approve', [ProtectionCommandController::class, 'approve']);
            Route::post('/approvals/{approvalId}/reject', [ProtectionCommandController::class, 'reject']);

            Route::get('/schedules', [ProtectionScheduleController::class, 'index'])->middleware('permission:protection.view');
            Route::post('/schedules', [ProtectionScheduleController::class, 'store'])->middleware('permission:protection.manage');
            Route::post('/schedules/preview', [ProtectionScheduleController::class, 'preview'])->middleware('permission:protection.manage');
            Route::get('/schedules/{scheduleId}', [ProtectionScheduleController::class, 'show'])->middleware('permission:protection.view');
            Route::match(['put', 'patch'], '/schedules/{scheduleId}', [ProtectionScheduleController::class, 'update'])->middleware('permission:protection.manage');
            Route::delete('/schedules/{scheduleId}', [ProtectionScheduleController::class, 'destroy'])->middleware('permission:protection.manage');
            Route::get('/schedules/{scheduleId}/executions', [ProtectionScheduleController::class, 'executions'])->middleware('permission:protection.view');
            Route::get('/maintenance-executions', [ProtectionScheduleController::class, 'allExecutions'])->middleware('permission:protection.view');

            Route::get('/blackouts', [ProtectionScheduleController::class, 'blackouts'])->middleware('permission:protection.view');
            Route::post('/blackouts', [ProtectionScheduleController::class, 'storeBlackout'])->middleware('permission:protection.manage');
            Route::match(['put', 'patch'], '/blackouts/{blackoutId}', [ProtectionScheduleController::class, 'updateBlackout'])->middleware('permission:protection.manage');
            Route::delete('/blackouts/{blackoutId}', [ProtectionScheduleController::class, 'destroyBlackout'])->middleware('permission:protection.manage');

            Route::get('/releases', [ProtectionReleaseController::class, 'index'])->middleware('permission:protection.view');
            Route::post('/releases', [ProtectionReleaseController::class, 'store'])->middleware('permission:protection.releases');
            Route::match(['put', 'patch'], '/releases/{releaseId}', [ProtectionReleaseController::class, 'update'])->middleware('permission:protection.releases');
            Route::post('/releases/{releaseId}/activate', [ProtectionReleaseController::class, 'activate'])->middleware('permission:protection.releases');
            Route::post('/releases/{releaseId}/retire', [ProtectionReleaseController::class, 'retire'])->middleware('permission:protection.releases');
            Route::post('/releases/{releaseId}/deploy', [ProtectionReleaseController::class, 'deploy'])->middleware('permission:protection.releases');
            Route::delete('/releases/{releaseId}', [ProtectionReleaseController::class, 'destroy'])->middleware('permission:protection.releases');

            Route::post('/recovery/response', [ProtectionRecoveryController::class, 'respond'])->middleware(['permission:protection.recovery', 'throttle:protection-recovery']);
            Route::post('/devices/{deviceId}/recovery-key/forget', [ProtectionRecoveryController::class, 'forgetKey'])->middleware('permission:protection.recovery');
            Route::get('/recovery/operations', [ProtectionRecoveryController::class, 'operations'])->middleware('permission:protection.recovery');
            Route::get('/recovery/coverage', [ProtectionRecoveryController::class, 'coverage'])->middleware('permission:protection.view');

            Route::get('/settings', [ProtectionSettingsController::class, 'show'])->middleware('permission:protection.view');
            Route::match(['put', 'patch'], '/settings', [ProtectionSettingsController::class, 'update'])->middleware('permission:protection.manage');
            Route::put('/settings/local-password', [ProtectionSettingsController::class, 'setLocalPassword'])->middleware(['permission:protection.manage', 'throttle:protection-secret']);
            Route::delete('/settings/local-password', [ProtectionSettingsController::class, 'clearLocalPassword'])->middleware('permission:protection.manage');
            Route::post('/settings/local-password/push', [ProtectionSettingsController::class, 'pushLocalPassword'])->middleware('permission:protection.manage');
        });
    });
});
