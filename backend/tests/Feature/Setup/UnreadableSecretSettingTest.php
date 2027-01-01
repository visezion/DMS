<?php

namespace Tests\Feature\Setup;

use App\Models\PlatformSetting;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A secret platform setting that can no longer be decrypted (APP_KEY changed, damaged row) used to abort loading, and every
 * setting read after it fell back to its default without any visible error.
 */
class UnreadableSecretSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unreadable_secret_only_loses_that_setting(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('setup.token_hash', 'abc123');
        $settings->set('org.name', 'Example University');
        $settings->set('auth.token_ttl_minutes', 90);
        PlatformSetting::query()->where('key', 'setup.token_hash')->update(['value' => 'not-an-encrypted-payload']);

        $settings->flush();

        $this->assertNull($settings->get('setup.token_hash'));
        $this->assertSame('Example University', $settings->get('org.name'));
        $this->assertSame(90, $settings->get('auth.token_ttl_minutes'));
    }
}
