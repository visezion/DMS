<?php

namespace Tests\Feature\Web;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\Outcome;
use App\Models\AdminNote;
use App\Models\AutonomousDecision;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\User;
use App\Services\Helpdesk\EventText;
use App\Services\Helpdesk\TicketService;
use App\Services\Integrations\ConnectorManager;
use App\Support\EnumLabel;
use App\Support\IntegrationErrorText;
use App\Support\JsonErrorLocator;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeConnector;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the second GUI test round (platform pages: helpdesk, intelligence, automation, settings, notes). */
class GuiRound2PlatformTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    private function device(): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::random(4), 'os_name' => 'Windows 11', 'agent_version' => '1.0', 'status' => 'online', 'tags' => []]);
    }

    // ---- 82: autonomy policy scope ------------------------------------------------------------------

    public function test_autonomy_policy_scope_id_must_be_an_existing_device_or_group_and_the_result_is_a_flash(): void
    {
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'device', 'scope_id' => 'not-a-uuid <b>', 'autonomy_level' => 'advisory', 'max_parallel_actions' => 5])
            ->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'device', 'scope_id' => (string) Str::uuid(), 'autonomy_level' => 'advisory'])
            ->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'group', 'scope_id' => (string) Str::uuid(), 'autonomy_level' => 'advisory'])
            ->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'global', 'autonomy_level' => 'advisory', 'max_parallel_actions' => 9999])
            ->assertSessionHasErrors('max_parallel_actions');
        $this->assertSame(0, \App\Models\AutonomyPolicy::query()->count());

        $device = $this->device();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'device', 'scope_id' => $device->id, 'autonomy_level' => 'advisory'])
            ->assertRedirect(route('admin.intelligence.autonomy'))->assertSessionHas('status', 'Autonomy policy saved.');
        $this->post(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'group', 'scope_id' => $group->id, 'autonomy_level' => 'auto'])
            ->assertRedirect(route('admin.intelligence.autonomy'));
        $this->assertSame(2, \App\Models\AutonomyPolicy::query()->count());

        // The page lists the new policies at once (it used to need a reload) and has no raw JSON output box.
        $this->get(route('admin.intelligence.autonomy'))->assertOk()->assertDontSee('Save Output')->assertSee($device->id);

        // A script that sends JSON still gets JSON.
        $this->postJson(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'global', 'autonomy_level' => 'off'])->assertOk()->assertJsonPath('message', 'Autonomy policy saved.');
        $this->postJson(route('admin.intelligence.autonomy.policies.save'), ['scope_type' => 'device', 'scope_id' => 'x', 'autonomy_level' => 'off'])->assertStatus(422);
    }

    // ---- 83, 84: confirmations ----------------------------------------------------------------------

    public function test_deleting_an_article_and_publishing_running_or_archiving_a_workflow_ask_for_confirmation(): void
    {
        $article = KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'body_markdown' => 'Steps', 'status' => 'published', 'created_by' => 1, 'updated_by' => 1]);
        $this->get(route('admin.helpdesk.kb.show', ['slug' => $article->slug]))->assertOk()->assertSee("confirm('Delete this article?", false);

        $definition = json_encode(['name' => 'Hello flow', 'trigger' => ['type' => 'manual'], 'targets' => [], 'limits' => ['max_devices' => 10], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Hi', 'message' => 'A workflow ran.']]]]);
        $this->post(route('admin.automation.workflows.store'), ['definition' => $definition])->assertRedirect();
        $workflow = \App\Models\Automation\AutomationWorkflow::query()->firstOrFail();
        $this->post(route('admin.automation.workflows.publish', $workflow->id))->assertSessionHas('status');
        $this->get(route('admin.automation.workflows.show', $workflow->id))->assertOk()
            ->assertSee("confirm('Run this workflow now?", false)
            ->assertSee("confirm('Archive this workflow?", false);

        $draft = json_decode($definition, true);
        $draft['name'] = 'Second flow';
        $this->post(route('admin.automation.workflows.store'), ['definition' => json_encode($draft)])->assertRedirect();
        $second = \App\Models\Automation\AutomationWorkflow::query()->where('name', 'Second flow')->firstOrFail();
        $this->get(route('admin.automation.workflows.show', $second->id))->assertOk()->assertSee("confirm('Publish this workflow?", false);
    }

    // ---- 85, 108: JSON errors say where --------------------------------------------------------------

    public function test_invalid_workflow_json_reports_line_and_column(): void
    {
        $this->assertSame(['line' => 1, 'column' => 3], JsonErrorLocator::locate('{ not json'));
        $this->assertSame(['line' => 3, 'column' => 1], JsonErrorLocator::locate("{\n  \"a\": [1,2\n}"));
        $this->assertNull(JsonErrorLocator::locate('{"a": "x\\n", "b": [1, 2.5, true, null]}'));

        $this->get(route('admin.automation.workflows.create'))->assertOk()->assertSee('data-workflow-guide', false)->assertSee('&quot;steps&quot;', false);

        $response = $this->from(route('admin.automation.workflows.create'))->post(route('admin.automation.workflows.store'), ['definition' => '{ not json']);
        $response->assertSessionHasErrors('definition');
        $messages = session('errors')->get('definition');
        $this->assertContains('Check the text near line 1, column 3.', $messages);
        $this->assertNotContains('Syntax error', $messages);

    }

    // ---- 86: typed values stay -----------------------------------------------------------------------

    public function test_autonomous_policy_and_branding_forms_keep_typed_values_after_an_error(): void
    {
        $long = str_repeat('N', 300);
        $this->from(route('admin.intelligence.autonomous.policies'))->post(route('admin.intelligence.autonomous.policies.store'), [
            'name' => $long, 'scope_type' => 'group', 'scope_id' => 'abc', 'trigger_type' => 'malware', 'autonomy_mode' => 'nonsense', 'minimum_confidence' => 55,
        ])->assertSessionHasErrors(['name', 'autonomy_mode']);
        $page = $this->get(route('admin.intelligence.autonomous.policies'))->assertOk();
        $page->assertSee($long, false)->assertSee('value="malware"', false)->assertSee('value="55"', false)->assertSee('data-policy-errors', false);

        $this->from(route('admin.settings.branding'))->post(route('admin.settings.branding.update'), ['project_name' => 'My Project', 'primary_color' => 'zzz'])->assertSessionHasErrors('primary_color');
        $this->get(route('admin.settings.branding'))->assertOk()->assertSee('value="My Project"', false);
    }

    // ---- 87: mapping saved message -------------------------------------------------------------------

    public function test_saving_a_mapping_shows_a_message_next_to_the_form(): void
    {
        $this->post(route('admin.intelligence.autonomous.mappings.store'), [
            'name' => 'Malware containment', 'trigger_type' => 'malware_detected', 'minimum_risk_score' => 0, 'priority' => 100,
            'candidate_actions' => [['action_key' => 'isolate_device', 'priority' => 1]], 'enabled' => 1,
        ])->assertRedirect(route('admin.intelligence.autonomous.mappings'));
        $this->get(route('admin.intelligence.autonomous.mappings'))->assertOk()->assertSee('data-mapping-status', false)->assertSee('Risk-to-action mapping saved.');
    }

    // ---- 88: recommend-only decisions, raw keys ------------------------------------------------------

    public function test_recommend_only_decisions_offer_no_execute_and_keys_are_shown_as_words(): void
    {
        $decision = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'require_manual_investigation',
            'decision_mode' => 'recommend_only', 'status' => 'generated', 'confidence_score' => 80, 'rationale' => 'Test', 'input_context' => [],
        ]);
        $approvalNeeded = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'restart_service',
            'decision_mode' => 'approval_required', 'status' => 'pending_approval', 'confidence_score' => 80, 'rationale' => 'Test', 'input_context' => [],
        ]);

        $page = $this->get(route('admin.intelligence.autonomous.decisions'))->assertOk();
        $page->assertSee('data-recommend-only', false)
            ->assertDontSee('decisions/'.$decision->id.'/execute', false)
            ->assertSee('Manual Evaluation')->assertSee('Require Manual Investigation')->assertSee('Pending Approval')
            ->assertDontSee('manual_evaluation')->assertDontSee('require_manual_investigation')->assertDontSee('pending_approval');

        $this->post(route('admin.intelligence.autonomous.decisions.execute', $decision->id))->assertSessionHasErrors('decision');
        $this->assertSame('generated', $decision->fresh()->status);
        $this->assertSame(0, \App\Models\RemediationPlan::query()->count(), 'no blocked plan is created for advice');

        $catalog = $this->get(route('admin.intelligence.autonomous.catalog'))->assertOk();
        $catalog->assertSee('Approval Required')->assertSee('Recommend Only')->assertDontSee('>approval_required<', false)->assertDontSee('>recommend_only<', false);

        $this->assertSame('Pending Approval', EnumLabel::words('pending_approval'));
        $this->assertSame('failed', EnumLabel::words('failed'));
        $this->assertSame('Restart Service', EnumLabel::action('restart_service'));
        $this->assertNotNull($approvalNeeded);
    }

    // ---- 91, 105: notes -----------------------------------------------------------------------------

    public function test_a_notes_search_without_a_match_says_so(): void
    {
        AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => auth()->id(), 'title' => 'Handover', 'body' => 'Check the lab', 'is_pinned' => false]);
        $this->get(route('admin.notes', ['q' => 'nomatch']))->assertOk()->assertSee('No notes match your search')->assertDontSee('No notes yet');
        $this->get(route('admin.notes'))->assertOk()->assertSee('Handover')->assertDontSee('No notes match');
    }

    // ---- 92: SMTP errors in plain words, backup folder ------------------------------------------------

    public function test_failure_texts_are_plain_and_keep_the_technical_detail(): void
    {
        $raw = 'Email not sent: stream_socket_client(): php_network_getaddresses: getaddrinfo for smtp.example.test failed: No such host is known.';
        $explained = IntegrationErrorText::explain($raw);
        $this->assertSame('The server name could not be found. Check the host name and the DNS settings.', $explained['plain']);
        $this->assertStringContainsString('getaddrinfo', (string) $explained['detail']);

        $curl = IntegrationErrorText::explain('cURL error 28: Failed to connect to 10.0.0.1 port 9191 after 5000 ms (see https://curl.se/libcurl/c/libcurl-errors.html) for http://10.0.0.1');
        $this->assertStringContainsString('did not answer in time', $curl['plain']);
        $this->assertStringNotContainsString('curl.se', (string) $curl['detail']);

        $this->assertSame(['plain' => 'relay said no', 'detail' => null], IntegrationErrorText::explain('relay said no'));
    }

    public function test_a_failed_integration_test_shows_a_plain_reason_and_the_detail_behind_a_disclosure(): void
    {
        FakeConnector::reset();
        app(ConnectorRegistry::class)->register(FakeConnector::class);
        $instance = app(ConnectorManager::class)->create('fake', 'Fake mail', ['host' => 'h.example', 'token' => 'secret-token-1']);
        FakeConnector::$outcomes = [Outcome::failed('Email not sent: stream_socket_client(): php_network_getaddresses: getaddrinfo for smtp.example.test failed: No such host is known.')];

        $this->post(route('admin.integrations.test', $instance->id))->assertSessionHasErrors('test');
        $page = $this->get(route('admin.integrations.index'))->assertOk();
        $page->assertSee('The server name could not be found.')->assertSee('Technical detail')->assertSee('data-integration-error', false);
        $this->assertStringContainsString('<code translate="no" class="break-all">', $page->getContent());
    }

    public function test_a_relative_backup_folder_is_refused_when_saving(): void
    {
        $this->post(route('admin.integrations.store', 'backup_local'), ['name' => 'Bad folder', 'config' => ['path' => '../../etc']])->assertSessionHasErrors('path');
        $this->post(route('admin.integrations.store', 'backup_local'), ['name' => 'Relative', 'config' => ['path' => 'backups/here']])->assertSessionHasErrors('path');
        $this->post(route('admin.integrations.store', 'backup_local'), ['name' => 'Dotdot', 'config' => ['path' => '/mnt/../etc']])->assertSessionHasErrors('path');
        $this->assertSame(0, ConnectorInstance::query()->count());

        $this->post(route('admin.integrations.store', 'backup_local'), ['name' => 'Good folder', 'config' => ['path' => '/mnt/nas/dms-backups']])->assertSessionHasNoErrors();
        $this->assertSame(1, ConnectorInstance::query()->count());
    }

    // ---- 93: AI helper date ------------------------------------------------------------------------

    public function test_the_device_summary_shows_a_readable_last_seen_time(): void
    {
        $reflection = new \ReflectionMethod(\App\Ai\AiAssistant::class, 'readableTime');
        $reflection->setAccessible(true);
        $this->assertSame('2026-12-08 20:09 UTC', $reflection->invoke(null, '2026-12-08T20:09:52+00:00'));
        $this->assertSame('never', $reflection->invoke(null, null));
    }

    // ---- 95, 96, 97: helpdesk ----------------------------------------------------------------------

    public function test_ticket_history_lines_are_translated_when_shown_and_names_are_kept(): void
    {
        $ticket = app(TicketService::class)->create(['subject' => 'Printer jams', 'type' => 'incident', 'priority' => 'medium'], auth()->user());
        app(TicketService::class)->transition($ticket, 'pending', auth()->user(), 'Asked for the room');

        $this->assertNull(EventText::localize('Ticket created (Incident, medium priority, via admin).', 'en'));
        $created = EventText::localize('Ticket created (Incident, medium priority, via admin).', 'tr');
        $this->assertSame('Talep oluşturuldu (Olay, orta öncelik, kaynak: Personel tarafından açıldı).', $created);
        $status = EventText::localize('Status changed from New to Waiting for requester: Asked for the room', 'tr');
        $this->assertSame('Durum "Yeni" değerinden "Talep edeni bekliyor" değerine değiştirildi: Asked for the room', $status);
        $this->assertSame('Atanan: Ayşe Yılmaz.', EventText::localize('Assigned to Ayşe Yılmaz.', 'tr'));
        $this->assertNull(EventText::localize('Something nobody wrote a template for.', 'tr'));

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk();
        $page->assertSee('Talep oluşturuldu (Olay, orta öncelik');
        $page->assertDontSee('Ticket created (');
    }

    public function test_helpdesk_flash_messages_and_draft_badge_are_turkish_and_the_bare_tickets_url_redirects(): void
    {
        $this->get('/admin/helpdesk/tickets')->assertRedirect('/admin/helpdesk');

        $localizer = app(UiTextLocalizer::class);
        $this->assertSame('TKT-00003 oluşturuldu.', $localizer->translatePlain('TKT-00003 was created.', 'tr')['text']);
        foreach (['Article saved.', 'Article deleted.', 'Comment added.', 'DRAFT', 'Note deleted.', 'Nothing changed.', 'Integration deleted.', 'Delete this integration?', 'Delete this article? This cannot be undone.'] as $english) {
            $this->assertSame('', $localizer->translatePlain($english, 'tr')['untranslated'], $english);
        }
    }

    public function test_the_self_service_link_hint_is_its_own_text(): void
    {
        $this->post(route('admin.helpdesk.settings.self'), ['enabled' => 1])->assertRedirect();
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.settings'))->assertOk();
        $page->assertSee('<code translate="no">', false)->assertDontSee('A link exists');
    }

    // ---- Turkish coverage of the pages of this group ------------------------------------------------

    public function test_platform_pages_are_fully_turkish_with_data_on_them(): void
    {
        $user = auth()->user();
        $ticket = app(TicketService::class)->create(['subject' => 'Printer jams', 'type' => 'incident', 'priority' => 'medium'], $user);
        app(TicketService::class)->comment($ticket, 'Looking at it', 'public', $user);
        app(TicketService::class)->transition($ticket, 'pending', $user, null);
        $article = KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'body_markdown' => 'Steps', 'status' => 'draft', 'created_by' => 1, 'updated_by' => 1]);
        AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'title' => 'Handover', 'body' => 'Check the lab', 'is_pinned' => false]);
        AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'require_manual_investigation',
            'decision_mode' => 'recommend_only', 'status' => 'generated', 'confidence_score' => 80, 'rationale' => 'Test', 'input_context' => [],
        ]);
        $plan = \App\Models\RemediationPlan::query()->create(['id' => (string) Str::uuid(), 'source_type' => 'autonomous_decision', 'source_id' => 'x', 'status' => 'blocked', 'risk_level' => 'medium']);
        \App\Models\RemediationAction::query()->create(['id' => (string) Str::uuid(), 'plan_id' => $plan->id, 'action_order' => 1, 'action_type' => 'require_manual_investigation', 'status' => 'blocked']);

        $pages = [
            route('admin.helpdesk.show', ['ticketId' => $ticket->id]),
            route('admin.helpdesk.kb.show', ['slug' => $article->slug]),
            route('admin.helpdesk.settings'),
            route('admin.intelligence.autonomy'),
            route('admin.intelligence.autonomous.decisions'),
            route('admin.intelligence.autonomous.catalog'),
            route('admin.intelligence.autonomous.policies'),
            route('admin.intelligence.autonomous.mappings'),
            route('admin.intelligence.remediation'),
            route('admin.notes'),
            route('admin.notes', ['q' => 'nomatch']),
            route('admin.automation.workflows.create'),
            route('admin.integrations.edit', app(ConnectorManager::class)->create('backup_local', 'NAS', ['path' => '/mnt/nas'])->id),
            route('admin.integrations.create', 'smtp'),
            route('admin.settings'),
            route('admin.settings.organization'),
        ];
        $localizer = app(UiTextLocalizer::class);
        $missing = [];
        foreach ($pages as $url) {
            $response = $this->withSession(['locale' => 'en'])->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            foreach ($localizer->untranslated((string) $response->getContent(), 'tr', ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test']) as $phrase) {
                // Data typed by people (a ticket subject, a comment, a person's name), the history lines that EventText translates
                // for the page, and a class attribute the splitter misreads are not dictionary phrases.
                if (preg_match('/Printer jams|Looking at it|Kyleigh|Quigley|^Ticket created \(|^Status changed from|min-w-0/', $phrase) === 1 || $phrase === $user->name) {
                    continue;
                }
                $missing[$phrase][] = $url;
            }
        }
        $this->assertNotNull($plan);
        $this->assertSame([], array_keys($missing), "Untranslated:\n".implode("\n", array_map(fn ($p, $u) => $p.'  <- '.$u[0], array_keys($missing), $missing)));
    }
}
