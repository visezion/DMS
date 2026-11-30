<?php

namespace Tests\Feature\Protection;

use App\Domain\Assistant\AssistantService;
use App\Domain\Assistant\OpenAiChatClient;
use App\Domain\Common\DeviceTelemetryDataBuilder;
use App\Domain\Risk\RiskScoringService;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * Phase 5 native kernel driver: reports are stored with their driver fields, the API exposes them, the display status
 * stays strict and the risk/assistant layers treat a failed volume or an exhausted overlay as a problem.
 */
class NativeDriverIngestionAndApiTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /**
     * @param  array<string,mixed>  $overrides
     * @param  list<array<string,mixed>>|null  $volumes
     * @return array<string,mixed>
     */
    private function nativeReport(array $overrides = [], ?array $volumes = null, array $details = []): array
    {
        return $this->protectionReport(array_merge([
            'active_provider' => 'native',
            'providers' => [
                ['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []],
                ['id' => 'native', 'available' => true, 'reason' => 'ok', 'details' => array_merge([
                    'implemented' => true, 'driver_service_present' => true, 'driver_package_bundled' => true, 'driver_version' => '0.2.0-phase5',
                    'protocol_version' => 2, 'capabilities' => ['ram_overlay'], 'attached_volumes' => 1, 'attach_failures' => 0,
                    'control_device' => 'open', 'test_signing' => true, 'system_volume_supported' => false, 'overlay_types' => ['ram'],
                ], $details)],
            ],
            'volumes' => $volumes ?? [[
                'volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'filesystem' => 'NTFS', 'size_bytes' => 1000000, 'free_bytes' => 500000,
                'instance_id' => 'inst-1', 'driver_state' => 'protected', 'overlay_max_mb' => 512, 'overlay_used_mb' => 12.5, 'overlay_status' => 'normal',
                'writes_redirected' => 120, 'writes_failed' => 0, 'reads_served' => 4500, 'last_error' => null,
            ]],
            'overlay' => ['type' => 'ram', 'max_size_mb' => 512, 'used_mb' => 12.5, 'status' => 'normal'],
            'state_revision' => 1,
        ], $overrides));
    }

    private function stateOf(string $deviceId): DeviceProtectionState
    {
        return DeviceProtectionState::query()->where('device_id', $deviceId)->firstOrFail();
    }

    public function test_a_native_report_keeps_the_driver_fields_in_the_stored_volumes_and_providers(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->nativeReport())->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('native', $state->active_provider);
        $this->assertSame('protected', $state->display_status);
        $this->assertSame('protected', $state->volumes[0]['driver_state']);
        $this->assertSame(120, $state->volumes[0]['writes_redirected']);
        $this->assertSame('ram', $state->overlay['type']);
        $this->assertSame(512.0, (float) $state->overlay_max_mb);
        $native = collect($state->providers)->firstWhere('id', 'native');
        $this->assertSame('0.2.0-phase5', $native['details']['driver_version']);
        $this->assertSame(2, $native['details']['protocol_version']);
    }

    public function test_a_driver_that_says_protected_cannot_make_the_device_look_protected(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'unprotected']))->assertOk();
        $this->assertSame('unprotected', $this->stateOf($device->id)->display_status);

        // A failed volume next to an engine that still says protected does not rewrite the status either: the engine decides.
        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'protected', 'state_revision' => 2], [
            ['volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'driver_state' => 'protection_failed', 'last_error' => '0xC000009A'],
        ]))->assertOk();
        $state = $this->stateOf($device->id);
        $this->assertSame('protected', $state->display_status);
        $this->assertSame('0xC000009A', $state->volumes[0]['last_error']);
    }

    public function test_a_newly_failed_volume_records_one_critical_server_event(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->nativeReport())->assertOk();

        $failed = [['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed', 'last_error' => '0xC000009A']];
        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'unprotected', 'state_revision' => 2], $failed))->assertOk();
        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'unprotected', 'state_revision' => 3], $failed))->assertOk();

        $events = ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'driver_volume_failed')->get();
        $this->assertCount(1, $events);
        $this->assertSame('critical', $events->first()->severity);
        $this->assertSame(['D:'], $events->first()->details['volumes']);
    }

    public function test_the_api_exposes_the_native_driver_summary_per_device_and_in_the_list(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()]);
        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'unprotected', 'state_revision' => 2], [
            ['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed', 'overlay_status' => 'critical', 'overlay_used_mb' => 500, 'overlay_max_mb' => 512, 'writes_failed' => 3, 'last_error' => '0xC000009A'],
        ], ['test_signing' => false]))->assertOk();
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $detail = $this->getJson("/api/v1/protection/devices/{$device->id}", $headers)->assertOk()->json('protection.native_driver');
        $this->assertTrue($detail['active']);
        $this->assertSame('0.2.0-phase5', $detail['driver_version']);
        $this->assertSame(2, $detail['protocol_version']);
        $this->assertSame(['D:'], $detail['failed_volumes']);
        $this->assertSame('critical', $detail['worst_overlay_status']);
        $this->assertSame('protection_failed', $detail['volumes'][0]['driver_state']);
        $this->assertSame(97.7, $detail['volumes'][0]['overlay_used_percent']);
        $codes = array_column($detail['warnings'], 'code');
        $this->assertContains('protection_failed', $codes);
        $this->assertContains('test_signing_off', $codes);

        $row = $this->getJson('/api/v1/protection/devices?provider=native', $headers)->assertOk()->json('data.0');
        $this->assertSame('native', $row['active_provider']);
        $this->assertSame('0.2.0-phase5', $row['native_driver']['driver_version']);
        $this->assertSame(['D:'], $row['native_driver']['failed_volumes']);
    }

    public function test_a_uwf_device_has_no_native_driver_block_in_the_list(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()]);
        $this->postCheckin($device, $this->protectionReport())->assertOk();
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $row = $this->getJson('/api/v1/protection/devices', $headers)->assertOk()->json('data.0');
        $this->assertNull($row['native_driver'], 'the default fixture lists a native provider that is unavailable, but UWF is active');
    }

    public function test_volume_rows_carry_the_driver_fields_and_filter_by_driver_state(): void
    {
        $device = $this->makeDevice(['last_seen_at' => now()]);
        $this->postCheckin($device, $this->nativeReport(['state_revision' => 1], [
            ['volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'driver_state' => 'protected', 'overlay_status' => 'normal', 'writes_redirected' => 5],
            ['volume' => 'E:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed', 'overlay_status' => 'unknown'],
        ]))->assertOk();
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $all = $this->getJson('/api/v1/protection/volumes', $headers)->assertOk();
        $this->assertSame(2, $all->json('meta.total'));
        $failed = $this->getJson('/api/v1/protection/volumes?driver_state=protection_failed', $headers)->assertOk();
        $this->assertSame(1, $failed->json('meta.total'));
        $this->assertSame('E:', $failed->json('data.0.volume'));
        $this->assertSame('protection_failed', $failed->json('data.0.driver_state'));
        $this->getJson('/api/v1/protection/volumes?driver_state=bogus', $headers)->assertStatus(422);
    }

    public function test_overview_and_report_summary_count_native_and_uwf_devices_and_driver_versions(): void
    {
        $native = $this->makeDevice(['hostname' => 'PC-NATIVE', 'last_seen_at' => now()]);
        $broken = $this->makeDevice(['hostname' => 'PC-BROKEN', 'last_seen_at' => now()]);
        $uwf = $this->makeDevice(['hostname' => 'PC-UWF', 'last_seen_at' => now()]);
        $this->postCheckin($native, $this->nativeReport())->assertOk();
        $this->postCheckin($broken, $this->nativeReport(['effective_state' => 'unprotected'], [
            ['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed'],
        ], ['driver_version' => '0.1.0-phase4', 'test_signing' => false]))->assertOk();
        $this->postCheckin($uwf, $this->protectionReport())->assertOk();
        $headers = $this->bearer($this->makeUser(['protection.view']));

        $fleet = $this->getJson('/api/v1/protection/overview', $headers)->assertOk()->json('native_driver');
        $this->assertSame(2, $fleet['native_devices']);
        $this->assertSame(1, $fleet['native_protected']);
        $this->assertSame(1, $fleet['uwf_devices']);
        $this->assertSame(1, $fleet['uwf_protected']);
        $this->assertSame(1, $fleet['failed_devices']);
        $this->assertSame(1, $fleet['test_signing_off_devices']);
        $this->assertSame([['version' => '0.2.0-phase5', 'count' => 1], ['version' => '0.1.0-phase4', 'count' => 1]], $fleet['driver_versions']);

        $this->assertSame($fleet, $this->getJson('/api/v1/protection/reports/summary', $headers)->assertOk()->json('native_driver'));
        $this->assertSame(2, $this->getJson('/api/v1/protection/overview', $headers)->json('metrics.native_devices'));
    }

    // ------------------------------------------------------------------------------------------------
    // Risk and assistant
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,float>
     */
    private function riskFactors(string $deviceId): array
    {
        $device = \App\Models\Device::query()->findOrFail($deviceId);
        $metrics = app(DeviceTelemetryDataBuilder::class)->build($device)['metrics'];

        return array_filter(app(RiskScoringService::class)->score($metrics)['factor_breakdown'], fn ($key) => str_starts_with((string) $key, 'protection_'), ARRAY_FILTER_USE_KEY);
    }

    public function test_a_failed_native_volume_and_an_exhausted_volume_overlay_are_risk_signals(): void
    {
        $healthy = $this->makeDevice(['hostname' => 'PC-HEALTHY', 'last_seen_at' => now()]);
        $this->postCheckin($healthy, $this->nativeReport())->assertOk();
        $this->assertSame([], $this->riskFactors($healthy->id));

        $failed = $this->makeDevice(['hostname' => 'PC-FAILED', 'last_seen_at' => now()]);
        $this->postCheckin($failed, $this->nativeReport([], [
            ['volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'driver_state' => 'protection_failed', 'overlay_status' => 'normal'],
        ]))->assertOk();
        $this->assertSame(['protection_volume_failed' => 14.0], $this->riskFactors($failed->id));

        $full = $this->makeDevice(['hostname' => 'PC-FULL', 'last_seen_at' => now()]);
        $this->postCheckin($full, $this->nativeReport([], [
            ['volume' => 'D:', 'protected_current' => true, 'protected_next' => true, 'driver_state' => 'protected', 'overlay_status' => 'exhausted', 'overlay_used_mb' => 64, 'overlay_max_mb' => 64],
        ]))->assertOk();
        $this->assertSame(['protection_overlay_exhausted' => 16.0], $this->riskFactors($full->id));
    }

    /**
     * @return array<string,mixed>
     */
    private function modelAnswer(): array
    {
        return [
            'reasoning_summary' => 'PC-FAILED has 1 protection question to review.',
            'known_facts' => [['statement' => 'The requested mode is frozen.', 'citations' => ['protection:device']]],
            'inferences' => [], 'confidence_score' => 0.8, 'risk_level' => 'medium', 'recommended_actions' => [],
            'why_this_action' => 'Review the device.', 'rollback_possible' => false, 'approval_required' => false,
            'requires_human_review' => true, 'context_gaps' => [], 'citations' => ['device:pc-failed'],
        ];
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $messages
     * @return array<string,mixed>
     */
    private function sentContext(array $messages): array
    {
        $prefix = 'Authoritative context JSON: ';
        foreach ($messages as $message) {
            if (str_starts_with((string) $message['content'], $prefix)) {
                return json_decode(substr((string) $message['content'], strlen($prefix)), true, 512, JSON_THROW_ON_ERROR);
            }
        }

        $this->fail('The model was not sent a context message.');
    }

    public function test_the_assistant_context_carries_native_facts_and_the_rules_still_forbid_claiming_protection(): void
    {
        Http::preventStrayRequests();
        $device = $this->makeDevice(['hostname' => 'PC-FAILED', 'last_seen_at' => now()]);
        $this->postCheckin($device, $this->nativeReport(['effective_state' => 'unprotected'], [
            ['volume' => 'D:', 'protected_current' => false, 'protected_next' => true, 'driver_state' => 'protection_failed'],
        ], ['test_signing' => false]))->assertOk();

        $captured = null;
        $this->mock(OpenAiChatClient::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('generateJson')->andReturnUsing(function (array $messages) use (&$captured): array {
                $captured = $messages;

                return ['payload' => $this->modelAnswer(), 'token_usage' => ['total_tokens' => 1], 'model' => 'mock-model'];
            });
        });
        app(AssistantService::class)->ask(['question' => 'Why is PC-FAILED not protected?', 'device_id' => $device->id, 'mode' => 'explain']);

        $context = $this->sentContext($captured);
        $native = $context['protection']['device']['native_driver'];
        $this->assertTrue($native['active']);
        $this->assertSame(['D:'], $native['failed_volumes']);
        $this->assertContains('protection_failed', $native['warnings']);
        $this->assertContains('test_signing_off', $native['warnings']);
        $this->assertSame('unprotected', $context['protection']['device']['display_status']);
        $this->assertArrayHasKey('native_devices', $context['protection']['fleet']);

        $system = implode("\n", array_column(array_filter($captured, fn ($m) => $m['role'] === 'system'), 'content'));
        $this->assertStringContainsString('native_driver', $system);
        $this->assertStringContainsString('never proof of protection', $system);
    }
}
