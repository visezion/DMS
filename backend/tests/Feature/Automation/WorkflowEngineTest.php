<?php

namespace Tests\Feature\Automation;

use App\Integrations\EventCatalog;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\AutomationException;
use App\Services\Automation\EventBridge;
use App\Services\Automation\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeAutomationAction;
use Tests\TestCase;

class WorkflowEngineTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private WorkflowService $svc;
    private User $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAutomationAction::reset();
        $registry = app(ActionRegistry::class);
        $registry->register(new FakeAutomationAction('fake.read', 'read'));
        $registry->register(new FakeAutomationAction('fake.change', 'change'));
        $this->svc = app(WorkflowService::class);
        $this->publisher = $this->makeUser(['automation.publish', 'automation.edit', 'automation.run']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param list<array<string,mixed>> $steps @param array<string,mixed> $trigger @param array<string,mixed> $extra */
    private function workflow(array $steps, array $trigger = ['type' => 'manual'], array $extra = [], bool $publish = true): AutomationWorkflow
    {
        $wf = $this->svc->createDraft(['name' => 'Test '.Str::random(4), 'trigger' => $trigger, 'steps' => $steps] + $extra, $this->publisher);

        return $publish ? $this->svc->publish($wf, $this->publisher) : $wf;
    }

    private function go(AutomationWorkflow $wf, ?User $by = null, array $data = [], ?string $key = null): AutomationRun
    {
        $run = $this->svc->start($wf, 'manual', $key, $data, $by ?? $this->publisher);

        return $this->svc->advanceNow($run);
    }

    private function approve(): array
    {
        return ['id' => 'approve', 'action' => 'approval.require', 'params' => ['reason' => 'Please approve']];
    }

    // ---- basics ------------------------------------------------------------------------------------------------------

    public function test_a_manual_run_executes_steps_in_order_and_audits_every_step(): void
    {
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read'], ['id' => 'b', 'action' => 'fake.read', 'params' => ['x' => '{{ steps.a.n }}']]]);
        $run = $this->go($wf);

        $this->assertSame('succeeded', $run->status);
        $this->assertSame(['a', 'b'], $run->steps()->pluck('step_id')->all());
        $this->assertSame(2, AuditLog::query()->where('action', 'automation.step.succeeded')->where('entity_id', $run->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'automation.run.succeeded')->where('entity_id', $run->id)->count());
        $this->assertSame(0, FakeAutomationAction::$seenParams[1]['x']);
    }

    public function test_conditions_branch_and_a_step_when_clause_skips(): void
    {
        $steps = [
            ['id' => 'pick', 'action' => 'condition', 'params' => ['if' => ['path' => 'trigger.data.size', 'op' => 'gt', 'value' => 5], 'then' => 'big', 'else' => 'small']],
            ['id' => 'big', 'action' => 'fake.read', 'params' => ['label' => 'big']],
            ['id' => 'stop', 'action' => 'end'],
            ['id' => 'small', 'action' => 'fake.read', 'params' => ['label' => 'small'], 'when' => ['path' => 'trigger.data.size', 'op' => 'lte', 'value' => 5]],
        ];
        $wf = $this->workflow($steps);

        $this->go($wf, null, ['size' => 9]);
        $this->assertSame('big', FakeAutomationAction::$seenParams[0]['label']);
        $this->assertCount(1, FakeAutomationAction::$seenParams);

        FakeAutomationAction::reset();
        $this->go($wf, null, ['size' => 2]);
        $this->assertSame('small', FakeAutomationAction::$seenParams[0]['label']);
    }

    public function test_an_unknown_action_is_rejected_when_saving(): void
    {
        $this->expectException(AutomationException::class);
        $this->workflow([['id' => 'a', 'action' => 'shell.run', 'params' => ['cmd' => 'del *']]], publish: false);
    }

    // ---- triggers ----------------------------------------------------------------------------------------------------

    public function test_an_event_trigger_matches_conditions_and_is_idempotent_per_event(): void
    {
        $wf = $this->workflow(
            [['id' => 'a', 'action' => 'fake.read']],
            ['type' => 'event', 'event' => 'protection.alert', 'conditions' => ['path' => 'trigger.severity', 'op' => 'eq', 'value' => 'critical']],
        );
        $device = $this->makeDevice();

        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'noise', 'severity' => 'warning', 'occurred_at' => now()]);
        $this->assertSame(0, AutomationRun::query()->count(), 'a warning does not match the condition');

        $event = ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'boot_tamper', 'severity' => 'critical', 'occurred_at' => now()]);
        $this->assertSame(1, AutomationRun::query()->count());
        $run = AutomationRun::query()->firstOrFail();
        $this->assertSame('succeeded', $run->status, 'the queued job advanced the run');
        $this->assertSame([$device->id], $run->context['device_ids']);

        // The same event delivered again (hook plus NotificationRouter) never starts a second run.
        app(EventBridge::class)->dispatch(EventCatalog::PROTECTION_ALERT, 'critical', ['device_id' => $device->id], 'protection:'.$event->id);
        $this->assertSame(1, AutomationRun::query()->count());
        $this->assertSame(1, FakeAutomationAction::$executed);
    }

    public function test_a_draft_or_archived_workflow_ignores_events(): void
    {
        $this->workflow([['id' => 'a', 'action' => 'fake.read']], ['type' => 'event', 'event' => 'protection.alert'], [], false);
        $device = $this->makeDevice();
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'x', 'severity' => 'critical', 'occurred_at' => now()]);
        $this->assertSame(0, AutomationRun::query()->count());
    }

    public function test_a_schedule_fires_once_per_due_time_and_a_missed_window_is_skipped_not_run_late(): void
    {
        Carbon::setTestNow('2026-01-05 02:00:30');
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read']], ['type' => 'schedule', 'cron' => '0 2 * * *']);
        $this->assertSame(0, $this->svc->tick()['started'], 'the 02:00 that already passed when it was published does not fire');

        Carbon::setTestNow('2026-01-06 02:01:10');
        $this->assertSame(1, $this->svc->tick()['started']);
        $this->assertSame(0, $this->svc->tick()['started'], 'same due time, no second run');
        $this->assertSame('succeeded', AutomationRun::query()->where('workflow_id', $wf->id)->firstOrFail()->status);

        Carbon::setTestNow('2026-01-08 05:00:00'); // the 02:00 window was missed by three hours
        $this->assertSame(0, $this->svc->tick()['started']);
        $this->assertSame(1, AutomationRun::query()->count());
    }

    // ---- retries, timeouts, waiting ----------------------------------------------------------------------------------

    public function test_failed_steps_retry_with_growing_back_off_then_succeed(): void
    {
        Carbon::setTestNow('2026-01-05 10:00:00');
        FakeAutomationAction::$failFirst = 2;
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'retries' => 3]]);
        $run = $this->go($wf);

        $this->assertSame('waiting', $run->status);
        $this->assertSame(1, $run->attempt);
        $this->assertEquals(Carbon::now()->addSeconds(30), $run->wait_until);
        $this->assertSame('waiting', $this->svc->advanceNow($run)->status, 'not due yet: asking early changes nothing');
        $this->assertSame(1, FakeAutomationAction::$executed);

        Carbon::setTestNow(Carbon::now()->addSeconds(31));
        $this->svc->tick();
        $run->refresh();
        $this->assertSame(2, $run->attempt);
        $this->assertEquals(Carbon::now()->addSeconds(60), $run->wait_until, 'back-off doubles');

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->svc->tick();
        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(3, FakeAutomationAction::$executed);
    }

    public function test_exhausted_retries_fail_the_run_unless_on_error_continues(): void
    {
        FakeAutomationAction::$failForever = true;
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'retries' => 0], ['id' => 'b', 'action' => 'fake.read']]);
        $run = $this->go($wf);
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('boom', (string) $run->error);

        FakeAutomationAction::reset();
        FakeAutomationAction::$failFirst = 1;
        $wf2 = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'on_error' => 'continue'], ['id' => 'b', 'action' => 'fake.read']]);
        $run2 = $this->go($wf2);
        $this->assertSame('succeeded', $run2->status);
        $this->assertSame(['failed', 'succeeded'], $run2->steps()->pluck('status')->all());
    }

    public function test_a_step_that_waits_too_long_times_out(): void
    {
        Carbon::setTestNow('2026-01-05 10:00:00');
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'params' => ['wait_calls' => 1000], 'timeout_minutes' => 1]]);
        $run = $this->go($wf);
        $this->assertSame('waiting', $run->status);

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $this->svc->tick();
        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('longer than 1 minutes', (string) $run->error);
    }

    public function test_the_whole_run_has_a_timeout(): void
    {
        Carbon::setTestNow('2026-01-05 10:00:00');
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'params' => ['wait_calls' => 1000], 'timeout_minutes' => 600]], extra: ['limits' => ['run_timeout_minutes' => 10]]);
        $run = $this->go($wf);
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->svc->tick();
        $this->assertSame('timed_out', $run->refresh()->status);
    }

    public function test_a_wait_step_sleeps_without_blocking_and_resumes(): void
    {
        Carbon::setTestNow('2026-01-05 10:00:00');
        $wf = $this->workflow([['id' => 'w', 'action' => 'wait', 'params' => ['minutes' => 10]], ['id' => 'a', 'action' => 'fake.read']]);
        $run = $this->go($wf);
        $this->assertSame('waiting', $run->status);
        $this->assertSame(0, FakeAutomationAction::$executed);
        Carbon::setTestNow(Carbon::now()->addMinutes(4));
        $this->svc->tick();
        $this->assertSame('waiting', $run->refresh()->status);
        $this->assertSame(0, FakeAutomationAction::$executed);
        Carbon::setTestNow(Carbon::now()->addMinutes(7));
        $this->svc->tick();
        $this->assertSame('succeeded', $run->refresh()->status);
    }

    // ---- approvals gate ----------------------------------------------------------------------------------------------

    public function test_a_workflow_with_a_changing_step_and_no_approval_cannot_be_published(): void
    {
        try {
            $this->workflow([['id' => 'c', 'action' => 'fake.change']]);
            $this->fail('published');
        } catch (AutomationException $e) {
            $this->assertSame('unsafe_workflow', $e->errorCode);
            $this->assertStringContainsString('approval.require', $e->problems[0]);
        }
        $this->assertNotNull($this->workflow([$this->approve(), ['id' => 'c', 'action' => 'fake.change']]));
    }

    public function test_the_gate_is_also_enforced_at_run_time(): void
    {
        $admin = $this->makeUser(['platform.admin']);
        $wf = $this->workflow([['id' => 'c', 'action' => 'fake.change']], publish: false);
        $this->svc->setPreApproved($wf, true, $admin);
        $this->svc->publish($wf, $this->publisher);
        $wf->forceFill(['pre_approved' => false])->save(); // pre-approval withdrawn after publishing

        $run = $this->go($wf);
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('nobody approved', (string) $run->error);
        $this->assertSame(0, FakeAutomationAction::$executed);
    }

    public function test_the_approval_step_waits_for_one_person_who_may_be_the_starter_and_never_for_an_ai(): void
    {
        $wf = $this->workflow([$this->approve(), ['id' => 'c', 'action' => 'fake.change']]);
        $starter = $this->makeUser(['automation.run']);
        $approver = $this->makeUser(['automation.run']);
        $nobody = $this->makeUser(['automation.view']);
        $run = $this->go($wf, $starter);

        $this->assertSame('awaiting_approval', $run->status);
        $this->assertSame(0, FakeAutomationAction::$executed);
        $this->assertSame(1, ApprovalRequest::query()->where('request_type', 'automation_run')->where('request_ref_id', $run->id)->where('status', 'pending')->count());

        foreach ([[$approver, 'ai', 'human_required'], [$nobody, 'human', 'permission_required']] as [$who, $type, $code]) {
            try {
                $this->svc->decide($run, $who, true, null, $type);
                $this->fail('decided');
            } catch (AutomationException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame('awaiting_approval', $run->refresh()->status);

        // No second-person rule: the person who started the run may approve it.
        $this->svc->decide($run, $starter, true, 'ok');
        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame($starter->id, $run->approved_by);
        $this->assertSame(1, FakeAutomationAction::$executed);
        $this->assertSame(1, AuditLog::query()->where('action', 'automation.approval.approved')->where('entity_id', $run->id)->count());
    }

    public function test_a_rejected_or_expired_approval_stops_the_run_before_any_change(): void
    {
        $wf = $this->workflow([$this->approve(), ['id' => 'c', 'action' => 'fake.change']]);
        $starter = $this->makeUser(['automation.run']);
        $approver = $this->makeUser(['automation.run']);

        $run = $this->go($wf, $starter);
        $this->svc->decide($run, $approver, false, 'no');
        $this->assertSame('rejected', $run->refresh()->status);

        $run2 = $this->go($wf, $starter);
        ApprovalRequest::query()->where('request_ref_id', $run2->id)->update(['expires_at' => now()->subMinute()]);
        $this->svc->tick();
        $this->assertSame('failed', $run2->refresh()->status);
        $this->assertSame(0, FakeAutomationAction::$executed);
    }

    public function test_pre_approval_needs_platform_admin_is_audited_cleared_by_edits_and_refused_for_ai_drafts(): void
    {
        $wf = $this->workflow([['id' => 'c', 'action' => 'fake.change']], publish: false);
        try {
            $this->svc->setPreApproved($wf, true, $this->publisher);
            $this->fail('allowed');
        } catch (AutomationException $e) {
            $this->assertSame('platform_admin_required', $e->errorCode);
        }
        $admin = $this->makeUser(['platform.admin']);
        $this->svc->setPreApproved($wf, true, $admin);
        $this->assertTrue($wf->refresh()->pre_approved);
        $this->assertSame(1, AuditLog::query()->where('action', 'automation.workflow.pre_approved')->count());
        $this->svc->publish($wf, $this->publisher);

        $this->svc->update($wf, (array) $wf->definition, $this->publisher);
        $this->assertFalse($wf->refresh()->pre_approved);
        $this->assertSame('draft', $wf->status);

        $ai = $this->svc->createDraft(['name' => 'ai', 'trigger' => ['type' => 'manual'], 'steps' => [['id' => 'c', 'action' => 'fake.change']]], null, 'ai');
        try {
            $this->svc->setPreApproved($ai, true, $admin);
            $this->fail('allowed');
        } catch (AutomationException $e) {
            $this->assertSame('ai_origin', $e->errorCode);
        }
    }

    public function test_a_pre_approved_workflow_runs_changing_steps_without_an_approval_step(): void
    {
        $admin = $this->makeUser(['platform.admin']);
        $wf = $this->workflow([['id' => 'c', 'action' => 'fake.change']], publish: false);
        $this->svc->setPreApproved($wf, true, $admin);
        $this->svc->publish($wf, $this->publisher);

        $this->assertSame('succeeded', $this->go($wf)->status);
        $this->assertSame(1, FakeAutomationAction::$executed);
    }

    // ---- blast radius, idempotency, cancellation ---------------------------------------------------------------------

    public function test_more_devices_than_the_limit_blocks_the_run_instead_of_truncating(): void
    {
        $ids = array_map(fn () => $this->makeDevice()->id, range(1, 5));
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read']], extra: ['targets' => ['device_ids' => $ids], 'limits' => ['max_devices' => 3]]);
        $run = $this->go($wf);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('more than', (string) $run->error);
        $this->assertSame(0, FakeAutomationAction::$executed);
        $this->assertSame(1, AuditLog::query()->where('action', 'automation.run.blocked')->count());
    }

    public function test_the_run_stops_when_too_many_devices_fail_in_a_step(): void
    {
        $ids = array_map(fn () => $this->makeDevice()->id, range(1, 4));
        FakeAutomationAction::$deviceFailures = 2; // 50% of 4
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read'], ['id' => 'b', 'action' => 'fake.read']], extra: ['targets' => ['device_ids' => $ids], 'limits' => ['max_devices' => 10, 'stop_on_error_percent' => 30]]);
        $run = $this->go($wf);
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('2 of 4 devices failed', (string) $run->error);
        $this->assertSame(1, FakeAutomationAction::$executed, 'the second step never started');

        FakeAutomationAction::reset();
        FakeAutomationAction::$deviceFailures = 1; // 25%
        $this->assertSame('succeeded', $this->go($wf)->status);
    }

    public function test_the_same_trigger_key_returns_the_same_run_and_runs_are_rate_limited(): void
    {
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read']]);
        $one = $this->svc->start($wf, 'manual', 'same-key');
        $two = $this->svc->start($wf, 'manual', 'same-key');
        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, AutomationRun::query()->count());

        config(['automation.max_runs_per_workflow_per_hour' => 2]);
        $this->svc->start($wf, 'manual', 'k2');
        try {
            $this->svc->start($wf, 'manual', 'k3');
            $this->fail('allowed');
        } catch (AutomationException $e) {
            $this->assertSame('rate_limited', $e->errorCode);
        }
    }

    public function test_a_run_can_be_cancelled_and_a_waiting_run_stops_when_its_workflow_is_unpublished(): void
    {
        $wf = $this->workflow([['id' => 'a', 'action' => 'fake.read', 'params' => ['wait_calls' => 1000]]]);
        $run = $this->go($wf);
        $this->assertSame('waiting', $run->status);

        try {
            $this->svc->cancel($run, $this->publisher, 'ai');
            $this->fail('allowed');
        } catch (AutomationException $e) {
            $this->assertSame('human_required', $e->errorCode);
        }
        $this->svc->cancel($run, $this->publisher);
        $this->assertSame('cancelled', $run->refresh()->status);

        FakeAutomationAction::reset();
        $run2 = $this->go($wf);
        $this->svc->archive($wf, $this->publisher);
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->svc->tick();
        $this->assertSame('cancelled', $run2->refresh()->status);
        $this->assertStringContainsString('no longer published', (string) $run2->error);
    }

    // ---- dry run -----------------------------------------------------------------------------------------------------

    public function test_a_dry_run_simulates_changes_and_a_draft_can_never_run_for_real(): void
    {
        $wf = $this->workflow([$this->approve(), ['id' => 'c', 'action' => 'fake.change'], ['id' => 'n', 'action' => 'notify', 'params' => ['title' => 'x']]], publish: false);

        try {
            $this->svc->start($wf, 'manual', null, [], $this->publisher, false);
            $this->fail('started');
        } catch (AutomationException $e) {
            $this->assertSame('not_published', $e->errorCode);
        }

        $run = $this->svc->advanceNow($this->svc->start($wf, 'manual', null, [], $this->publisher, true));
        $this->assertSame('succeeded', $run->status);
        $this->assertTrue($run->dry_run);
        $this->assertSame(0, FakeAutomationAction::$executed);
        $this->assertGreaterThanOrEqual(1, FakeAutomationAction::$simulated);
        $this->assertSame(0, ApprovalRequest::query()->where('request_type', 'automation_run')->count());
        $this->assertSame(3, $run->steps()->where('simulated', true)->count());
    }
}
