<?php

namespace App\Services\Automation\Actions;

use App\Exceptions\ProtectionException;
use App\Models\ProtectionCommand;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;

/**
 * protection.set_mode | maintenance | restart | discard_maintenance | diagnostics | status.
 *
 * Calls ProtectionCommandService::submit() with origin "system", so every rule of that service still applies (device
 * eligibility, idempotency, always-approval actions such as discard_maintenance, audit). The step then waits until the
 * commands reach a terminal state; commands that wait for a protection approval keep the step waiting.
 */
final class ProtectionCommandAction extends BaseAction
{
    public const VARIANTS = [
        'set_mode' => ['action' => ProtectionActionCatalog::SET_MODE, 'risk' => 'change', 'label' => 'Freeze, thaw or set the protection mode'],
        'maintenance' => ['action' => ProtectionActionCatalog::MAINTENANCE, 'risk' => 'change', 'label' => 'Open a protection maintenance window'],
        'restart' => ['action' => ProtectionActionCatalog::POWER, 'risk' => 'change', 'label' => 'Restart the computer (a frozen PC returns to its clean baseline)', 'fixed' => ['action' => 'restart']],
        'discard_maintenance' => ['action' => ProtectionActionCatalog::DISCARD_MAINTENANCE, 'risk' => 'change', 'label' => 'Discard maintenance changes and re-freeze'],
        'diagnostics' => ['action' => ProtectionActionCatalog::DIAGNOSTICS, 'risk' => 'read', 'label' => 'Collect protection diagnostics'],
        'status' => ['action' => ProtectionActionCatalog::STATUS, 'risk' => 'read', 'label' => 'Refresh protection status'],
    ];

    public function __construct(private readonly string $variant)
    {
    }

    public function key(): string { return 'protection.'.$this->variant; }
    public function label(): string { return self::VARIANTS[$this->variant]['label']; }
    public function risk(): string { return self::VARIANTS[$this->variant]['risk']; }
    public function describe(): string { return 'Runs the "'.self::VARIANTS[$this->variant]['action'].'" protection command on the run\'s devices. Params: params (the action\'s own parameters), reason, expires_in_minutes, device_ids.'; }

    public function validate(array $params): array
    {
        return isset($params['params']) && ! is_array($params['params']) ? [$this->key().': params must be an object.'] : [];
    }

    public function execute(ActionContext $context): ActionResult
    {
        $state = $context->state;
        $targets = $context->targets();
        if ($targets === []) {
            return ActionResult::done(['skipped' => true, 'command_ids' => []], 'No devices to act on.');
        }

        if (! isset($state['command_ids'])) {
            $definition = self::VARIANTS[$this->variant];
            $params = array_merge((array) $context->param('params', []), $definition['fixed'] ?? []);
            try {
                $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(
                    action: $definition['action'],
                    params: $params,
                    deviceIds: $targets,
                    reason: $context->param('reason', 'Automation run '.$context->run->id),
                    origin: 'system',
                    requestedBy: $context->humanActorId(),
                    idempotencyKey: $context->idempotencyKey(),
                    expiresInMinutes: $context->param('expires_in_minutes'),
                ));
            } catch (ProtectionException $e) {
                return ActionResult::failed($e->getMessage(), false);
            }
            $ids = array_map(fn (ProtectionCommand $c) => $c->id, $result->commands);
            if ($ids === []) {
                return ActionResult::done(['command_ids' => [], 'skipped' => count($result->skipped)], 'Every device was skipped by the protection rules.', count($targets), count($result->skipped));
            }
            $state = ['command_ids' => $ids, 'skipped' => count($result->skipped), 'total' => count($targets)];
        }

        $commands = ProtectionCommand::query()->whereIn('id', $state['command_ids'])->get();
        $open = $commands->filter(fn (ProtectionCommand $c) => $c->isOpen())->count();
        if ($open > 0) {
            return ActionResult::waiting($state, 30, $open.' command(s) still running or waiting for a protection approval.');
        }
        $failed = $commands->where('status', '!=', ProtectionCommand::STATUS_SUCCEEDED)->pluck('device_id')->all();
        $failedCount = count($failed) + (int) ($state['skipped'] ?? 0);
        $total = (int) ($state['total'] ?? $commands->count());
        $output = ['command_ids' => $state['command_ids'], 'failed_device_ids' => array_values($failed), 'succeeded' => $commands->count() - count($failed)];
        if ($failedCount >= $total && $total > 0) {
            return ActionResult::failed('The command did not succeed on any device.', false, $output);
        }

        return ActionResult::done($output, $failedCount > 0 ? "{$failedCount} of {$total} device(s) did not succeed." : 'Succeeded on all devices.', $total, $failedCount);
    }
}
