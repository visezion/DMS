<?php

namespace App\Services\Automation;

use App\Integrations\EventCatalog;
use App\Models\ApprovalRequest;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationRunStep;
use App\Models\Automation\AutomationWorkflow;
use App\Services\AuditLogger;
use App\Services\Integrations\NotificationRouter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one workflow run, a step at a time, as a persisted state machine.
 *
 *  - pending -> running -> (waiting | awaiting_approval)* -> succeeded | failed | cancelled | rejected | timed_out
 *  - Every step is a row (automation_run_steps) and an audit entry. Waiting never blocks a worker: the run is saved with wait_until
 *    and the scheduler (dms:automation:tick) or a queued job picks it up again.
 *  - Only one executor works on a run at a time (atomic claim on status; a lock older than automation.lock_seconds is reclaimed).
 *  - Safety gates are re-checked at run time, not only at publish time: a change action without an approved approval step (or a
 *    pre-approved workflow) fails the step; a draft/archived workflow stops its live runs; blast-radius limits stop the run.
 *  - Dry runs call simulate() on every action except read-only ones, so nothing changes and nothing is sent.
 */
class WorkflowEngine
{
    public function __construct(
        private readonly ActionRegistry $actions,
        private readonly AuditLogger $audit,
        private readonly NotificationRouter $router,
    ) {
    }

    public function advance(AutomationRun $run): AutomationRun
    {
        // A run that is backing off or sleeping is not due yet, whoever asks (scheduler, queue job or a person).
        if ($run->wait_until !== null && $run->wait_until->isFuture()) {
            return $run;
        }
        if (! $this->claim($run)) {
            return $run->refresh();
        }

        try {
            for ($i = 0; $i < (int) config('automation.max_steps_per_tick', 60); $i++) {
                $run->refresh();
                if ($run->isFinished()) {
                    return $run;
                }
                if ($run->cancel_requested) {
                    $this->finish($run, 'cancelled', 'Cancelled by a person.');

                    return $run;
                }
                $workflow = AutomationWorkflow::query()->find($run->workflow_id);
                if (! $run->dry_run && (! $workflow || $workflow->status !== 'published')) {
                    $this->finish($run, 'cancelled', 'The workflow is no longer published, so this run was stopped.');

                    return $run;
                }
                $limitMinutes = (int) ($run->definition['limits']['run_timeout_minutes'] ?? config('automation.default_run_timeout_minutes', 1440));
                if ($run->started_at && $run->started_at->copy()->addMinutes($limitMinutes)->isPast()) {
                    $this->finish($run, 'timed_out', "The run took longer than {$limitMinutes} minutes.");

                    return $run;
                }
                $steps = (array) ($run->definition['steps'] ?? []);
                $step = $steps[$run->cursor] ?? null;
                if ($step === null) {
                    $this->finish($run, 'succeeded', null);

                    return $run;
                }
                if (! $this->runStep($run, $workflow, (array) $step)) {
                    return $run;
                }
            }
            $run->forceFill(['status' => 'waiting', 'wait_until' => now()])->save();
        } catch (Throwable $e) {
            report($e);
            $this->finish($run->refresh(), 'failed', 'Internal error: '.mb_substr($e->getMessage(), 0, 300));
        } finally {
            AutomationRun::query()->whereKey($run->id)->update(['locked_at' => null]);
        }

        return $run->refresh();
    }

    /** Stops a run that nobody is executing right now. A run that is mid-step stops at the next step boundary. */
    public function cancelNow(AutomationRun $run, string $message = 'Cancelled by a person.'): AutomationRun
    {
        $run->forceFill(['cancel_requested' => true])->save();
        if ($this->claim($run)) {
            try {
                $this->finish($run->refresh(), 'cancelled', $message);
            } finally {
                AutomationRun::query()->whereKey($run->id)->update(['locked_at' => null]);
            }
        }

        return $run->refresh();
    }

    private function claim(AutomationRun $run): bool
    {
        $claimed = AutomationRun::query()->whereKey($run->id)->whereIn('status', ['pending', 'waiting', 'awaiting_approval'])
            ->update(['status' => 'running', 'locked_at' => now()]);
        if ($claimed === 0) {
            $stale = now()->subSeconds((int) config('automation.lock_seconds', 600));
            $claimed = AutomationRun::query()->whereKey($run->id)->where('status', 'running')->where('locked_at', '<', $stale)
                ->update(['locked_at' => now()]);
        }
        if ($claimed === 0) {
            return false;
        }
        $run->refresh();
        if ($run->started_at === null) {
            $run->forceFill(['started_at' => now()])->save();
            $this->audit->log('automation.run.started', 'automation_run', $run->id, null, ['workflow_id' => $run->workflow_id, 'dry_run' => $run->dry_run, 'trigger' => $run->trigger_type, 'devices' => $run->device_count], $run->started_by);
        }

        return true;
    }

