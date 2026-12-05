<?php

namespace App\Domain\Remediation;

use App\Domain\Common\DeviceProtectionFactsBuilder;
use App\Exceptions\ProtectionException;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionCommand;
use App\Models\RemediationAction;
use App\Models\RemediationPlan;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionStatus;

/**
 * Executes the vetted AI protection actions (ProtectionAiActions) for the remediation planner.
 *
 * Execution is a single call: ProtectionCommandService::submit(new CommandSubmission(..., origin: 'ai')). Nothing here
 * creates a job. The protection module then applies its own rules to the command: a mutating action (the re-freeze)
 * waits for a human decision through POST /api/v1/protection/approvals/{id}/approve and is only turned into a
 * `protection_set_mode` job at that moment; read-only actions are queued at once. Every command is audited by the
 * module (`protection.command.create`, origin "ai") and by this class (`remediation.protection_action.submitted`).
 *
 * Before submitting, the executor re-checks from stored data that the action still makes sense (the plan may be hours
 * old): the jobs kill switch is off, the human who executes the plan may operate protection, and, for the re-freeze,
 * the device is online, expected to be protected, reports "unprotected", is not in maintenance or emergency recovery
 * and has no other open mode/maintenance command (the AI never competes with a human command).
 */
class ProtectionActionExecutor
{
    public function __construct(
        private readonly ProtectionCommandService $commands,
        private readonly DeviceProtectionFactsBuilder $facts,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Whether a vetted action is applicable to the device right now. Used to decide what may be recommended and
     * re-checked at execution time.
     *
     * @return array{ok:bool,code:?string,reason:?string}
     */
    public function applicability(string $actionKey, ?string $deviceId): array
    {
        if (! ProtectionAiActions::isVetted($actionKey)) {
            return $this->no('action_not_vetted', 'This is not a vetted protection action.');
        }

        $device = $deviceId !== null && $deviceId !== '' ? Device::query()->find($deviceId) : null;
        if ($device === null) {
            return $this->no('device_not_found', 'The target device was not found.');
        }

        if (! ProtectionAiActions::isMutating($actionKey)) {
            return ['ok' => true, 'code' => null, 'reason' => null];
        }

        // Re-freeze: only a device that should be protected, is online and reports "unprotected".
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $facts = $this->facts->build($device);
        if ($state === null || $facts === null) {
            return $this->no('no_protection_data', 'No protection report has been received from this device.');
        }
        if ($state->engine_installed === false) {
            return $this->no('engine_not_installed', 'The protection engine is not installed on this device.');
        }
        if (! $facts['fresh']) {
            return $this->no('device_offline', 'The device is offline, so its protection state cannot be confirmed.');
        }
        if ($state->requested_mode === 'emergency_recovery') {
            return $this->no('emergency_recovery_active', 'The device is in emergency recovery; only a human may change its mode.');
        }
        if ($state->maintenance_phase !== null && ! in_array($state->maintenance_phase, ProtectionStatus::MAINTENANCE_FINAL_PHASES, true)) {
            return $this->no('maintenance_active', 'A maintenance session is active on this device.');
        }
        if (! $facts['expected_protected']) {
            return $this->no('not_expected_protected', 'Protection is not expected on this device: its requested mode is not frozen and no active protection policy applies.');
        }
        if ($facts['display_status'] !== 'unprotected') {
            return $this->no('not_unprotected', sprintf('The device reports "%s", not "unprotected"; a re-freeze is not needed or not safe to propose.', $facts['display_status']));
        }

        $competing = ProtectionCommand::query()
            ->where('device_id', $device->id)
            ->whereIn('action', [ProtectionActionCatalog::SET_MODE, ProtectionActionCatalog::MAINTENANCE])
            ->whereIn('status', ProtectionCommand::OPEN_STATUSES)
            ->exists();
        if ($competing) {
            return $this->no('conflicting_command_open', 'Another mode or maintenance command is already open for this device.');
        }

        return ['ok' => true, 'code' => null, 'reason' => null];
    }

    /**
     * @return array{status:string,code:?string,reason:?string,command:?ProtectionCommand,batch_id:?string,approval_id:?string,duplicate:bool}
     */
    public function execute(RemediationAction $action, RemediationPlan $plan, ?User $actor): array
    {
        $key = (string) $action->action_type;
        if (! ProtectionAiActions::isVetted($key)) {
            return $this->blocked('action_not_vetted', 'This is not a vetted protection action.');
        }

        $deviceId = (string) ($action->target_device_id ?? '');
        if ($deviceId === '' || $action->target_group_id !== null) {
            return $this->blocked('device_scope_required', 'Protection actions target exactly one device.');
        }

        // The same remediation action never creates a second command (a retried execution returns the first one).
        $idempotencyKey = ProtectionAiActions::IDEMPOTENCY_PREFIX.$action->id;
        $existing = ProtectionCommand::query()->where('device_id', $deviceId)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return $this->submitted($existing, $existing->batch_id, $existing->approval_request_id, true);
        }

        if ($this->killSwitchEnabled()) {
            return $this->blocked('kill_switch_enabled', 'The jobs kill switch is on: AI protection commands are not created while it is on.');
        }

        $protectionAction = ProtectionAiActions::protectionAction($key);
        $permission = ProtectionActionCatalog::permission($protectionAction);
        if ($actor !== null && ! $actor->hasPermission($permission)) {
            return $this->blocked('permission_denied', 'You need the '.$permission.' permission to run protection actions from a remediation plan.');
        }

        $applicability = $this->applicability($key, $deviceId);
        if (! $applicability['ok']) {
            return $this->blocked((string) $applicability['code'], (string) $applicability['reason']);
        }

        try {
            $result = $this->commands->submit(new CommandSubmission(
                action: $protectionAction,
                params: ProtectionAiActions::params($key),
                deviceIds: [$deviceId],
                reason: $this->reason($key, $plan),
                origin: 'ai',
                requestedBy: $actor?->id,
                idempotencyKey: $idempotencyKey,
            ));
        } catch (ProtectionException $e) {
            return $this->blocked($e->errorCode, $e->getMessage());
        }

        $command = $result->commands[0] ?? null;
        if ($command === null) {
            $skip = $result->skipped[0] ?? null;

            return $this->blocked((string) ($skip['code'] ?? 'not_submitted'), (string) ($skip['reason'] ?? 'The protection module did not create a command.'));
        }

        $this->audit->log(
            'remediation.protection_action.submitted',
            'remediation_action',
            (string) $action->id,
            null,
            [
                'plan_id' => $plan->id,
                'action_type' => $key,
                'protection_action' => $protectionAction,
                'command_id' => $command->id,
                'command_status' => $command->status,
                'approval_request_id' => $command->approval_request_id,
                'device_id' => $deviceId,
                'origin' => 'ai',
            ],
            $actor?->id,
            null
        );

        return $this->submitted($command, $result->batchId, $result->approval?->id ?? $command->approval_request_id, in_array($command->id, $result->duplicateIds, true));
    }

