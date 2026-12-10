<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Services\Security\HardeningControls;
use App\Services\Settings\SettingsService;
use App\Support\ServerMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The server mode chosen in the Ubuntu server menu (DMS_SERVER_MODE): testing = plain HTTP only, production = HTTPS only.
 * It wins over the address and cookie settings stored from the dashboard.
 */
class ServerModeTest extends TestCase
{
    use RefreshDatabase;

    /** Runs the provider's runtime settings step, as at the start of every request. */
    private function applyRuntimeSettings(): void
    {
        $method = new \ReflectionMethod(AppServiceProvider::class, 'applyRuntimeSettings');
        $method->invoke(new AppServiceProvider($this->app));
    }

    public function test_no_mode_changes_nothing(): void
    {
        config(['dms.server_mode' => '', 'app.url' => 'http://dms.test', 'session.secure' => false]);

        $this->applyRuntimeSettings();

        $this->assertSame('', ServerMode::current());
        $this->assertSame('http://dms.test', config('app.url'));
        $this->assertFalse((bool) config('session.secure'));
    }

    public function test_an_unknown_mode_counts_as_none(): void
    {
        config(['dms.server_mode' => 'staging']);

        $this->assertSame('', ServerMode::current());
    }

    public function test_production_forces_https_and_secure_cookies(): void
    {
        config(['dms.server_mode' => 'Production', 'app.url' => 'http://dms.test', 'session.secure' => false]);

        $this->applyRuntimeSettings();

        $this->assertTrue(ServerMode::isProduction());
        $this->assertSame('https://dms.test', config('app.url'));
        $this->assertTrue((bool) config('session.secure'));
        $this->assertStringStartsWith('https://', URL::to('/admin'));
    }

    public function test_production_wins_over_an_http_address_saved_in_the_dashboard(): void
    {
        config(['dms.server_mode' => 'production', 'app.url' => 'https://dms.test:8443']);
        app(SettingsService::class)->set('app.url', 'http://dms.test', null);
        app(SettingsService::class)->set('session.secure_cookie', false, null);

        $this->applyRuntimeSettings();

        // The .env address (written by dmsctl with the HTTPS port) names the same host: it is used.
        $this->assertSame('https://dms.test:8443', config('app.url'));
        $this->assertTrue((bool) config('session.secure'));
    }

    public function test_testing_turns_off_secure_cookies_saved_in_the_dashboard(): void
    {
        // Secure cookies are never sent over plain HTTP: sign-in would fail on a testing server.
        config(['dms.server_mode' => 'testing', 'app.url' => 'http://dms.test:8080', 'session.secure' => true]);
        app(SettingsService::class)->set('app.url', 'https://dms.test', null);
        app(SettingsService::class)->set('session.secure_cookie', true, null);

        $this->applyRuntimeSettings();

        $this->assertTrue(ServerMode::isTesting());
        $this->assertSame('http://dms.test:8080', config('app.url'));
        $this->assertFalse((bool) config('session.secure'));
    }

    public function test_testing_switches_the_scheme_of_a_dashboard_address_with_another_host(): void
    {
        config(['dms.server_mode' => 'testing', 'app.url' => 'http://10.0.0.5']);
        app(SettingsService::class)->set('app.url', 'https://dms.example.org:443', null);

        $this->applyRuntimeSettings();

        $this->assertSame('http://dms.example.org', config('app.url'));
    }

    public function test_the_address_keeps_its_path_and_ip_v6_hosts_stay_valid(): void
    {
        $this->assertSame('https://dms.test/dms', ServerMode::withScheme('http://dms.test:8080/dms', 'https'));
        $this->assertSame('http://[2001:db8::1]', ServerMode::withScheme('https://[2001:db8::1]:8443', 'http'));
        $this->assertSame('not a url', ServerMode::withScheme('not a url', 'https'));
    }

    public function test_security_hardening_shows_the_mode(): void
    {
        $find = fn (): array => collect(app(HardeningControls::class)->controls())
            ->firstWhere('title', 'Run the server in production mode');

        config(['dms.server_mode' => 'testing']);
        $this->assertSame('warning', $find()['status']);
        $this->assertStringContainsString('Testing mode: plain HTTP only', $find()['description']);

        config(['dms.server_mode' => 'production']);
        $this->assertSame('good', $find()['status']);

        config(['dms.server_mode' => '']);
        $this->assertSame('warning', $find()['status']);
        $this->assertStringContainsString('No server mode chosen', $find()['description']);
    }
}