    /** @param array<string,mixed> $step @return bool true to keep going with the next step */
    private function runStep(AutomationRun $run, ?AutomationWorkflow $workflow, array $step): bool
    {
        $id = (string) $step['id'];
        $actionKey = (string) ($step['action'] ?? '');
        if (! $this->actions->has($actionKey)) {
            $this->finish($run, 'failed', "Step \"{$id}\" names an action that does not exist: {$actionKey}.");

            return false;
        }
        $action = $this->actions->get($actionKey);
        $context = (array) $run->context;
        $context['run'] = ['id' => $run->id, 'dry_run' => $run->dry_run];

        if (isset($step['when']) && ! Conditions::evaluate((array) $step['when'], $context)) {
            $this->record($run, $step, 'skipped', 1, [], 'Skipped: its "when" condition is false.', false);
            $this->moveTo($run, $run->cursor + 1);

            return true;
        }

        $row = AutomationRunStep::query()->where('run_id', $run->id)->where('seq', $run->cursor)->whereIn('status', ['running', 'waiting'])->first();
        if ($run->step_started_at === null) {
            $run->forceFill(['step_started_at' => now()])->save();
        }
        $rendered = Conditions::render((array) ($step['params'] ?? []), $context);
        $timeout = (int) ($step['timeout_minutes'] ?? $this->defaultTimeout($actionKey, $rendered));
        if ($run->step_started_at->copy()->addMinutes($timeout)->isPast()) {
            return $this->failed($run, $step, $row, ActionResult::failed("The step took longer than {$timeout} minutes.", false));
        }

        $state = (array) ($context['state'][$id] ?? []);
        $ctx = new ActionContext($run, $step, $rendered, $state, array_values((array) ($context['device_ids'] ?? [])), $run->dry_run);

        if (! $run->dry_run && ($blocked = $this->gate($run, $workflow, $action, $rendered)) !== null) {
            return $this->failed($run, $step, $row, ActionResult::failed($blocked, false));
        }

        try {
            $result = $run->dry_run && ! $action->safeInDryRun() ? $action->simulate($ctx) : $action->execute($ctx);
        } catch (Throwable $e) {
            report($e);
            $result = ActionResult::failed('The action raised an error: '.mb_substr($e->getMessage(), 0, 300));
        }

        return match ($result->status) {
            ActionResult::DONE => $this->done($run, $step, $row, $result),
            ActionResult::WAITING => $this->waiting($run, $step, $row, $result, $actionKey),
            ActionResult::AWAIT_APPROVAL => $this->awaitApproval($run, $workflow, $step, $row, $result),
            ActionResult::REJECTED => $this->rejected($run, $step, $row, $result),
            ActionResult::END => $this->ended($run, $step, $row, $result),
            default => $this->failed($run, $step, $row, $result),
        };
    }

    /** @param array<string,mixed> $params */
    private function defaultTimeout(string $actionKey, array $params): int
    {
        return match ($actionKey) {
            'approval.require' => (int) config('automation.approval_expiry_hours', 48) * 60 + 5,
            'patch.run' => (int) ($params['window_minutes'] ?? 240) + 180,
            'wait' => (int) ($params['minutes'] ?? 1) + 5,
            'device.verify' => (int) ($params['timeout_minutes'] ?? 30) + 5,
            default => (int) config('automation.default_step_timeout_minutes', 120),
        };
    }

    /** The human gate, re-checked at run time. @return string|null why the step must not run */
    private function gate(AutomationRun $run, ?AutomationWorkflow $workflow, WorkflowAction $action, array $params): ?string
    {
        $risk = $action->risk();
        $changing = $risk === 'change';
        $manyWrites = $risk === 'write' && ! empty($params['per_device']) && $run->device_count > (int) config('automation.wide_change_devices', 10);
        if (! $changing && ! $manyWrites) {
            return null;
        }
        if ($run->approved || ($workflow && $workflow->pre_approved)) {
            return null;
        }

        return $changing
            ? 'This step changes protection, power, software or updates and nobody approved it. Add an approval step before it.'
            : "This step would touch {$run->device_count} devices and nobody approved it.";
    }

