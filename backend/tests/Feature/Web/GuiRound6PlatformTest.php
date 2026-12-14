<?php

namespace Tests\Feature\Web;

use App\Models\AutonomousDecision;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\PackageVersion;
use App\Models\User;
use App\Support\RunbookLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the sixth GUI test round (platform pages: helpdesk, intelligence, automation, settings, integrations, docs). */
class GuiRound6PlatformTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    public function test_the_latest_risk_update_card_title_is_turkish(): void
    {
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.risk'))->assertOk();
        $page->assertSee('Son risk güncellemesi')->assertDontSee('Latest Risk Update')->assertDontSee('Latest Risİk');
    }

    public function test_the_docs_guides_are_shown_from_their_turkish_copies_on_a_turkish_page(): void
    {
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.docs'))->assertOk();
        $tr->assertSee('<h1>İşletim Kılavuzu</h1>', false)
            ->assertSee('<h1>Mimari</h1>', false)
            ->assertSee('<h1>DMS İşlev Kılavuzu</h1>', false)
            ->assertSee('<h2>Yedekleme ve geri yükleme tatbikatı</h2>', false)
            ->assertSee('<h2>Yeniden deneme ve bekleme süresi</h2>', false)
            ->assertSee('<h3>Olay: bir cihaz konsolunun dışında kaldı</h3>', false)
            ->assertSee('<h2>Prometheus ile izleme</h2>', false)
            ->assertDontSee('data-runbooks-english-only', false)
            ->assertDontSee('<h1>Operations Runbook</h1>', false)
            ->assertDontSee('<h2>Retry and backoff</h2>', false);
        // Commands stay as typed.
        $tr->assertSee('backend/scripts/backup.ps1', false);

        $en = $this->withSession(['locale' => 'en'])->get(route('admin.docs'))->assertOk();
        $en->assertSee('<h1>Operations Runbook</h1>', false)->assertSee('Queue depth and worker health.');
    }

    public function test_smtp_recipients_must_be_valid_addresses_and_the_typed_input_is_kept(): void
    {
        $form = ['name' => 'Mail', 'config' => ['host' => 'example.test', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'dms@example.test', 'recipients' => 'x, y@@z']];
        $this->post(route('admin.integrations.store', 'smtp'), $form)->assertSessionHasErrors('recipients');
        $this->assertSame(0, ConnectorInstance::query()->count());

        $page = $this->from(route('admin.integrations.create', 'smtp'))->followingRedirects()
            ->post(route('admin.integrations.store', 'smtp'), $form);
        $page->assertSee('x, y@@z', false)->assertSee('Every recipient must be a valid e-mail address, separated by commas.');

        $form['config']['recipients'] = 'it@example.test, oncall@example.test';
        $this->post(route('admin.integrations.store', 'smtp'), $form)->assertSessionHasNoErrors();
        $this->assertSame(1, ConnectorInstance::query()->count());
    }

    public function test_the_flash_shows_the_default_integration_name_in_the_page_language(): void
    {
        $name = 'E-posta (SMTP)';
        $config = ['host' => 'example.test', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'dms@example.test', 'recipients' => 'it@example.test'];
        $page = $this->withSession(['locale' => 'tr'])->followingRedirects()->post(route('admin.integrations.store', 'smtp'), ['name' => $name, 'config' => $config]);
        $page->assertSee('"E-posta (SMTP)"', false)->assertDontSee('"Email (SMTP)"', false);
    }

    public function test_package_detail_deployment_history_uses_words_in_both_languages(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'DEPLOY-PC', 'os_name' => 'Windows', 'os_version' => '10.0.19045', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '2.0.2']);
        $package = \App\Models\PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'Notepad++', 'slug' => 'notepadplusplus.notepadplusplus', 'publisher' => 'Notepad++', 'package_type' => 'winget', 'is_active' => true]);
        $version = PackageVersion::query()->create(['id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '8.6.0', 'channel' => 'stable', 'install_args' => ['winget_id' => 'Notepad++.Notepad++'], 'uninstall_args' => [], 'detection_rules' => ['type' => 'version', 'value' => '8.6.0'], 'is_deprecated' => false]);
        DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'queued', 'priority' => 100, 'payload' => ['package_version_id' => $version->id], 'target_type' => 'device', 'target_id' => $device->id]);

        $en = $this->withSession(['locale' => 'en'])->get(route('admin.packages.show', $package->id))->assertOk();
        $en->assertSee('Deployment History')->assertSee('Install package')->assertSee('DEPLOY-PC')->assertDontSee('install_package')->assertDontSee('No deployments yet.');

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.packages.show', $package->id))->assertOk();
        $tr->assertSee('Paket kur')->assertSee('DEPLOY-PC')->assertDontSee('install_package')->assertDontSee('Install package')->assertDontSee('>queued<', false)->assertDontSee('>Queued<', false);
    }

    public function test_decision_confidence_uses_the_decimal_comma_on_turkish_pages(): void
    {
        $decision = AutonomousDecision::query()->create([
            'id' => (string) Str::uuid(), 'trigger_source' => 'manual_evaluation', 'recommended_action' => 'require_manual_investigation',
            'decision_mode' => 'recommend_only', 'status' => 'generated', 'confidence_score' => 45.5, 'rationale' => 'Test', 'input_context' => [],
        ]);

        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.autonomous.decisions'))->assertOk();
        $tr->assertSee('45,50')->assertDontSee('45.50');
        $en = $this->withSession(['locale' => 'en'])->get(route('admin.intelligence.autonomous.decisions'))->assertOk();
        $en->assertSee('45.50');
        $this->withSession(['locale' => 'tr'])->get(route('admin.intelligence.autonomous.decisions.show', $decision->id))->assertOk()->assertSee('45,50');
    }
}
