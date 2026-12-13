<?php

namespace App\Services\Automation;

use App\Integrations\EventCatalog;
use App\Jobs\AdvanceAutomationRunJob;
use App\Models\ApprovalRequest;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\Automation\AutomationWorkflowVersion;
use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integrations\NotificationRouter;
use App\Services\Patch\PatchRunService;
use App\Models\Patch\PatchRun;
use App\Services\Protection\ProtectionCommandService;
use Cron\CronExpression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Workflow lifecycle and run control. Everything a person (or the scheduler / an event) may do with workflows goes through here.
 *
 * Human-only operations (publish, pre-approve, start, cancel, decide) take a User. There is no code path that gives them to an
 * AI helper: AI-created workflows are drafts with origin "ai", and a draft can only be dry-run.
 */
class WorkflowService
{
    public function __construct(
        private readonly DefinitionValidator $validator,
        private readonly WorkflowDrafts $drafts,
        private readonly WorkflowEngine $engine,
        private readonly AuditLogger $audit,
        private readonly NotificationRouter $router,
    ) {
    }

    // ---- drafts and publishing ---------------------------------------------------------------------------------------

    /** @param array<string,mixed> $definition */
    public function createDraft(array $definition, ?User $actor, string $origin = 'human', ?string $templateKey = null): AutomationWorkflow
    {
        return $this->drafts->createDraft($definition, $actor, $origin, $templateKey);
    }

    /** Editing sends a published workflow back to draft and clears its pre-approval: what was reviewed is no longer what is saved. */
    public function update(AutomationWorkflow $workflow, array $definition, User $actor): AutomationWorkflow
    {
        $definition = $this->normalise($definition);
        $this->assertValid($definition);
        $before = ['version' => $workflow->version, 'status' => $workflow->status, 'pre_approved' => $workflow->pre_approved];
        $workflow->forceFill([
            'name' => mb_substr((string) $definition['name'], 0, 160),
            'description' => isset($definition['description']) ? mb_substr((string) $definition['description'], 0, 1000) : null,
            'definition' => $definition, 'version' => $workflow->version + 1, 'status' => 'draft',
            'trigger_type' => (string) $definition['trigger']['type'],
            'trigger_event' => ($definition['trigger']['type'] ?? '') === 'event' ? (string) $definition['trigger']['event'] : null,
            'pre_approved' => false, 'pre_approved_by' => null, 'pre_approved_at' => null,
            'origin' => $workflow->origin === 'ai' ? 'human' : $workflow->origin, // a person has now reviewed and changed it
        ])->save();
        $this->audit->log('automation.workflow.updated', 'automation_workflow', $workflow->id, $before, ['version' => $workflow->version, 'status' => 'draft'], $actor->id);

        return $workflow;
    }

    public function publish(AutomationWorkflow $workflow, User $actor, string $actorType = 'human'): AutomationWorkflow
    {
        $this->assertHuman($actorType, 'publish a workflow');
        $def = (array) $workflow->definition;
        $this->assertValid($def);
        $problems = $this->validator->safetyProblems($def, (bool) $workflow->pre_approved);
        if ($problems !== []) {
            throw new AutomationException('unsafe_workflow', 'This workflow cannot be published yet.', $problems);
        }
        DB::transaction(function () use ($workflow, $actor, $def): void {
            $workflow->forceFill(['status' => 'published', 'published_by' => $actor->id, 'published_at' => now(), 'last_scheduled_at' => now()])->save();
            AutomationWorkflowVersion::query()->updateOrCreate(
                ['workflow_id' => $workflow->id, 'version' => $workflow->version],
                ['id' => (string) Str::orderedUuid(), 'definition' => $def, 'published_by' => $actor->id, 'created_at' => now()],
            );
        });
        $this->audit->log('automation.workflow.published', 'automation_workflow', $workflow->id, null, ['version' => $workflow->version, 'pre_approved' => $workflow->pre_approved, 'origin' => $workflow->origin], $actor->id);

        return $workflow;
    }

    public function archive(AutomationWorkflow $workflow, User $actor): AutomationWorkflow
    {
        $workflow->forceFill(['status' => 'archived'])->save();
        $this->audit->log('automation.workflow.archived', 'automation_workflow', $workflow->id, null, ['version' => $workflow->version], $actor->id);

        return $workflow;
    }

