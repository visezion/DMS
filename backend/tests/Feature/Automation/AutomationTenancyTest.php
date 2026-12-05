<?php

namespace Tests\Feature\Automation;

use App\Exceptions\Tenancy\MissingTenantContextException;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\Device;
use App\Models\ProtectionEvent;
use App\Models\Tenant;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\WorkflowService;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeAutomationAction;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Multi-tenant mode: workflows, runs, triggers and targets never cross organisations. */
class AutomationTenancyTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAutomationAction::reset();
        app(ActionRegistry::class)->register(new FakeAutomationAction('fake.read', 'read'));
        $this->a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $this->b = Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
    }

    private function device(Tenant $t, string $host): Device
    {
        return Tenancy::runForTenant($t, fn () => Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'tags' => []]));
    }

    private function workflow(Tenant $t, string $name, array $trigger = ['type' => 'manual'], array $extra = []): AutomationWorkflow
    {
        return Tenancy::runForTenant($t, function () use ($name, $trigger, $extra) {
            $svc = app(WorkflowService::class);
            $wf = $svc->createDraft(['name' => $name, 'trigger' => $trigger, 'steps' => [['id' => 'a', 'action' => 'fake.read']]] + $extra, null);

            return $svc->publish($wf, \App\Models\User::query()->make(['id' => 1, 'name' => 'x']));
        });
    }

    public function test_workflows_and_runs_are_invisible_across_tenants_and_need_a_context(): void
    {
        $wfA = $this->workflow($this->a, 'A flow');
        $this->workflow($this->b, 'B flow');
        Tenancy::runForTenant($this->a, function () use ($wfA) {
            $svc = app(WorkflowService::class);
            $svc->advanceNow($svc->start($wfA, 'manual', 'k1'));
        });

        $this->assertSame(['A flow'], Tenancy::runForTenant($this->a, fn () => AutomationWorkflow::query()->pluck('name')->all()));
        $this->assertSame([], Tenancy::runForTenant($this->b, fn () => AutomationRun::query()->pluck('id')->all()));
        $this->assertNull(Tenancy::runForTenant($this->b, fn () => AutomationWorkflow::query()->find($wfA->id)));

        app(TenantContext::class)->clear();
        $this->expectException(MissingTenantContextException::class);
        AutomationWorkflow::query()->count();
    }

    public function test_a_run_can_only_target_devices_of_its_own_tenant(): void
    {
        $mine = $this->device($this->a, 'A-PC');
        $theirs = $this->device($this->b, 'B-PC');
        $wf = $this->workflow($this->a, 'Targets', extra: ['targets' => ['device_ids' => [$mine->id, $theirs->id]]]);

        $run = Tenancy::runForTenant($this->a, fn () => app(WorkflowService::class)->start($wf, 'manual', 'k'));
        $this->assertSame([$mine->id], $run->context['device_ids']);
        $this->assertSame($this->a->id, $run->tenant_id);
    }

    public function test_an_event_in_one_tenant_never_starts_another_tenants_workflow(): void
    {
        $this->workflow($this->a, 'A listens', ['type' => 'event', 'event' => 'protection.alert']);
        $wfB = $this->workflow($this->b, 'B listens', ['type' => 'event', 'event' => 'protection.alert']);
        $deviceB = $this->device($this->b, 'B-PC');

        Tenancy::runForTenant($this->b, fn () => ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $deviceB->id, 'type' => 'x', 'severity' => 'critical', 'occurred_at' => now()]));

        $this->assertSame(0, Tenancy::runForTenant($this->a, fn () => AutomationRun::query()->count()));
        $this->assertSame([$wfB->id], Tenancy::runForTenant($this->b, fn () => AutomationRun::query()->pluck('workflow_id')->all()));
    }

    public function test_the_scheduler_advances_each_tenants_runs_under_that_tenant(): void
    {
        $wfA = $this->workflow($this->a, 'A flow');
        $wfB = $this->workflow($this->b, 'B flow');
        $runs = [];
        foreach ([[$this->a, $wfA], [$this->b, $wfB]] as [$t, $wf]) {
            $runs[$t->id] = Tenancy::runForTenant($t, fn () => app(WorkflowService::class)->start($wf, 'manual', 'pending-'.$t->slug)->id);
        }

        $this->artisan('dms:automation:tick')->assertSuccessful();

        foreach ([$this->a, $this->b] as $t) {
            $this->assertSame('succeeded', Tenancy::runForTenant($t, fn () => AutomationRun::query()->findOrFail($runs[$t->id])->status));
        }
    }

    public function test_the_ai_helpers_only_read_the_current_tenants_data(): void
    {
        \Illuminate\Support\Facades\Config::set('services.openai.api_key', null);
        $deviceB = $this->device($this->b, 'B-SECRET-PC');
        $deviceA = $this->device($this->a, 'A-PC');
        $user = Tenancy::runForTenant($this->a, fn () => \App\Models\User::query()->create(['name' => 'Ann', 'email' => 'ann@a.test', 'password' => 'password', 'is_active' => true]));

        Tenancy::runForTenant($this->a, function () use ($deviceA, $deviceB, $user) {
            $assistant = app(\App\Ai\AiAssistant::class);
            $this->assertStringContainsString('A-PC', $assistant->summariseDevice($deviceA, $user)['text']);
            $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
            $assistant->summariseDevice($deviceB, $user);
        });
    }
}
