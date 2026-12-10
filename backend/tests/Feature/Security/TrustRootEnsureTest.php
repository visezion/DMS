<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\KeyMaterial;
use App\Services\Printing\PrintingOverview;
use App\Services\Trust\TrustRootService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Printing\PrintingSyncFixtures;
use Tests\Support\CreatesTrustRoot;
use Tests\TestCase;

/**
 * A fresh server must never run without the agent trust root (field report: every job on the only PC failed with
 * E_SIG_UNKNOWN_KID because nothing ever created the root), and the dashboard must say so and offer the fix.
 */
class TrustRootEnsureTest extends TestCase
{
    use CreatesTrustRoot;
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-ensure-'.Str::random(8);
        config(['dms.trust.key_dir' => $this->keyDir, 'dms.trust.offer_days' => 60]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->keyDir);
        parent::tearDown();
    }

    private function platformAdmin(): \App\Models\User
    {
        return app(\App\Services\Setup\InitialSetupService::class)->createAdmin('Ada', 'ada'.Str::lower(Str::random(5)).'@example.test', self::PASSWORD);
    }

    private function device(array $tags = [], string $host = 'LAB-PC01'): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'status' => 'online',
            'last_seen_at' => now(), 'agent_version' => '2.0.2', 'tags' => $tags,
        ]);
    }

    // ---------------------------------------------------------------- service

    public function test_ensure_creates_the_root_on_a_fresh_server_with_the_offer_closed_and_is_idempotent(): void
    {
        $trust = app(TrustRootService::class);

        $first = $trust->ensure();
        $this->assertSame('created', $first['result']);
        $this->assertTrue($trust->isInitialised());
        $this->assertFalse($trust->offerOpen(), 'a fresh server has nothing to migrate: no root offer');
        $signed = $trust->signedKeyset([]);
        $this->assertArrayHasKey('root_signature', $signed);

        $second = $trust->ensure();
        $this->assertSame('exists', $second['result']);
        $this->assertSame($first['key']->kid, $second['key']->kid);
        $this->assertSame(1, KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', 'trust_root')->count(), 'never a second root, never a rotation');
    }

    public function test_ensure_respects_an_explicit_offer_window(): void
    {
        $trust = app(TrustRootService::class);
        $trust->ensure(14);
        $this->assertTrue($trust->offerOpen());
    }

    public function test_ensure_creates_nothing_when_devices_are_already_enrolled(): void
    {
        $this->device();
        $trust = app(TrustRootService::class);

        $this->assertSame('devices_exist', $trust->ensure()['result']);
        $this->assertNull($trust->active(), 'devices in their legacy migration window: creating a root is an operator decision');
    }

    public function test_ensure_fails_clearly_without_an_app_key(): void
    {
        config(['app.key' => '']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY');
        app(TrustRootService::class)->ensure();
    }

    public function test_status_reports_missing_ready_and_unpinned_devices(): void
    {
        $trust = app(TrustRootService::class);
        $this->device(['agent_security' => ['trust_status' => 'not_provisioned']], 'STUCK-PC');
        $this->device(['agent_security' => ['trust_status' => 'pinned']], 'GOOD-PC');
        $this->assertSame('missing', $trust->status()['state']);

        $trust->init(null, 0);
        $status = $trust->status();
        $this->assertSame('ready', $status['state']);
        $this->assertSame(2, $status['enrolled_devices']);
        $this->assertSame(1, $status['unpinned_devices']);
        $this->assertSame(['STUCK-PC'], $status['unpinned_names']);
    }

    // ---------------------------------------------------------------- command

    public function test_command_ensure_creates_audits_prints_no_key_material_and_is_idempotent(): void
    {
        $this->artisan('dms:trust-root', ['action' => 'ensure'])->expectsOutputToContain('Trust root created')->assertExitCode(0);
        $key = KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', 'trust_root')->firstOrFail();
        $audit = AuditLog::query()->where('action', 'trust.root.init.auto')->firstOrFail();
        $this->assertSame($key->kid, $audit->after['kid']);

        $secret = (string) file_get_contents(glob($this->keyDir.DIRECTORY_SEPARATOR.'*.sk')[0]);
        $this->artisan('dms:trust-root', ['action' => 'ensure'])->expectsOutputToContain('already exists')->assertExitCode(0);
        $this->assertSame(1, AuditLog::query()->where('action', 'trust.root.init.auto')->count());
        $this->assertStringNotContainsString($secret, json_encode(AuditLog::query()->get()->toArray()));

        Artisan::call('dms:trust-root', ['action' => 'ensure']);
        $this->assertStringNotContainsString('enc1:', Artisan::output());
    }

    public function test_command_ensure_warns_loudly_when_devices_exist_and_can_be_made_to_fail(): void
    {
        $this->device();
        $this->artisan('dms:trust-root', ['action' => 'ensure'])->expectsOutputToContain('NO TRUST ROOT')->assertExitCode(0);
        $this->artisan('dms:trust-root', ['action' => 'ensure', '--require' => true])->assertExitCode(1);
        $this->assertNull(app(TrustRootService::class)->active());
    }

    public function test_command_ensure_fails_when_the_existing_root_cannot_be_read(): void
    {
        app(TrustRootService::class)->init(null, 0);
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*.sk') as $file) {
            unlink($file);
        }
        $this->artisan('dms:trust-root', ['action' => 'ensure'])->expectsOutputToContain('NOT readable')->assertExitCode(1);
    }

    // ---------------------------------------------------------------- dashboard: create action

    public function test_the_trust_root_page_warns_and_offers_the_form_only_while_none_exists(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin)->get(route('admin.settings.certificates.index'))
            ->assertOk()->assertSee('data-trust-root-missing', false)->assertSee('data-trust-root-form', false)
            ->assertSee('E_SIG_UNKNOWN_KID');

        app(TrustRootService::class)->init(null, 0);
        $this->actingAs($admin)->get(route('admin.settings.certificates.index'))
            ->assertOk()->assertDontSee('data-trust-root-missing', false)->assertDontSee('data-trust-root-form', false)
            ->assertSee('data-trust-root-state="ready"', false);
    }

    public function test_creating_the_root_needs_the_password_is_audited_and_never_replaces_one(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);

        $this->post(route('admin.settings.certificates.trust-root'), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertNull(app(TrustRootService::class)->active());
        $this->assertSame(1, AuditLog::query()->where('action', 'trust.root.init.web.denied')->count());

        $this->post(route('admin.settings.certificates.trust-root'), ['confirm_password' => self::PASSWORD, 'offer_days' => 0])
            ->assertRedirect()->assertSessionHas('status');
        $trust = app(TrustRootService::class);
        $this->assertTrue($trust->isInitialised());
        $this->assertFalse($trust->offerOpen());
        $audit = AuditLog::query()->where('action', 'trust.root.init.web')->firstOrFail();
        $this->assertSame($trust->active()->kid, $audit->after['kid']);
        $this->assertArrayNotHasKey('private_key_path', $audit->after);
        $kid = $trust->active()->kid;

        $this->post(route('admin.settings.certificates.trust-root'), ['confirm_password' => self::PASSWORD])->assertSessionHasErrors('trust_root');
        $this->assertSame($kid, $trust->active()->kid);
        $this->assertSame(1, KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', 'trust_root')->count());
    }

    public function test_the_offer_window_default_is_always_zero(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin)->get(route('admin.settings.certificates.index'))->assertSee('name="offer_days" min="0" max="365" value="0"', false);
        $this->device();
        $this->actingAs($admin)->get(route('admin.settings.certificates.index'))->assertSee('name="offer_days" min="0" max="365" value="0"', false);
    }

    public function test_only_platform_admins_can_create_the_root(): void
    {
        $plain = \App\Models\User::factory()->create();
        $this->actingAs($plain)->post(route('admin.settings.certificates.trust-root'), ['confirm_password' => 'x'])->assertForbidden();
        $this->assertNull(app(TrustRootService::class)->active());
    }

    // ---------------------------------------------------------------- dashboard: delivery, hardening

    public function test_installers_are_refused_while_there_is_no_root_and_the_agent_page_says_why(): void
    {
        $admin = $this->platformAdmin();
        $release = \App\Models\AgentRelease::query()->create([
            'id' => (string) Str::uuid(), 'version' => '2.0.2', 'platform' => 'windows-x64', 'file_name' => 'dms-agent.zip',
            'storage_path' => 'agent-releases/dms-agent.zip', 'sha256' => str_repeat('a', 64), 'size_bytes' => 10, 'is_active' => true,
        ]);

        $this->actingAs($admin)->get(route('admin.agent'))->assertOk()->assertSee('data-trust-root-warning', false)->assertSee('No agent trust root exists on this server.');
        $this->actingAs($admin)->get(route('admin.enroll-devices'))->assertOk()->assertSee('data-trust-root-warning', false);

        $this->actingAs($admin)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id, 'api_base_url' => 'https://dms.example.test/api/v1', 'public_base_url' => 'https://dms.example.test',
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'trust root'));
        $this->assertSame(0, \App\Models\EnrollmentToken::query()->count(), 'no enrollment token is created for an installer that cannot work');

        app(TrustRootService::class)->init(null, 0);
        $this->actingAs($admin)->get(route('admin.agent'))->assertOk()->assertDontSee('data-trust-root-warning', false);
        $this->actingAs($admin)->postJson('/admin/agent/releases/generate-json', [
            'release_id' => $release->id, 'api_base_url' => 'https://dms.example.test/api/v1', 'public_base_url' => 'https://dms.example.test',
        ])->assertOk();
    }

    public function test_a_signed_install_script_link_made_before_the_root_existed_is_refused(): void
    {
        $release = \App\Models\AgentRelease::query()->create([
            'id' => (string) Str::uuid(), 'version' => '2.0.2', 'platform' => 'windows-x64', 'file_name' => 'dms-agent.zip',
            'storage_path' => 'agent-releases/dms-agent.zip', 'sha256' => str_repeat('a', 64), 'size_bytes' => 10, 'is_active' => true,
        ]);
        $url = app(\App\Services\Agent\AgentReleaseLinkService::class)->buildSignedUrl('http://localhost', 'agent.release.script', now()->addHour(), [
            'releaseId' => $release->id, 'token' => 'x', 'api_base_url' => 'https://dms.example.test/api/v1', 'install_mode' => 'silent', 'lab_allow_http' => 0,
            'tenant' => app(\App\Services\Agent\AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $this->get($url)->assertStatus(409);

        app(TrustRootService::class)->init(null, 0);
        $this->get($url)->assertOk();
    }

    public function test_the_hardening_page_has_an_agent_trust_root_control(): void
    {
        $controls = fn () => collect(app(\App\Services\Security\HardeningControls::class)->controls())->firstWhere('title', 'Agent trust root');

        $missing = $controls();
        $this->assertSame('warning', $missing['status']);
        $this->assertSame('critical', $missing['priority']);
        $this->assertStringContainsString('#trust-root', $missing['action_route']);

        app(TrustRootService::class)->init(null, 0);
        $this->device(['agent_security' => ['trust_status' => 'not_provisioned']]);
        $unpinned = $controls();
        $this->assertSame('warning', $unpinned['status']);
        $this->assertSame('high', $unpinned['priority']);

        Device::query()->delete();
        $this->assertSame('good', $controls()['status']);
    }

    // ---------------------------------------------------------------- job / device clarity

    public function test_a_run_failed_with_unknown_kid_explains_itself_on_the_job_and_device_pages_and_changes_nothing_else(): void
    {
        $admin = $this->platformAdmin();
        $device = $this->device(['agent_security' => ['trust_status' => 'not_provisioned', 'trust_pin_source' => '-', 'transport' => 'http']]);
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'run_script', 'status' => 'failed', 'priority' => 100,
            'payload' => ['script' => 'echo hi'], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed', 'last_error' => 'E_SIG_UNKNOWN_KID']);
        $hint = "This PC does not trust this server's command keys. Reinstall the agent with an installer downloaded from this server after the trust root exists.";

        $this->actingAs($admin)->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('data-trust-hint', false)->assertSee(e($hint), false)->assertSee('E_SIG_UNKNOWN_KID');
        $page = $this->actingAs($admin)->get(route('admin.devices.show', $device->id))->assertOk();
        $page->assertSee(e($hint), false)->assertSee('data-trust-hint', false);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('E_SIG_UNKNOWN_KID', $run->fresh()->last_error);

        // The Turkish pages carry the same explanation, translated.
        $tr = $this->withSession(['locale' => 'tr'])->actingAs($admin)->get(route('admin.devices.show', $device->id))->assertOk();
        $this->assertStringNotContainsString(e($hint), (string) $tr->getContent());
        $this->assertStringContainsString('data-trust-hint', (string) $tr->getContent());
    }

    public function test_an_unrelated_error_gets_no_trust_hint(): void
    {
        $this->assertNull(\App\Support\Admin\AgentTrustHint::forError('E_SIG_INVALID'));
        $this->assertNull(\App\Support\Admin\AgentTrustHint::forTrustStatus('pinned'));
        $this->assertNotNull(\App\Support\Admin\AgentTrustHint::forTrustStatus('rejected'));
    }

    // ---------------------------------------------------------------- the device page 500 (PostgreSQL uuid columns)

    public function test_the_printing_overview_never_compares_a_uuid_column_with_a_made_up_string(): void
    {
        // SQLite accepts target_id IN ('-'); PostgreSQL rejects it with SQLSTATE 22P02 (invalid input syntax for type uuid) and
        // the device page was a 500 for every PC that is in no group. Look at the bindings instead of relying on the engine.
        $this->printingOn();
        $device = $this->device();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(PrintingOverview::class)->forDevice($device);
        $bindings = collect(DB::getQueryLog())->pluck('bindings')->flatten()->filter(fn ($b) => is_string($b));
        DB::disableQueryLog();

        $this->assertNotContains('-', $bindings->all());
        foreach ($bindings as $binding) {
            $this->assertTrue(Str::isUuid($binding) || in_array($binding, ['device', 'group', 'idle'], true) || ! preg_match('/^[-\s]*$/', $binding), 'suspicious non-uuid binding: '.$binding);
        }
    }

    public function test_the_device_page_opens_for_a_pc_with_no_groups_no_printers_and_a_not_provisioned_agent(): void
    {
        $this->printingOn();
        $admin = $this->platformAdmin();
        $device = $this->device(['agent_security' => ['trust_status' => 'not_provisioned', 'trust_pin_source' => '-', 'transport' => 'http', 'trust_root_kids' => [], 'run_command_enabled' => false]]);

        $this->actingAs($admin)->get(route('admin.devices.show', $device->id))
            ->assertOk()->assertSee('not_provisioned', false)->assertSee('Agent security');
    }

    public function test_a_payload_package_version_that_is_not_a_uuid_does_not_break_the_device_page(): void
    {
        $admin = $this->platformAdmin();
        $device = $this->device();
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'failed', 'priority' => 100,
            'payload' => ['package_version_id' => 'Google.Chrome'], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed']);

        $uuidIn = [];
        DB::listen(function ($q) use (&$uuidIn) {
            if (str_contains($q->sql, 'package_versions')) {
                $uuidIn[] = $q->bindings;
            }
        });
        $this->actingAs($admin)->get(route('admin.devices.show', $device->id))->assertOk();
        foreach ($uuidIn as $bindings) {
            $this->assertNotContains('Google.Chrome', $bindings);
        }
    }

    public function test_a_device_address_that_is_not_a_uuid_is_a_404_not_a_database_error(): void
    {
        $this->actingAs($this->platformAdmin())->get('/admin/devices/not-a-uuid')->assertNotFound();
    }

    public function test_an_unusable_root_key_gives_a_503_and_never_an_unsigned_keyset(): void
    {
        // Field report: the key file was created by root and php-fpm could not read it, so the keyset answered 500.
        app(TrustRootService::class)->init(null, 0);
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }

        $response = $this->getJson('/api/v1/device/keyset');
        $response->assertStatus(503)->assertJsonPath('error', 'trust_root_unusable');
        $this->assertArrayNotHasKey('keys', $response->json());
    }

    // ---------------------------------------------------------------- Turkish

    public function test_every_new_page_text_has_a_turkish_translation(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $admin = $this->platformAdmin();
        $device = $this->device(['agent_security' => ['trust_status' => 'not_provisioned', 'trust_pin_source' => '-', 'transport' => 'http']], 'STUCK-PC');
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_script', 'status' => 'failed', 'priority' => 100, 'payload' => ['script' => 'x'], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'failed', 'last_error' => 'E_SIG_UNKNOWN_KID']);

        $missing = [];
        $collect = function (string $label, string $html) use ($localizer, &$missing): void {
            foreach ($localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'STUCK', 'PC', 'http']) as $phrase) {
                // Data on the page (a device's reported trust status, a generated key id), written the same in every language.
                if ($phrase === 'not_provisioned (-)' || str_starts_with($phrase, 'root-')) {
                    continue;
                }
                $missing[$phrase][] = $label;
            }
        };
        $get = fn (string $url) => (string) $this->withSession(['locale' => 'en'])->actingAs($admin)->get($url)->assertOk()->getContent();

        $collect('certificates missing', $get(route('admin.settings.certificates.index')));
        $collect('agent missing', $get(route('admin.agent')));
        $collect('enroll missing', $get(route('admin.enroll-devices')));
        $collect('hardening missing', $get(route('admin.security-hardening')));
        $collect('device', $get(route('admin.devices.show', $device->id)));
        $collect('job', $get(route('admin.jobs.show', $job->id)));

        app(TrustRootService::class)->init(null, 0);
        $collect('certificates ready with unpinned device', $get(route('admin.settings.certificates.index')));
        $collect('hardening unpinned', $get(route('admin.security-hardening')));
        $collect('agent ready', $get(route('admin.agent')));
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*.sk') as $file) {
            unlink($file);
        }
        $collect('certificates unreadable', $get(route('admin.settings.certificates.index')));
        $collect('hardening unreadable', $get(route('admin.security-hardening')));

        $this->assertSame([], $missing, 'Add these to lang/tr/runtime/trust-root.php');
        $this->assertNotSame(\App\Support\Admin\AgentTrustHint::TEXT, $localizer->translatePlain(\App\Support\Admin\AgentTrustHint::TEXT, 'tr')['text']);
        // The setup wizard is not translated by the dashboard; its new lines still have Turkish entries for when it is.
        $dictionary = require lang_path('tr/runtime/trust-root.php');
        foreach (['Agent trust root:', 'will be created when you finish', 'its private key cannot be read'] as $phrase) {
            $this->assertArrayHasKey($phrase, $dictionary);
        }
    }
}
