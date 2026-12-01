<?php

namespace App\Services\Automation\Actions;

use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\User;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Patch\PatchException;
use App\Services\Patch\PatchRunService;

/**
 * patch.run: hands the devices to the Updates module's own run engine (thaw, install approved updates, restart, verify, re-freeze)
 * and waits for it. Nothing of that engine is duplicated here.
 *
 * Patch rules still apply: a person creates the run (the person who started the workflow, else the one who approved it), and a run that
 * thaws protected PCs needs a SECOND person's approval in the Updates module. If the workflow approver is a different person who holds
 * patch.approve and protection.operate, that decision is reused; otherwise the patch run waits in Updates for its own approval.
 * The step finishes "done" with output.ok = false when the run needs attention, so the workflow can branch (for example roll back).
 */
final class PatchRunAction extends BaseAction
{
    public function key(): string { return 'patch.run'; }
    public function label(): string { return 'Install approved updates (Updates module run)'; }
    public function risk(): string { return 'change'; }
    public function describe(): string { return 'Params: name, window_minutes, allow_reboot, on_failure (keep_maintenance|refreeze_anyway), max_reboot_cycles, max_concurrency, device_ids.'; }

    public function validate(array $params): array
    {
        $errors = [];
        if (isset($params['on_failure']) && ! in_array($params['on_failure'], ['keep_maintenance', 'refreeze_anyway'], true)) {
            $errors[] = 'patch.run: on_failure must be keep_maintenance or refreeze_anyway.';
        }

        return $errors;
    }

    public function execute(ActionContext $context): ActionResult
    {
        $state = $context->state;
        if (! isset($state['patch_run_id'])) {
            $targets = $context->targets();
            if ($targets === []) {
                return ActionResult::done(['ok' => true, 'skipped' => true, 'failed_device_ids' => []], 'No devices to patch.');
            }
            $starter = $context->run->started_by ? User::query()->find($context->run->started_by) : null;
            $approver = $context->run->approved_by ? User::query()->find($context->run->approved_by) : null;
            $actor = $starter ?? $approver;
            if ($actor === null) {
                return ActionResult::failed('A patch run must be created by a person. Start the workflow manually or add an approval step before it.', false);
            }
            $service = app(PatchRunService::class);
            try {
                $patchRun = $service->create([
                    'name' => (string) $context->param('name', 'Automation: '.($context->run->definition['name'] ?? 'workflow')),
                    'device_ids' => $targets,
                    'window_minutes' => (int) $context->param('window_minutes', 240),
                    'on_failure' => (string) $context->param('on_failure', 'keep_maintenance'),
                    'allow_reboot' => (bool) $context->param('allow_reboot', true),
                    'max_reboot_cycles' => (int) $context->param('max_reboot_cycles', 2),
                    'max_concurrency' => (int) $context->param('max_concurrency', 10),
                ], $actor, 'human');
                if ($patchRun->status === 'awaiting_approval' && $approver !== null && (int) $approver->id !== (int) $actor->id) {
                    try {
                        $service->approve($patchRun, $approver, 'human');
                    } catch (PatchException) {
                        // Stays in Updates, waiting for a person who may approve it.
                    }
                }
            } catch (PatchException $e) {
                return ActionResult::failed($e->getMessage(), false);
            }
            $state = ['patch_run_id' => $patchRun->id];
        }

        $run = PatchRun::query()->find($state['patch_run_id']);
        if (! $run) {
            return ActionResult::failed('The patch run no longer exists.', false);
        }
        if (! in_array($run->status, ['completed', 'needs_attention', 'cancelled', 'rejected'], true)) {
            return ActionResult::waiting($state, 60, 'Patch run is '.str_replace('_', ' ', (string) $run->status).'.');
        }

        $devices = PatchRunDevice::query()->where('run_id', $run->id)->get();
        $bad = $devices->whereIn('state', ['failed', 'attention', 'deferred'])->pluck('device_id')->values()->all();
        $ok = $run->status === 'completed';

        return ActionResult::done(
            ['ok' => $ok, 'status' => (string) $run->status, 'patch_run_id' => $run->id, 'failed_device_ids' => $bad],
            'Patch run '.str_replace('_', ' ', (string) $run->status).'.', $devices->count(), count($bad),
        );
    }

    public function simulate(\App\Services\Automation\ActionContext $context): ActionResult
    {
        return ActionResult::done(['simulated' => true, 'ok' => true, 'status' => 'completed', 'failed_device_ids' => [], 'would' => 'Create a patch run for '.count($context->targets()).' device(s)'], 'Dry run: no patch run created.', count($context->targets()), 0);
    }
}
