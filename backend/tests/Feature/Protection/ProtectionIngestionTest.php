<?php

namespace Tests\Feature\Protection;

use App\Models\AuditLog;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionEvent;
use App\Services\Protection\ProtectionIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ProtectionIngestionTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function stateOf(string $deviceId): ?DeviceProtectionState
    {
        return DeviceProtectionState::query()->where('device_id', $deviceId)->first();
    }

    /**
     * @return list<string>
     */
    private function eventTypes(string $deviceId): array
    {
        return ProtectionEvent::query()->where('device_id', $deviceId)->orderBy('created_at')->pluck('type')->all();
    }

    public function test_checkin_without_protection_is_unchanged_for_older_agents(): void
    {
        $device = $this->makeDevice();

        $response = $this->postCheckin($device);

        $response->assertOk();
        $response->assertJsonStructure(['server_time', 'commands', 'bootstrap']);
        $response->assertJsonMissingPath('protection_ack');
        $this->assertNull($this->stateOf($device->id));
        $this->assertSame(0, ProtectionEvent::query()->count());
    }

    public function test_heartbeat_without_protection_is_unchanged_for_older_agents(): void
    {
        $device = $this->makeDevice();

        $response = $this->postHeartbeat($device);

        $response->assertOk()->assertJsonPath('ok', true);
        $response->assertJsonMissingPath('protection_ack');
        $this->assertNull($this->stateOf($device->id));
    }

    public function test_the_jobs_kill_switch_pauses_commands_but_not_protection_reporting(): void
    {
        \App\Models\ControlPlaneSetting::query()->updateOrCreate(['key' => 'jobs.kill_switch'], ['value' => ['value' => true]]);
        $device = $this->makeDevice();

        $response = $this->postCheckin($device, $this->protectionReport([
            'recovery_key' => ['key_id' => 'key-kill', 'secret_b64' => base64_encode(str_repeat('k', 32))],
        ]));

        $response->assertOk();
        $response->assertJsonPath('control.jobs_paused', true);
        $response->assertJsonPath('commands', []);
        $response->assertJsonPath('protection_ack.recovery_key_id', 'key-kill');
        $state = $this->stateOf($device->id);
        $this->assertNotNull($state, 'the report is still stored while jobs are paused');
        $this->assertSame('protected', $state->display_status);
        $this->assertTrue($state->hasRecoveryKey());
    }

    public function test_valid_report_in_checkin_creates_state_events_and_ack(): void
    {
        $device = $this->makeDevice();

        $response = $this->postCheckin($device, $this->protectionReport());

        $response->assertOk();
        $response->assertJsonStructure(['server_time', 'commands', 'bootstrap', 'protection_ack' => ['recovery_key_id', 'event_ids']]);
        $response->assertJsonPath('protection_ack.recovery_key_id', null);
        $response->assertJsonPath('protection_ack.event_ids', []);

        $state = $this->stateOf($device->id);
        $this->assertNotNull($state);
        $this->assertSame('protected', $state->effective_state);
        $this->assertSame('protected', $state->display_status);
        $this->assertSame('frozen', $state->requested_mode);
        $this->assertSame('uwf', $state->active_provider);
        $this->assertSame('0.1.0', $state->engine_version);
        $this->assertTrue($state->engine_installed);
        $this->assertTrue($state->engine_reachable);
        $this->assertTrue($state->protection_capable);
        $this->assertSame('normal', $state->overlay_status);
        $this->assertSame(312.5, $state->overlay_used_mb);
        $this->assertSame(42, $state->state_revision);
        $this->assertSame('checkin', $state->last_report_channel);
        $this->assertNotNull($state->reported_at);
        $this->assertSame('C:', $state->volumes[0]['volume']);
        $this->assertSame($device->tenant_id, $state->tenant_id);
        $this->assertSame(['first_report'], $this->eventTypes($device->id));
    }

    public function test_valid_report_in_heartbeat_creates_state_and_ack(): void
    {
        $device = $this->makeDevice();

        $response = $this->postHeartbeat($device, $this->protectionReport(['effective_state' => 'unprotected', 'requested_mode' => 'thawed']));

        $response->assertOk()->assertJsonPath('ok', true);
        $response->assertJsonPath('protection_ack.event_ids', []);
        $state = $this->stateOf($device->id);
        $this->assertSame('unprotected', $state->display_status);
        $this->assertSame('heartbeat', $state->last_report_channel);
    }

    public function test_malformed_reports_never_fail_the_checkin_and_keep_the_last_good_state(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport())->assertOk();
        $good = $this->stateOf($device->id)->only(['effective_state', 'display_status', 'engine_version', 'state_revision']);

        $malformed = [
            'a string' => 'this is not a report',
            'an integer' => 1234,
            'a boolean' => true,
            'a list' => [1, 2, 3],
            'unsupported schema' => ['schema' => 'dms.protection-report.v9', 'effective_state' => 'unprotected'],
            'wrong typed state' => ['effective_state' => ['unprotected'], 'restart_required' => 'maybe'],
            'engine as string' => ['engine' => 'oops', 'effective_state' => 'unprotected'],
        ];

        foreach ($malformed as $label => $payload) {
            Cache::flush(); // defeat event throttling so each variant records its own event
            $response = $this->postCheckin($device, $payload);
            $response->assertOk();
            $response->assertJsonStructure(['commands', 'protection_ack' => ['recovery_key_id', 'event_ids']]);

            $this->assertSame(
                $good,
                $this->stateOf($device->id)->only(['effective_state', 'display_status', 'engine_version', 'state_revision']),
                "state must be untouched after: $label"
            );
        }

        $invalid = ProtectionEvent::query()->where('device_id', $device->id)->where('type', 'protection_report_invalid')->get();
        $this->assertGreaterThanOrEqual(5, $invalid->count());
        $this->assertSame('server', $invalid->first()->source);
        $this->assertTrue((bool) $invalid->first()->details['fatal']);
        $this->assertNotEmpty($invalid->first()->details['problems']);
    }

    public function test_malformed_reports_are_throttled_so_a_broken_agent_cannot_flood_events(): void
    {
        $device = $this->makeDevice();
        Cache::flush();

        for ($i = 0; $i < 6; $i++) {
            $this->postCheckin($device, 'garbage')->assertOk();
        }

        $this->assertSame(1, ProtectionEvent::query()->where('type', 'protection_report_invalid')->count());
    }

    public function test_a_malformed_first_report_leaves_no_state_and_devices_stay_unknown(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, ['effective_state' => 12])->assertOk();

        $this->assertNull($this->stateOf($device->id));
        $this->assertSame(['protection_report_invalid'], $this->eventTypes($device->id));
    }

    public function test_report_accepted_with_sanitised_fields_records_a_non_fatal_invalid_event(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->protectionReport([
            'volumes' => [['volume' => 'C:', 'protected_current' => true], 'junk'],
        ]))->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertCount(1, $state->volumes);
        $event = ProtectionEvent::query()->where('type', 'protection_report_invalid')->firstOrFail();
        $this->assertFalse((bool) $event->details['fatal']);
        $this->assertSame('info', $event->severity);
    }

    public function test_infrastructure_failure_in_ingestion_never_breaks_the_checkin(): void
    {
        $device = $this->makeDevice();
        $this->mock(ProtectionIngestionService::class, function ($mock): void {
            $mock->shouldReceive('ingest')->andThrow(new \RuntimeException('database exploded'));
        });

        $response = $this->postCheckin($device, $this->protectionReport());

        $response->assertOk();
        $response->assertJsonPath('protection_ack.recovery_key_id', null);
        $response->assertJsonPath('protection_ack.event_ids', []);
    }

    public function test_state_transitions_generate_server_events(): void
    {
        $device = $this->makeDevice();
        $revision = 1;
        $send = function (array $overrides) use ($device, &$revision): void {
            $this->postCheckin($device, $this->protectionReport($overrides + ['state_revision' => ++$revision]))->assertOk();
        };

        $send([]);
        $this->assertSame(['first_report'], $this->eventTypes($device->id));

        // protected -> unprotected
        $send(['effective_state' => 'unprotected', 'requested_mode' => 'thawed']);
        // restart becomes required
        $send(['effective_state' => 'unprotected', 'requested_mode' => 'frozen', 'restart_required' => true, 'pending' => ['mode' => 'frozen', 'reason' => 'freeze on next restart']]);
        // overlay turns critical
        $send(['effective_state' => 'unprotected', 'restart_required' => true, 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'used_mb' => 3900, 'available_mb' => 196, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584, 'status' => 'critical']]);
        // maintenance starts
        $send(['effective_state' => 'maintenance', 'requested_mode' => 'maintenance', 'maintenance' => ['id' => 'm-1', 'phase' => 'thawed_verified', 'started_at' => '2026-11-27T10:00:00Z', 'deadline_at' => '2026-11-27T12:00:00Z', 'tasks_total' => 3, 'tasks_completed' => 0, 'last_error' => null]]);
        // maintenance phase advances
        $send(['effective_state' => 'maintenance', 'maintenance' => ['id' => 'm-1', 'phase' => 'executing', 'tasks_total' => 3, 'tasks_completed' => 1]]);
        // engine upgraded
        $send(['effective_state' => 'protected', 'maintenance' => null, 'engine' => ['installed' => true, 'reachable' => true, 'version' => '0.2.0', 'api_version' => 1, 'install_id' => '11111111-1111-4111-8111-111111111111', 'operating_mode' => 'managed']]);
        // engine removed
        $send(['effective_state' => 'unprotected', 'engine' => ['installed' => false, 'reachable' => false, 'version' => null, 'api_version' => null, 'install_id' => null, 'operating_mode' => null]]);

        $events = ProtectionEvent::query()->where('device_id', $device->id)->get()->groupBy('type');

        $this->assertCount(1, $events['first_report']);
        $this->assertGreaterThanOrEqual(3, $events['effective_state_changed']->count());
        $this->assertTrue($events['effective_state_changed']->contains(fn ($e) => $e->details['from'] === 'protected' && $e->details['to'] === 'unprotected'));
        $this->assertTrue($events['display_status_changed']->contains(fn ($e) => $e->details['to'] === 'pending_restart'));
        $this->assertTrue($events['display_status_changed']->contains(fn ($e) => $e->details['to'] === 'maintenance'));
        $this->assertTrue($events['restart_required_changed']->contains(fn ($e) => $e->details['to'] === true));
        $this->assertTrue($events['overlay_status_changed']->contains(fn ($e) => $e->details['from'] === 'normal' && $e->details['to'] === 'critical' && $e->severity === 'critical'));
        $this->assertTrue($events['maintenance_phase_changed']->contains(fn ($e) => $e->details['to'] === 'thawed_verified'));
        $this->assertTrue($events['maintenance_phase_changed']->contains(fn ($e) => $e->details['from'] === 'thawed_verified' && $e->details['to'] === 'executing'));
        $this->assertTrue($events['maintenance_phase_changed']->contains(fn ($e) => $e->details['to'] === null && $e->details['from'] === 'executing'), 'maintenance ending is recorded');
        $this->assertTrue($events['engine_version_changed']->contains(fn ($e) => $e->details['from'] === '0.1.0' && $e->details['to'] === '0.2.0'));
        $this->assertCount(1, $events['engine_removed']);
        $this->assertSame('server', $events['engine_removed']->first()->source);
    }

    public function test_an_unchanged_report_does_not_generate_transition_events(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 1]))->assertOk();
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 2]))->assertOk();
        $this->postHeartbeat($device, $this->protectionReport(['state_revision' => 3]))->assertOk();

        $this->assertSame(['first_report'], $this->eventTypes($device->id));
    }

    public function test_critical_report_error_makes_the_display_status_error(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->protectionReport([
            'errors' => [['code' => 'verification_failed', 'message' => 'readback mismatch', 'severity' => 'critical']],
        ]))->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('protected', $state->effective_state);
        $this->assertSame('error', $state->display_status);
        $this->assertTrue($state->has_critical_error);
    }

    public function test_the_withheld_recovery_key_warning_of_older_agents_gets_its_own_code_and_is_not_an_engine_failure(): void
    {
        $device = $this->makeDevice();
        $withheld = 'The recovery key was withheld because the DMS server address is not https. Use https, or set DMS_ALLOW_INSECURE_RECOVERY_KEY=true on the agent to send it anyway.';

        $this->postCheckin($device, $this->protectionReport([
            'errors' => [
                ['code' => 'internal_error', 'message' => $withheld, 'severity' => 'warning'],
                ['code' => 'internal_error', 'message' => 'something else broke', 'severity' => 'warning'],
            ],
        ]))->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('recovery_key_withheld', $state->errors[0]['code']);
        $this->assertSame($withheld, $state->errors[0]['message']);
        $this->assertSame('internal_error', $state->errors[1]['code']);
        $this->assertFalse($state->has_critical_error);
        $this->assertSame('protected', $state->display_status);
        $this->assertContains('recovery_key_withheld', \App\Services\Protection\ProtectionStatus::REPORT_ONLY_ERROR_CODES);
        $this->assertStringStartsWith('Not a failure', (string) \App\Support\Protection\ProtectionFormat::errorHint('recovery_key_withheld'));
    }

    public function test_agent_probe_report_without_engine_is_stored_and_marked_capable_when_a_provider_is_available(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->protectionReport([
            'source' => 'agent_probe',
            'engine' => ['installed' => false, 'reachable' => false, 'version' => null, 'api_version' => null, 'install_id' => null, 'operating_mode' => null],
            'requested_mode' => null,
            'effective_state' => 'unprotected',
            'active_provider' => null,
            'overlay' => '__unset__',
            'volumes' => [['volume' => 'C:', 'protected_current' => false, 'protected_next' => false]],
        ]))->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('agent_probe', $state->source);
        $this->assertFalse($state->engine_installed);
        $this->assertNull($state->requested_mode);
        $this->assertTrue($state->protection_capable);
        $this->assertSame('unprotected', $state->display_status);
    }

    public function test_unsupported_devices_are_not_capable(): void
    {
        $device = $this->makeDevice();

        $this->postCheckin($device, $this->protectionReport([
            'engine' => ['installed' => false, 'reachable' => false],
            'effective_state' => 'unsupported',
            'providers' => [['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => []]],
            'active_provider' => null,
        ]))->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('unsupported', $state->display_status);
        $this->assertFalse($state->protection_capable);
    }

    public function test_a_partial_report_updates_only_what_it_contains(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport())->assertOk();

        $this->postCheckin($device, ['effective_state' => 'unprotected', 'requested_mode' => 'thawed', 'restart_required' => false])->assertOk();

        $state = $this->stateOf($device->id);
        $this->assertSame('unprotected', $state->display_status);
        $this->assertSame('C:', $state->volumes[0]['volume'], 'volumes from the earlier full report are kept');
        $this->assertSame('0.1.0', $state->engine_version, 'engine data from the earlier report is kept');
        $this->assertSame('normal', $state->overlay_status);
    }

    public function test_stale_reports_from_the_same_engine_installation_are_ignored(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 50, 'effective_state' => 'unprotected']))->assertOk();

        $this->postCheckin($device, $this->protectionReport(['state_revision' => 40, 'effective_state' => 'protected']))->assertOk();
        $this->assertSame('unprotected', $this->stateOf($device->id)->effective_state, 'a lower revision is stale');

        $reinstalled = $this->protectionReport(['state_revision' => 3, 'effective_state' => 'protected']);
        $reinstalled['engine']['install_id'] = '22222222-2222-4222-8222-222222222222';
        $this->postCheckin($device, $reinstalled)->assertOk();
        $this->assertSame('protected', $this->stateOf($device->id)->effective_state, 'a new install id resets revision ordering');
    }

    public function test_a_lower_revision_collected_later_is_accepted_after_a_restart_into_a_restored_baseline(): void
    {
        // E-lab-5: the protected Windows carries the engine state captured with its baseline, so its revision restarts lower.
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport(['state_revision' => 9, 'effective_state' => 'unsupported', 'collected_at' => '2026-12-03T09:30:01Z']))->assertOk();

        $this->postCheckin($device, $this->protectionReport(['state_revision' => 8, 'effective_state' => 'protected', 'collected_at' => '2026-12-03T10:17:16Z']))->assertOk();
        $this->assertSame('protected', $this->stateOf($device->id)->effective_state);
        $this->assertSame(8, (int) $this->stateOf($device->id)->state_revision);

        $this->postCheckin($device, $this->protectionReport(['state_revision' => 7, 'effective_state' => 'unprotected', 'collected_at' => '2026-12-03T10:00:00Z']))->assertOk();
        $this->assertSame('protected', $this->stateOf($device->id)->effective_state, 'a lower revision collected earlier is still stale');
    }

    public function test_reported_events_are_inserted_idempotently_and_acknowledged(): void
    {
        $device = $this->makeDevice();
        $e1 = (string) Str::uuid();
        $e2 = strtoupper((string) Str::uuid());
        $events = [
            ['id' => $e1, 'type' => 'overlay_warning', 'severity' => 'warning', 'occurred_at' => '2026-11-27T09:00:00Z', 'details' => ['used_mb' => 3100]],
            ['id' => $e2, 'type' => 'maintenance_deadline_enforced', 'severity' => 'critical', 'occurred_at' => '2026-11-27T09:30:00Z', 'details' => []],
            ['id' => $e1, 'type' => 'overlay_warning', 'severity' => 'warning', 'occurred_at' => '2026-11-27T09:00:00Z', 'details' => ['used_mb' => 3100]],
        ];

        $first = $this->postCheckin($device, $this->protectionReport(['events' => $events]));
        $second = $this->postCheckin($device, $this->protectionReport(['events' => $events, 'state_revision' => 43]));

        foreach ([$first, $second] as $response) {
            $response->assertOk();
            $this->assertEqualsCanonicalizing([$e1, $e2], $response->json('protection_ack.event_ids'));
        }

        $engineEvents = ProtectionEvent::query()->where('device_id', $device->id)->where('source', 'engine')->get();
        $this->assertCount(2, $engineEvents, 'duplicate deliveries must not create duplicate rows');
        $this->assertTrue($engineEvents->contains(fn ($e) => $e->type === 'overlay_warning' && $e->details['used_mb'] === 3100));
        $this->assertSame('critical', $engineEvents->firstWhere('type', 'maintenance_deadline_enforced')->severity);
        $this->assertSame('2026-11-27T09:00:00Z', \App\Services\Protection\ProtectionTime::iso($engineEvents->firstWhere('type', 'overlay_warning')->occurred_at), 'engine occurrence time is preserved across timezones');
    }

    public function test_events_are_acknowledged_even_when_the_core_report_is_unusable(): void
    {
        $device = $this->makeDevice();
        $eventId = (string) Str::uuid();

        $response = $this->postCheckin($device, [
            'effective_state' => ['broken'],
            'events' => [['id' => $eventId, 'type' => 'overlay_warning', 'severity' => 'warning']],
        ]);

        $response->assertOk();
        $response->assertJsonPath('protection_ack.event_ids', [$eventId]);
        $this->assertSame(1, ProtectionEvent::query()->where('engine_event_id', $eventId)->count());
    }

    public function test_recovery_key_is_stored_encrypted_and_acknowledged_and_never_leaks(): void
    {
        $device = $this->makeDevice();
        $secret = base64_encode(random_bytes(32));

        $response = $this->postCheckin($device, $this->protectionReport([
            'recovery_key' => ['key_id' => 'key-abc', 'secret_b64' => $secret],
        ]));

        $response->assertOk();
        $response->assertJsonPath('protection_ack.recovery_key_id', 'key-abc');
        $this->assertStringNotContainsString($secret, $response->getContent());

        $state = $this->stateOf($device->id);
        $this->assertSame('key-abc', $state->recovery_key_id);
        $raw = \DB::table('device_protection_states')->where('device_id', $device->id)->value('recovery_secret_encrypted');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, (string) $raw);
        $this->assertSame($secret, Crypt::decryptString($raw));
        $this->assertTrue($state->hasRecoveryKey());
        $this->assertArrayNotHasKey('recovery_secret_encrypted', $state->toArray(), 'secret must be hidden from serialisation');
        $this->assertStringNotContainsString($secret, $state->toJson());

        // A retransmission (engine has not seen the ack yet) is acknowledged again without changing storage.
        $again = $this->postHeartbeat($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-abc', 'secret_b64' => $secret], 'state_revision' => 43]));
        $again->assertJsonPath('protection_ack.recovery_key_id', 'key-abc');
        $this->assertSame($raw, \DB::table('device_protection_states')->where('device_id', $device->id)->value('recovery_secret_encrypted'));

        // Nothing anywhere may contain the secret in clear text.
        $this->assertSame(0, ProtectionEvent::query()->get()->filter(fn ($e) => str_contains(json_encode($e->toArray()), $secret))->count());
        $this->assertSame(0, AuditLog::query()->get()->filter(fn ($a) => str_contains(json_encode($a->toArray()), $secret))->count());
        $this->assertTrue(ProtectionEvent::query()->where('type', 'recovery_key_received')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery_key.stored')->exists());
    }

    public function test_a_different_recovery_key_in_a_signed_request_replaces_the_old_one_and_is_audited(): void
    {
        $device = $this->makeDevice();
        $signingKey = $this->registerSigningKey($device);
        $first = base64_encode(random_bytes(32));
        $second = base64_encode(random_bytes(32));

        $this->signedCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-1', 'secret_b64' => $first]]), $signingKey)
            ->assertOk()->assertJsonPath('protection_ack.recovery_key_id', 'key-1');
        $response = $this->signedCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-2', 'secret_b64' => $second], 'state_revision' => 43]), $signingKey);

        $response->assertOk()->assertJsonPath('protection_ack.recovery_key_id', 'key-2');
        $state = $this->stateOf($device->id);
        $this->assertSame('key-2', $state->recovery_key_id);
        $this->assertSame($second, Crypt::decryptString($state->recovery_secret_encrypted));
        $this->assertTrue(ProtectionEvent::query()->where('type', 'recovery_key_rotated')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery_key.rotated')->exists());
    }

    public function test_a_different_recovery_key_in_an_unsigned_request_is_refused_and_recorded_once(): void
    {
        $device = $this->makeDevice();
        $first = base64_encode(random_bytes(32));
        $forged = base64_encode(random_bytes(32));

        $this->postCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-1', 'secret_b64' => $first]]))
            ->assertOk()->assertJsonPath('protection_ack.recovery_key_id', 'key-1');

        // A forged check-in must not swap the secret the server computes recovery codes from (SECURITY_MODEL SR-03).
        foreach ([43, 44] as $revision) {
            $this->postCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-2', 'secret_b64' => $forged], 'state_revision' => $revision]))
                ->assertOk()->assertJsonPath('protection_ack.recovery_key_id', null);
        }

        $state = $this->stateOf($device->id);
        $this->assertSame('key-1', $state->recovery_key_id);
        $this->assertSame($first, Crypt::decryptString($state->recovery_secret_encrypted));
        $this->assertSame(44, (int) $state->state_revision, 'the rest of the report is still applied');
        $refused = ProtectionEvent::query()->where('type', 'recovery_key_refused')->get();
        $this->assertCount(1, $refused, 'recorded once per refused key id');
        $this->assertSame('critical', $refused->first()->severity);
        $this->assertSame(['key_id' => 'key-2', 'stored_key_id' => 'key-1'], $refused->first()->details);
        $this->assertSame(1, AuditLog::query()->where('action', 'protection.recovery_key.refused')->count());
        $this->assertFalse(ProtectionEvent::query()->where('type', 'recovery_key_rotated')->exists());
        $this->assertSame(0, AuditLog::query()->get()->filter(fn ($a) => str_contains(json_encode($a->toArray()), $forged))->count());
    }

    /**
     * Registers an Ed25519 request-signing key for the device, as enrollment does, and returns the secret key.
     */
    private function registerSigningKey(\App\Models\Device $device): string
    {
        $keypair = sodium_crypto_sign_keypair();
        \App\Models\DeviceIdentity::query()->create([
            'device_id' => $device->id,
            'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => base64_encode(sodium_crypto_sign_publickey($keypair)),
            'revoked' => false,
        ]);

        return sodium_crypto_sign_secretkey($keypair);
    }

    /**
     * A check-in signed the way the agent signs it (VerifyDeviceRequest).
     *
     * @param  array<string,mixed>  $protection
     */
    private function signedCheckin(\App\Models\Device $device, array $protection, string $secretKey): \Illuminate\Testing\TestResponse
    {
        $uri = '/api/v1/device/checkin';
        $json = json_encode(['device_id' => $device->id, 'agent_version' => '2.0.0', 'protection' => $protection], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $nonce = base64_encode(random_bytes(16));
        $message = implode("\n", ['POST', $uri, $timestamp, $nonce, $device->id, hash('sha256', (string) $json)]);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DMS_DEVICE_ID' => $device->id,
            'HTTP_X_DMS_TIMESTAMP' => $timestamp,
            'HTTP_X_DMS_NONCE' => $nonce,
            'HTTP_X_DMS_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
        ], (string) $json);
    }

    public function test_an_invalid_recovery_key_is_not_stored_or_acknowledged(): void
    {
        $device = $this->makeDevice();

        $response = $this->postCheckin($device, $this->protectionReport([
            'recovery_key' => ['key_id' => 'key-bad', 'secret_b64' => base64_encode('too short')],
        ]));

        $response->assertOk();
        $response->assertJsonPath('protection_ack.recovery_key_id', null);
        $this->assertFalse($this->stateOf($device->id)->hasRecoveryKey());
    }

    public function test_a_recovery_key_in_an_unusable_first_report_is_still_stored(): void
    {
        $device = $this->makeDevice();
        $secret = base64_encode(random_bytes(32));

        $response = $this->postCheckin($device, [
            'effective_state' => ['broken'],
            'recovery_key' => ['key_id' => 'key-first', 'secret_b64' => $secret],
        ]);

        $response->assertJsonPath('protection_ack.recovery_key_id', 'key-first');
        $state = $this->stateOf($device->id);
        $this->assertTrue($state->hasRecoveryKey());
        $this->assertNull($state->reported_at, 'a key-only row must not look like a received protection report');
        $this->assertSame('unknown', $state->display_status);
    }

    public function test_deleting_a_device_removes_its_protection_rows(): void
    {
        $device = $this->makeDevice();
        $this->postCheckin($device, $this->protectionReport())->assertOk();
        $this->assertSame(1, DeviceProtectionState::query()->count());
        $this->assertGreaterThan(0, ProtectionEvent::query()->count());

        // The admin purge path deletes devices with a mass query (no model events): rely on the FK cascade.
        \App\Models\Device::query()->where('id', $device->id)->delete();

        $this->assertSame(0, DeviceProtectionState::query()->count());
        $this->assertSame(0, ProtectionEvent::query()->count());
    }
}