    /** "Pre-approved": its changing steps need no approval step. Only a platform administrator may grant it; it is cleared by any edit. */
    public function setPreApproved(AutomationWorkflow $workflow, bool $on, User $actor, string $actorType = 'human'): AutomationWorkflow
    {
        $this->assertHuman($actorType, 'pre-approve a workflow');
        if ($on) {
            if (! $actor->hasPermission('platform.admin')) {
                throw new AutomationException('platform_admin_required', 'Only a platform administrator can mark a workflow pre-approved.');
            }
            if ($workflow->origin === 'ai') {
                throw new AutomationException('ai_origin', 'A workflow drafted by AI must be reviewed and saved by a person before it can be pre-approved.');
            }
        }
        $workflow->forceFill(['pre_approved' => $on, 'pre_approved_by' => $on ? $actor->id : null, 'pre_approved_at' => $on ? now() : null])->save();
        $this->audit->log($on ? 'automation.workflow.pre_approved' : 'automation.workflow.pre_approval_removed', 'automation_workflow', $workflow->id, null, ['version' => $workflow->version], $actor->id);

        return $workflow;
    }

    // ---- runs --------------------------------------------------------------------------------------------------------

    /**
     * Creates (does not execute) a run. Idempotent per (workflow, trigger key): the same trigger returns the same run.
     *
     * @param  array<string,mixed>  $triggerData  event payload, or device_id / device_ids for a manual start
     */
    public function start(AutomationWorkflow $workflow, string $triggerType, ?string $triggerKey, array $triggerData = [], ?User $actor = null, bool $dryRun = false, string $severity = 'info'): AutomationRun
    {
        if (! $dryRun && $workflow->status !== 'published') {
            throw new AutomationException('not_published', 'Only a published workflow can run for real. Use a dry run to try a draft.');
        }
        $key = $triggerKey !== null && $triggerKey !== '' ? mb_substr($triggerKey, 0, 190) : ($dryRun ? 'dry:' : 'manual:').Str::uuid();
        $existing = AutomationRun::query()->where('workflow_id', $workflow->id)->where('trigger_key', $key)->first();
        if ($existing) {
            return $existing;
        }

        $def = (array) $workflow->definition;
        $limits = (array) ($def['limits'] ?? []);
        if (! $dryRun) {
            $perHour = (int) config('automation.max_runs_per_workflow_per_hour', 20);
            if (AutomationRun::query()->where('workflow_id', $workflow->id)->where('dry_run', false)->where('created_at', '>=', now()->subHour())->count() >= $perHour) {
                throw new AutomationException('rate_limited', "This workflow already started {$perHour} runs in the last hour.");
            }
            $active = AutomationRun::query()->where('workflow_id', $workflow->id)->where('dry_run', false)->whereNotIn('status', AutomationRun::FINISHED)->count();
            if ($active >= (int) ($limits['max_active_runs'] ?? 5)) {
                throw new AutomationException('too_many_active_runs', 'This workflow already has '.$active.' runs in progress.');
            }
        }

        $deviceIds = $this->resolveDevices((array) ($def['targets'] ?? []), $triggerData);
        $maxDevices = min((int) ($limits['max_devices'] ?? config('automation.default_max_devices', 25)), (int) config('automation.max_devices_per_run', 200));
        $tooMany = count($deviceIds) > $maxDevices;

        try {
            $run = AutomationRun::query()->create([
                'id' => (string) Str::orderedUuid(),
                'workflow_id' => $workflow->id, 'workflow_version' => $workflow->version,
                'status' => $tooMany ? 'failed' : 'pending', 'dry_run' => $dryRun,
                'trigger_type' => $triggerType, 'trigger_key' => $key,
                'definition' => $def + ['name' => $workflow->name],
                'context' => [
                    'trigger' => ['type' => $triggerType, 'event' => $def['trigger']['event'] ?? null, 'severity' => $severity, 'data' => $triggerData],
                    'device_ids' => $tooMany ? [] : $deviceIds, 'vars' => [], 'steps' => [], 'state' => [],
                ],
                'device_count' => count($deviceIds), 'started_by' => $actor?->id,
                'error' => $tooMany ? 'Not started: '.count($deviceIds)." devices is more than this workflow's limit of {$maxDevices}. Raise the limit on purpose or narrow the targets." : null,
                'finished_at' => $tooMany ? now() : null,
            ]);
        } catch (QueryException $e) {
            // Two triggers raced for the same key: the unique index decided, return the winner.
            $winner = AutomationRun::query()->where('workflow_id', $workflow->id)->where('trigger_key', $key)->first();
            if ($winner) {
                return $winner;
            }
            throw $e;
        }

        $this->audit->log($tooMany ? 'automation.run.blocked' : 'automation.run.created', 'automation_run', $run->id, null, [
            'workflow_id' => $workflow->id, 'version' => $workflow->version, 'trigger' => $triggerType, 'dry_run' => $dryRun, 'devices' => count($deviceIds), 'reason' => $run->error,
        ], $actor?->id);
        if ($tooMany && ! $dryRun) {
            $this->router->publish(EventCatalog::AUTOMATION_NOTICE, 'warning', 'Automation blocked: '.$workflow->name, (string) $run->error, ['run_id' => $run->id], 'automation-run:'.$run->id.':blocked', $run->tenant_id);
        }

        return $run;
    }

