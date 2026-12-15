<?php

namespace Tests\Feature\Web;

use App\Models\AgentRelease;
use App\Models\Backup\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupSettings;
use App\Services\Settings\SettingsService;
use App\Services\Setup\GettingStartedGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Getting started: a setup checklist read from the real state, with skip, the way back, the Overview banner and the production sign-off. */
class GettingStartedTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeSuperAdmin();
        $this->actingAs($this->admin);
    }

    private ?string $heartbeatDir = null;

    protected function tearDown(): void
    {
        // Heartbeats go to a folder of this test only: the real storage/runtime ones would tell parallel tests a scheduler runs.
        if ($this->heartbeatDir !== null) {
            array_map('unlink', glob($this->heartbeatDir.DIRECTORY_SEPARATOR.'*') ?: []);
            @rmdir($this->heartbeatDir);
        }
        parent::tearDown();
    }

    /** Everything a production setup needs, from the real sources the checklist reads. */
    private function completeRequiredSteps(): void
    {
        config(['dms.server_mode' => 'production']);
        $this->admin->forceFill(['mfa_enabled' => true, 'mfa_secret' => 'encrypted-secret'])->save();
        $this->makeSuperAdmin();
        app(BackupSettings::class)->set(['enabled' => true]);
        BackupRun::query()->create(['status' => 'success', 'finished_at' => now()->subHour()]);
        $this->beat();
        app(SettingsService::class)->set('org.name', 'Example University', $this->admin->id);
        AgentRelease::query()->create(['id' => (string) Str::uuid(), 'version' => '1.14.1', 'file_name' => 'agent.zip', 'storage_path' => 'agent.zip',
            'size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'is_active' => true]);
        $this->makeDevice();
        $this->makeGroup();
    }

    private function beat(): void
    {
        $this->heartbeatDir = storage_path('framework/testing/heartbeats-'.Str::random(8));
        @mkdir($this->heartbeatDir, 0777, true);
        config(['dms.runtime_heartbeat_dir' => $this->heartbeatDir]);
        foreach (['scheduler-heartbeat', 'queue-heartbeat'] as $name) {
            file_put_contents($this->heartbeatDir.DIRECTORY_SEPARATOR.$name, (string) time());
        }
    }

    public function test_a_new_install_shows_the_steps_in_order_with_the_real_state_and_the_next_step(): void
    {
        $this->makeDevice(['status' => 'pending']); // waiting to enroll: not an enrolled PC yet
        $this->makeGroup();

        $html = $this->get(route('admin.getting-started'))->assertOk()
            ->assertSee('data-getting-started-status="not_ready"', false)
            ->assertSee('Not ready for production yet')
            ->assertSee('data-next-step="https"', false)
            ->getContent();

        $order = [];
        preg_match_all('/data-step="([a-z_]+)"/', $html, $m);
        $order = $m[1];
        $this->assertSame(GettingStartedGuide::stepKeys(), $order, 'every step, in the order of the setup path');
        $this->assertMatchesRegularExpression('/data-step="groups" data-done="1"/', $html, 'a group exists');
        $this->assertMatchesRegularExpression('/data-step="enroll" data-done="0"/', $html, 'a pending PC is not enrolled');
        $this->assertStringContainsString('id="gs-ready"', $html);
        $this->assertMatchesRegularExpression('/id="gs-ready"[^>]*disabled/', $html, 'production cannot be confirmed yet');
    }

    public function test_a_step_link_opens_its_page_and_every_page_offers_the_way_back(): void
    {
        $this->get(route('admin.getting-started.go', ['step' => 'groups']))->assertRedirect(route('admin.groups'));
        $this->get(route('admin.groups'))->assertOk()
            ->assertSee('data-getting-started-return="groups"', false)
            ->assertSee('Back to Getting started');

        $this->post(route('admin.getting-started.leave'))->assertRedirect();
        $this->get(route('admin.groups'))->assertOk()->assertDontSee('data-getting-started-return', false);

        // Opening the checklist also ends the trip.
        $this->get(route('admin.getting-started.go', ['step' => 'packages']))->assertRedirect(route('admin.packages'));
        $this->get(route('admin.getting-started'))->assertOk()->assertDontSee('data-getting-started-return', false);

        // An unknown step goes back to the checklist.
        $this->get(route('admin.getting-started.go', ['step' => 'nope']))->assertRedirect(route('admin.getting-started'));
    }

    public function test_skipping_moves_on_but_a_skipped_required_step_still_blocks_production(): void
    {
        $this->post(route('admin.getting-started.skip', ['step' => 'https']))->assertRedirect(route('admin.getting-started'));
        $html = $this->get(route('admin.getting-started'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-next-step="https"', $html, 'the next step moves on');
        $this->assertMatchesRegularExpression('/data-step="https" data-done="0" data-skipped="1"/', $html);
        $this->assertStringContainsString('href="#step-https"', $html, 'still listed as needed for production');
        $this->assertDatabaseHas('audit_logs', ['action' => 'setup.step.skipped', 'entity_id' => 'https']);

        $this->post(route('admin.getting-started.unskip', ['step' => 'https']))->assertRedirect();
        $this->get(route('admin.getting-started'))->assertSee('data-next-step="https"', false);

        $this->post('/admin/getting-started/steps/nope/skip')->assertNotFound();
    }

    public function test_only_settings_managers_skip_or_confirm_and_everyone_sees_their_own_checklist(): void
    {
        $viewer = $this->makeUser(['devices.read']);
        $this->actingAs($viewer);
        $this->get(route('admin.getting-started'))->assertOk()
            ->assertDontSee('id="gs-ready"', false)
            ->assertSee('Ask an administrator who can open');
        $this->post(route('admin.getting-started.skip', ['step' => 'https']))->assertForbidden();
        $this->post(route('admin.getting-started.production'), ['ready' => 1])->assertForbidden();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-getting-started-banner', false);
    }

    public function test_production_is_confirmed_only_when_every_required_step_is_done_and_drops_back_when_one_breaks(): void
    {
        $this->post(route('admin.getting-started.production'), ['ready' => 1])->assertSessionHasErrors('ready');
        $this->assertNull(app(GettingStartedGuide::class)->confirmation());

        $this->completeRequiredSteps();
        $this->get(route('admin.getting-started'))->assertOk()
            ->assertSee('data-getting-started-status="complete"', false)
            ->assertDontSee('data-readiness-missing', false);
        $this->get(route('admin.dashboard'))->assertSee('data-getting-started-banner="complete"', false);

        $this->post(route('admin.getting-started.production'), ['ready' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'setup.production_ready.confirmed']);
        $this->get(route('admin.getting-started'))->assertSee('data-getting-started-status="ready"', false)->assertSee('Ready for production');
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-getting-started-banner', false);

        // Backups stop: the confirmation stays on record, but the page and the banner say it is no longer true.
        BackupRun::query()->update(['finished_at' => now()->subDays(5)]);
        $this->get(route('admin.getting-started'))->assertSee('data-getting-started-status="regressed"', false);
        $this->get(route('admin.dashboard'))->assertSee('data-getting-started-banner="regressed"', false);

        $this->post(route('admin.getting-started.production'), ['ready' => 0])->assertSessionHasNoErrors();
        $this->assertNull(app(GettingStartedGuide::class)->confirmation());
        $this->assertDatabaseHas('audit_logs', ['action' => 'setup.production_ready.withdrawn']);
    }

    public function test_the_menu_entry_leaves_the_sidebar_at_100_percent_and_comes_back_when_a_step_breaks(): void
    {
        $menuLink = 'href="'.route('admin.getting-started').'"';
        $this->get(route('admin.devices'))->assertOk()->assertSee($menuLink, false);

        $this->completeRequiredSteps();
        $this->get(route('admin.getting-started'))->assertOk(); // Opening the guide refreshes the cached answer at once.
        $this->get(route('admin.devices'))->assertOk()->assertDontSee($menuLink, false);
        // On the page itself the entry stays, so the menu shows where you are.
        $this->get(route('admin.getting-started'))->assertOk()->assertSee('data-getting-started-status="complete"', false)->assertSee($menuLink, false);

        BackupRun::query()->delete();
        $this->get(route('admin.getting-started'))->assertOk();
        $this->get(route('admin.devices'))->assertOk()->assertSee($menuLink, false);
    }

    public function test_the_overview_banner_can_be_hidden_and_shown_again_and_the_page_stays_in_the_menu(): void
    {
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-getting-started-banner="not_ready"', false)
            ->assertSee('Continue setup')
            ->assertSee('href="'.route('admin.getting-started').'"', false);

        $this->post(route('admin.getting-started.banner'), ['hidden' => 1, 'from' => 'dashboard'])->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('data-getting-started-banner', false)
            ->assertSee('href="'.route('admin.getting-started').'"', false);

        // Hidden for this admin only.
        $other = $this->makeSuperAdmin();
        $this->actingAs($other)->get(route('admin.dashboard'))->assertSee('data-getting-started-banner', false);

        $this->actingAs($this->admin)->post(route('admin.getting-started.banner'), ['hidden' => 0])->assertRedirect(route('admin.getting-started'));
        $this->get(route('admin.dashboard'))->assertSee('data-getting-started-banner', false);
    }

    public function test_server_steps_belong_to_the_operator_for_a_tenant_user_in_multi_tenant_mode(): void
    {
        config(['dms.standalone_mode' => false]);
        $tenant = DB::table('tenants')->insertGetId(['id' => (string) Str::uuid(), 'name' => 'Org A', 'slug' => 'org-a-'.Str::random(4), 'created_at' => now(), 'updated_at' => now()], 'id');
        $tenantId = (string) DB::table('tenants')->value('id');
        $user = $this->makeUser(['settings.manage', 'groups.read'], $tenantId);
        $this->actingAs($user);

        $state = app(GettingStartedGuide::class)->build($user, \App\Support\Navigation\NavContext::forRequest());
        $byKey = collect($state['steps'])->keyBy('key');
        foreach (['https', 'backups', 'background'] as $key) {
            $this->assertTrue($byKey[$key]['managed'], $key.' is the server operator\'s job');
        }
        $this->assertFalse($byKey['groups']['managed']);
        $this->assertNotContains('https', array_column($state['readiness']['missing'], 'key'));
    }

    public function test_every_state_of_the_page_and_the_banner_is_fully_translated_into_turkish(): void
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $missing = [];
        $check = function (string $route, string $state) use ($localizer, &$missing): void {
            $html = (string) $this->withSession(['locale' => 'en'])->get(route($route))->assertOk()->getContent();
            foreach ($localizer->untranslated($html, 'tr', []) as $phrase) {
                $missing[$phrase][] = $state;
            }
        };

        $check('admin.getting-started', 'new');
        $check('admin.dashboard', 'new banner');
        $this->post(route('admin.getting-started.skip', ['step' => 'directory']));
        $this->get(route('admin.getting-started.go', ['step' => 'groups']));
        $check('admin.groups', 'return bar');
        $this->completeRequiredSteps();
        $check('admin.getting-started', 'complete');
        $check('admin.dashboard', 'complete banner');
        $this->post(route('admin.getting-started.production'), ['ready' => 1]);
        $check('admin.getting-started', 'ready');
        BackupRun::query()->update(['finished_at' => now()->subDays(5)]);
        $check('admin.getting-started', 'regressed');
        $this->post(route('admin.getting-started.banner'), ['hidden' => 1]);
        $check('admin.getting-started', 'banner hidden');

        $this->assertSame([], array_map(fn ($states) => implode(', ', array_unique($states)), $missing));
    }
}
