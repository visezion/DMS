<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Services\GroupPolicy\GpoCapability;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\FakeGpoLdapWriter;
use Tests\Support\FakeSambaDirectoryAdmin;
use Tests\Support\FakeSambaToolRunner;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** F5: Group Policy without a stored Administrator password, unlocked per session. */
class GpoSessionUnlockTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private ConnectorInstance $instance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        FakeSambaDirectoryAdmin::reset();
        $this->app->bind(\App\Services\GroupPolicy\Setup\SambaDirectoryAdmin::class, FakeSambaDirectoryAdmin::class);
        // The admin account is known, its password is not stored.
        $this->instance = $this->sambaConnection(withAdmin: false, extra: ['gpo_admin_user' => 'Administrator']);
        FakeGpoLdapWriter::$adminPassword = 'Administrator-Pass-1';
    }

    private function lab(): string
    {
        return trim(self::LAB_GPO, '{}');
    }

    public function test_without_a_stored_password_changes_are_locked_until_someone_unlocks_with_the_right_password(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->assertSame(GpoCapability::LOCKED, app(GroupPolicyAvailability::class)->management()->reason);
        $this->get(route('admin.gpo.index'))->assertOk()->assertSee('data-gpo-locked', false)->assertSee('data-gpo-unlock', false);
        $this->post(route('admin.gpo.rename', $this->lab()), ['name' => 'Students - Exam'])->assertSessionHasErrors('gpo');
        $this->assertSame([], FakeGpoLdapWriter::$writes);

        $this->post(route('admin.gpo.unlock'), ['admin_password' => 'wrong-password'])->assertSessionHasErrors('gpo');
        $this->assertTrue(AuditLog::query()->where('action', 'gpo.unlock.failed')->exists());
        $this->post(route('admin.gpo.unlock'), ['admin_password' => 'Administrator-Pass-1'])->assertSessionHasNoErrors();
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);
        $this->assertSame('Administrator-Pass-1', app(GroupPolicyAvailability::class)->target()->password());

        $this->get(route('admin.gpo.index'))->assertOk()->assertSee('data-gpo-unlocked', false);
        $this->post(route('admin.gpo.rename', $this->lab()), ['name' => 'Students - Exam'])->assertSessionHasNoErrors();
        $this->assertCount(1, FakeGpoLdapWriter::$writes);

        // Never stored, never in the audit log.
        $this->assertSame('', (string) app(ConnectorManager::class)->context($this->instance->fresh())->secret('gpo_admin_password', ''));
        $this->assertStringNotContainsString('Administrator-Pass-1', AuditLog::query()->get()->toJson());
        $this->assertStringNotContainsString('Administrator-Pass-1', json_encode(session()->all()));

        $this->post(route('admin.gpo.lock'))->assertSessionHasNoErrors();
        $this->assertSame(GpoCapability::LOCKED, app(GroupPolicyAvailability::class)->management()->reason);
    }

    public function test_the_unlock_expires_and_belongs_to_one_person(): void
    {
        $first = $this->makeSuperAdmin();
        $this->actingAs($first)->post(route('admin.gpo.unlock'), ['admin_password' => 'Administrator-Pass-1'])->assertSessionHasNoErrors();
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);

        // Another person in the same session store sees it locked.
        $this->actingAs($this->makeSuperAdmin());
        $this->assertSame(GpoCapability::LOCKED, app(GroupPolicyAvailability::class)->management()->reason);

        $this->actingAs($first);
        $this->travel(16)->minutes();
        $this->assertSame(GpoCapability::LOCKED, app(GroupPolicyAvailability::class)->management()->reason);
    }

    public function test_unlock_needs_gpo_manage_and_a_stored_password_needs_no_unlock(): void
    {
        $this->actingAs($this->makeUser(['gpo.view']))->post(route('admin.gpo.unlock'), ['admin_password' => 'Administrator-Pass-1'])->assertForbidden();
        $this->assertSame(0, FakeGpoLdapWriter::$verifications);

        app(ConnectorManager::class)->update($this->instance->fresh(), 'Samba AD', array_merge((array) $this->instance->fresh()->config, ['gpo_admin_password' => 'stored-pass-1']), null);
        app(GroupPolicyAvailability::class)->refresh();
        $this->actingAs($this->makeSuperAdmin())->post(route('admin.gpo.unlock'), ['admin_password' => 'Administrator-Pass-1'])->assertSessionHasErrors('gpo');
        $this->assertTrue(app(GroupPolicyAvailability::class)->management()->available);
    }

    public function test_setup_can_keep_only_the_user_name_and_an_existing_stored_password_can_be_removed(): void
    {
        app(ConnectorManager::class)->update($this->instance->fresh(), 'Samba AD', array_merge((array) $this->instance->fresh()->config, ['gpo_admin_password' => 'stored-pass-1']), null);
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.setup'))->assertOk()->assertSee('data-gpo-password-mode="stored"', false);
        $this->post(route('admin.gpo.setup.forget'), ['confirm' => 'nope'])->assertSessionHasErrors('confirm');
        $this->post(route('admin.gpo.setup.forget'), ['confirm' => 'FORGET'])->assertSessionHasNoErrors();
        $this->assertSame('', (string) app(ConnectorManager::class)->context($this->instance->fresh())->secret('gpo_admin_password', ''));
        $this->assertSame('Administrator', app(ConnectorManager::class)->context($this->instance->fresh())->config('gpo_admin_user'));
        $this->assertTrue(AuditLog::query()->where('action', 'gpo.admin_password.forgotten')->exists());
        $this->get(route('admin.gpo.setup'))->assertOk()->assertSee('data-gpo-password-mode="per_session"', false);

        // Running the setup with "unlock per session" does not store the password it was given.
        app(ConnectorManager::class)->update($this->instance->fresh(), 'Samba AD', array_merge((array) $this->instance->fresh()->config, ['gpo_admin_password' => 'stored-pass-1']), null);
        FakeSambaDirectoryAdmin::$users = [];
        $this->post(route('admin.gpo.setup.run'), ['admin_user' => 'Administrator', 'admin_password' => 'Setup-Admin-Pass-9', 'gpo' => '1', 'gpo_per_session' => '1'])->assertSessionHas('status');
        $context = app(ConnectorManager::class)->context($this->instance->fresh());
        $this->assertSame('', (string) $context->secret('gpo_admin_password', ''));
        $this->assertSame('Administrator', $context->config('gpo_admin_user'));
    }

    public function test_the_pages_are_fully_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $ignore = ['DMS', 'SYSTEM', 'AD', 'GPO', 'OU'];
        $locked = (string) $this->get(route('admin.gpo.index'))->getContent();
        $this->assertSame([], array_values(array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($locked, 'tr', $ignore), fn ($p) => str_contains($p, 'nlock') || str_contains($p, 'session') || str_contains($p, 'locked') || str_contains($p, 'Administrator password'))));
        $this->post(route('admin.gpo.unlock'), ['admin_password' => 'Administrator-Pass-1']);
        $unlocked = (string) $this->get(route('admin.gpo.index'))->getContent();
        $setup = (string) $this->get(route('admin.gpo.setup'))->getContent();
        foreach ([$unlocked, $setup] as $html) {
            $this->assertSame([], array_values(array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', $ignore), fn ($p) => str_contains($p, 'nlock') || str_contains($p, 'session') || str_contains($p, 'Lock now') || str_contains($p, 'stored'))));
        }
    }
}