    private function done(AutomationRun $run, array $step, ?AutomationRunStep $row, ActionResult $r): bool
    {
        $id = (string) $step['id'];
        $context = (array) $run->context;
        $output = $r->output + ['message' => $r->message];
        $context['steps'][$id] = $output;
        unset($context['state'][$id]);
        $updates = ['attempt' => 0, 'step_started_at' => null, 'wait_until' => null];
        if ($r->setDevices !== null) {
            $context['device_ids'] = array_values($r->setDevices);
            $updates['device_count'] = count($r->setDevices);
        }
        $updates['error_count'] = $run->error_count + $r->devicesFailed;
        $run->forceFill($updates + ['context' => $context])->save();
        $this->record($run, $step, 'succeeded', $row?->attempt ?? 1, $output, $r->message, ! empty($r->output['simulated']), $row);

        $limits = (array) ($run->definition['limits'] ?? []);
        $percent = (int) ($limits['stop_on_error_percent'] ?? config('automation.default_stop_on_error_percent', 30));
        $maxErrors = isset($limits['max_errors']) ? (int) $limits['max_errors'] : null;
        if ($r->devicesFailed > 0 && $r->devicesTotal > 0 && ($r->devicesFailed * 100 / $r->devicesTotal) >= $percent) {
            $this->finish($run, 'failed', "Stopped: {$r->devicesFailed} of {$r->devicesTotal} devices failed in step \"{$id}\" (limit {$percent}%).");

            return false;
        }
        if ($maxErrors !== null && $run->error_count >= $maxErrors) {
            $this->finish($run, 'failed', "Stopped: {$run->error_count} errors reached the limit of {$maxErrors}.");

            return false;
        }

        if ($r->goto !== null) {
            if ($r->goto === 'end') {
                $this->finish($run, 'succeeded', null);

                return false;
            }
            $index = $this->indexOf($run, $r->goto);
            if ($index !== null) {
                $this->moveTo($run, $index);

                return true;
            }
        }
        $this->moveTo($run, $run->cursor + 1);

        return true;
    }

    private function waiting(AutomationRun $run, array $step, ?AutomationRunStep $row, ActionResult $r, string $actionKey): bool
    {
        $id = (string) $step['id'];
        $context = (array) $run->context;
        $context['state'][$id] = $r->state;
        $run->forceFill([
            'context' => $context, 'wait_until' => now()->addSeconds($r->waitSeconds),
            'status' => $actionKey === 'approval.require' ? 'awaiting_approval' : 'waiting',
        ])->save();
        $this->record($run, $step, 'waiting', $row?->attempt ?? 1, $r->output, $r->message, $run->dry_run, $row, false);

        return false;
    }

