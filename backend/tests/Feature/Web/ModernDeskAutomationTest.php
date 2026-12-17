<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Automation: the flow canvas (ghost flow when empty), in English and Turkish, with the classic cards kept. */
class ModernDeskAutomationTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_flow_canvas_shows_the_ghost_flow_when_there_are_no_workflows(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.automation.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-automation', $html);
        $this->assertStringContainsString('data-mu-desk="automation"', $html);
        $this->assertStringContainsString('mu-automation-ghost', $html);
        $this->assertStringContainsString('mu-automation-lane', $html);
        $this->assertStringContainsString(route('admin.automation.workflows.create'), $html);
        // The classic cards stay in the page (hidden by CSS in the modern view only).
        $this->assertStringContainsString('data-workflows', $html);
        $this->assertStringContainsString('data-recent-runs', $html);
    }

    public function test_a_workflow_is_drawn_as_a_chain_of_nodes_with_its_run_on_the_lane(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $svc = app(\App\Services\Automation\WorkflowService::class);
        $wf = $svc->createDraft(\App\Services\Automation\WorkflowTemplates::definition('protected_maintenance'), $admin, 'template', 'protected_maintenance');
        $svc->start($wf, 'manual', null, [], $admin, true);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.automation.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-workflow-flow', $html);
        $this->assertStringContainsString('mu-automation-node is-trigger', $html);
        $this->assertStringContainsString('mu-automation-pulse', $html);
        $this->assertStringContainsString(route('admin.automation.workflows.show', $wf->id), $html);
        $this->assertStringNotContainsString('mu-automation-ghost"', $html);
    }

    public function test_the_flow_canvas_is_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.automation.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Akış tuvali', $html);
        $this->assertStringContainsString('Örnek iş akışı', $html);
        $this->assertStringContainsString('Yeni iş akışı', $html);
        $this->assertStringContainsString('Son çalıştırmalar', $html);
    }
}
