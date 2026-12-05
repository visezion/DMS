<?php

namespace App\Services\Automation\Actions;

use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Automation\Conditions;

/**
 * Flow-control actions (no side effects): wait, condition, end and the approval gate.
 * One class per key keeps the registry simple; each is created with the key it answers to.
 */
final class FlowActions extends BaseAction
{
    public function __construct(private readonly string $kind)
    {
    }

    public function key(): string { return ['wait' => 'wait', 'condition' => 'condition', 'end' => 'end', 'approval' => 'approval.require'][$this->kind]; }
    public function label(): string { return ['wait' => 'Wait', 'condition' => 'Branch on a condition', 'end' => 'Finish the workflow here', 'approval' => 'Require a person to approve'][$this->kind]; }
    public function risk(): string { return 'read'; }

    public function describe(): string
    {
        return [
            'wait' => 'Params: minutes (1 to 1440). The run sleeps, it does not block a worker.',
            'condition' => 'Params: if (a condition), then (step id or "end"), else (step id or "end").',
            'end' => 'Params: outcome (succeeded|failed), message. Use it on a branch.',
            'approval' => 'Params: reason, risk (low|medium|high|critical), expires_hours. A person with automation.run decides; the run waits.',
        ][$this->kind];
    }

    public function validate(array $params): array
    {
        return match ($this->kind) {
            'wait' => ((int) ($params['minutes'] ?? 0) < 1 || (int) ($params['minutes'] ?? 0) > 1440) ? ['wait: minutes must be between 1 and 1440.'] : [],
            'condition' => array_merge($this->requireKeys($params, ['if']), Conditions::validate($params['if'] ?? null, 'condition')),
            'end' => isset($params['outcome']) && ! in_array($params['outcome'], ['succeeded', 'failed'], true) ? ['end: outcome must be succeeded or failed.'] : [],
            default => [],
        };
    }

    public function safeInDryRun(): bool
    {
        return $this->kind === 'condition' || $this->kind === 'end';
    }

    public function execute(ActionContext $context): ActionResult
    {
        switch ($this->kind) {
            case 'wait':
                $state = $context->state;
                $until = isset($state['until']) ? (int) $state['until'] : now()->timestamp + 60 * (int) $context->param('minutes', 1);
                if (now()->timestamp >= $until) {
                    return ActionResult::done(['waited_minutes' => (int) $context->param('minutes', 1)]);
                }

                return ActionResult::waiting(['until' => $until], max(5, min(300, $until - now()->timestamp)), 'Waiting.');
            case 'condition':
                $result = Conditions::evaluate((array) $context->param('if'), $context->context());
                $goto = (string) ($result ? $context->param('then', '') : $context->param('else', ''));

                return ActionResult::done(['result' => $result], $result ? 'Condition is true.' : 'Condition is false.', 0, 0, $goto !== '' ? $goto : null);
            case 'end':
                return ActionResult::end((string) $context->param('outcome', 'succeeded'), (string) $context->param('message', ''));
            default:
                return $this->approval($context);
        }
    }

    private function approval(ActionContext $context): ActionResult
    {
        $state = $context->state;
        if (empty($state['requested'])) {
            return ActionResult::awaitApproval((string) $context->param('reason', 'This workflow wants to make changes.'), (string) $context->param('risk', 'high'));
        }
        $approval = $context->run->approval_request_id ? \App\Models\ApprovalRequest::query()->find($context->run->approval_request_id) : null;
        if (! $approval) {
            return ActionResult::failed('The approval request is missing.', false);
        }
        if ($approval->status === 'approved') {
            return ActionResult::done(['approved_by' => $approval->decided_by], 'Approved.');
        }
        if ($approval->status === 'rejected') {
            return ActionResult::rejected('The approval was rejected: '.mb_substr((string) $approval->decision_note, 0, 200));
        }
        if ($approval->status === 'expired' || ($approval->expires_at && $approval->expires_at->lte(now()))) {
            return ActionResult::failed('The approval expired before anyone decided.', false);
        }

        return ActionResult::waiting($state, 300, 'Waiting for a person to decide.');
    }

    public function simulate(ActionContext $context): ActionResult
    {
        return match ($this->kind) {
            'wait' => ActionResult::done(['simulated' => true, 'would' => 'wait '.(int) $context->param('minutes', 1).' minute(s)'], 'Dry run: not waiting.'),
            'approval' => ActionResult::done(['simulated' => true, 'would' => 'ask a person to approve: '.mb_substr((string) $context->param('reason', ''), 0, 120)], 'Dry run: treated as approved.'),
            default => $this->execute($context),
        };
    }
}
