<?php

namespace Tests\Feature\Relay;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\JobEvent;
use App\Models\JobRun;
use App\Models\Relay;
use App\Services\Relay\RelayService;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesRelayFixtures;
use Tests\TestCase;

/** Delayed device requests delivered by a branch relay (docs/strategy/AGENT_GATEWAY.md 7.3, 7.4). */
class RelayedDeviceRequestsTest extends TestCase
{
    use CreatesRelayFixtures;
    use RefreshDatabase;

    private Device $device;

    private string $deviceSecret;

    private Relay $relay;

    private string $relaySecret;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->device, $this->deviceSecret] = $this->relayDevice();
        [$this->relay, $this->relaySecret] = $this->relay('branch-north', null, ['site' => 'North', 'url' => 'https://relay-north.school.example']);
    }

    private function relayed(string $uri, array $payload, array $o = [])
    {
        return $this->relayedCall($uri, $payload, $this->device, $this->deviceSecret, $this->relay, $this->relaySecret, $o);
    }

    private function resultPayload(JobRun $run, array $extra = []): array
    {
        return array_merge(['job_run_id' => $run->id, 'device_id' => $this->device->id, 'status' => 'success', 'exit_code' => 0, 'idempotency_key' => $run->id.':1:success:0'], $extra);
    }

    // ---- accepted -------------------------------------------------------------------------------------------------

    public function test_a_result_signed_two_hours_ago_is_accepted_with_its_original_signature(): void
    {
        [$run] = $this->pendingRun($this->device);
        $signedAt = now()->subHours(2)->timestamp;

        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run), ['signed_at' => $signedAt, 'received_at' => $signedAt + 3])
            ->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('success', $run->refresh()->status);
        $event = JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'completed')->firstOrFail();
        $this->assertSame('branch-north', $event->event_payload['relayed_via']);
        $this->assertEqualsWithDelta(7200, $event->event_payload['relayed_delay_seconds'], 5);
        $audit = AuditLog::query()->where('action', 'job.result')->where('entity_id', $run->id)->firstOrFail();
        $this->assertSame('branch-north', $audit->after['relayed_via']);
        $this->assertEqualsWithDelta(7200, $audit->after['relayed_delay_seconds'], 5);
    }

    public function test_an_ack_and_a_compliance_report_are_accepted_relayed(): void
    {
        [$run] = $this->pendingRun($this->device);
        $signedAt = now()->subMinutes(30)->timestamp;

        $this->relayed('/api/v1/device/job-ack', ['job_run_id' => $run->id, 'device_id' => $this->device->id], ['signed_at' => $signedAt])->assertOk();
        $this->assertSame('acked', $run->refresh()->status);

        $this->relayed('/api/v1/device/compliance-report', ['device_id' => $this->device->id, 'results' => [['status' => 'compliant', 'details' => ['x' => 1]]]], ['signed_at' => $signedAt])->assertOk();
    }

    public function test_the_device_signature_is_still_verified_exactly(): void
    {
        [$run] = $this->pendingRun($this->device);
        [, $wrongSecret] = $this->newRequestSigningKeypair();

        // valid attestation, but the device signature was made with another key
        $this->relayedCall('/api/v1/device/job-result', $this->resultPayload($run), $this->device, $wrongSecret, $this->relay, $this->relaySecret)
            ->assertStatus(401)->assertJsonPath('reason', 'invalid_signature');
        $this->assertSame('pending', $run->refresh()->status);
    }

    // ---- rejected -------------------------------------------------------------------------------------------------

    public function test_a_revoked_or_disabled_relay_is_not_accepted(): void
    {
        [$run] = $this->pendingRun($this->device);
        $service = app(RelayService::class);

        $service->disable($this->relay, null);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run))->assertStatus(401)->assertJsonPath('reason', 'relay_attestation_invalid');
        $service->enable($this->relay->refresh(), null);
        $service->revoke($this->relay->refresh(), null);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run))->assertStatus(401)->assertJsonPath('reason', 'relay_attestation_invalid');
        $this->assertSame('pending', $run->refresh()->status);
    }

    public function test_an_unknown_relay_and_missing_or_tampered_attestations_are_rejected(): void
    {
        [$run] = $this->pendingRun($this->device);
        $payload = $this->resultPayload($run);
        $invalid = fn ($response) => $response->assertStatus(401)->assertJsonPath('reason', 'relay_attestation_invalid');

        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['tamper' => fn ($h) => array_merge($h, ['X-DMS-Relay-Id' => 'ghost-relay'])]));
        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['tamper' => fn ($h) => array_diff_key($h, ['X-DMS-Relay-Signature' => 1])]));
        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['tamper' => fn ($h) => array_merge($h, ['X-DMS-Relay-Signature' => base64_encode(str_repeat('x', 64))])]));
        // received_at changed after the relay signed it
        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['tamper' => fn ($h) => array_merge($h, ['X-DMS-Relay-Received-At' => (string) ($h['X-DMS-Timestamp'] + 1)])]));
        // attestation signed by a key that is not the registered one
        [, $stranger] = $this->newRequestSigningKeypair();
        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['relay_secret' => $stranger]));
        // attestation copied from another request (other nonce)
        $this->relayed('/api/v1/device/job-result', $payload, ['nonce' => 'nonce-A', 'tamper' => function ($h) {
            $this->capturedAttestation = $h['X-DMS-Relay-Signature'];

            return $h;
        }])->assertOk();
        $invalid($this->relayed('/api/v1/device/job-result', $this->resultPayload($run, ['status' => 'running']), ['nonce' => 'nonce-B', 'tamper' => fn ($h) => array_merge($h, ['X-DMS-Relay-Signature' => (string) $this->capturedAttestation])]));
        // "relayed" flag without any relay headers
        $invalid($this->relayed('/api/v1/device/job-result', $payload, ['direct' => true, 'headers' => ['X-DMS-Relayed' => '1']]));
    }

    /** @var string|null */
    private $capturedAttestation = null;

    public function test_freshness_is_bounded_by_the_relay_receipt_time_and_the_maximum_age(): void
    {
        [$run] = $this->pendingRun($this->device);
        $payload = $this->resultPayload($run);
        $outside = fn ($response) => $response->assertStatus(401)->assertJsonPath('reason', 'timestamp_out_of_window');
        $window = (int) config('services.endpoint_intelligence.nonce_window_seconds');
        $maxAge = (int) config('relay.max_age_seconds');
        $this->assertSame(7 * 86400, $maxAge);

        // beyond the hard cap
        $old = now()->subSeconds($maxAge + 120)->timestamp;
        $outside($this->relayed('/api/v1/device/job-result', $payload, ['signed_at' => $old, 'received_at' => $old + 1]));
        // the relay says it received the request long after the device signed it
        $signed = now()->subHour()->timestamp;
        $outside($this->relayed('/api/v1/device/job-result', $payload, ['signed_at' => $signed, 'received_at' => $signed + $window + 60]));
        // received in the future / signed in the future
        $outside($this->relayed('/api/v1/device/job-result', $payload, ['signed_at' => now()->addHour()->timestamp, 'received_at' => now()->addHour()->timestamp]));
        $outside($this->relayed('/api/v1/device/job-result', $payload, ['signed_at' => $signed, 'received_at' => now()->addHour()->timestamp]));
        $this->assertSame('pending', $run->refresh()->status);

        // just inside the cap is accepted
        $edge = now()->subSeconds($maxAge - 60)->timestamp;
        $this->relayed('/api/v1/device/job-result', $payload, ['signed_at' => $edge, 'received_at' => $edge + 2])->assertOk();
        $this->assertSame('success', $run->refresh()->status);
    }

    public function test_a_direct_request_outside_the_window_is_still_refused(): void
    {
        [$run] = $this->pendingRun($this->device);

        $this->relayedCall('/api/v1/device/job-result', $this->resultPayload($run), $this->device, $this->deviceSecret, $this->relay, $this->relaySecret, ['direct' => true, 'signed_at' => now()->subHours(2)->timestamp])
            ->assertStatus(401)->assertJsonPath('reason', 'timestamp_out_of_window');
    }

    public function test_only_the_listed_routes_accept_relayed_requests(): void
    {
        $denied = fn ($response) => $response->assertStatus(403)->assertJsonPath('reason', 'relayed_not_allowed');

        $denied($this->relayed('/api/v1/device/pki/certificate', ['csr_pem' => 'x']));
        $denied($this->relayed('/api/v1/device/enroll', ['enrollment_token' => 'x']));
        $denied($this->relayed('/api/v1/auth/login', ['email' => 'a@b.c', 'password' => 'x']));
        $denied($this->withHeaders(['X-DMS-Relayed' => '1'])->getJson('/api/v1/device/policies?device_id='.$this->device->id));
        $denied($this->withHeaders(['X-DMS-Relayed' => '1'])->getJson('/api/v1/device/keyset'));
        // the allowed ones are routed normally (these fail on content, not on the route rule)
        foreach (['job-ack', 'job-result', 'compliance-report', 'behavior-log', 'heartbeat', 'checkin'] as $route) {
            $this->assertNotSame(403, $this->relayed('/api/v1/device/'.$route, ['device_id' => $this->device->id])->status(), $route);
        }
    }

    // ---- nonces ---------------------------------------------------------------------------------------------------

    public function test_a_relayed_request_cannot_be_replayed_even_after_a_cache_flush(): void
    {
        [$run] = $this->pendingRun($this->device);
        $o = ['nonce' => 'durable-nonce-1', 'signed_at' => now()->subHours(3)->timestamp];

        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run), $o)->assertOk();
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run), $o)->assertStatus(401)->assertJsonPath('reason', 'replay_detected');

        Cache::flush();
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run), $o)->assertStatus(401)->assertJsonPath('reason', 'replay_detected');

        $row = DB::table('request_nonces')->where('scope', $this->device->id)->where('nonce_hash', hash('sha256', 'durable-nonce-1'))->first();
        $this->assertNotNull($row);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($row->expires_at)->gt(now()->addDays(4)), 'the nonce is kept for about relay_max_age after the signing time');
    }

    public function test_direct_and_relayed_requests_share_the_nonce_store(): void
    {
        [$run] = $this->pendingRun($this->device);
        $payload = $this->resultPayload($run, ['status' => 'running']);

        // direct first, then the same signed request through the relay (even after the volatile cache is gone)
        $o = ['nonce' => 'shared-1'];
        $this->relayed('/api/v1/device/job-result', $payload, $o + ['direct' => true])->assertOk();
        Cache::flush();
        $this->relayed('/api/v1/device/job-result', $payload, $o)->assertStatus(401)->assertJsonPath('reason', 'replay_detected');

        // relayed first, then direct
        $o = ['nonce' => 'shared-2'];
        $this->relayed('/api/v1/device/job-result', $payload, $o)->assertOk();
        Cache::flush();
        $this->relayed('/api/v1/device/job-result', $payload, $o + ['direct' => true])->assertStatus(401)->assertJsonPath('reason', 'replay_detected');
    }

    public function test_an_organisation_without_relays_keeps_direct_nonces_in_the_cache_only(): void
    {
        DB::table('relays')->delete();
        Cache::flush();
        [$device, $secret] = $this->relayDevice();

        $this->relayedCall('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'], $device, $secret, null, null)->assertOk();
        $this->assertSame(0, DB::table('request_nonces')->where('scope', $device->id)->count());
    }

    // ---- check-in and heartbeat ----------------------------------------------------------------------------------

    public function test_a_delayed_checkin_returns_no_commands_and_has_no_live_side_effects(): void
    {
        [$run] = $this->pendingRun($this->device);
        $this->device->forceFill(['status' => 'offline', 'last_seen_at' => now()->subDays(1)])->save();
        $signedAt = now()->subHours(2)->timestamp;
        $receivedAt = $signedAt + 4;

        $response = $this->relayed('/api/v1/device/checkin', ['device_id' => $this->device->id, 'agent_version' => '2.0.0'], ['signed_at' => $signedAt, 'received_at' => $receivedAt]);
        $response->assertOk()->assertJsonPath('commands', [])->assertJsonPath('relay.relayed', true);

        $this->assertSame('pending', $run->refresh()->status, 'no run may be handed out');
        $this->assertFalse(JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'dispatched')->exists());
        $device = $this->device->refresh();
        $this->assertSame('offline', $device->status, 'the device is not marked online now');
        $this->assertSame($receivedAt, $device->last_seen_at->timestamp, 'last seen is the relay receipt time, not now');
        $this->assertSame($signedAt, $device->last_seen_via_relay_at->timestamp);
        $this->assertSame('branch-north', $device->relayed_via);
        $this->assertEqualsWithDelta(7200, $device->relayed_delay_seconds, 5);

        // the same device checking in directly still gets its command
        $this->relayedCall('/api/v1/device/checkin', ['device_id' => $this->device->id, 'agent_version' => '2.0.0'], $this->device, $this->deviceSecret, null, null)
            ->assertOk()->assertJsonCount(1, 'commands');
    }

    public function test_a_delayed_heartbeat_does_not_mark_the_device_online_or_move_last_seen_backwards(): void
    {
        $recent = now()->subMinutes(5);
        $this->device->forceFill(['status' => 'offline', 'last_seen_at' => $recent])->save();
        $signedAt = now()->subHours(3)->timestamp;

        $this->relayed('/api/v1/device/heartbeat', ['device_id' => $this->device->id, 'agent_version' => '9.9.9'], ['signed_at' => $signedAt])
            ->assertOk()->assertJsonPath('ok', true);

        $device = $this->device->refresh();
        $this->assertSame('offline', $device->status);
        $this->assertSame($recent->timestamp, $device->last_seen_at->timestamp, 'older relayed presence never rewinds last_seen_at');
        $this->assertSame('2.0.0', $device->agent_version, 'no live data is applied from a delayed heartbeat');
        $this->assertSame($signedAt, $device->last_seen_via_relay_at->timestamp);
    }

    // ---- idempotency ----------------------------------------------------------------------------------------------

    public function test_a_result_delivered_twice_is_applied_once(): void
    {
        [$run] = $this->pendingRun($this->device);
        $payload = $this->resultPayload($run);

        $this->relayed('/api/v1/device/job-result', $payload)->assertOk()->assertJsonMissing(['duplicate' => true]);
        // a retry with a fresh nonce/signature but the same idempotency key (another relay attempt, a failover)
        $this->relayed('/api/v1/device/job-result', $payload)->assertOk()->assertJsonPath('duplicate', true);
        $this->relayed('/api/v1/device/job-result', $payload, ['direct' => true])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'completed')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'job.result')->where('entity_id', $run->id)->count());
    }

    public function test_a_late_relayed_result_for_a_finished_run_is_acknowledged_and_ignored(): void
    {
        [$run] = $this->pendingRun($this->device);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run))->assertOk();

        $late = $this->resultPayload($run, ['status' => 'failed', 'exit_code' => 9, 'idempotency_key' => 'another-key']);
        $this->relayed('/api/v1/device/job-result', $late, ['signed_at' => now()->subHours(5)->timestamp])->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame('success', $run->refresh()->status);
        $this->assertSame(0, (int) $run->exit_code);
    }

    public function test_an_ack_is_idempotent_and_never_moves_a_finished_run_backwards(): void
    {
        [$run] = $this->pendingRun($this->device);
        $ack = ['job_run_id' => $run->id, 'device_id' => $this->device->id];

        $this->relayed('/api/v1/device/job-ack', $ack)->assertOk()->assertJsonMissing(['duplicate' => true]);
        $this->relayed('/api/v1/device/job-ack', $ack)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'ack')->count());

        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run))->assertOk();
        $this->relayed('/api/v1/device/job-ack', $ack)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame('success', $run->refresh()->status);
    }

    // ---- client address --------------------------------------------------------------------------------------------

    public function test_x_forwarded_for_is_honoured_only_from_a_verified_relay_and_only_its_last_entry(): void
    {
        [$run] = $this->pendingRun($this->device);
        $xff = ['X-Forwarded-For' => '6.6.6.6, 10.20.30.40'];

        // attested relay: the address the relay saw (last entry) is the request address; an earlier, client-supplied entry is ignored
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run), ['headers' => $xff])->assertOk();
        $this->assertSame('10.20.30.40', AuditLog::query()->where('action', 'job.result')->where('entity_id', $run->id)->firstOrFail()->ip_address);

        // a direct request that merely names a relay and sends X-Forwarded-For: not a verified relay, header ignored
        [$run2] = $this->pendingRun($this->device);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run2), ['direct' => true, 'headers' => $xff + ['X-DMS-Via-Relay' => 'branch-north']])->assertOk();
        $this->assertSame('127.0.0.1', AuditLog::query()->where('action', 'job.result')->where('entity_id', $run2->id)->firstOrFail()->ip_address);

        // a relayed request whose attestation is invalid never gets its address honoured (it is rejected outright)
        [$run3] = $this->pendingRun($this->device);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run3), ['headers' => $xff, 'relay_secret' => $this->newRequestSigningKeypair()[1]])->assertStatus(401);

        // garbage in the header is not an address
        [$run4] = $this->pendingRun($this->device);
        $this->relayed('/api/v1/device/job-result', $this->resultPayload($run4), ['headers' => ['X-Forwarded-For' => 'not-an-ip']])->assertOk();
        $this->assertSame('127.0.0.1', AuditLog::query()->where('action', 'job.result')->where('entity_id', $run4->id)->firstOrFail()->ip_address);
    }

    // ---- mutual TLS -----------------------------------------------------------------------------------------------

    public function test_with_required_mtls_the_registered_relay_certificate_replaces_the_device_certificate(): void
    {
        app(SettingsService::class)->set('agent_transport.mtls', 'required');
        $this->relay->forceFill(['client_cert_serial' => 'abc123', 'client_cert_fingerprint' => str_repeat('ab', 32)])->save();
        $cert = fn (string $serial) => ['server' => ['HTTP_X_SSL_CLIENT_VERIFY' => 'SUCCESS', 'HTTP_X_SSL_CLIENT_SERIAL' => $serial]];
        $hb = fn (array $o = []) => $this->relayed('/api/v1/device/heartbeat', ['device_id' => $this->device->id, 'agent_version' => '2.0.0'], $o);

        $hb()->assertStatus(401)->assertJsonPath('reason', 'client_certificate_required');
        $hb($cert('ABC123'))->assertOk();
        $hb($cert('abc124'))->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');
        $hb($cert('ffff'))->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');
        $hb(['server' => ['HTTP_X_SSL_CLIENT_VERIFY' => 'SUCCESS', 'HTTP_X_SSL_CLIENT_FINGERPRINT' => str_repeat('AB', 32)]])->assertOk();
        $hb(['server' => ['HTTP_X_SSL_CLIENT_VERIFY' => 'FAILED:expired', 'HTTP_X_SSL_CLIENT_SERIAL' => 'abc123']])->assertStatus(401)->assertJsonPath('reason', 'client_certificate_invalid');

        // the relay certificate does not open the door for a plain direct request, nor when the relay is revoked
        $this->relayedCall('/api/v1/device/heartbeat', ['device_id' => $this->device->id, 'agent_version' => '2.0.0'], $this->device, $this->deviceSecret, null, null, $cert('abc123'))
            ->assertStatus(401)->assertJsonPath('reason', 'client_certificate_rejected');
        app(RelayService::class)->revoke($this->relay->refresh(), null);
        $hb($cert('abc123'))->assertStatus(401);
    }

    public function test_a_live_request_through_a_relay_with_its_certificate_has_its_forwarded_address_honoured(): void
    {
        app(SettingsService::class)->set('agent_transport.mtls', 'required');
        $this->relay->forceFill(['client_cert_serial' => 'abc123'])->save();
        [$run] = $this->pendingRun($this->device);
        $server = ['HTTP_X_SSL_CLIENT_VERIFY' => 'SUCCESS', 'HTTP_X_SSL_CLIENT_SERIAL' => 'abc123'];

        // live (not delayed): no attestation headers, only the relay's own certificate and X-DMS-Via-Relay
        $this->relayedCall('/api/v1/device/job-result', $this->resultPayload($run), $this->device, $this->deviceSecret, $this->relay, $this->relaySecret, [
            'direct' => true, 'server' => $server, 'headers' => ['X-DMS-Via-Relay' => 'branch-north', 'X-Forwarded-For' => '10.9.8.7'],
        ])->assertOk();
        $this->assertSame('10.9.8.7', AuditLog::query()->where('action', 'job.result')->where('entity_id', $run->id)->firstOrFail()->ip_address);
    }

    // ---- bootstrap ------------------------------------------------------------------------------------------------

    public function test_the_checkin_answer_lists_the_relays_of_the_organisation_site_first(): void
    {
        $this->relay('branch-south', null, ['site' => 'South', 'url' => 'https://relay-south.school.example', 'name' => 'A South']);
        $this->relay('branch-nourl', null, []);
        [$revoked] = $this->relay('branch-gone', null, ['url' => 'https://gone.example']);
        app(RelayService::class)->revoke($revoked, null);
        $this->device->forceFill(['tags' => ['site' => 'South']])->save();
        Cache::flush();

        $response = $this->relayedCall('/api/v1/device/checkin', ['device_id' => $this->device->id, 'agent_version' => '2.0.0'], $this->device, $this->deviceSecret, null, null)->assertOk();

        $this->assertSame([
            ['id' => 'branch-south', 'url' => 'https://relay-south.school.example', 'site' => 'South'],
            ['id' => 'branch-north', 'url' => 'https://relay-north.school.example', 'site' => 'North'],
        ], $response->json('bootstrap.relays'));
    }
}