    private function awaitApproval(AutomationRun $run, ?AutomationWorkflow $workflow, array $step, ?AutomationRunStep $row, ActionResult $r): bool
    {
        $id = (string) $step['id'];
        $approval = ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(),
            'request_type' => 'automation_run',
            'request_ref_id' => $run->id,
            'risk_level' => in_array($r->output['risk'] ?? 'high', ['low', 'medium', 'high', 'critical'], true) ? $r->output['risk'] : 'high',
            'reason' => mb_substr('Workflow "'.($workflow->name ?? 'workflow').'": '.$r->message, 0, 1000),
            'requested_by' => $run->started_by,
            'status' => 'pending',
            'expires_at' => now()->addHours((int) config('automation.approval_expiry_hours', 48)),
        ]);
        $context = (array) $run->context;
        $context['state'][$id] = ['requested' => true];
        $run->forceFill(['context' => $context, 'approval_request_id' => $approval->id, 'approved' => false, 'status' => 'awaiting_approval', 'wait_until' => null])->save();
        $this->record($run, $step, 'waiting', $row?->attempt ?? 1, ['approval_request_id' => $approval->id], 'Waiting for a person to approve: '.$r->message, false, $row, false);
        $this->audit->log('automation.approval.requested', 'automation_run', $run->id, null, ['approval_request_id' => $approval->id, 'step' => $id, 'reason' => $r->message], $run->started_by);

        return false;
    }

    private function rejected(AutomationRun $run, array $step, ?AutomationRunStep $row, ActionResult $r): bool
    {
        $this->record($run, $step, 'failed', $row?->attempt ?? 1, [], $r->message, false, $row);
        $this->finish($run, 'rejected', $r->message);

        return false;
    }

    private function ended(AutomationRun $run, array $step, ?AutomationRunStep $row, ActionResult $r): bool
    {
        $this->record($run, $step, 'succeeded', $row?->attempt ?? 1, ['end' => $r->endStatus], $r->message, $run->dry_run, $row);
        $this->finish($run, $r->endStatus, $r->message);

        return false;
    }

    private function failed(AutomationRun $run, array $step, ?AutomationRunStep $row, ActionResult $r): bool
    {
        $id = (string) $step['id'];
        $retries = min((int) ($step['retries'] ?? 0), (int) config('automation.max_retries', 5));
        if ($r->retryable && $run->attempt < $retries) {
            $attempt = $run->attempt + 1;
            $delay = min((int) config('automation.retry_max_seconds', 3600), (int) config('automation.retry_base_seconds', 30) * (2 ** ($attempt - 1)));
            $run->forceFill(['attempt' => $attempt, 'status' => 'waiting', 'wait_until' => now()->addSeconds($delay)])->save();
            $this->record($run, $step, 'waiting', $attempt, [], "Attempt {$attempt} of ".($retries + 1)." failed: {$r->message} Retrying in {$delay}s.", false, $row, false);

            return false;
        }

        $context = (array) $run->context;
        $context['steps'][$id] = $r->output + ['failed' => true, 'message' => $r->message];
        unset($context['state'][$id]);
        $run->forceFill(['context' => $context, 'error_count' => $run->error_count + 1, 'attempt' => 0, 'step_started_at' => null])->save();
        $this->record($run, $step, 'failed', $row?->attempt ?? 1, $r->output, $r->message, false, $row);

        $policy = (string) ($step['on_error'] ?? 'stop');
        if ($policy === 'continue') {
            $this->moveTo($run, $run->cursor + 1);

            return true;
        }
        if (str_starts_with($policy, 'goto:') && ($index = $this->indexOf($run, substr($policy, 5))) !== null) {
            $this->moveTo($run, $index);

            return true;
        }
        $this->finish($run, 'failed', "Step \"{$id}\" failed: {$r->message}");

        return false;
    }

    private function moveTo(AutomationRun $run, int $cursor): void
    {
        $run->forceFill(['cursor' => $cursor, 'attempt' => 0, 'step_started_at' => null, 'wait_until' => null])->save();
    }

    private function indexOf(AutomationRun $run, string $stepId): ?int
    {
        foreach ((array) ($run->definition['steps'] ?? []) as $i => $s) {
            if (($s['id'] ?? null) === $stepId) {
                return (int) $i;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $output */
    private function record(AutomationRun $run, array $step, string $status, int $attempt, array $output, ?string $message, bool $simulated, ?AutomationRunStep $row = null, bool $audit = true): void
    {
        $finished = in_array($status, ['succeeded', 'failed', 'skipped'], true);
        $data = [
            'status' => $status, 'attempt' => $attempt, 'simulated' => $simulated || $run->dry_run,
            'output' => $this->smallOutput($output), 'message' => $message !== null ? mb_substr($message, 0, 1000) : null,
            'finished_at' => $finished ? now() : null,
        ];
        if ($row) {
            $row->forceFill($data)->save();
        } else {
            AutomationRunStep::query()->create($data + [
                'id' => (string) Str::orderedUuid(), 'run_id' => $run->id, 'seq' => $run->cursor, 'step_id' => (string) $step['id'],
                'action' => (string) $step['action'], 'started_at' => now(),
            ]);
        }
        if ($audit && $finished) {
            $this->audit->log('automation.step.'.$status, 'automation_run', $run->id, null, [
                'workflow_id' => $run->workflow_id, 'step' => $step['id'], 'action' => $step['action'], 'attempt' => $attempt,
                'dry_run' => $run->dry_run, 'message' => $message !== null ? mb_substr($message, 0, 300) : null, 'devices' => $run->device_count,
            ], $run->approved_by ?? $run->started_by);
        }
    }

    /** @param array<string,mixed> $output @return array<string,mixed> */
    private function smallOutput(array $output): array
    {
        $json = json_encode($output);
        if ($json !== false && strlen($json) <= 8000) {
            return $output;
        }

        return ['truncated' => true];
    }

    private function finish(AutomationRun $run, string $status, ?string $message): void
    {
        $run->forceFill([
            'status' => $status, 'error' => $status === 'succeeded' ? null : $message, 'finished_at' => now(),
            'wait_until' => null, 'step_started_at' => null,
        ])->save();
        $this->audit->log('automation.run.'.$status, 'automation_run', $run->id, null, [
            'workflow_id' => $run->workflow_id, 'dry_run' => $run->dry_run, 'message' => $message !== null ? mb_substr($message, 0, 300) : null, 'errors' => $run->error_count,
        ], $run->approved_by ?? $run->started_by);

        if (! $run->dry_run && in_array($status, ['failed', 'timed_out', 'rejected'], true)) {
            $name = (string) ($run->definition['name'] ?? 'workflow');
            $this->router->publish(EventCatalog::AUTOMATION_NOTICE, 'warning', "Automation {$status}: {$name}", (string) $message, ['run_id' => $run->id, 'workflow_id' => $run->workflow_id, 'status' => $status], 'automation-run:'.$run->id.':'.$status, $run->tenant_id);
        }
    }
}
