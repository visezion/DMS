<?php

namespace Tests\Unit\Protection;

use App\Services\Protection\ProtectionReportNormalizer;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionReportNormalizerTest extends TestCase
{
    use CreatesProtectionFixtures;

    private function normalize(mixed $raw): array
    {
        return (new ProtectionReportNormalizer())->normalize($raw);
    }

    public function test_a_complete_report_is_usable_and_keeps_known_fields(): void
    {
        $result = $this->normalize($this->protectionReport());

        $this->assertTrue($result['usable']);
        $this->assertSame([], $result['problems']);
        $this->assertSame('protected', $result['fields']['effective_state']);
        $this->assertFalse($result['fields']['restart_required']);
        $this->assertSame('0.1.0', $result['fields']['engine']['version']);
        $this->assertSame('C:', $result['fields']['volumes'][0]['volume']);
        $this->assertSame(255000000000, $result['fields']['volumes'][0]['size_bytes']);
        $this->assertSame('normal', $result['fields']['overlay']['status']);
        $this->assertSame(42, $result['fields']['state_revision']);
    }

    public function test_unknown_top_level_and_nested_keys_are_ignored_not_rejected(): void
    {
        $report = $this->protectionReport([
            'future_field' => ['anything' => true],
            'engine' => [
                'installed' => true, 'reachable' => true, 'version' => '9.9.9', 'api_version' => 1,
                'install_id' => 'x', 'operating_mode' => 'managed', 'brand_new_key' => 'value',
            ],
        ]);

        $result = $this->normalize($report);

        $this->assertTrue($result['usable']);
        $this->assertArrayNotHasKey('future_field', $result['fields']);
        $this->assertSame('9.9.9', $result['fields']['engine']['version']);
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function unusableReports(): array
    {
        return [
            'string instead of object' => ['not a report'],
            'integer' => [5],
            'list instead of object' => [[1, 2, 3]],
            'empty object' => [[]],
            'only unknown keys' => [['hello' => 'world']],
            'unsupported schema' => [['schema' => 'dms.protection-report.v2', 'effective_state' => 'protected']],
            'effective_state wrong type' => [['effective_state' => ['protected']]],
            'restart_required wrong type' => [['effective_state' => 'protected', 'restart_required' => 'yes']],
            'engine wrong type' => [['effective_state' => 'protected', 'engine' => 'installed']],
            'providers not a list' => [['providers' => ['uwf' => true]]],
            'volumes not a list' => [['volumes' => ['C:' => true]]],
            'overlay wrong type' => [['effective_state' => 'protected', 'overlay' => 'normal']],
            'maintenance wrong type' => [['effective_state' => 'protected', 'maintenance' => 'running']],
            'errors not a list' => [['errors' => 'boom']],
            'requested_mode wrong type' => [['requested_mode' => 12]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableReports')]
    public function test_malformed_core_structure_makes_the_report_unusable(mixed $raw): void
    {
        $result = $this->normalize($raw);

        $this->assertFalse($result['usable']);
        $this->assertNotEmpty($result['problems']);
        $this->assertSame([], $result['fields'], 'no state may be taken from an unusable report');
        $this->assertTrue(collect($result['problems'])->contains(fn (array $p) => $p['fatal']));
    }

    public function test_oversized_reports_are_rejected(): void
    {
        $report = $this->protectionReport();
        $report['events'] = [];
        $report['compatibility']['os_caption'] = str_repeat('A', ProtectionReportNormalizer::MAX_JSON_BYTES + 10);

        $result = $this->normalize($report);

        $this->assertFalse($result['usable']);
        $this->assertSame('too_large', $result['problems'][0]['code']);
    }

    public function test_a_partial_report_only_returns_the_keys_that_were_present(): void
    {
        $result = $this->normalize(['effective_state' => 'unprotected', 'restart_required' => true]);

        $this->assertTrue($result['usable']);
        $this->assertSame(['effective_state' => 'unprotected', 'restart_required' => true], $result['fields']);
    }

    public function test_an_explicit_null_clears_nullable_structures(): void
    {
        $result = $this->normalize($this->protectionReport(['pending' => null, 'maintenance' => null, 'overlay' => null]));

        $this->assertTrue($result['usable']);
        $this->assertArrayHasKey('pending', $result['fields']);
        $this->assertNull($result['fields']['pending']);
        $this->assertNull($result['fields']['maintenance']);
        $this->assertNull($result['fields']['overlay']);
    }

    public function test_unknown_effective_state_values_degrade_to_unknown_without_rejecting(): void
    {
        $result = $this->normalize(['effective_state' => 'degraded']);

        $this->assertTrue($result['usable']);
        $this->assertSame('unknown', $result['fields']['effective_state']);
        $this->assertSame('unknown_value', $result['problems'][0]['code']);
        $this->assertFalse($result['problems'][0]['fatal']);
    }

    public function test_invalid_list_entries_are_dropped_and_reported_as_non_fatal(): void
    {
        $result = $this->normalize($this->protectionReport([
            'volumes' => [['volume' => 'C:', 'protected_current' => true], 'garbage', ['no_volume_key' => 1]],
        ]));

        $this->assertTrue($result['usable']);
        $this->assertCount(1, $result['fields']['volumes']);
        $this->assertCount(2, $result['problems']);
    }

    public function test_critical_errors_are_normalised_and_severity_is_constrained(): void
    {
        $result = $this->normalize($this->protectionReport([
            'errors' => [
                ['code' => 'overlay_exhausted', 'message' => 'full', 'severity' => 'critical'],
                ['code' => 'provider_unavailable', 'message' => 'x', 'severity' => 'catastrophic'],
            ],
        ]));

        $this->assertSame('critical', $result['fields']['errors'][0]['severity']);
        $this->assertSame('warning', $result['fields']['errors'][1]['severity']);
    }

    public function test_recovery_key_is_validated_and_never_echoed_into_problems(): void
    {
        $good = base64_encode(random_bytes(32));
        $ok = $this->normalize($this->protectionReport(['recovery_key' => ['key_id' => 'key-1', 'secret_b64' => $good]]));
        $this->assertSame(['key_id' => 'key-1', 'secret_b64' => $good], $ok['recovery_key']);

        $badSecrets = [
            'not-base64!!!',
            base64_encode(random_bytes(16)),
            base64_encode(random_bytes(33)),
        ];
        foreach ($badSecrets as $secret) {
            $bad = $this->normalize($this->protectionReport(['recovery_key' => ['key_id' => 'key-2', 'secret_b64' => $secret]]));
            $this->assertNull($bad['recovery_key']);
            $this->assertTrue($bad['usable'], 'a bad recovery key must not invalidate the rest of the report');
            $this->assertStringNotContainsString($secret, json_encode($bad['problems']));
        }
    }

    public function test_events_require_a_uuid_id_and_are_capped_at_100(): void
    {
        $events = [];
        for ($i = 0; $i < 130; $i++) {
            $events[] = ['id' => (string) Str::uuid(), 'type' => 'overlay_warning', 'severity' => 'warning', 'occurred_at' => '2026-11-27T09:00:00Z', 'details' => ['n' => $i]];
        }
        $events[] = ['id' => 'not-a-uuid', 'type' => 'x'];

        $result = $this->normalize($this->protectionReport(['events' => $events]));

        $this->assertCount(ProtectionReportNormalizer::MAX_EVENTS, $result['events']);
        $this->assertContains('too_many', array_column($result['problems'], 'code'));

        $mixed = $this->normalize($this->protectionReport(['events' => [
            ['id' => 'not-a-uuid', 'type' => 'x'],
            ['id' => (string) Str::uuid(), 'type' => ''],
            ['id' => (string) Str::uuid(), 'type' => 'ok', 'severity' => 'weird'],
        ]]));
        $this->assertCount(1, $mixed['events']);
        $this->assertSame('info', $mixed['events'][0]['severity']);
    }

    public function test_secret_looking_keys_in_free_form_details_are_redacted(): void
    {
        $result = $this->normalize($this->protectionReport([
            'providers' => [['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => ['password' => 'hunter2', 'nested' => ['api_token' => 'abc', 'fine' => 'yes']]]],
            'events' => [['id' => (string) Str::uuid(), 'type' => 'x', 'details' => ['secret_b64' => 'AAAA', 'ok' => 1]]],
        ]));

        $this->assertSame('[redacted]', $result['fields']['providers'][0]['details']['password']);
        $this->assertSame('[redacted]', $result['fields']['providers'][0]['details']['nested']['api_token']);
        $this->assertSame('yes', $result['fields']['providers'][0]['details']['nested']['fine']);
        $this->assertSame('[redacted]', $result['events'][0]['details']['secret_b64']);
        $this->assertSame(1, $result['events'][0]['details']['ok']);
    }

    public function test_problem_signature_is_stable_for_the_same_problems(): void
    {
        $a = $this->normalize(['effective_state' => ['x']]);
        $b = $this->normalize(['effective_state' => ['y']]);
        $c = $this->normalize(['engine' => 'x']);

        $this->assertSame($a['signature'], $b['signature']);
        $this->assertNotSame($a['signature'], $c['signature']);
    }
}
