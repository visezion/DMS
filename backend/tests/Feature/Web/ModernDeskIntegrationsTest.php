<?php

namespace Tests\Feature\Web;

use App\Models\ConnectorInstance;
use App\Models\IntegrationOutbox;
use App\Services\Integrations\ConnectorManager;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Settings > Integrations: the patch bay, with the classic page kept underneath. */
class ModernDeskIntegrationsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function smtp(string $name, bool $enabled): ConnectorInstance
    {
        $instance = app(ConnectorManager::class)->create('smtp', $name, [
            'host' => 'mail.example.org', 'port' => 587, 'encryption' => 'starttls', 'username' => 'dms',
            'password' => 'never-show-this-secret-123', 'from_address' => 'dms@example.org', 'recipients' => 'it@example.org',
        ]);
        if ($enabled) {
            $instance->forceFill(['enabled' => true, 'state' => 'enabled'])->save();
        }

        return $instance->refresh();
    }

    public function test_modules_forms_and_links_use_the_same_routes_as_the_classic_page_and_no_secret_leaks(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $on = $this->smtp('Mail <b>relay</b>', true);
        $off = $this->smtp('Spare mail', false);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-integrations', $html);
        $this->assertSame(1, preg_match_all('/data-ib-unit="'.$on->id.'"/', $html));
        $this->assertSame(1, preg_match_all('/data-ib-unit="'.$off->id.'"/', $html));
        $this->assertStringContainsString('method="POST" action="'.route('admin.integrations.test', $on->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.integrations.disable', $on->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.integrations.enable', $off->id).'"', $html);
        $this->assertStringContainsString('href="'.route('admin.integrations.edit', $off->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.integrations.delete', $off->id).'" data-confirm-message="Delete this integration?"', $html);
        // An enabled integration cannot be deleted: no delete form for it, as on the classic page.
        $this->assertStringNotContainsString('action="'.route('admin.integrations.delete', $on->id).'" data-confirm-message', $html);
        $this->assertStringContainsString('href="'.route('admin.integrations.create', 'smtp').'"', $html);
        $this->assertStringContainsString('method="POST" action="'.route('admin.integrations.routing').'"', $html);
        $this->assertStringContainsString('name="routes[', $html);
        $this->assertStringNotContainsString('never-show-this-secret-123', $html);
        $this->assertStringNotContainsString('Mail <b>relay</b>', $html);
        $this->assertStringContainsString('Mail &lt;b&gt;relay&lt;/b&gt;', $html);
        $this->assertStringContainsString('data-integ-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-integ-classic] { display: none !important; }', $html);
    }

    public function test_dead_delivery_has_a_retry_form_and_the_empty_bay_renders(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $empty = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Nothing configured yet.', $empty);
        $this->assertStringContainsString('class="ib-empty', $empty);

        $inst = $this->smtp('Mail', true);
        $id = (string) Str::uuid();
        IntegrationOutbox::query()->create(['id' => $id, 'connector_instance_id' => $inst->id, 'event_type' => 'device.offline', 'event_key' => Str::random(12), 'payload' => [], 'status' => IntegrationOutbox::DEAD, 'attempts' => 5, 'last_error' => 'Connection refused', 'next_attempt_at' => now()]);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('action="'.route('admin.integrations.retry', $id).'"', $html);
    }

    public function test_page_is_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $inst = $this->smtp('Email (SMTP)', true);
        IntegrationOutbox::query()->create(['id' => (string) Str::uuid(), 'connector_instance_id' => $inst->id, 'event_type' => 'device.offline', 'event_key' => Str::random(12), 'payload' => [], 'status' => IntegrationOutbox::PENDING, 'attempts' => 1, 'last_error' => 'Connection refused', 'next_attempt_at' => now()]);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        // The modern heading is "Integrations" (it was "Patch bay"); the hub counts what is configured and what can still be added.
        $this->assertStringContainsString('<h2>Entegrasyonlar</h2>', $tr);
        $this->assertStringContainsString('Eklenebilecek bağlayıcı türleri', $tr);
        $this->assertStringContainsString('DMS merkezi', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.index'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
    }

    public function test_secrets_saved_under_another_server_key_do_not_break_the_pages(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $inst = $this->smtp('Restored mail', true);
        // As after a database restore on a server with another APP_KEY: the stored value cannot be decrypted.
        $other = new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC');
        \Illuminate\Support\Facades\DB::table('connector_instances')->where('id', $inst->id)
            ->update(['secrets' => $other->encryptString(json_encode(['password' => 'other-key-secret-456']))]);

        $this->assertNull(app(ConnectorManager::class)->readSecrets($inst->fresh()));
        $index = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-ib-unit="'.$inst->id.'"', $index);

        $edit = (string) $this->withSession(['locale' => 'en'])->get(route('admin.integrations.edit', $inst->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-secrets-unreadable', $edit);
        $this->assertStringNotContainsString('other-key-secret-456', $edit);
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($edit, 'tr')));

        // Saving the form used to answer 500 (the model's change check decrypted the old value). With the secret entered
        // again it saves, and the new value is readable under the current key.
        $this->withSession(['locale' => 'en'])->post(route('admin.integrations.update', $inst->id), [
            'name' => 'Restored mail',
            'config' => ['host' => 'mail.example.org', 'port' => 587, 'encryption' => 'starttls', 'username' => 'dms', 'password' => 'entered-again-789', 'from_address' => 'dms@example.org', 'recipients' => 'it@example.org'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('entered-again-789', app(ConnectorManager::class)->readSecrets($inst->fresh())['password'] ?? null);
        // A plain save of another column does not touch a value that cannot be read.
        \Illuminate\Support\Facades\DB::table('connector_instances')->where('id', $inst->id)
            ->update(['secrets' => $other->encryptString(json_encode(['password' => 'other-key-secret-456']))]);
        $fresh = $inst->fresh();
        $raw = $fresh->getRawOriginal('secrets');
        $this->assertSame([], $fresh->secrets);
        $fresh->forceFill(['name' => 'Renamed'])->save();
        $this->assertSame($raw, \Illuminate\Support\Facades\DB::table('connector_instances')->where('id', $inst->id)->value('secrets'));
    }
}
