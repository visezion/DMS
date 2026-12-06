<?php

namespace App\Observers;

use App\Domain\Remediation\ProtectionAiActions;
use App\Models\ApprovalRequest;
use App\Models\ProtectionCommand;
use App\Models\RemediationAction;
use App\Models\RemediationActionResult;
use App\Models\RemediationPlan;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the remediation action of an AI protection command in step with the command's life.
 *
 * ProtectionActionExecutor submits a vetted action as a protection command (origin "ai", idempotency key
 * "ai-remediation-<remediation action id>"). The command then waits for the protection module's approval, gets its
 * job when a human approves, and finishes through the normal device job result. Observing the command (and the
 * protection approval request) lets the remediation action and its result show that progress: the job ids are linked
 * when the job appears (the existing job-result handling then records the outcome as for any remediation job),
 * and a rejected, expired or cancelled command ends the action instead of leaving it "pending approval" forever.
 *
 * Read-only for the protection module: it only writes remediation records. Never throws into the caller.
 */
class ProtectionRemediationLinkObserver
{
    public function updated(Model $model): void
    {
        try {
            if ($model instanceof ProtectionCommand) {
                $this->syncCommand($model);
            } elseif ($model instanceof ApprovalRequest) {
                $this->syncApproval($model);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function syncCommand(ProtectionCommand $command): void
    {
        $actionId = ProtectionAiActions::remediationActionId($command->idempotency_key);
        if ($actionId === null || $command->origin !== 'ai') {
            return;
        }

        [$actionStatus, $resultStatus, $error] = match ($command->status) {
            ProtectionCommand::STATUS_PENDING_APPROVAL => ['pending_approval', 'pending_approval', null],
            ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT => ['queued', 'queued', null],
            ProtectionCommand::STATUS_ACKED, ProtectionCommand::STATUS_RUNNING => ['running', 'running', null],
            ProtectionCommand::STATUS_SUCCEEDED => ['completed', 'success', null],
            ProtectionCommand::STATUS_FAILED => ['failed', 'failed', $command->error_code],
            ProtectionCommand::STATUS_EXPIRED => ['failed', 'expired', 'expired'],
            ProtectionCommand::STATUS_CANCELLED => ['failed', 'cancelled', $command->error_code ?? 'cancelled'],
            ProtectionCommand::STATUS_REJECTED => ['blocked', 'rejected', 'approval_rejected'],
            default => [null, null, null],
        };
        if ($actionStatus === null) {
            return;
        }

        $this->apply($actionId, $actionStatus, $resultStatus, $error, $command);
    }

    /**
     * A rejected or expired protection approval ends every AI command of its batch. The commands themselves are
     * updated with a bulk statement, which raises no model events, so the approval is the signal.
     */
    private function syncApproval(ApprovalRequest $approval): void
    {
        if ($approval->request_type !== 'protection_batch' || ! $approval->wasChanged('status')
            || ! in_array($approval->status, ['rejected', 'expired'], true)) {
            return;
        }

        $rejected = $approval->status === 'rejected';
        $commands = ProtectionCommand::query()
            ->withoutGlobalScopes()
            ->where('batch_id', $approval->request_ref_id)
            ->where('origin', 'ai')
            ->where('status', ProtectionCommand::STATUS_PENDING_APPROVAL)
            ->get();

        foreach ($commands as $command) {
            $actionId = ProtectionAiActions::remediationActionId($command->idempotency_key);
            if ($actionId !== null) {
                $this->apply(
                    $actionId,
                    $rejected ? 'blocked' : 'failed',
                    $rejected ? 'rejected' : 'expired',
                    $rejected ? 'approval_rejected' : 'approval_expired',
                    $command
                );
            }
        }
    }

    private function apply(string $actionId, string $actionStatus, string $resultStatus, ?string $error, ProtectionCommand $command): void
    {
        $action = RemediationAction::query()->withoutGlobalScopes()->find($actionId);
        if ($action === null) {
            return;
        }

        $terminal = in_array($resultStatus, ['success', 'failed', 'rejected', 'expired', 'cancelled'], true);
        $result = RemediationActionResult::query()->withoutGlobalScopes()->where('action_id', $actionId)->latest('created_at')->first();
        if ($result !== null) {
            $evidence = is_array($result->evidence) ? $result->evidence : [];
            $evidence['protection'] = array_merge(is_array($evidence['protection'] ?? null) ? $evidence['protection'] : [], [
                'command_id' => $command->id,
                'command_status' => $command->status,
                'error_code' => $error,
            ]);

            $result->forceFill([
                'job_id' => $command->job_id ?? $result->job_id,
                'job_run_id' => $command->job_run_id ?? $result->job_run_id,
                'status' => $resultStatus,
                'evidence' => $evidence,
                'error_text' => $error ?? $result->error_text,
                'finished_at' => $terminal ? ($result->finished_at ?? now()) : $result->finished_at,
            ])->save();
        }

        $action->forceFill(['status' => $actionStatus])->save();

        if (in_array($actionStatus, ['queued', 'running', 'completed'], true)) {
            RemediationPlan::query()
                ->withoutGlobalScopes()
                ->where('id', $action->plan_id)
                ->whereIn('status', ['pending_approval', 'approved'])
                ->update(['status' => 'executing', 'executed_at' => now()]);
        }
    }
}
