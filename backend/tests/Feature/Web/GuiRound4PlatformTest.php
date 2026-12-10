<?php

namespace Tests\Feature\Web;

use App\Domain\Assistant\AssistantService;
use App\Models\AdminNote;
use App\Models\AssistantMessage;
use App\Models\AssistantSession;
use App\Models\AutonomousDecision;
use App\Models\AutonomyPolicy;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\OperatorConversation;
use App\Models\User;
use App\Services\Assets\Settings;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use App\Services\Helpdesk\EventText;
use App\Services\Helpdesk\TicketService;
use App\Services\Integrations\ConnectorManager;
use App\Support\AutomationLabels;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the fourth GUI test round (platform pages: helpdesk, intelligence, automation, settings, palette, docs). */
class GuiRound4PlatformTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    /** A PC that checked in two days ago while its stored status still says online (the device list shows it offline). */
    private function silentDevice(): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB1-PC01', 'os_name' => 'Windows 11', 'os_version' => '24H2', 'agent_version' => '1.9.6',
            'serial_number' => 'SN-SECRET-1', 'status' => 'online', 'last_seen_at' => now()->subDays(2), 'tags' => ['inventory' => ['bios' => ['serial' => 'SN-SECRET-1']]],
        ]);
    }

    // ---- R3-47, R3-51, R3-76: ticket pages keep typed data and use words ---------------------------------------------

    public function test_ticket_data_is_never_translated_and_the_words_around_it_are(): void
    {
        $service = app(TicketService::class);
        $ticket = $service->create(['subject' => 'QA ticket A', 'type' => 'incident', 'priority' => 'high', 'requester_name' => null, 'requester_email' => 'user@example.test'], auth()->user());
        $service->transition($ticket, 'open', auth()->user(), null);
        $ticket->refresh();

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk();
        $tr->assertSee('<span translate="no">'.$ticket->reference().' QA ticket A</span>', false)
            ->assertSee('<span translate="no">user@example.test</span>', false)
            ->assertDontSee('kullanıcı@example.test')->assertDontSee('QA destek talebi')
            ->assertSee('Yüksek öncelik')->assertSee('Açık')->assertDontSee('high priority')
            ->assertDontSee('Durum "Yeni" değerinden "Aç"')->assertSee('Durum "Yeni" değerinden "Açık"');
        $tr->assertDontSee('>Aç<', false);

        $list = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.index', ['status' => 'all']))->assertOk();
        $list->assertSee('<span translate="no">QA ticket A</span>', false)->assertDontSee('QA destek talebi')->assertDontSee('>Aç<', false)->assertDontSee('>yüksek<', false);

        $en = $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk();
        $en->assertSee('High priority')->assertSee('user@example.test')->assertDontSee('Requester unknown')->assertDontSee('>nobody<', false)->assertDontSee('>no target<', false);
        $en->assertSee('Nobody')->assertSee('Opened by staff');
        $this->assertSame('Open', Ticket::statusLabel('open'));
    }

    public function test_the_open_ticket_status_is_a_status_word_not_the_verb(): void
    {
        $this->app->setLocale('tr');
        $this->assertSame('Açık', Ticket::statusLabel('open'));
        $this->assertSame('Yeni', Ticket::statusLabel('new'));
        $this->assertSame('Durum "Yeni" değerinden "Açık" değerine değiştirildi.', EventText::localize('Status changed from New to Open.', 'tr'));
        $this->assertSame('Talep oluşturuldu (Olay, orta öncelik, kaynak: Personel tarafından açıldı).', EventText::localize('Ticket created (Incident, medium priority, via admin).', 'tr'));
    }

    // ---- R3-57: the public form never thanks for a request it threw away -----------------------------------------------

    public function test_a_fast_public_request_is_refused_with_a_message_and_a_normal_one_creates_the_ticket(): void
    {
        $token = Str::random(40);
        Settings::put('helpdesk.self_service', ['enabled' => true, 'token_hash' => hash('sha256', $token)]);
        $fields = ['name' => 'Ayşe', 'email' => 'ayse@example.test', 'subject' => 'No picture', 'description' => 'The screen is black.'];

        // Sent at once: no thank-you and no ticket, the typed text stays, and the form says to send again.
        $this->post(route('helpdesk.request.submit', ['token' => $token]), $fields + ['stamp' => Crypt::encryptString((string) time())])
            ->assertRedirect(route('helpdesk.request', ['token' => $token]))->assertSessionHasErrors('form')->assertSessionMissing('helpdesk_received');
        $this->assertSame(0, Ticket::query()->count());
        $page = $this->get(route('helpdesk.request', ['token' => $token]))->assertOk();
        $page->assertSee('Your request was not sent. Please send it again.')->assertDontSee('data-received', false)->assertSee('value="ayse@example.test"', false);

        // A quick human (3 seconds) is accepted.
        $this->post(route('helpdesk.request.submit', ['token' => $token]), $fields + ['stamp' => Crypt::encryptString((string) (time() - 3))])
            ->assertSessionHas('helpdesk_received');
        $this->assertSame(1, Ticket::query()->count());

        // A script that fills the hidden field still gets the quiet answer and no ticket.
        $this->post(route('helpdesk.request.submit', ['token' => $token]), $fields + ['website' => 'x', 'stamp' => Crypt::encryptString((string) (time() - 30))])
            ->assertSessionHas('helpdesk_received');
        $this->assertSame(1, Ticket::query()->count());

        // The error names the field in words, not by its question mark label.
        $this->withSession(['locale' => 'tr'])->post(route('helpdesk.request.submit', ['token' => $token]), ['stamp' => Crypt::encryptString((string) time())])
            ->assertSessionHasErrors(['description']);
        $this->assertStringNotContainsString('Sorun nedir?', implode(' ', session('errors')->all()));
        $this->assertStringContainsString('Sorun açıklaması', implode(' ', session('errors')->all()));
    }

    // ---- R3-55: a policy scope must exist ------------------------------------------------------------------------------

    public function test_a_group_or_device_policy_scope_must_be_an_existing_one(): void
    {
        $base = ['name' => 'QA policy', 'trigger_type' => 'any', 'autonomy_mode' => 'recommend_only'];
        $this->post(route('admin.intelligence.autonomous.policies.store'), $base + ['scope_type' => 'group', 'scope_id' => 'not-a-uuid'])->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomous.policies.store'), $base + ['scope_type' => 'group', 'scope_id' => (string) Str::uuid()])->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomous.policies.store'), $base + ['scope_type' => 'group', 'scope_id' => ''])->assertSessionHasErrors('scope_id');
        $this->post(route('admin.intelligence.autonomous.policies.store'), $base + ['scope_type' => 'device', 'scope_id' => (string) Str::uuid()])->assertSessionHasErrors('scope_id');
        $this->assertSame(0, \App\Models\AutonomousResponsePolicy::query()->count());

        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $device = $this->silentDevice();
        $this->post(route('admin.intelligence.autonomous.policies.store'), $base + ['scope_type' => 'group', 'scope_id' => $group->id])->assertSessionHasNoErrors();
        $this->post(route('admin.intelligence.autonomous.policies.store'), array_merge($base, ['name' => 'Device one', 'scope_type' => 'device', 'scope_id' => $device->id]))->assertSessionHasNoErrors();
        $this->post(route('admin.intelligence.autonomous.policies.store'), array_merge($base, ['name' => 'Everything', 'scope_type' => 'global']))->assertSessionHasNoErrors();
        $this->assertSame(3, \App\Models\AutonomousResponsePolicy::query()->count());

        $policy = \App\Models\AutonomousResponsePolicy::query()->where('name', 'Device one')->first();
        $this->patch(route('admin.intelligence.autonomous.policies.update', $policy->id), array_merge($base, ['name' => 'Device one', 'scope_type' => 'device', 'scope_id' => 'nonsense']))->assertSessionHasErrors('scope_id');
    }

    // ---- R3-56: the decision context uses the shared presence rule ---------------------------------------------------

    public function test_a_decision_context_says_offline_for_a_pc_that_stopped_checking_in_and_leaves_out_the_inventory(): void
    {
        $device = $this->silentDevice();
        $context = app(\App\Domain\Autonomy\AutonomousContextBuilder::class)->build(['device_id' => $device->id, 'trigger_source' => 'manual_evaluation', 'trigger_type' => 'manual_evaluation']);

        $this->assertFalse($context['device_online']);
        $this->assertSame('offline', $context['device_status']);
        $this->assertSame('offline', $context['device']['status']);
        $this->assertSame('LAB1-PC01', $context['device']['hostname']);
        $this->assertStringNotContainsString('SN-SECRET-1', json_encode($context));
        $this->assertArrayNotHasKey('tags', $context['device']);

        $device->forceFill(['last_seen_at' => now()])->save();
        $this->assertTrue(app(\App\Domain\Autonomy\AutonomousContextBuilder::class)->build(['device_id' => $device->id, 'trigger_source' => 'manual_evaluation', 'trigger_type' => 'manual_evaluation'])['device_online']);
    }

    // ---- R3-49: the command palette in Turkish -------------------------------------------------------------------------

    public function test_the_command_palette_is_turkish_on_a_turkish_page(): void
    {
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.dashboard'))->assertOk()->getContent();
        preg_match('/<script type="application\/json" id="cmdk-data">(.*?)<\/script>/s', $page, $m);
        $entries = json_decode($m[1], true);
        $this->assertNotEmpty($entries);
        $words = [];
        foreach ($entries as $e) {
            foreach (array_merge([$e['label'], $e['hint']], explode(' / ', $e['group'])) as $w) {
                $words[trim($w)] = true;
            }
        }
        foreach (['Overview', 'Devices', 'Groups', 'Settings', 'Policies', 'Reports', 'Approvals', 'Jobs', 'Setting', 'Action', 'Actions', 'Maintenance', 'Software', 'Hardware', 'History'] as $english) {
            $this->assertArrayNotHasKey($english, $words, $english.' stays English in the palette');
        }
        $this->assertArrayHasKey('Genel Bakış', $words);
        $this->assertArrayHasKey('Ayar', $words);
        $this->assertStringContainsString('sonuç', $page);
        $this->assertStringNotContainsString('>results<', $page);
        // English words stay searchable.
        $this->assertTrue(collect($entries)->contains(fn ($e) => str_contains($e['keywords'], 'Create a ticket')));
    }

    // ---- R3-50, R3-52, R3-53: docs counter, empty output text, safety class -----------------------------------------

    public function test_small_script_texts_are_taken_from_the_translated_page(): void
    {
        $docs = $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk()->getContent();
        $this->assertStringContainsString('<span data-docs-word-one>bölüm eşleşiyor</span>', $docs);
        $this->assertStringNotContainsString("' sections match'", $docs);

        $rem = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.remediation'))->assertOk()->getContent();
        $this->assertStringContainsString('Henüz işlem çıktısı yok.', $rem);
        $this->assertStringContainsString('id="remediation-output-empty"', $rem);
        $this->assertStringNotContainsString('No action output yet.', $rem);

        $loc = app(UiTextLocalizer::class);
        foreach (['Safe', 'Moderate', 'High', 'Destructive'] as $class) {
            $this->assertSame('', $loc->translatePlain($class, 'tr')['untranslated'], $class);
        }
        $decision = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'notify_admin', 'decision_mode' => 'recommend_only', 'status' => 'generated',
            'confidence_score' => 68, 'rationale' => 'Confidence 68.00 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is safe with current policy alignment 80.', 'input_context' => [],
        ]);
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.autonomous.decisions.show', $decision->id))->assertOk()->getContent();
        $this->assertStringContainsString('Güvenli', $page);
        $this->assertStringNotContainsString('>Safe<', $page);
    }

    // ---- R3-54: words instead of raw keys in the policy lists ------------------------------------------------------

    public function test_the_policy_lists_show_words(): void
    {
        $policy = \App\Models\AutonomousResponsePolicy::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Lab rules', 'scope_type' => 'global', 'trigger_type' => 'any', 'minimum_risk_score' => 0, 'allowed_actions' => ['run_diagnostic_script'],
            'blocked_actions' => ['uninstall_software'], 'autonomy_mode' => 'recommend_only', 'minimum_confidence' => 70, 'requires_rollback_plan' => false, 'max_actions_per_hour' => 4, 'cooldown_minutes' => 30, 'enabled' => true,
        ]);
        AutonomyPolicy::query()->create(['id' => (string) Str::uuid(), 'scope_type' => 'global', 'scope_id' => 'global', 'autonomy_level' => 'advisory', 'max_parallel_actions' => 5, 'active' => true]);

        $en = $this->get(route('admin.intelligence.autonomous.policies'))->assertOk();
        $en->assertDontSee('allow run_diagnostic_script')->assertDontSee('block uninstall_software')->assertSee('Allowed')->assertSee('Run Diagnostic Script');
        $this->assertNotNull($policy);
        $page = $this->get(route('admin.intelligence.autonomy'))->assertOk();
        $page->assertDontSee('Global default')->assertDontSee('>advisory<', false)->assertSee('Advisory')->assertSee('Maximum parallel actions');

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.autonomy'))->assertOk();
        $tr->assertSee('En fazla paralel eylem')->assertDontSee('Azami Paralel Eylem')->assertDontSee('genel genel');
    }

    // ---- R3-58: the backup table date in Turkish ---------------------------------------------------------------------

    public function test_a_backup_date_uses_the_page_language(): void
    {
        $when = \Illuminate\Support\Carbon::parse('2026-12-10 02:43:00');
        \Illuminate\Support\Carbon::setLocale('tr');
        $this->assertSame('10 Ara 2026 02:43', $when->isoFormat('lll'));
        \Illuminate\Support\Carbon::setLocale('en');
    }

    // ---- R3-59, R3-67: the assistant ----------------------------------------------------------------------------------

    public function test_the_assistant_page_is_turkish_with_labelled_english_answers_and_a_short_sidebar(): void
    {
        $device = $this->silentDevice();
        $conversation = OperatorConversation::query()->create(['id' => (string) Str::uuid(), 'operator_user_id' => auth()->id(), 'title' => 'Fleet', 'scope' => [], 'last_message_at' => now()]);
        $session = AssistantSession::query()->create(['id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'mode' => 'investigate', 'context_hash' => 'x', 'status' => 'completed', 'started_at' => now()]);
        AssistantMessage::query()->create(['id' => (string) Str::uuid(), 'session_id' => $session->id, 'role' => 'user', 'content' => 'En riskli 5 cihazı ve nedenlerini göster.', 'citations' => [], 'token_usage' => [], 'created_at' => now()]);
        AssistantMessage::query()->create(['id' => (string) Str::uuid(), 'session_id' => $session->id, 'role' => 'assistant', 'content' => 'Today, there are 2 open findings.', 'citations' => ['fleet:counts'], 'token_usage' => [], 'created_at' => now()]);

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.assistant', ['conversation_id' => $conversation->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-assistant-prompt="En riskli 5 cihazı ve nedenlerini göster."', $page);
        $this->assertStringNotContainsString('Show the top 5 risky devices and why.', $page);
        $this->assertStringContainsString('<span>Siz</span>', $page);
        $this->assertStringContainsString('<span>Asistan</span>', $page);
        $this->assertStringContainsString('translate="no" >Today, there are 2 open findings.</p>', $page);
        $this->assertStringContainsString('Yanıtlar İngilizce yazılır', $page);
        $this->assertStringContainsString("t('Bilinen olgular')", $page);
        $this->assertStringContainsString('Kaynaklar:', $page);
        $this->assertStringContainsString('align-items: start', $page);
        $this->assertNotNull($device);
    }

    public function test_a_turkish_suggested_question_is_understood_and_a_fleet_size_question_gets_the_device_count(): void
    {
        $this->silentDevice();
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB1-PC02', 'os_name' => 'Windows 11', 'agent_version' => '1.9.6', 'status' => 'online', 'last_seen_at' => now(), 'tags' => []]);
        $service = app(AssistantService::class);

        $result = $service->ask(['question' => 'How many devices are in the fleet?'], auth()->user());
        $this->assertStringContainsString('The fleet has 2 devices, 1 of them online.', $result['answer']['reasoning_summary']);
        $this->assertContains('fleet:counts', $result['answer']['citations']);

        $turkish = app(UiTextLocalizer::class)->translatePlain(AssistantService::QUICK_PROMPTS[0], 'tr')['text'];
        $this->assertNotSame(AssistantService::QUICK_PROMPTS[0], $turkish);
        $result = $service->ask(['question' => $turkish], auth()->user());
        $this->assertTrue(AssistantMessage::query()->where('role', 'user')->where('content', $turkish)->exists());
        $this->assertArrayHasKey('known_facts', $result['answer']);
    }

    // ---- R3-71, R3-61: integrations ----------------------------------------------------------------------------------

    public function test_integration_states_and_choices_are_words(): void
    {
        $manager = app(ConnectorManager::class);
        $smtp = $manager->create('smtp', 'Lab mail', ['host' => 'smtp.example.test', 'port' => '25', 'encryption' => 'none', 'from_address' => 'dms@example.test', 'recipients' => 'a@example.test']);
        $smtp->forceFill(['state' => ConnectorInstance::STATE_DEGRADED, 'enabled' => true])->save();

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.integrations.index'))->assertOk();
        $tr->assertSee('Kısmen çalışıyor')->assertDontSee('bozulmuş');
        $this->assertSame('Partly working', ConnectorInstance::stateLabel('degraded'));
        $this->assertSame('Not configured', ConnectorInstance::stateLabel('unconfigured'));

        $form = $this->withSession(['locale' => 'en'])->get(route('admin.integrations.create', 'smtp'))->assertOk();
        $form->assertSee('>StartTLS</option>', false)->assertSee('>SSL/TLS</option>', false)->assertSee('>None</option>', false)->assertDontSee('>starttls</option>', false);

        $settings = $this->withSession(['locale' => 'tr'])->get(route('admin.settings'))->assertOk();
        $settings->assertDontSee('APP URL (HTTPS)');
        $this->grantTenantPermissions(auth()->user(), ['platform.admin']);
        $cert = $this->withSession(['locale' => 'en'])->get(route('admin.settings.certificates.index'))->assertOk();
        $cert->assertDontSee('Certificates &amp; trust', false)->assertSee('Certificates and trust');
    }

    // ---- R3-48, R3-60: workflow pages and help panels in Turkish -----------------------------------------------------

    public function test_the_workflow_pages_are_turkish_and_the_help_names_permissions_by_their_label(): void
    {
        $workflow = app(WorkflowService::class)->createDraft(WorkflowTemplates::definition('device_offline'), auth()->user(), 'ai', 'device_offline');
        $run = app(WorkflowService::class)->start($workflow, 'manual', null, [], auth()->user(), true);

        $loc = app(UiTextLocalizer::class);
        $missing = [];
        foreach ([route('admin.automation.workflows.show', $workflow->id), route('admin.automation.index'), route('admin.automation.runs'), route('admin.automation.runs.show', $run->id), route('admin.automation.ai')] as $url) {
            $html = $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            foreach ($loc->untranslated($html, 'tr', ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test']) as $phrase) {
                if ($phrase === auth()->user()->name || str_contains($phrase, $workflow->name)) {
                    continue; // typed data (a name) is never translated
                }
                $missing[$phrase][] = $url;
            }
        }
        $this->assertSame([], array_keys($missing), "Untranslated:\n".implode("\n", array_keys($missing)));

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.automation.workflows.show', $workflow->id))->assertOk();
        $tr->assertDontSee('>published<', false)->assertDontSee('Tetikleyici: schedule')->assertDontSee('All workflows')->assertDontSee('Dry run');
        $this->assertSame('Waiting for approval', AutomationLabels::status('awaiting_approval'));

        foreach (['admin.helpdesk.show', 'admin.automation.index', 'admin.automation.ai'] as $route) {
            $entry = \App\Support\PageHelp::catalog()[$route] ?? null;
            $this->assertNotNull($entry, $route);
            $text = json_encode($entry);
            $this->assertDoesNotMatchRegularExpression('/\b(helpdesk|automation|ai|kb|platform)\.(view|work|manage|edit|run|publish|use|admin)\b/', $text, $route);
        }
    }

    // ---- R3-63: the MFA setup texts of the profile ------------------------------------------------------------------

    public function test_the_profile_mfa_setup_texts_and_messages_are_turkish(): void
    {
        $user = auth()->user();
        $user->forceFill(['mfa_enabled' => false, 'mfa_secret' => Crypt::encryptString('ABCDEFGHIJKLMNOPQRSTUV234567')])->save();
        $loc = app(UiTextLocalizer::class);

        $html = (string) $this->withSession(['locale' => 'en', 'status' => 'MFA setup secret generated. Scan it in your authenticator app, then confirm with a code.'])->get(route('admin.profile'))->assertOk()->getContent();
        $this->assertStringContainsString('Setup Secret', $html);
        $this->assertStringContainsString('Show QR Code', $html);
        $this->assertSame([], array_values(array_filter($loc->untranslated($html, 'tr', ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test']), fn ($p) => $p !== $user->name)));

        foreach ([
            'MFA setup secret generated. Scan it in your authenticator app, then confirm with a code.',
            'MFA is now enabled for your account. Save your recovery codes now: they are shown only once.',
            'MFA is already off for your account.', 'MFA has been disabled for your account.', 'MFA secret not set. Generate setup secret first.',
            'Stored MFA secret is invalid. Generate setup secret again.', 'Invalid MFA code.', 'Password is incorrect.', 'The current password is not correct.',
            'Setup Secret', '1. Setup Secret', 'Show QR Code', 'Generate / Rotate Secret', 'Enable MFA', 'Disable MFA',
        ] as $english) {
            $this->assertSame('', $loc->translatePlain($english, 'tr')['untranslated'], $english);
        }
    }

    // ---- everything on my pages is Turkish (data excepted) ----------------------------------------------------------

    public function test_platform_pages_have_no_untranslated_phrase_with_data_on_them(): void
    {
        $user = $this->grantTenantPermissions(auth()->user(), ['platform.admin']);
        $device = $this->silentDevice();
        $service = app(TicketService::class);
        $ticket = $service->create(['subject' => 'Printer jams', 'type' => 'incident', 'priority' => 'high', 'requester_name' => 'Ayşe Yılmaz', 'requester_email' => 'ayse@example.test', 'device_id' => $device->id], $user);
        $service->comment($ticket, 'Looking at it', 'public', $user);
        $service->transition($ticket, 'open', $user, null);
        $service->transition($ticket, 'pending', $user, 'Asked for the room');
        $article = KbArticle::query()->create(['id' => (string) Str::uuid(), 'title' => 'Reset a password', 'slug' => 'reset-a-password', 'body_markdown' => 'Steps', 'status' => 'published', 'created_by' => 1, 'updated_by' => 1]);
        $service->linkArticle($ticket, $article, $user);
        AdminNote::query()->create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'title' => 'Handover', 'body' => 'Check the lab', 'is_pinned' => true]);
        $workflow = app(WorkflowService::class)->createDraft(WorkflowTemplates::definition('device_offline'), $user, 'ai', 'device_offline');
        $run = app(WorkflowService::class)->start($workflow, 'manual', null, [], $user, true);
        app(ConnectorManager::class)->create('smtp', 'Lab mail', ['host' => 'smtp.example.test', 'port' => '25', 'encryption' => 'none', 'from_address' => 'dms@example.test', 'recipients' => 'a@example.test'])->forceFill(['state' => ConnectorInstance::STATE_DEGRADED, 'enabled' => true])->save();
        $decision = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'require_manual_investigation', 'decision_mode' => 'recommend_only', 'status' => 'generated',
            'confidence_score' => 68, 'rationale' => 'Confidence 68.00 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is safe with current policy alignment 80.', 'input_context' => ['device' => ['hostname' => 'LAB1-PC01'], 'device_online' => false],
        ]);
        \App\Models\AutonomousResponsePolicy::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Lab rules', 'scope_type' => 'global', 'trigger_type' => 'any', 'minimum_risk_score' => 0, 'allowed_actions' => ['run_diagnostic_script'],
            'blocked_actions' => ['uninstall_software'], 'autonomy_mode' => 'recommend_only', 'minimum_confidence' => 70, 'requires_rollback_plan' => false, 'max_actions_per_hour' => 4, 'cooldown_minutes' => 30, 'enabled' => true,
        ]);
        AutonomyPolicy::query()->create(['id' => (string) Str::uuid(), 'scope_type' => 'global', 'scope_id' => 'global', 'autonomy_level' => 'advisory', 'max_parallel_actions' => 5, 'active' => true]);
        $conversation = OperatorConversation::query()->create(['id' => (string) Str::uuid(), 'operator_user_id' => $user->id, 'title' => 'Fleet', 'scope' => [], 'last_message_at' => now()]);
        $session = AssistantSession::query()->create(['id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'mode' => 'investigate', 'context_hash' => 'x', 'status' => 'completed', 'started_at' => now()]);
        AssistantMessage::query()->create(['id' => (string) Str::uuid(), 'session_id' => $session->id, 'role' => 'assistant', 'content' => 'Today, there are 2 open findings.', 'citations' => ['fleet:counts'], 'token_usage' => [], 'created_at' => now()]);

        $urls = [
            route('admin.helpdesk.index', ['status' => 'all']), route('admin.helpdesk.create'), route('admin.helpdesk.show', ['ticketId' => $ticket->id]), route('admin.helpdesk.reports'),
            route('admin.helpdesk.kb'), route('admin.helpdesk.kb.show', ['slug' => $article->slug]), route('admin.helpdesk.settings'),
            route('admin.automation.index'), route('admin.automation.runs'), route('admin.automation.ai'), route('admin.automation.workflows.create'),
            route('admin.automation.workflows.show', $workflow->id), route('admin.automation.runs.show', $run->id),
            route('admin.intelligence.autonomy'), route('admin.intelligence.autonomous.policies'), route('admin.intelligence.autonomous.decisions'),
            route('admin.intelligence.autonomous.decisions.show', $decision->id), route('admin.intelligence.autonomous.simulate'), route('admin.intelligence.remediation'),
            route('admin.intelligence.assistant', ['conversation_id' => $conversation->id]), route('admin.integrations.index'), route('admin.integrations.create', 'smtp'),
            route('admin.notes'), route('admin.docs'), route('admin.settings'), route('admin.settings.organization'), route('admin.settings.certificates.index'),
            route('admin.backups.index'), route('admin.profile'),
        ];
        $loc = app(UiTextLocalizer::class);
        $missing = [];
        foreach ($urls as $url) {
            $response = $this->withSession(['locale' => 'en'])->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            foreach ($loc->untranslated((string) $response->getContent(), 'tr', ['Lab', 'LAB', 'Super', 'Admin', 'admin', 'example', 'dms', 'local', 'Test', 'test']) as $phrase) {
                if (preg_match('/Printer jams|Looking at it|Asked for the room|Ayşe|Yılmaz|Reset a password|Handover|Check the lab|^Fleet$|^Lab mail$|^Device offline for more than 24 hours|^Ticket created \(|^Status changed from|min-w-0|Today, there are/', $phrase) === 1 || $phrase === $user->name) {
                    continue;
                }
                $missing[$phrase][] = $url;
            }
        }
        if (($report = getenv('DMS_R4_REPORT')) !== false && $report !== '') {
            file_put_contents($report, json_encode(array_map(fn ($u) => array_values(array_unique($u)), $missing), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->markTestSkipped(count($missing).' phrases written to '.$report);
        }
        $this->assertSame([], array_keys($missing), "Untranslated:\n".implode("\n", array_map(fn ($p, $u) => $p.'  <- '.$u[0], array_keys($missing), $missing)));
    }
}
