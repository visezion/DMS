<?php

namespace Tests\Feature\Automation;

use App\Models\ApprovalRequest;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\Helpdesk\Ticket;
use App\Models\Tenant;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use App\Services\Integrations\ConnectorManager;
use App\Support\Navigation\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeAutomationAction;
use Tests\TestCase;

class AutomationPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAutomationAction::reset();
        Config::set('services.openai.api_key', null);
    }

    private function workflowFromTemplate(string $key = 'device_offline'): AutomationWorkflow
    {
        $editor = $this->makeUser(['automation.edit']);

        return app(WorkflowService::class)->createDraft(WorkflowTemplates::definition($key), $editor, 'template', $key);
    }

    public function test_the_pages_are_gated_by_the_new_permissions(): void
    {
        $wf = $this->workflowFromTemplate();
        $nobody = $this->makeUser(['devices.read']);
        $this->actingAs($nobody);
        foreach ([route('admin.automation.index'), route('admin.automation.runs'), route('admin.automation.workflows.show', $wf->id), route('admin.automation.workflows.create'), route('admin.automation.ai'), route('admin.automation.legacy')] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post(route('admin.automation.workflows.publish', $wf->id))->assertForbidden();
        $this->post(route('admin.automation.workflows.run', $wf->id))->assertForbidden();

        $viewer = $this->makeUser(['automation.view']);
        $this->actingAs($viewer);
        $this->get(route('admin.automation.index'))->assertOk()->assertSee('Rule-based mode');
        $this->get(route('admin.automation.workflows.show', $wf->id))->assertOk()->assertDontSee('data-ai-origin', false);
        $this->get(route('admin.automation.workflows.create'))->assertForbidden();
        $this->post(route('admin.automation.workflows.publish', $wf->id))->assertForbidden();
        $this->get(route('admin.automation.ai'))->assertForbidden();

        $this->actingAs($this->makeUser(['automation.edit']));
        $this->post(route('admin.automation.workflows.publish', $wf->id))->assertForbidden();
    }

    public function test_the_navigation_has_one_automation_group_with_legacy_pages_labelled(): void
    {
        $this->actingAs($this->makeUser(['automation.view', 'ai.use', 'health.read', 'remediation.read']));
        $html = $this->get(route('admin.automation.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-nav-group="automation"', $html);
        $this->assertStringNotContainsString('data-nav-group="intelligence"', $html);

        $all = AdminNavigation::visible(fn ($p) => true, ['super' => true, 'saas' => true, 'intel' => true], fn (string ...$p) => false);
        $group = collect($all)->firstWhere('key', 'automation');
        $labels = collect($group['items'])->pluck('label')->all();
        foreach (['Workflows', 'Runs and approvals', 'AI helpers', 'Fleet health', 'Risk dashboard', 'Incidents', 'Assistant', 'Remediation', 'Autonomy'] as $label) {
            $this->assertContains($label, $labels);
        }
        $legacy = collect($group['items'])->where('badge', 'Legacy')->pluck('key')->all();
        $this->assertContains('ei-remediation', $legacy);
        $this->assertContains('ei-autonomy', $legacy);
        $this->assertNotContains('ei-health', $legacy, 'current intelligence pages are not marked legacy');

        $none = AdminNavigation::visible(fn ($p) => false, ['intel' => true], fn (string ...$p) => false);
        $this->assertNull(collect($none)->firstWhere('key', 'automation'));
        $ids = collect(AdminNavigation::visible(fn ($p) => (bool) array_intersect((array) $p, ['health.read']), ['intel' => true], fn (string ...$p) => false))->firstWhere('key', 'automation')['items'];
        $this->assertSame(['Fleet health'], collect($ids)->pluck('label')->all(), 'existing permission checks are kept');
    }

    public function test_the_legacy_pages_still_work_and_are_linked_from_the_legacy_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.automation.legacy'))->assertOk()->getContent();
        foreach (['admin.intelligence.health', 'admin.intelligence.remediation', 'admin.intelligence.autonomy', 'admin.intelligence.autonomous.decisions', 'admin.intelligence.autonomous.simulate'] as $route) {
            $this->assertStringContainsString(route($route), $html, $route);
        }
        $this->assertStringContainsString('legacy', $html);
        $this->get(route('admin.intelligence.remediation'))->assertOk();
        $this->get(route('admin.intelligence.autonomous.decisions'))->assertOk();
    }

    public function test_create_dry_run_publish_run_and_approve_through_the_pages(): void
    {
        $editor = $this->makeUser(['automation.view', 'automation.edit', 'automation.run', 'automation.publish']);
        $this->actingAs($editor);

        $this->get(route('admin.automation.workflows.create', ['template' => 'protected_maintenance']))->assertOk()->assertSee('patch.run', false)->assertSee('approval.require', false);
        $json = json_encode(WorkflowTemplates::definition('device_offline', ['hours' => 12]));

        $this->post(route('admin.automation.workflows.store'), ['definition' => '{nope'])->assertSessionHasErrors('definition');
        $bad = json_encode(['name' => 'Bad', 'trigger' => ['type' => 'manual'], 'steps' => [['id' => 'x', 'action' => 'shell.run']]]);
        $this->post(route('admin.automation.workflows.store'), ['definition' => $bad])->assertSessionHasErrors('definition');

        $response = $this->post(route('admin.automation.workflows.store'), ['definition' => $json, 'template' => 'device_offline'])->assertRedirect();
        $wf = AutomationWorkflow::query()->firstOrFail();
        $this->assertSame('draft', $wf->status);
        $this->assertSame('template', $wf->origin);

        $this->followRedirects($response)->assertOk()->assertSee('Dry run');

        $this->makeDevice(['last_seen_at' => now()->subHours(20)]);
        $this->post(route('admin.automation.workflows.dry-run', $wf->id))->assertRedirect();
        $run = AutomationRun::query()->firstOrFail();
        $this->assertTrue($run->dry_run);
        $this->get(route('admin.automation.runs.show', $run->id))->assertOk()->assertSee('This was a dry run', false)->assertSee('simulated');
        $this->assertSame(0, Ticket::query()->count());

        $this->post(route('admin.automation.workflows.run', $wf->id))->assertSessionHasErrors('run');

        $this->post(route('admin.automation.workflows.publish', $wf->id))->assertSessionHas('status');
        $this->assertSame('published', $wf->refresh()->status);
        $this->post(route('admin.automation.workflows.run', $wf->id))->assertRedirect();
        $this->assertSame(1, AutomationRun::query()->where('dry_run', false)->count());
        $this->get(route('admin.automation.runs'))->assertOk()->assertSee('dry run');
        $this->get(route('admin.automation.index'))->assertOk()->assertSee($wf->name);
    }

    public function test_approving_a_run_on_the_page_needs_your_password_and_the_legacy_approval_endpoint_refuses_it(): void
    {
        app(ActionRegistry::class)->register(new FakeAutomationAction('fake.change', 'change'));
        $starter = $this->makeUser(['automation.view', 'automation.edit', 'automation.run', 'automation.publish']);
        $svc = app(WorkflowService::class);
        $wf = $svc->createDraft(['name' => 'Gate', 'trigger' => ['type' => 'manual'], 'steps' => [['id' => 'ok', 'action' => 'approval.require', 'params' => ['reason' => 'Do the thing']], ['id' => 'c', 'action' => 'fake.change']]], $starter);
        $svc->publish($wf, $starter);

        $this->actingAs($starter)->post(route('admin.automation.workflows.run', $wf->id))->assertRedirect();
        $run = AutomationRun::query()->firstOrFail();
        $this->assertSame('awaiting_approval', $run->status);
        $this->get(route('admin.automation.index'))->assertSee('Waiting for an approval');
        $this->get(route('admin.automation.runs.show', $run->id))->assertSee('Approval needed')->assertSee('Do the thing');

        // Approving asks for the approver's own password; a wrong or missing one changes nothing.
        $this->post(route('admin.automation.runs.decide', [$run->id, 'approve']))->assertSessionHasErrors('confirm_password');
        $this->post(route('admin.automation.runs.decide', [$run->id, 'approve']), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('awaiting_approval', $run->refresh()->status);
        $this->assertSame(0, FakeAutomationAction::$executed);
        $this->assertDatabaseHas('audit_logs', ['action' => 'automation.run.approve.denied']);

        // The old generic approval endpoints cannot be used to wave a workflow through.
        $approvalId = ApprovalRequest::query()->where('request_ref_id', $run->id)->value('id');
        $this->actingAs($this->makeSuperAdmin())->post(route('admin.intelligence.approvals.approve', $approvalId))->assertStatus(409);
        $this->assertSame('pending', ApprovalRequest::query()->findOrFail($approvalId)->status);

        // The person who started the run may approve it, with their password.
        $this->post(route('admin.automation.runs.decide', [$run->id, 'approve']), ['confirm_password' => 'password'])->assertSessionHas('status');
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'automation.run.approve.confirmed']);
        $this->assertSame(1, FakeAutomationAction::$executed);

        $this->actingAs($this->makeUser(['automation.view']))->post(route('admin.automation.runs.decide', [$run->id, 'approve']))->assertForbidden();
    }

    public function test_pre_approval_is_offered_only_to_platform_administrators(): void
    {
        $wf = $this->workflowFromTemplate();
        $publisher = $this->makeUser(['automation.view', 'automation.publish']);
        $this->actingAs($publisher)->get(route('admin.automation.workflows.show', $wf->id))->assertDontSee('Mark pre-approved');
        $this->post(route('admin.automation.workflows.pre-approve', $wf->id), ['on' => 1, 'confirm_password' => 'password'])->assertSessionHasErrors('automation');
        $this->assertFalse($wf->refresh()->pre_approved);

        $admin = $this->makeUser(['automation.view', 'automation.publish', 'platform.admin']);
        $this->actingAs($admin)->get(route('admin.automation.workflows.show', $wf->id))->assertSee('Mark pre-approved');
        $this->post(route('admin.automation.workflows.pre-approve', $wf->id), ['on' => 1, 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertFalse($wf->refresh()->pre_approved);
        $this->post(route('admin.automation.workflows.pre-approve', $wf->id), ['on' => 1, 'confirm_password' => 'password'])->assertSessionHas('status');
        $this->assertTrue($wf->refresh()->pre_approved);
        $this->get(route('admin.automation.workflows.show', $wf->id))->assertSee('Pre-approved');
    }

    public function test_the_ai_page_shows_rule_based_mode_then_the_model_and_its_licence_notice(): void
    {
        $user = $this->makeUser(['automation.view', 'ai.use', 'automation.edit']);
        $this->actingAs($user);
        $this->get(route('admin.automation.ai'))->assertOk()->assertSee('Rule-based mode')->assertDontSee('data-licence', false);

        $device = $this->makeDevice(['hostname' => 'AI-PAGE-PC']);
        $this->post(route('admin.automation.ai.run', 'summarise-device'), ['device_id' => $device->id])->assertRedirect();
        $this->get(route('admin.automation.ai'))->assertSee('Rule-based answer')->assertSee('AI-PAGE-PC');

        $manager = app(ConnectorManager::class);
        $manager->setEnabled($manager->create('llm_openai_compatible', 'Local', ['base_url' => 'http://127.0.0.1:11434/v1', 'model' => 'qwen2.5:3b']), true);
        $html = $this->get(route('admin.automation.ai'))->assertOk()->getContent();
        $this->assertStringContainsString('AI model: qwen2.5:3b', $html);
        $this->assertStringContainsString('data-licence', $html);
        $this->assertStringContainsString('Research use only', $html);

        Http::fake(['http://127.0.0.1:11434/v1/chat/completions' => Http::response(['model' => 'qwen2.5:3b', 'choices' => [['message' => ['content' => 'Looks quiet.']]], 'usage' => ['total_tokens' => 9]])]);
        $this->post(route('admin.automation.ai.run', 'summarise-device'), ['device_id' => $device->id]);
        $this->get(route('admin.automation.ai'))->assertSee('AI proposal (not applied)')->assertSee('Looks quiet.');

        $this->actingAs($this->makeUser(['ai.use']))->post(route('admin.automation.ai.run', 'suggest-workflow'), ['goal' => 'watch offline pcs'])->assertForbidden();
        $this->actingAs($this->makeUser(['automation.view']))->post(route('admin.automation.ai.run', 'summarise-device'), ['device_id' => $device->id])->assertForbidden();
    }

    public function test_the_integrations_page_shows_the_licence_notice_for_the_configured_model(): void
    {
        $manager = app(ConnectorManager::class);
        $manager->create('llm_openai_compatible', 'Local', ['base_url' => 'http://127.0.0.1:11434/v1', 'model' => 'llama3.1:8b']);
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-model-licence', $html);
        $this->assertStringContainsString('Built with Llama', $html);
    }
}
