<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\ProtectionRecoveryOperation;
use App\Services\Protection\CommandBatchResult;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionCommandValidator;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionCommandQuery;
use App\Services\Protection\RecoveryCodeService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Admin intents: create (bulk) commands, follow them, cancel them and decide their approvals.
 */
class CommandController extends ProtectionApiController
{
    public function store(Request $request, ProtectionCommandService $service): JsonResponse
    {
        $data = $this->validated($request->all(), [
            'action' => ['required', 'string', 'max:64'],
            'params' => ['nullable', 'array'],
            'targets' => ['required', 'array'],
            'targets.device_ids' => ['nullable', 'array', 'max:'.ProtectionCommandService::MAX_TARGETS],
            'targets.device_ids.*' => ['uuid'],
            'targets.group_ids' => ['nullable', 'array', 'max:200'],
            'targets.group_ids.*' => ['uuid'],
            'targets.all' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'wave_size' => ['nullable', 'integer', 'min:1', 'max:500', 'required_with:wave_gap_minutes'],
            'wave_gap_minutes' => ['nullable', 'integer', 'min:1', 'max:1440', 'required_with:wave_size'],
            'public_base_url' => ['nullable', 'url', 'max:255'],
            'confirm_password' => ['nullable', 'string', 'max:255'],
        ]);

        $action = (string) $data['action'];
        if (! ProtectionActionCatalog::exists($action)) {
            throw ProtectionException::validation(['action' => ['Unknown protection action. Allowed: '.implode(', ', ProtectionActionCatalog::actions()).'.']]);
        }
        $user = $this->requirePermission($request, ProtectionActionCatalog::permission($action));

        $headerKey = $request->header('Idempotency-Key');
        $bodyKey = $data['idempotency_key'] ?? null;
        if (is_string($headerKey) && $headerKey !== '' && $bodyKey !== null && $bodyKey !== $headerKey) {
            throw ProtectionException::validation(['idempotency_key' => ['The Idempotency-Key header and the idempotency_key field differ.']]);
        }

        // Dangerous actions (always-approval) are confirmed with the caller's own password in the request body and run at once.
        $confirmed = ProtectionActionCatalog::requiresApproval($action, 'human');
        if ($confirmed) {
            Validator::make($request->all(), ActionConfirmation::rule())->validate();
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'protection.'.$action, 'protection_action', $action);
        }

        $result = $service->submit(new CommandSubmission(
            action: $action,
            params: (array) ($data['params'] ?? []),
            deviceIds: array_values((array) ($data['targets']['device_ids'] ?? [])),
            groupIds: array_values((array) ($data['targets']['group_ids'] ?? [])),
            allDevices: (bool) ($data['targets']['all'] ?? false),
            reason: $data['reason'] ?? null,
            origin: 'human', // AI-originated commands never come through this endpoint
            requestedBy: $user->id,
            idempotencyKey: (is_string($headerKey) && $headerKey !== '') ? $headerKey : $bodyKey,
            expiresInMinutes: isset($data['expires_in_minutes']) ? (int) $data['expires_in_minutes'] : null,
            staggerSeconds: isset($data['stagger_seconds']) ? (int) $data['stagger_seconds'] : null,
            publicBaseUrl: $data['public_base_url'] ?? null,
            waveSize: isset($data['wave_size']) ? (int) $data['wave_size'] : null,
            waveGapMinutes: isset($data['wave_gap_minutes']) ? (int) $data['wave_gap_minutes'] : null,
            confirmedBy: $confirmed ? $user : null,
        ));

        $status = $result->pendingApproval() ? 202 : ($result->createdCount() > 0 ? 201 : 200);

