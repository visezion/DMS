<?php

namespace Tests\Feature\Automation;

use App\Models\ApprovalRequest;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\DeviceProtectionState;
use App\Models\Helpdesk\Ticket;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\DefinitionValidator;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeAutomationAction;
use Tests\TestCase;

/** The three shipped templates: valid and safe as shipped, dry-run with fakes, and (c) and (b) end to end on the real services. */
class WorkflowTemplatesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private WorkflowService $svc;
    private User $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAutomationAction::reset();
        $this->svc = app(WorkflowService::class);
        $this->publisher = $this->makeUser(['automation.publish', 'automation.edit', 'automation.run']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function publishTemplate(string $key, array $options = []): AutomationWorkflow
    {
        $wf = $this->svc->createDraft(WorkflowTemplates::definition($key, $options), $this->publisher, 'template', $key);

        return $this->svc->publish($wf, $this->publisher);
    }

    public function test_every_template_is_valid_and_safe_as_shipped(): void
    {
        $validator = app(DefinitionValidator::class);
        foreach (array_keys(WorkflowTemplates::catalog()) as $key) {
            $def = WorkflowTemplates::definition($key);
            $this->assertSame([], $validator->validate($def), $key);
            $this->assertSame([], $validator->safetyProblems($def, false), $key.' must pass the approval gate without pre-approval');
        }
    }

    public function test_protected_maintenance_dry_run_takes_the_success_path_and_never_touches_anything(): void
    {
        $devices = [$this->makeDevice()->id, $this->makeDevice()->id];
        $wf = $this->publishTemplate('protected_maintenance', ['device_ids' => $devices]);
        $run = $this->svc->advanceNow($this->svc->start($wf, 'manual', null, [], $this->publisher, true));

        $this->assertSame('succeeded', $run->status);
        $ids = $run->steps()->pluck('step_id')->all();
        $this->assertSame(['approve', 'notify-start', 'patch', 'verify', 'check', 'report-ok'], $ids);
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_protected_maintenance_rolls_back_with_discard_maintenance_when_the_updates_do_not_finish(): void
    {
        $devices = [$this->makeDevice()->id];
        // The Updates module run is replaced by a double that reports a failed device; everything else is the real template.
        app(ActionRegistry::class)->register(new FakeAutomationAction('patch.run', 'change'));
        FakeAutomationAction::$simulateOutput = ['ok' => false, 'status' => 'needs_attention', 'failed_device_ids' => $devices];
        $wf = $this->publishTemplate('protected_maintenance', ['device_ids' => $devices]);
        $run = $this->svc->advanceNow($this->svc->start($wf, 'manual', null, [], $this->publisher, true));

        $ids = $run->steps()->pluck('step_id')->all();
        $this->assertContains('rollback', $ids);
        $this->assertContains('report-failed', $ids);
        $this->assertNotContains('report-ok', $ids);
        $this->assertSame('failed', $run->status);
        $rollback = $run->steps()->where('step_id', 'rollback')->firstOrFail();
        $this->assertSame('protection.discard_maintenance', $rollback->action);
        $this->assertTrue($rollback->simulated);
    }

    public function test_the_protected_maintenance_patch_step_uses_the_updates_module_not_its_own_engine(): void
    {
        $this->assertSame('patch.run', collect(WorkflowTemplates::definition('protected_maintenance')['steps'])->firstWhere('id', 'patch')['action']);
        $this->assertInstanceOf(\App\Services\Automation\Actions\PatchRunAction::class, app(ActionRegistry::class)->get('patch.run'));
    }

    public function test_self_heal_dry_run_with_a_sample_device_walks_the_whole_flow(): void
    {
        $device = $this->makeDevice();
        $wf = $this->publishTemplate('self_heal_protected_pc');
        $run = $this->svc->advanceNow($this->svc->start($wf, 'manual', null, ['device_id' => $device->id, 'event_type' => 'boot_tamper'], $this->publisher, true));

        $this->assertSame('succeeded', $run->status);
        $this->assertSame(['diagnose', 'ticket', 'approve', 'restart', 'back-online', 'verify', 'close', 'done'], $run->steps()->pluck('step_id')->all());
        $this->assertSame([$device->id], $run->context['device_ids']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_self_heal_end_to_end_on_the_real_services(): void
    {
        $device = $this->makeDevice();
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'effective_state' => 'unprotected', 'display_status' => 'unprotected', 'reported_at' => now()]);
        $wf = $this->publishTemplate('self_heal_protected_pc');

        // A critical alert starts the run by itself (the queue is synchronous in tests).
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'boot_tamper', 'severity' => 'critical', 'occurred_at' => now()]);
        $run = AutomationRun::query()->where('workflow_id', $wf->id)->firstOrFail();
        $this->assertSame('waiting', $run->status, 'waiting for the diagnostics command');

        $diag = ProtectionCommand::query()->where('device_id', $device->id)->where('action', 'diagnostics')->firstOrFail();
        $this->assertSame('system', $diag->origin);
        $diag->forceFill(['status' => ProtectionCommand::STATUS_SUCCEEDED])->save();
        Carbon::setTestNow(now()->addMinute());
        $this->svc->tick();
        $this->svc->tick();

        $run->refresh();
        $this->assertSame('awaiting_approval', $run->status);
        $ticket = Ticket::query()->where('source', 'automation')->firstOrFail();
        $this->assertNull(ProtectionCommand::query()->where('action', 'power')->first(), 'no restart before a person approves');

        $approver = $this->makeUser(['automation.run']);
        $this->svc->decide($run, $approver, true, 'go');
        $restart = ProtectionCommand::query()->where('device_id', $device->id)->where('action', 'power')->firstOrFail();
        $this->assertSame('system', $restart->origin);
        $restart->forceFill(['status' => ProtectionCommand::STATUS_SUCCEEDED])->save();
        DeviceProtectionState::query()->where('device_id', $device->id)->update(['effective_state' => 'protected']);

        for ($i = 0; $i < 4; $i++) {
            Carbon::setTestNow(now()->addMinute());
            $this->svc->tick();
        }
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame('resolved', $ticket->refresh()->status, 'the person who approved resolves the ticket');
    }

    public function test_self_heal_escalates_when_the_pc_does_not_come_back(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()->subDay()]);
        DeviceProtectionState::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'engine_installed' => true, 'effective_state' => 'unprotected', 'display_status' => 'unprotected', 'reported_at' => now()]);
        $wf = $this->publishTemplate('self_heal_protected_pc');
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'engine_failure', 'severity' => 'critical', 'occurred_at' => now()]);
        $run = AutomationRun::query()->where('workflow_id', $wf->id)->firstOrFail();

        ProtectionCommand::query()->where('action', 'diagnostics')->update(['status' => ProtectionCommand::STATUS_SUCCEEDED]);
        Carbon::setTestNow(now()->addMinute());
        $this->svc->tick();
        $this->svc->tick();
        $this->svc->decide($run->refresh(), $this->makeUser(['automation.run']), true);
        ProtectionCommand::query()->where('action', 'power')->update(['status' => ProtectionCommand::STATUS_SUCCEEDED]);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->svc->tick();
        Carbon::setTestNow(now()->addMinutes(45)); // never comes back online within 30 minutes
        $this->svc->tick();
        $this->svc->tick();

        $ids = $run->refresh()->steps()->pluck('step_id')->all();
        $this->assertContains('escalate', $ids);
        $this->assertNotContains('close', $ids);
        $this->assertSame('critical', Ticket::query()->where('source', 'automation')->firstOrFail()->priority);
    }

    public function test_device_offline_finds_only_long_silent_devices_notifies_and_opens_one_summary_ticket(): void
    {
        $silent = $this->makeDevice(['hostname' => 'SILENT-1', 'last_seen_at' => now()->subHours(30)]);
        $this->makeDevice(['hostname' => 'FINE-1', 'last_seen_at' => now()->subMinutes(5)]);
        $this->makeDevice(['hostname' => 'SHORT-1', 'last_seen_at' => now()->subHours(3)]);
        $wf = $this->publishTemplate('device_offline', ['hours' => 24]);

        $run = $this->svc->advanceNow($this->svc->start($wf, 'schedule', 'schedule:1', [], null));
        $this->assertSame('succeeded', $run->status);
        $this->assertSame([$silent->id], $run->context['device_ids']);
        $ticket = Ticket::query()->where('source', 'automation')->firstOrFail();
        $this->assertStringContainsString('SILENT-1', (string) $ticket->description);
        $this->assertStringNotContainsString('FINE-1', (string) $ticket->description);

        $this->svc->advanceNow($this->svc->start($wf, 'schedule', 'schedule:2', [], null));
        $this->assertSame(1, Ticket::query()->where('source', 'automation')->count(), 'the second run adds to the open ticket');
        $this->assertSame(2, (int) $ticket->refresh()->occurrences);
        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing is sent to devices');
    }

    public function test_device_offline_with_nothing_offline_ends_quietly(): void
    {
        $this->makeDevice(['last_seen_at' => now()]);
        $wf = $this->publishTemplate('device_offline');
        $run = $this->svc->advanceNow($this->svc->start($wf, 'schedule', 'schedule:3', [], null));
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertNotContains('ticket', $run->steps()->pluck('step_id')->all());
    }

    public function test_a_dry_run_of_device_offline_finds_for_real_but_creates_nothing(): void
    {
        $this->makeDevice(['last_seen_at' => now()->subDays(3)]);
        $wf = $this->publishTemplate('device_offline');
        $run = $this->svc->advanceNow($this->svc->start($wf, 'manual', null, [], $this->publisher, true));
        $this->assertSame(1, $run->device_count);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertTrue($run->steps()->where('step_id', 'ticket')->firstOrFail()->simulated);
    }
}
