<?php

namespace Tests\Feature;

use App\Models\ControlPlaneSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** GET /metrics: Prometheus text, off without a token, bearer token required, no names or secrets. */
class MetricsEndpointTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_off_without_a_token_and_refused_with_a_wrong_one(): void
    {
        config(['dms.metrics.token' => '']);
        $this->get('/metrics')->assertNotFound();
        config(['dms.metrics.token' => 'scrape-token-1234567890']);
        $this->get('/metrics')->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer wrong')->get('/metrics')->assertUnauthorized();
    }

    public function test_counts_and_timestamps_in_prometheus_format_without_names(): void
    {
        config(['dms.metrics.token' => 'scrape-token-1234567890']);
        $this->makeDevice(['hostname' => 'SECRET-HOST-NAME', 'last_seen_at' => now()]);
        $this->makeDevice(['hostname' => 'OTHER-PC', 'last_seen_at' => now()->subDays(10)]);
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'identity.lifecycle.last'], ['value' => ['value' => [
            'finished_at' => '2026-12-06T10:00:00+00:00', 'aborted' => null, 'placement_aborted' => 'too many',
        ]]]);

        $response = $this->withHeader('Authorization', 'Bearer scrape-token-1234567890')->get('/metrics')->assertOk();
        $this->assertStringStartsWith('text/plain; version=0.0.4', (string) $response->headers->get('Content-Type'));
        $body = (string) $response->getContent();
        $this->assertStringContainsString("# TYPE dms_devices gauge\n", $body);
        $this->assertStringContainsString('dms_devices{state="total"} 2', $body);
        $this->assertStringContainsString('dms_devices{state="unseen_7d"} 1', $body);
        $this->assertStringContainsString('dms_identity_lifecycle_last_finished_timestamp_seconds 1796551200', $body);
        $this->assertStringContainsString('dms_identity_lifecycle_aborted 0', $body);
        $this->assertStringContainsString('dms_identity_lifecycle_placement_aborted 1', $body);
        $this->assertStringContainsString('dms_metrics_errors 0', $body);
        $this->assertStringNotContainsString('SECRET-HOST-NAME', $body);
        // Every sample line is "name{labels} number".
        foreach (explode("\n", trim($body)) as $line) {
            if (! str_starts_with($line, '#')) {
                $this->assertMatchesRegularExpression('/^[a-z_]+(\{[a-z_]+="[^"]*"(,[a-z_]+="[^"]*")*\})? -?\d+(\.\d+)?$/', $line);
            }
        }
    }
}
