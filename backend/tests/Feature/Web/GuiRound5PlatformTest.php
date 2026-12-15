<?php

namespace Tests\Feature\Web;

use App\Models\AssistantMessage;
use App\Models\Automation\AutomationWorkflow;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\User;
use App\Services\Helpdesk\TicketService;
use App\Support\IntegrationErrorText;
use App\Support\LocaleNumber;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the fifth GUI test round (platform pages: helpdesk, intelligence, automation, settings, integrations, docs). */
class GuiRound5PlatformTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    /** The super-admin role of the test user also holds platform.admin (the pre-approval switch and the HTTPS policy need it). */
    private function withPlatformAdmin(): void
    {
        $role = \App\Models\Role::query()->where('slug', 'super-admin')->firstOrFail();
        $permission = \App\Models\Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
    }

    public function test_typed_turkish_text_in_a_workflow_definition_is_shown_as_typed(): void
    {
        $definition = ['name' => 'QA Akış R4 İ', 'trigger' => ['type' => 'manual'], 'targets' => [], 'limits' => ['max_devices' => 10],
            'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Merhaba', 'message' => 'Çalıştı']]]];
        $this->post(route('admin.automation.workflows.store'), ['definition' => json_encode($definition, JSON_UNESCAPED_UNICODE)])->assertRedirect();
        $workflow = AutomationWorkflow::query()->firstOrFail();

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.automation.workflows.show', $workflow->id))->assertOk()->getContent();
        $this->assertStringContainsString('"name": "QA Akış R4 İ"', html_entity_decode($page, ENT_QUOTES));
        $this->assertStringNotContainsString('\u0131', $page);
        $this->assertStringNotContainsString('\u0130', $page);

        $new = $this->get(route('admin.automation.workflows.create'))->assertOk()->getContent();
        $this->assertStringNotContainsString('\u', $new);
    }

    public function test_a_wrong_pre_approval_password_is_shown_once_and_the_button_is_turkish(): void
    {
        $this->withPlatformAdmin();
        $workflow = app(\App\Services\Automation\WorkflowService::class)->createDraft(\App\Services\Automation\WorkflowTemplates::definition('device_offline'), auth()->user(), 'human');
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.automation.workflows.show', $workflow->id))->assertOk();
        $tr->assertDontSee('Mark pre-approved')->assertSee('Önceden onaylı olarak işaretle');

        $page = $this->withSession(['locale' => 'en', 'errors' => new \Illuminate\Support\ViewErrorBag])->from(route('admin.automation.workflows.show', $workflow->id))
            ->post(route('admin.automation.workflows.pre-approve', $workflow->id), ['on' => 1, 'confirm_password' => 'wrong-password'])->assertRedirect();
        $html = $this->followingRedirects()->withSession(['locale' => 'en'])->from(route('admin.automation.workflows.show', $workflow->id))
            ->post(route('admin.automation.workflows.pre-approve', $workflow->id), ['on' => 1, 'confirm_password' => 'wrong-password'])->getContent();
        $this->assertLessThanOrEqual(1, substr_count($html, 'Your password is not correct.'));
    }

    public function test_the_run_heading_the_ai_helper_answer_and_its_messages_are_turkish_with_an_english_note(): void
    {
        $workflow = app(\App\Services\Automation\WorkflowService::class)->createDraft(\App\Services\Automation\WorkflowTemplates::definition('device_offline'), auth()->user(), 'human');
        $run = app(\App\Services\Automation\WorkflowService::class)->start($workflow, 'manual', null, [], auth()->user(), true);
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.automation.runs.show', $run->id))->assertOk();
        $tr->assertDontSee('Workflow run')->assertSee('İş akışı çalıştırması');

        $ticket = app(TicketService::class)->create(['subject' => 'QA ticket', 'type' => 'incident', 'priority' => 'high', 'requester_name' => null, 'requester_email' => 'user@example.test'], auth()->user());
        $result = $this->withSession(['locale' => 'tr'])->post(route('admin.automation.ai.run', 'ticket-reply'), ['ticket_id' => $ticket->id])->assertRedirect();
        $page = $this->withSession(['locale' => 'tr', 'ai_result' => ['feature' => 'ticket-reply', 'text' => 'Hello, thanks.', 'mode' => 'rule_based', 'model' => null, 'comment_id' => 'x']])->get(route('admin.automation.ai'))->assertOk();
        $page->assertSee('Kural tabanlı yanıt')->assertDontSee('Rule-based answer')->assertSee('Yanıtlar İngilizce yazılır.')
            ->assertSee('Talepte dahili bir taslak yorum olarak kaydedildi.')->assertSee('translate="no"', false)->assertSee($ticket->reference());

        $empty = $this->from(route('admin.automation.ai'))->withSession(['locale' => 'tr'])->post(route('admin.automation.ai.run', 'explain-patch-run'), [])->assertSessionHasErrors('patch_run_id');
        $this->assertSame('Choose a patch run first.', session('errors')->first('patch_run_id'));
        $goal = $this->from(route('admin.automation.ai'))->post(route('admin.automation.ai.run', 'suggest-workflow'), ['goal' => ''])->assertSessionHasErrors('goal');
        $this->assertSame('Describe what the workflow should do.', session('errors')->first('goal'));
        $loc = app(UiTextLocalizer::class);
        foreach (['Choose a patch run first.', 'Describe what the workflow should do.', 'No template matches that description. Start from one of the three templates and edit it.', 'Saved as an internal draft comment on the ticket. Only a person can publish it.'] as $english) {
            $this->assertSame('', $loc->translatePlain($english, 'tr')['untranslated'], $english);
        }
    }

    public function test_an_article_page_and_the_technician_report_use_turkish_words(): void
    {
        $article = KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'body_markdown' => 'Steps', 'status' => 'published', 'created_by' => 1, 'updated_by' => 1]);
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.kb.show', $article->slug))->assertOk();
        $tr->assertSee('Güncellendi')->assertDontSee('>Updated<', false);

        app(TicketService::class)->create(['subject' => 'QA ticket', 'type' => 'incident', 'priority' => 'high', 'requester_name' => null, 'requester_email' => 'user@example.test'], auth()->user());
        $reports = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.reports'))->assertOk();
        $reports->assertSee('Atanmamış')->assertDontSee('Unassigned');
    }

    public function test_the_https_policy_error_is_an_error_message_in_the_page_language(): void
    {
        $this->withPlatformAdmin();
        $response = $this->from(route('admin.settings'))->post(route('admin.settings.https-app-url'), ['app_url' => 'http://203.0.113.10']);
        $response->assertSessionHasErrors('https_app_url');
        $page = $this->withSession(['locale' => 'tr', 'errors' => session('errors')])->get(route('admin.settings'))->assertOk();
        $page->assertSee('data-https-error', false)->assertSee('HTTPS’i zorunlu kılmak için APP_URL, https:// ile başlamalıdır.')->assertSee('text-red-700', false);
    }

    public function test_the_sla_form_keeps_what_was_typed_after_an_error(): void
    {
        $this->from(route('admin.helpdesk.settings'))->post(route('admin.helpdesk.settings.sla'), ['sla' => ['low' => ['response_minutes' => '-5', 'resolve_minutes' => 'abc']]])
            ->assertSessionHasErrors(['sla.low.response_minutes', 'sla.low.resolve_minutes']);
        $page = $this->withSession(['locale' => 'tr', 'errors' => session('errors'), '_old_input' => ['sla' => ['low' => ['response_minutes' => '-5', 'resolve_minutes' => 'abc']]]])
            ->get(route('admin.helpdesk.settings'))->assertOk();
        $page->assertSee('name="sla[low][response_minutes]" value="-5"', false)->assertSee('name="sla[low][resolve_minutes]" value="abc"', false);
    }

    public function test_connector_test_texts_become_a_sentence_with_the_address_as_detail(): void
    {
        $ok = IntegrationErrorText::explain('Reached 172.16.43.124 on port 8631.');
        $this->assertSame('The server answered on that port.', $ok['plain']);
        $this->assertSame('Reached 172.16.43.124 on port 8631.', $ok['detail']);
        $fail = IntegrationErrorText::explain('Could not connect to 203.0.113.10 on port 8631.');
        $this->assertSame('The server could not be reached. Check the address, the port and the network.', $fail['plain']);
        $loc = app(UiTextLocalizer::class);
        $this->assertSame('', $loc->translatePlain($ok['plain'], 'tr')['untranslated']);
        $this->assertSame('', $loc->translatePlain($fail['plain'], 'tr')['untranslated']);
    }

    public function test_numbers_follow_the_page_language(): void
    {
        $this->assertSame('45,50', LocaleNumber::format(45.5, 2, 'tr'));
        $this->assertSame('45.50', LocaleNumber::format(45.5, 2, 'en'));
        $this->assertSame('%66,7', LocaleNumber::percent(0.667, 1, 'tr'));
        $this->assertSame('66.7%', LocaleNumber::percent(0.667, 1, 'en'));
    }

    public function test_the_assistant_answer_returns_the_stored_counters_so_the_page_needs_no_reload(): void
    {
        $json = $this->postJson(route('admin.intelligence.assistant.ask'), ['question' => 'How many devices are in the fleet?'])->assertOk()->json();
        $this->assertSame(AssistantMessage::query()->count(), $json['metrics']['assistant_messages']);
        $this->assertGreaterThanOrEqual(2, $json['metrics']['assistant_messages']);
        $this->assertGreaterThanOrEqual(1, $json['metrics']['sessions_24h']);

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.assistant'))->assertOk()->getContent();
        $this->assertStringContainsString('data-metric="assistant_messages"', $page);
        $this->assertStringContainsString('data-metric="sessions_24h"', $page);
        $this->assertStringContainsString('function updateMetrics', $page);
    }

    public function test_no_english_reference_note_while_every_guide_has_a_turkish_copy(): void
    {
        // Every embedded guide has a .tr.md copy (DocsTranslationSyncTest), so the English-reference note stays hidden.
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk();
        $tr->assertDontSee('data-runbooks-english-only', false);
        $this->assertSame(4, substr_count($tr->getContent(), '<article lang="tr" translate="no" class="dk-runbook'));
        $this->withSession(['locale' => 'en'])->get(route('admin.docs'))->assertOk()->assertDontSee('data-runbooks-english-only', false);
    }
}
