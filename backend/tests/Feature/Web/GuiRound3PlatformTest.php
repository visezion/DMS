<?php

namespace Tests\Feature\Web;

use App\Ai\AiAssistant;
use App\Models\AutonomousDecision;
use App\Models\Device;
use App\Models\Helpdesk\Ticket;
use App\Models\User;
use App\Services\Assets\Settings;
use App\Services\Helpdesk\TicketService;
use App\Services\Integrations\ConnectorManager;
use App\Support\AutonomyLabels;
use App\Support\CitationLabel;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the third GUI test round (platform pages). */
class GuiRound3PlatformTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    /** A PC whose stored status says online but that has not checked in for a day (the device list shows it offline). */
    private function silentDevice(): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'LAB1-PC01', 'os_name' => 'Windows 11', 'agent_version' => '1.0',
            'status' => 'online', 'last_seen_at' => now()->subDay(), 'tags' => [],
        ]);
    }

    // ---- R2-4, R2-52: integration card names ------------------------------------------------------------

    public function test_an_integration_card_does_not_repeat_the_connector_name_and_keeps_the_technical_detail_apart(): void
    {
        $manager = app(ConnectorManager::class);
        $manager->create('smtp', 'Email (SMTP)', ['host' => 'smtp.example.test', 'port' => '25', 'encryption' => 'none', 'from_address' => 'dms@example.test', 'recipients' => 'a@example.test']);
        $papercut = $manager->create('papercut', 'Lab PaperCut', ['server_host' => 'pc.example.test', 'licence_confirmed' => true]);
        $papercut->forceFill(['last_error' => 'cURL error 7: Failed to connect to pc.example.test port 9192: Connection refused'])->save();

        $page = $this->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Email (SMTP) (Email (SMTP))', $page);
        $this->assertStringNotContainsString('(PaperCut (', $page);
        $this->assertMatchesRegularExpression('/Lab PaperCut<\/span>\s*<span class="text-xs text-slate-500">&middot; <span>PaperCut \(print accounting, read only\)<\/span>/', $page);
        // A space between the plain sentence and the disclosure.
        $this->assertMatchesRegularExpression('/<\/span> <details class="inline">/', $page);

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('E-posta (SMTP) (E-posta (SMTP))', $tr);
        $this->assertStringContainsString('Lab PaperCut', $tr);
        $this->assertStringNotContainsString('(PaperCut (yazdırma', $tr);

        // The default name of the form is in the page language.
        $form = $this->withSession(['locale' => 'tr'])->get(route('admin.integrations.create', 'smtp'))->assertOk()->getContent();
        $this->assertStringContainsString('value="E-posta (SMTP)"', $form);
    }

    // ---- R2-39, R2-51, R2-56: simulation and decisions ----------------------------------------------------

    public function test_statuses_are_capitalised_and_the_generated_rationale_is_split_into_words(): void
    {
        $this->assertSame('Generated', AutonomyLabels::status('generated'));
        $this->assertSame('Pending Approval', AutonomyLabels::status('pending_approval'));

        $parsed = AutonomyLabels::parseRationale('Confidence 68.00 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is low with current policy alignment 80.');
        $this->assertSame('malware_detected', $parsed['trigger']);
        $this->assertSame('notify_admin', $parsed['action']);
        $this->assertSame('68.00', $parsed['confidence']);
        $this->assertNull(AutonomyLabels::parseRationale('The AI model chose this candidate.'));

        AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'require_manual_investigation',
            'decision_mode' => 'recommend_only', 'status' => 'generated', 'confidence_score' => 80, 'rationale' => 'Test', 'input_context' => [],
        ]);
        $this->get(route('admin.intelligence.autonomous.decisions'))->assertOk()->assertSee('>Generated<', false)->assertDontSee('>generated<', false);
    }

    public function test_the_simulation_form_has_labels_and_a_preview_that_cannot_squash_it(): void
    {
        $page = $this->get(route('admin.intelligence.autonomous.simulate'))->assertOk();
        $page->assertSee('for="sim-trigger-type"', false)->assertSee('Trigger type')->assertSee('Risk score (0 to 100)')
            ->assertDontSee('value="manual_simulation" class=', false);

        $response = $this->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85])->assertOk();
        $response->assertSee('min-w-0', false)->assertSee('whitespace-pre-wrap', false)->assertSee('data-rationale-parts', false);

        $tr = $this->withSession(['locale' => 'tr'])->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85])->assertOk();
        $tr->assertDontSee('Recommended Action')->assertDontSee('RECOMMENDED')->assertSee('Önerilen İşlem')->assertSee('Kötü Amaçlı Yazılım Algılandı');
    }

    private function userNameMatches(string $phrase): bool
    {
        return $phrase === auth()->user()->name;
    }

    // ---- R2-47: the same presence rule everywhere ------------------------------------------------------------

    public function test_the_ticket_page_and_the_device_summary_use_the_presence_of_the_device_list(): void
    {
        $device = $this->silentDevice();
        $this->assertSame('offline', $device->presence());

        $ticket = app(TicketService::class)->create(['subject' => 'No picture', 'type' => 'incident', 'priority' => 'medium', 'device_id' => $device->id], auth()->user());
        $this->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk()
            ->assertSeeText('LAB1-PC01: offline, last seen')->assertDontSeeText('LAB1-PC01: online');

        $summary = app(AiAssistant::class)->summariseDevice($device, auth()->user());
        $this->assertStringContainsString('status offline', $summary['text']);
        $this->assertStringNotContainsString('status online', $summary['text']);
    }

    // ---- R2-40, R2-49, R2-54: ticket pages ----------------------------------------------------------------------

    public function test_the_ticket_page_links_a_device_and_asset_from_lists_and_has_turkish_words(): void
    {
        $device = $this->silentDevice();
        $ticket = app(TicketService::class)->create(['subject' => 'No picture', 'type' => 'incident', 'priority' => 'medium', 'device_id' => $device->id], auth()->user());

        $en = $this->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk();
        $en->assertDontSee('placeholder="device id"', false)->assertDontSee('placeholder="asset id"', false)
            ->assertSee('<option value="'.$device->id.'" selected translate="no">LAB1-PC01</option>', false);

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.show', ['ticketId' => $ticket->id]))->assertOk();
        $tr->assertDontSee('Write a comment')->assertDontSee('Health detail')->assertDontSee('no score yet')->assertDontSee('Go to')
            ->assertSee('Sağlık puanı')->assertSee('henüz puan yok');

        $create = $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.create'))->assertOk();
        $create->assertDontSee('person with helpdesk.manage approves it')->assertSee('yardım masasını yöneten bir kişi');

        // The workflow options name every target status in Turkish.
        $localizer = app(UiTextLocalizer::class);
        foreach (Ticket::STATUSES as $label) {
            $this->assertSame('', $localizer->translatePlain('Move to '.$label, 'tr')['untranslated'], $label);
        }

        // A link can be set and cleared with the lists.
        $this->post(route('admin.helpdesk.update', ['ticketId' => $ticket->id]), ['device_id' => '', 'asset_id' => ''])->assertRedirect();
        $this->assertNull($ticket->fresh()->device_id);
    }

    // ---- R2-48, R2-50: public request form and the one-time link ------------------------------------------------

    public function test_the_public_request_form_is_one_language_and_goes_away_after_sending(): void
    {
        $token = Str::random(40);
        Settings::put('helpdesk.self_service', ['enabled' => true, 'token_hash' => hash('sha256', $token)]);

        $page = $this->withSession(['locale' => 'tr'])->get(route('helpdesk.request', ['token' => $token]))->assertOk();
        $page->assertSee('<html lang="tr">', false)->assertSee('Adınız')->assertSee('E-posta adresiniz')->assertSee('Sorun nedir?')->assertSee('İsteği gönder')
            ->assertDontSee('Your name')->assertDontSee('What is the problem?');

        $this->withSession(['locale' => 'tr'])->post(route('helpdesk.request.submit', ['token' => $token]), ['stamp' => Crypt::encryptString((string) time())])
            ->assertSessionHasErrors(['name', 'email', 'subject', 'description']);
        $errors = session('errors')->all();
        $this->assertStringContainsString('Adınız', $errors[0]);

        $done = $this->withSession(['helpdesk_received' => true, 'locale' => 'tr'])->get(route('helpdesk.request', ['token' => $token]))->assertOk();
        $done->assertSee('data-received', false)->assertDontSee('data-request-form', false);

        $this->assertSame('', app(UiTextLocalizer::class)->translatePlain('Copy this link now. It is shown only once.', 'tr')['untranslated']);
    }

    public function test_a_card_made_from_the_turkish_form_does_not_repeat_the_connector_name(): void
    {
        app(ConnectorManager::class)->create('smtp', 'E-posta (SMTP)', ['host' => 'smtp.example.test', 'port' => '25', 'encryption' => 'none', 'from_address' => 'dms@example.test', 'recipients' => 'a@example.test']);
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('&middot; <span>Email (SMTP)', $tr);
        $this->assertStringNotContainsString('&middot; <span>E-posta (SMTP)', $tr);
    }

    public function test_the_assistant_citation_labels_in_the_script_are_turkish(): void
    {
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.assistant'))->assertOk()->getContent();
        $this->assertStringContainsString('Filo say\u0131lar\u0131', $page);
        $this->assertStringContainsString('Bu cihaz', $page);
    }

    // ---- R2-43: assistant sources in words ----------------------------------------------------------------------------

    public function test_assistant_sources_are_words_not_keys(): void
    {
        $this->assertSame('Fleet counts', CitationLabel::words('fleet:counts'));
        $this->assertSame('Protection of this device', CitationLabel::words('protection:device:abc'));
        $this->assertSame('This device', CitationLabel::words('device:abc'));
        $this->assertSame(['Fleet counts'], CitationLabel::labels(['fleet:counts', 'fleet:counts']));
        $this->assertSame('something:else', CitationLabel::words('something:else'));
    }

    // ---- R2-44, R2-45: settings and profile ----------------------------------------------------------------------------

    public function test_the_environment_choices_and_the_profile_mfa_texts_are_turkish(): void
    {
        $settings = $this->withSession(['locale' => 'tr'])->get(route('admin.settings'))->assertOk();
        $settings->assertDontSee('>production<', false)->assertDontSee('>staging<', false)->assertSee('Üretim')->assertSee('Hazırlık');

        $localizer = app(UiTextLocalizer::class);
        foreach (['Setup Secret', 'Show QR Code', 'Scan MFA QR Code', 'Enable MFA', 'MFA is optional for this account.', 'MFA setup secret generated. Scan it in your authenticator app, then confirm with a code.'] as $english) {
            $this->assertSame('', $localizer->translatePlain($english, 'tr')['untranslated'], $english);
        }
        $profile = $this->withSession(['locale' => 'tr'])->get(route('admin.profile'))->assertOk();
        $this->assertStringNotContainsString('Policy:', $profile->getContent());
    }

    // ---- R2-53: runbooks ---------------------------------------------------------------------------------------------------

    public function test_embedded_runbooks_are_formatted_and_shown_from_the_turkish_copies_on_a_turkish_page(): void
    {
        $en = $this->get(route('admin.docs'))->assertOk();
        $en->assertDontSee('<pre class="dk-raw">', false)->assertDontSee('data-runbooks-english-only', false)->assertSee('class="dk-runbook', false);
        $this->assertMatchesRegularExpression('/<article lang="en" translate="no" class="dk-runbook[^"]*"><h1>/', $en->getContent());

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk();
        $tr->assertDontSee('data-runbooks-english-only', false)->assertSee('<article lang="tr" translate="no" class="dk-runbook', false);
        $this->assertStringContainsString('<h1>', $tr->getContent());
    }

    // ---- R2-55: AI helper with nothing to pick ---------------------------------------------------------------------

    public function test_a_helper_with_nothing_to_pick_says_so_and_has_a_disabled_button(): void
    {
        $page = $this->get(route('admin.automation.ai'))->assertOk();
        $page->assertSee('No patch runs yet.')->assertDontSee('name="patch_run_id"', false);
        $this->assertMatchesRegularExpression('/data-ai-form="explain-patch-run".*?<button[^>]*disabled/s', $page->getContent());
    }
}
