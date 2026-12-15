<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ProtectionException;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\AuditLogger;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class JobAdminController extends Controller
{
    public function index(): JsonResponse
    {
        $jobs = DmsJob::query()->latest('created_at')->paginate(25);
        // A protection job's console password hash is for the device only; it is never listed.
        $jobs->getCollection()->each(function (DmsJob $job): void {
            $job->payload = ProtectionPresenter::jobPayload($job->job_type, $job->payload);
        });

        return response()->json($jobs);
    }

    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'job_type' => ['required', 'string'],
            'payload' => ['required', 'array'],
            'target_type' => ['required', 'in:device,group'],
            'target_id' => ['required', 'string'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        // The target must exist in the caller's organisation (tenant scoping applies to these lookups).
        if ($payload['target_type'] === 'device') {
            Device::query()->findOrFail($payload['target_id']);
        } else {
            abort_unless(\App\Models\DeviceGroup::query()->whereKey($payload['target_id'])->exists(), 404, 'Device group not found.');
        }

        // Trusting a code-signing certificate on the PCs is done only by the server's own sync (CodeSigningTrustDispatcher).
        if (\App\Services\Trust\CodeSigningJobGuard::isCodeSigningJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule(\App\Services\Trust\CodeSigningJobGuard::CODE_RESERVED, 'Code-signing trust jobs are created only by the DMS server itself.', 403);
        }
        // Workstation Protection jobs carry their own permissions, approvals and idempotency (command_id): they are
        // created only through /api/v1/protection/commands, never through the generic job endpoint.
        if (ProtectionActionCatalog::isProtectionJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('protection_job_type_reserved', 'Protection jobs must be created through /api/v1/protection/commands.', 403);
        }

        // Patch installs and Windows Update policy go through the Updates pages (permissions, approvals, protection-aware runs).
        if (\App\Services\Patch\PatchRules::isChangingJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('patch_job_type_reserved', 'Update installation jobs are created from the Updates pages by a person.', 403);
        }

        // Classroom jobs (profiles, screen lock) are created by the Classroom pages and the timetable, for a person.
        if (\App\Services\Classroom\ClassroomRules::isClassroomJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('classroom_job_type_reserved', 'Classroom jobs are created from the Classroom pages by a person.', 403);
        }

        // Network discovery and SNMP polls carry credentials and probe the network: the Network pages create them, for a person.
        if (\App\Services\Network\NetworkRules::isNetworkJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('network_job_type_reserved', 'Network jobs are created from the Network pages by a person.', 403);
        }

        // Application control jobs and rules go through the Lockdown pages (permissions, second-person approval, audit gate).
        if (\App\Services\Lockdown\LockdownRules::isLockdownJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('lockdown_job_type_reserved', 'Application control jobs are created from the Lockdown pages by a person.', 403);
        }
        // Local-admin password rotation and temporary admin rights are created by the identity services (permission, approval, audit).
        if (\App\Services\Identity\IdentityJobs::isIdentityJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('identity_job_type_reserved', 'Local administrator and Windows sign-in jobs are created from the Directory and Windows sign-in pages by a person.', 403);
        }
        // Endpoint file backup jobs carry sealed repository credentials and are created only by the backup service (policy, permission, audit).
        if (\App\Services\Backup\EndpointBackupService::isBackupJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('backup_job_type_reserved', 'Endpoint backup jobs are created from the Backups page by a person.', 403);
        }
        // Wake-on-LAN preparation may carry the sealed BIOS password: created only from the power schedule pages (permission, password, audit).
        if (\App\Services\Power\PowerWake::isPrepareJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('power_job_type_reserved', 'Wake-on-LAN preparation jobs are created from the Power schedules pages by a person.', 403);
        }
        // Group Policy refresh and report jobs are created from the Group Policy pages (module on, domain-joined PC, recent agent).
        if (\App\Services\GroupPolicy\GpoJobs::isGpoJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('gpo_job_type_reserved', 'Group Policy jobs are created from the Group Policy pages by a person.', 403);
        }
        // Printer deployment jobs carry the whole desired printer state of a PC: the Printing module creates them, for a person.
        if (\App\Services\Printing\PrintingRules::isPrintJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('print_job_type_reserved', 'Printing jobs are created by the Printing module, not through the job API.', 403);
        }
        // Imaging jobs (download, re-image, capture, domain join) are created only by the Imaging pages after review.
        if (\App\Services\Imaging\ImageDeploymentService::isImagingJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('imaging_job_type_reserved', 'Imaging jobs are created from the Windows images pages by a person.', 403);
        }
        // Leaving the domain is one step of "Remove from DMS and the domain" (device page, permission, password, typed PC name).
        if (\App\Services\Devices\DeviceDecommissionService::isDecommissionJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('decommission_job_type_reserved', 'Leaving the domain is started from the device page (Remove from DMS and the domain) by a person.', 403);
        }
        // The consent question for remote support is created only by the remote session flow, so its answer can be trusted.
        if (\App\Services\Remote\RemoteRules::isRemoteJobType((string) $payload['job_type'])) {
            throw ProtectionException::rule('remote_job_type_reserved', 'Remote consent requests are created from the remote support flow by a person.', 403);
        }
        if ((string) $payload['job_type'] === 'apply_policy' && ($lockdownError = \App\Services\Lockdown\LockdownRules::firstErrorInPayload($payload['payload'])) !== null) {
            throw ProtectionException::rule('lockdown_rule_invalid', $lockdownError, 422);
        }
        if ((string) $payload['job_type'] === 'apply_policy') {
            // Rules that run commands as SYSTEM are only queued from a policy version confirmed with an admin's password.
            app(\App\Services\Policies\PrivilegedExecutionService::class)->assertPayloadAllowed(is_array($payload['payload']) ? $payload['payload'] : [], $request->user()?->id);
        }

        // Raw command jobs run as SYSTEM: the author needs policies.privileged_execute. With confirm_password (the admin's own
        // password) and a reason the job is queued at once; without it the job is held until one admin confirms it
        // (PrivilegedJobApproval). A wrong password creates nothing.
        $approvals = app(\App\Services\Jobs\PrivilegedJobApproval::class);
        $confirmedCommand = false;
        if (\App\Services\Jobs\PrivilegedJobApproval::requires((string) $payload['job_type'])) {
            if (! $approvals->mayAuthor($request->user())) {
                throw ProtectionException::rule('privileged_permission_required', 'Command jobs run as SYSTEM on the devices. Writing one needs the "policies.privileged_execute" permission.', 403);
            }
            $confirmedCommand = $request->input('confirm_password') !== null;
            if ($confirmedCommand && mb_strlen(trim((string) $request->input('reason', ''))) < 5) {
                throw ProtectionException::rule('reason_required', 'Give a reason (at least 5 characters): why this command must run on these devices.', 422);
            }
            if (trim((string) ($payload['payload']['script'] ?? '')) === '') {
                throw ProtectionException::rule('script_required', 'run_command requires payload.script.', 422);
            }
            $payload['payload']['script_sha256'] = strtolower(hash('sha256', (string) $payload['payload']['script']));
            if ($confirmedCommand) {
                $approvals->assertConfirmed($request->user(), $request->input('confirm_password'));
            }
        }

        if ((string) $payload['job_type'] === 'uninstall_agent') {
            // Server-side confirmation fields win over anything the caller put in the payload (no forged approver or TTL).
            $payload['payload'] = array_merge($payload['payload'], [
                'admin_confirmed' => true,
                'admin_confirmed_at' => now()->toIso8601String(),
                'admin_confirmed_by_user_id' => $request->user()?->id,
                'admin_confirmation_ttl_minutes' => 30,
                'admin_confirmation_nonce' => (string) Str::uuid(),
            ]);
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $payload['job_type'],
            'payload' => $payload['payload'],
            'target_type' => $payload['target_type'],
            'target_id' => $payload['target_id'],
            'priority' => $payload['priority'] ?? 100,
            'status' => 'queued',
            'created_by' => $request->user()?->id,
        ]);

        if ($job->target_type === 'device') {
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $job->target_id,
                'status' => 'pending',
            ]);
        } else {
            $devices = Device::query()->whereIn('id', function ($q) use ($job) {
                $q->from('device_group_memberships')->select('device_id')->where('device_group_id', $job->target_id);
            })->get();
            foreach ($devices as $device) {
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $device->id,
                    'status' => 'pending',
                ]);
            }
        }

        $row = $job->toArray();
        if (isset($row['payload']['script'])) {
            $row['payload']['script'] = \App\Services\Jobs\PrivilegedJobApproval::redactedScript($job);
        }
        $auditLogger->log('job.create', 'job', $job->id, null, $row, $request->user()?->id);
        if ($job->status === \App\Services\Jobs\PrivilegedJobApproval::STATUS && $confirmedCommand) {
            $approvals->release($job, $request->user(), (string) $request->input('reason'));
            $job->refresh();
        }

        return response()->json($job, 201);
    }

    /** Confirms (approve: needs confirm_password, the admin's own password) or refuses a held command job: policies.privileged_execute. The creator may confirm. */
    public function decide(Request $request, string $jobId): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'confirm_password' => ['required_if:decision,approve', 'nullable', 'string', 'max:255']]);
        $job = DmsJob::query()->findOrFail($jobId);
        try {
            $approval = app(\App\Services\Jobs\PrivilegedJobApproval::class)->decide($job, $request->user(), $data['decision'] === 'approve', $data['reason'], $data['confirm_password'] ?? null);
        } catch (\RuntimeException $e) {
            throw ProtectionException::rule('approval_refused', $e->getMessage(), 409);
        }

        return response()->json(['job_id' => $job->id, 'job_status' => $job->fresh()->status, 'approval_status' => $approval->status]);
    }
}