    public function dispatch(AutomationRun $run): void
    {
        if ($run->isFinished()) {
            return;
        }
        try {
            AdvanceAutomationRunJob::dispatch($run->id)->afterCommit();
        } catch (Throwable $e) {
            report($e); // the scheduler (dms:automation:tick) will pick the run up
        }
    }

    public function cancel(AutomationRun $run, User $actor, string $actorType = 'human'): AutomationRun
    {
        $this->assertHuman($actorType, 'cancel a run');
        if ($run->isFinished()) {
            throw new AutomationException('run_finished', 'This run is already finished.');
        }
        $this->audit->log('automation.run.cancel_requested', 'automation_run', $run->id, null, ['workflow_id' => $run->workflow_id], $actor->id);
        $this->recallInFlight($run, $actor);

        return $this->engine->cancelNow($run);
    }

    /** Best effort: protection commands that no device has picked up yet and a patch run that has not started are cancelled with the run. */
    private function recallInFlight(AutomationRun $run, User $actor): void
    {
        foreach ((array) (($run->context['state'] ?? [])) as $state) {
            try {
                foreach (ProtectionCommand::query()->whereIn('id', (array) ($state['command_ids'] ?? []))->get() as $command) {
                    if ($command->isOpen()) {
                        app(ProtectionCommandService::class)->cancel($command, $actor->id, 'Cancelled with automation run '.$run->id);
                    }
                }
                if (! empty($state['patch_run_id']) && ($patch = PatchRun::query()->find($state['patch_run_id']))) {
                    app(PatchRunService::class)->cancel($patch, $actor, 'human');
                }
            } catch (Throwable) {
                // Already picked up by a device or finished: it cannot be recalled, the run still stops.
            }
        }
    }

    /** A person decides the approval step of a run (the web layer asks for their password first). Never an AI; the person who started the run may approve it. */
    public function decide(AutomationRun $run, User $actor, bool $approve, ?string $note = null, string $actorType = 'human'): AutomationRun
    {
        $this->assertHuman($actorType, 'decide an approval');
        if (! $actor->hasPermission('automation.run')) {
            throw new AutomationException('permission_required', 'Deciding a workflow approval needs the automation run permission.');
        }
        $approval = $run->approval_request_id ? ApprovalRequest::query()->find($run->approval_request_id) : null;
        if ($run->status !== 'awaiting_approval' || ! $approval || $approval->status !== 'pending') {
            throw new AutomationException('not_awaiting_approval', 'This run is not waiting for an approval.');
        }
        if ($run->dry_run) {
            throw new AutomationException('dry_run', 'A dry run never needs an approval.');
        }
        if ($approval->expires_at && $approval->expires_at->lte(now())) {
            $approval->forceFill(['status' => 'expired'])->save();
            $this->wake($run);
            throw new AutomationException('expired', 'This approval expired.');
        }

        DB::transaction(function () use ($run, $approval, $actor, $approve, $note): void {
            $approval->forceFill([
                'status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : ($approve ? 'Approved.' : 'Rejected.'),
            ])->save();
            $run->forceFill($approve ? ['approved' => true, 'approved_by' => $actor->id] : [])->save();
            $this->wake($run);
            $this->audit->log($approve ? 'automation.approval.approved' : 'automation.approval.rejected', 'automation_run', $run->id, ['status' => 'pending'], [
                'approval_request_id' => $approval->id, 'workflow_id' => $run->workflow_id, 'note' => $note !== null ? mb_substr($note, 0, 200) : null,
            ], $actor->id);
        });
        $this->dispatch($run->refresh());

        return $run->refresh();
    }

    private function wake(AutomationRun $run): void
    {
        AutomationRun::query()->whereKey($run->id)->where('status', 'awaiting_approval')->update(['status' => 'waiting', 'wait_until' => null]);
    }

    // ---- scheduler ---------------------------------------------------------------------------------------------------