    private function reason(string $key, RemediationPlan $plan): string
    {
        if ($key === ProtectionAiActions::REFREEZE) {
            return 'Re-freeze proposed by the DMS AI (remediation plan '.$plan->id.'): the device is expected to be protected but reports "unprotected". Freezes on the next restart; no restart is forced.';
        }

        return 'Protection check requested by the DMS AI (remediation plan '.$plan->id.').';
    }

    private function killSwitchEnabled(): bool
    {
        $setting = ControlPlaneSetting::query()->find('jobs.kill_switch');

        return is_array($setting?->value) && (bool) ($setting->value['value'] ?? false);
    }

    /**
     * @return array{ok:bool,code:?string,reason:?string}
     */
    private function no(string $code, string $reason): array
    {
        return ['ok' => false, 'code' => $code, 'reason' => $reason];
    }

    /**
     * @return array{status:string,code:?string,reason:?string,command:?ProtectionCommand,batch_id:?string,approval_id:?string,duplicate:bool}
     */
    private function blocked(string $code, string $reason): array
    {
        return ['status' => 'blocked', 'code' => $code, 'reason' => $reason, 'command' => null, 'batch_id' => null, 'approval_id' => null, 'duplicate' => false];
    }

    /**
     * @return array{status:string,code:?string,reason:?string,command:?ProtectionCommand,batch_id:?string,approval_id:?string,duplicate:bool}
     */
    private function submitted(ProtectionCommand $command, ?string $batchId, ?string $approvalId, bool $duplicate): array
    {
        return ['status' => 'submitted', 'code' => null, 'reason' => null, 'command' => $command, 'batch_id' => $batchId, 'approval_id' => $approvalId, 'duplicate' => $duplicate];
    }
}