        return response()->json($this->batchPayload($result), $status);
    }

    public function index(Request $request, ProtectionCommandQuery $commands): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'device_id' => ['nullable', 'uuid'],
            'batch_id' => ['nullable', 'uuid'],
            'action' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string', 'max:200'],
            'origin' => ['nullable', 'string', 'in:human,ai,system'],
            'requested_by' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($commands->paginate($params, $paging['per_page'], $paging['page']));
    }

    public function show(string $commandId, ProtectionCommandQuery $commands): JsonResponse
    {
        $command = $commands->find($commandId);
        if ($command === null) {
            throw ProtectionException::notFound('Command not found.');
        }

        return response()->json($command);
    }

    public function batch(string $batchId, ProtectionCommandQuery $commands): JsonResponse
    {
        $batch = $commands->batch($batchId);
        if ($batch === null) {
            throw ProtectionException::notFound('Command batch not found.');
        }

        return response()->json($batch);
    }

    public function cancel(Request $request, string $commandId, ProtectionCommandService $service): JsonResponse
    {
        $data = $this->validated($request->all(), ['reason' => ['nullable', 'string', 'max:500']]);
        $command = ProtectionCommand::query()->find($commandId);
        if ($command === null) {
            throw ProtectionException::notFound('Command not found.');
        }
        // Cancelling needs the permission the action itself needs.
        $user = $this->requirePermission($request, ProtectionActionCatalog::permission($command->action));

        $cancelled = $service->cancel($command, $user->id, $data['reason'] ?? 'Cancelled by operator.');

        return response()->json(['command' => ProtectionPresenter::command($cancelled, Device::query()->whereKey($cancelled->device_id)->value('hostname'))]);
    }

    /**
     * Decide a protection approval that was left pending (AI-originated commands, or requests made before passwords replaced the
     * second-person rule). Approving needs the caller's own password in `confirm_password`; the requester may approve.
     */
    public function approve(Request $request, string $approvalId, ProtectionCommandService $commands, RecoveryCodeService $recovery): JsonResponse
    {
        return $this->decide($request, $approvalId, true, $commands, $recovery);
    }

    public function reject(Request $request, string $approvalId, ProtectionCommandService $commands, RecoveryCodeService $recovery): JsonResponse
    {
        return $this->decide($request, $approvalId, false, $commands, $recovery);
    }

    /**
     * What the UI may offer: actions, the permission each needs (and whether the caller has it), limits and vocabularies.
     */
    public function catalog(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $actions = [];
        foreach (ProtectionActionCatalog::actions() as $action) {
            $definition = ProtectionActionCatalog::definition($action);
            $actions[] = [
                'action' => $action,
                'job_type' => $definition['job_type'],
                'permission' => $definition['permission'],
                'allowed' => $user->hasPermission((string) $definition['permission']),
                'requires_engine' => (bool) $definition['requires_engine'],
                'requires_approval' => (bool) $definition['always_approval'],
                'reason_required' => (bool) $definition['reason_required'],
            ];
        }

        return response()->json([
            'actions' => $actions,
            'limits' => [
                'max_targets' => ProtectionCommandService::MAX_TARGETS,
                'restarts' => ['min' => 1, 'max' => 50],
                'delay_seconds' => ['min' => 0, 'max' => 3600],
                'expires_in_minutes' => ['min' => 1, 'max' => 10080],
            ],
            'modes' => ProtectionCommandValidator::SET_MODE_MODES,
            'restart_when' => ProtectionCommandValidator::RESTART_WHEN,
            'power_actions' => ProtectionCommandValidator::POWER_ACTIONS,
            'statuses' => array_merge(ProtectionCommand::OPEN_STATUSES, ProtectionCommand::TERMINAL_STATUSES),
            'display_statuses' => ProtectionStatus::DISPLAY_STATUSES,
        ]);
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    private function batchPayload(CommandBatchResult $result): array
    {
        $hostnames = Device::query()->whereIn('id', array_map(fn (ProtectionCommand $c) => $c->device_id, $result->commands))->pluck('hostname', 'id');

        return [
            'batch_id' => $result->batchId,
            'status' => $result->pendingApproval() ? 'pending_approval' : ($result->createdCount() > 0 ? 'queued' : 'unchanged'),
            'summary' => $result->summary(),
            'approval' => $result->approval !== null ? ProtectionPresenter::approval($result->approval) : null,
            'commands' => array_map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null) + ['duplicate' => in_array($c->id, $result->duplicateIds, true)], $result->commands),
            'skipped' => $result->skipped,
        ];
    }

    private function decide(Request $request, string $approvalId, bool $approve, ProtectionCommandService $commands, RecoveryCodeService $recovery): JsonResponse
    {
        $data = $this->validated($request->all(), ['note' => ['nullable', 'string', 'max:500'], 'confirm_password' => ['nullable', 'string', 'max:255']]);
        $user = $this->actor($request);
        $approval = ApprovalRequest::query()->find($approvalId);
        if ($approval === null || ! in_array($approval->request_type, ['protection_batch', 'protection_recovery'], true)) {
            throw ProtectionException::notFound('Protection approval request not found.');
        }
        if ($approve) {
            Validator::make($request->all(), ActionConfirmation::rule())->validate();
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'protection.approval', 'approval_request', (string) $approval->id);
        }

        if ($approval->request_type === 'protection_recovery') {
            $operation = ProtectionRecoveryOperation::query()->find($approval->request_ref_id);
            if ($operation === null) {
                throw ProtectionException::notFound('Recovery operation not found.');
            }
            $operation = $approve ? $recovery->approve($operation, $user, $data['note'] ?? null) : $recovery->reject($operation, $user, $data['note'] ?? null);

            return response()->json([
                'approval' => ProtectionPresenter::approval($approval->refresh()),
                'operation' => ProtectionPresenter::recoveryOperation($operation),
            ]);
        }

        if ($approve) {
            $released = $commands->approve($approval, $user, $data['note'] ?? null);
            $hostnames = Device::query()->whereIn('id', array_map(fn ($c) => $c->device_id, $released))->pluck('hostname', 'id');

            return response()->json([
                'approval' => ProtectionPresenter::approval($approval->refresh()),
                'released' => count($released),
                'commands' => array_map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null), $released),
            ]);
        }

        $count = $commands->reject($approval, $user, $data['note'] ?? null);

        return response()->json(['approval' => ProtectionPresenter::approval($approval->refresh()), 'rejected' => $count]);
    }
}