    /**
     * One scheduler pass for the CURRENT tenant: fire due cron triggers, expire stale approvals, advance runs that are due.
     *
     * @return array{started:int,advanced:int,expired:int}
     */
    public function tick(): array
    {
        $stats = ['started' => 0, 'advanced' => 0, 'expired' => 0];

        foreach (AutomationWorkflow::query()->where('status', 'published')->where('trigger_type', 'schedule')->get() as $workflow) {
            try {
                $cron = new CronExpression((string) ($workflow->definition['trigger']['cron'] ?? ''));
                $due = \Illuminate\Support\Carbon::instance($cron->getPreviousRunDate(now(), 0, true));
            } catch (Throwable) {
                continue;
            }
            $since = $workflow->last_scheduled_at ?? $workflow->published_at ?? now()->subMinutes(5);
            // A window that was missed is skipped, never run late: only fire a run that came due in the last 5 minutes.
            if ($due->gt($since) && $due->gte(now()->subMinutes(5))) {
                $workflow->forceFill(['last_scheduled_at' => $due])->save();
                try {
                    $run = $this->start($workflow, 'schedule', 'schedule:'.$due->format('Y-m-d\TH:i'), ['scheduled_for' => $due->toIso8601String()]);
                    $stats['started']++;
                    $this->advanceNow($run);
                } catch (AutomationException $e) {
                    $this->audit->log('automation.run.skipped', 'automation_workflow', $workflow->id, null, ['reason' => $e->getMessage()]);
                }
            }
        }

        foreach (ApprovalRequest::query()->where('request_type', 'automation_run')->where('status', 'pending')->where('expires_at', '<=', now())->limit(100)->get() as $approval) {
            $approval->forceFill(['status' => 'expired'])->save();
            AutomationRun::query()->whereKey($approval->request_ref_id)->where('status', 'awaiting_approval')->update(['status' => 'waiting', 'wait_until' => null]);
            $stats['expired']++;
        }

        $due = AutomationRun::query()
            ->where(fn ($q) => $q->whereIn('status', ['pending', 'waiting'])->where(fn ($w) => $w->whereNull('wait_until')->orWhere('wait_until', '<=', now()))
                ->orWhere(fn ($r) => $r->where('status', 'running')->where('locked_at', '<', now()->subSeconds((int) config('automation.lock_seconds', 600)))))
            ->orderBy('created_at')->limit(100)->get();
        foreach ($due as $run) {
            $this->advanceNow($run);
            $stats['advanced']++;
        }

        return $stats;
    }

    public function advanceNow(AutomationRun $run): AutomationRun
    {
        return $this->engine->advance($run);
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------

    /**
     * The devices a run started without a chosen device would act on, and the limit start() applies: more devices than the limit do not
     * "run the first N", the whole run is refused. Used by the workflow page so it says what a run really does.
     *
     * @return array{ids:list<string>,matched:int,max:int,too_many:bool}
     */
    public function previewTargets(AutomationWorkflow $workflow): array
    {
        $def = (array) $workflow->definition;
        $ids = $this->resolveDevices((array) ($def['targets'] ?? []), []);
        $max = min((int) (((array) ($def['limits'] ?? []))['max_devices'] ?? config('automation.default_max_devices', 25)), (int) config('automation.max_devices_per_run', 200));

        return ['ids' => $ids, 'matched' => count($ids), 'max' => $max, 'too_many' => count($ids) > $max];
    }

    /** @param array<string,mixed> $targets @param array<string,mixed> $triggerData @return list<string> */
    private function resolveDevices(array $targets, array $triggerData): array
    {
        $ids = [];
        if (! empty($targets['group_id'])) {
            $ids = array_merge($ids, DB::table('device_group_memberships')->where('device_group_id', (string) $targets['group_id'])->pluck('device_id')->all());
        }
        $ids = array_merge($ids, array_filter((array) ($targets['device_ids'] ?? []), 'is_string'));
        if (($targets['from_trigger'] ?? true) !== false) {
            if (! empty($triggerData['device_id']) && is_string($triggerData['device_id'])) {
                $ids[] = $triggerData['device_id'];
            }
            $ids = array_merge($ids, array_filter((array) ($triggerData['device_ids'] ?? []), 'is_string'));
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        // Tenant isolation: only devices of the current tenant survive this query.
        return Device::query()->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    /** @param array<string,mixed> $definition @return array<string,mixed> */
    private function normalise(array $definition): array
    {
        return $this->drafts->normalise($definition);
    }

    /** @param array<string,mixed> $definition */
    private function assertValid(array $definition): void
    {
        $this->drafts->assertValid($definition);
    }

    private function assertHuman(string $actorType, string $what): void
    {
        if ($actorType !== 'human') {
            throw new AutomationException('human_required', "Only a person can {$what}. AI helpers and automation may propose, never decide.");
        }
    }
}
