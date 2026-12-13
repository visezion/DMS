<?php

namespace Tests\Feature\Web;

use App\Models\Automation\AutomationWorkflow;
use App\Models\Device;
use App\Models\Helpdesk\Ticket;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use App\Services\Helpdesk\EventText;
use App\Services\Helpdesk\TicketService;
use App\Support\AutonomyLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Fixes from the browser test of helpdesk, intelligence, automation workflows and the header search. */
class PlatformBrowserFixesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @param array<string,string> $messages */
    private function bag(array $messages): \Illuminate\Support\ViewErrorBag
    {
        return (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag($messages));
    }

    private function device(string $hostname, ?string $serial = null): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $hostname, 'os_name' => 'Windows 11', 'status' => 'online', 'serial_number' => $serial, 'agent_version' => '1.0']);
    }

    public function test_ticket_requester_must_be_a_directory_person_or_an_email(): void
    {
        $admin = $this->makeSuperAdmin();
        $base = ['subject' => 'Printer', 'type' => 'incident', 'priority' => 'low'];

        $this->actingAs($admin)->from(route('admin.helpdesk.create'))->post(route('admin.helpdesk.store'), $base + ['requester' => 'not an email!!'])
            ->assertRedirect(route('admin.helpdesk.create'))->assertSessionHasErrors(['requester' => 'Choose a person from the directory or type an e-mail address.']);
        $this->assertSame(0, Ticket::query()->count());

        $this->actingAs($admin)->post(route('admin.helpdesk.store'), $base + ['requester' => 'ali@example.com'])->assertRedirect();
        $this->assertSame('ali@example.com', Ticket::query()->first()->requester_email);

        $this->actingAs($admin)->post(route('admin.helpdesk.store'), $base)->assertRedirect(); // empty stays allowed
        $this->assertSame(2, Ticket::query()->count());

        $this->actingAs($admin)->withSession(['errors' => $this->bag(['requester' => 'Choose a person from the directory or type an e-mail address.'])])
            ->get(route('admin.helpdesk.create'))->assertSee('data-field-error', false);
    }

    public function test_ticket_page_breadcrumb_ends_with_the_ticket_number_and_history_uses_the_header_wording(): void
    {
        $admin = $this->makeSuperAdmin();
        $ticket = app(TicketService::class)->create(['subject' => 'Broken screen', 'type' => 'incident', 'priority' => 'low'], $admin);

        $html = $this->actingAs($admin)->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<strong aria-current="page"[^>]*>'.preg_quote($ticket->reference(), '/').'<\/strong>/', $html);
        $this->assertStringContainsString('source: Opened by staff', $html);
        $this->assertStringNotContainsString('via admin', $html);
        $this->assertSame('Ticket created (Incident, low priority, source: Opened by staff).', EventText::readable('Ticket created (Incident, low priority, via admin).'));
    }

    public function test_reports_say_none_yet_without_sources_and_settings_table_scrolls(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->get(route('admin.helpdesk.reports'))->assertOk()->assertSee('None yet');
        $this->actingAs($admin)->get(route('admin.helpdesk.settings'))->assertOk()->assertSee('overflow-x-auto', false);
    }

    public function test_intelligence_root_redirects_to_the_first_page_the_user_may_open(): void
    {
        $this->actingAs($this->makeSuperAdmin())->get('/admin/intelligence')->assertRedirect(route('admin.intelligence.health'));
        $risk = $this->makeUser(['risk.read']);
        $this->actingAs($risk)->get('/admin/intelligence')->assertRedirect(route('admin.intelligence.risk'));
    }

    public function test_autonomy_scope_message_is_plain_and_shown_under_the_field_and_in_the_summary(): void
    {
        $admin = $this->makeSuperAdmin();
        $response = $this->actingAs($admin)->from(route('admin.intelligence.autonomy'))->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'tenant', 'autonomy_level' => 'advisory']);
        $response->assertSessionHasErrors(['scope_id' => 'Choose a scope, or set the scope type to Global.']);

        $html = $this->actingAs($admin)->withSession(['errors' => $this->bag(['scope_id' => 'Choose a scope, or set the scope type to Global.'])])->get(route('admin.intelligence.autonomy'))->assertOk()->getContent();
        $this->assertStringContainsString('data-field-error', $html);
        $this->assertStringContainsString('Policies that allow DMS to act on its own.', $html);
        // The summary above the page still lists it although the field shows it too.
        $this->assertSame(2, substr_count($html, 'Choose a scope, or set the scope type to Global.'));
    }

    public function test_rationale_shows_rounded_confidence_percent_and_no_stray_period(): void
    {
        $parts = AutonomyLabels::parseRationale('Confidence 60.25 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is low with current policy alignment 35.');
        $this->assertSame('60.25', $parts['confidence']);
        $this->assertSame('35', $parts['alignment']);
        $html = view('admin.endpoint-intelligence.autonomous.partials.rationale', ['text' => 'Confidence 60.25 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is low with current policy alignment 35.'])->render();
        $this->assertStringContainsString('60%', $html);
        $this->assertStringNotContainsString('60.25', $html);
        $this->assertMatchesRegularExpression('/>35<\/span>\s*<\/li>/', $html);
    }

    public function test_simulation_says_blocked_when_the_policy_blocks_every_proposed_action(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->device('LAB-PC1');
        $catalog = array_keys(app(\App\Domain\Remediation\ActionCatalog::class)->all());
        \App\Models\AutonomousResponsePolicy::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Block all', 'scope_type' => 'global', 'scope_id' => null, 'trigger_type' => 'any',
            'minimum_risk_score' => 0, 'allowed_actions' => [], 'blocked_actions' => $catalog, 'autonomy_mode' => 'recommend_only', 'minimum_confidence' => 10,
            'requires_rollback_plan' => false, 'max_actions_per_hour' => 10, 'cooldown_minutes' => 0, 'enabled' => true,
        ]);

        $preview = app(\App\Domain\Autonomy\AutonomousResponseEngine::class)->evaluate(['trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85, 'device_id' => $device->id, 'simulation' => true, 'dry_run' => true], $admin, false);
        $this->assertSame('Action blocked by autonomous response policy.', $preview['failure_reason']);
        $this->assertTrue($preview['explanation']['blocked'], 'the data must say blocked when the failure reason does');

        $this->actingAs($admin)->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85, 'device_id' => $device->id])
            ->assertOk()->assertSee('data-preview-blocked', false)->assertSee('Blocked by policy');
    }

    public function test_simulate_form_shows_errors_under_the_field(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'risk_score' => 500])
            ->assertSessionHasErrors('risk_score');
        $this->actingAs($admin)->withSession(['_old_input' => ['trigger_source' => 'manual_simulation']])->withSession(['errors' => $this->bag(['risk_score' => 'The risk score field must not be greater than 100.'])])
            ->get(route('admin.intelligence.autonomous.simulate'))->assertOk()->assertSee('data-field-error', false);
    }

    public function test_catalog_shows_the_technical_name_as_muted_code(): void
    {
        $this->actingAs($this->makeSuperAdmin())->get(route('admin.intelligence.autonomous.catalog'))->assertOk()
            ->assertSee('data-technical-id', false)->assertSee('Technical name');
    }

    public function test_new_workflow_page_offers_examples_and_every_example_saves_as_a_draft(): void
    {
        $admin = $this->makeSuperAdmin();
        $html = $this->actingAs($admin)->get(route('admin.automation.workflows.create'))->assertOk()->assertSee('Start from an example')->assertSee('data-action-reference', false)->getContent();
        $this->assertStringNotContainsString('<details', substr($html, strpos($html, 'data-workflow-form')));
        $svc = app(WorkflowService::class);
        foreach (WorkflowTemplates::examples() as $example) {
            $draft = $svc->createDraft($example['definition'], $admin);
            $this->assertSame('draft', $draft->status, $example['key']);
        }
    }

    public function test_workflow_page_tells_what_a_run_with_too_many_devices_does(): void
    {
        $admin = $this->makeSuperAdmin();
        $ids = [];
        foreach (range(1, 8) as $i) {
            $ids[] = $this->device('PC-'.$i)->id;
        }
        $svc = app(WorkflowService::class);
        $wf = $svc->createDraft(['name' => 'Limited', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => $ids], 'limits' => ['max_devices' => 5], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'x', 'message' => 'y']]]], $admin);

        $preview = $svc->previewTargets($wf);
        $this->assertSame(8, $preview['matched']);
        $this->assertSame(5, $preview['max']);
        $this->assertTrue($preview['too_many']);
        $this->actingAs($admin)->get(route('admin.automation.workflows.show', $wf->id))->assertOk()->assertSee('data-target-preview', false)->assertSee('8 devices match but the limit is 5.');

        $few = $svc->createDraft(['name' => 'Few', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => array_slice($ids, 0, 2)], 'limits' => ['max_devices' => 5], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'x', 'message' => 'y']]]], $admin);
        $this->actingAs($admin)->get(route('admin.automation.workflows.show', $few->id))->assertOk()->assertSee('2 devices would run:')->assertSee('PC-1');

        $none = $svc->createDraft(['name' => 'None', 'trigger' => ['type' => 'manual'], 'targets' => [], 'limits' => ['max_devices' => 5], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'x', 'message' => 'y']]]], $admin);
        $this->actingAs($admin)->get(route('admin.automation.workflows.show', $none->id))->assertOk()->assertSee('names no devices of its own');
    }

    public function test_header_search_finds_pcs_and_tickets_within_permissions(): void
    {
        $this->device('LAB2-PC07', 'SN-98765');
        $this->device('OFFICE-1');
        $admin = $this->makeSuperAdmin();
        $ticket = app(TicketService::class)->create(['subject' => 'LAB2 projector flickers', 'type' => 'incident', 'priority' => 'low'], $admin);

        $json = $this->actingAs($admin)->getJson(route('admin.search', ['q' => 'lab2']))->assertOk()->json('results');
        $types = collect($json)->groupBy('type');
        $this->assertCount(1, $types['device']);
        $this->assertSame('LAB2-PC07', $types['device'][0]['label']);
        $this->assertCount(1, $types['ticket']);
        $this->assertStringContainsString($ticket->reference(), $types['ticket'][0]['label']);

        $this->assertSame('LAB2-PC07', $this->actingAs($admin)->getJson(route('admin.search', ['q' => 'SN-987']))->json('results.0.label'));
        $this->assertSame($ticket->id, basename(parse_url($this->actingAs($admin)->getJson(route('admin.search', ['q' => $ticket->reference()]))->json('results.0.url'), PHP_URL_PATH)));
        $this->assertSame([], $this->actingAs($admin)->getJson(route('admin.search', ['q' => 'a']))->json('results'));

        // Only what the person may open: a helpdesk-only user sees tickets but no PCs, and vice versa.
        $helpdesk = $this->makeUser(['helpdesk.view']);
        $kinds = collect($this->actingAs($helpdesk)->getJson(route('admin.search', ['q' => 'lab2']))->json('results'))->pluck('type')->unique()->values()->all();
        $this->assertSame(['ticket'], $kinds);
        $devices = $this->makeUser(['devices.read']);
        $kinds = collect($this->actingAs($devices)->getJson(route('admin.search', ['q' => 'lab2']))->json('results'))->pluck('type')->unique()->values()->all();
        $this->assertSame(['device'], $kinds);
        $this->assertSame([], $this->actingAs($this->makeUser(['risk.read']))->getJson(route('admin.search', ['q' => 'lab2']))->json('results'));
    }

    public function test_header_search_returns_at_most_five_per_source(): void
    {
        foreach (range(1, 8) as $i) {
            $this->device('SEARCH-PC-'.$i);
        }
        $rows = $this->actingAs($this->makeSuperAdmin())->getJson(route('admin.search', ['q' => 'search-pc']))->json('results');
        $this->assertCount(5, $rows);
    }

    public function test_language_and_theme_are_reachable_from_the_account_menu_on_small_screens(): void
    {
        $this->actingAs($this->makeSuperAdmin())->get(route('admin.dashboard'))->assertOk()->assertSee('data-account-compact', false)->assertSee('account-theme-select', false);
    }

    public function test_workflow_service_is_unchanged_for_runs_with_too_many_devices(): void
    {
        // A real run with more devices than the limit is refused as a whole: the page text above says exactly that.
        $admin = $this->makeSuperAdmin();
        $ids = [];
        foreach (range(1, 3) as $i) {
            $ids[] = $this->device('R-'.$i)->id;
        }
        $svc = app(WorkflowService::class);
        $wf = $svc->createDraft(['name' => 'Cap', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => $ids], 'limits' => ['max_devices' => 2], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'x', 'message' => 'y']]]], $admin);
        $run = $svc->start($wf, 'manual', null, [], $admin, true);
        $this->assertSame('failed', $run->status);
        $this->assertInstanceOf(AutomationWorkflow::class, $wf);
    }

    public function test_the_new_texts_are_fully_turkish(): void
    {
        $admin = $this->makeSuperAdmin();
        $loc = app(\App\Support\UiTextLocalizer::class);
        $ids = [];
        foreach (range(1, 8) as $i) {
            $ids[] = $this->device('PC-'.$i)->id;
        }
        $svc = app(WorkflowService::class);
        $steps = [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'x', 'message' => 'y']]];
        $wf = $svc->createDraft(['name' => 'Limited', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => $ids], 'limits' => ['max_devices' => 5], 'steps' => $steps], $admin);
        $ok = $svc->createDraft(['name' => 'Fits', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => array_slice($ids, 0, 2)], 'limits' => ['max_devices' => 5], 'steps' => $steps], $admin);
        $ticket = app(TicketService::class)->create(['subject' => 'Broken screen', 'type' => 'incident', 'priority' => 'low'], $admin);
        $errors = $this->bag(['requester' => 'Choose a person from the directory or type an e-mail address.', 'scope_id' => 'Choose a scope, or set the scope type to Global.']);

        $en = ['locale' => 'en'];
        $pages = [
            'workflow new' => $this->actingAs($admin)->withSession($en)->get(route('admin.automation.workflows.create')),
            'workflow too many' => $this->actingAs($admin)->withSession($en)->get(route('admin.automation.workflows.show', $wf->id)),
            'workflow fits' => $this->actingAs($admin)->withSession($en)->get(route('admin.automation.workflows.show', $ok->id)),
            'ticket' => $this->actingAs($admin)->withSession($en)->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id])),
            'ticket new error' => $this->actingAs($admin)->withSession($en + ['errors' => $errors])->get(route('admin.helpdesk.create')),
            'autonomy error' => $this->actingAs($admin)->withSession($en + ['errors' => $errors])->get(route('admin.intelligence.autonomy')),
            'catalog' => $this->actingAs($admin)->withSession($en)->get(route('admin.intelligence.autonomous.catalog')),
            'risk' => $this->actingAs($admin)->withSession($en)->get(route('admin.intelligence.risk')),
            'simulate' => $this->actingAs($admin)->withSession($en)->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85]),
        ];
        foreach ($pages as $name => $response) {
            $response->assertOk();
            // (a class attribute of the ticket page that holds a ">" is read as text by the checker: not a phrase of the page)
            $missing = array_values(array_filter($loc->untranslated((string) $response->getContent(), 'tr', ['Lab', 'Limited', 'Fits', 'Broken', 'screen', 'Super', 'Admin']), fn ($p) => ! str_contains((string) $p, '[&_dd]')));
            $this->assertSame([], $missing, $name);
        }
    }
}
