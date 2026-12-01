<?php

namespace Tests\Feature\Relay;

use App\Models\AuditLog;
use App\Models\Relay;
use App\Models\RelayEnrolmentToken;
use App\Services\Relay\RelayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\CreatesRelayFixtures;
use Tests\TestCase;

/** Relay enrolment (one-time token, binds an Ed25519 key) and the signed heartbeat (replay-protected, stores status). */
class RelayEnrolmentAndHeartbeatTest extends TestCase
{
    use CreatesRelayFixtures;
    use RefreshDatabase;

    private function service(): RelayService
    {
        return app(RelayService::class);
    }

    /** @return array{0:Relay,1:string} pending relay and its plain token */
    private function pending(string $relayId = 'branch-north'): array
    {
        $relay = $this->service()->create(['relay_id' => $relayId, 'name' => 'North branch', 'site' => 'North'], null);
        $issued = $this->service()->createToken($relay, null);

        return [$relay, $issued['token']];
    }

    private function enrol(string $relayId, string $token, ?string $publicKey = null, ?string $version = '1.0.0.0')
    {
        $publicKey ??= $this->newRequestSigningKeypair()[0];

        return $this->postJson('/api/v1/relay/enroll', ['relay_id' => $relayId, 'public_key_base64' => $publicKey, 'enrolment_token' => $token, 'version' => $version]);
    }

    // ---- enrolment ------------------------------------------------------------------------------------------------

    public function test_a_valid_token_enrols_the_relay_once_and_binds_its_key(): void
    {
        [$relay, $token] = $this->pending();
        [$public] = $this->newRequestSigningKeypair();

        $this->enrol('branch-north', $token, $public)->assertOk()->assertExactJson(['relay_id' => 'branch-north']);

        $relay->refresh();
        $this->assertSame(Relay::STATUS_ACTIVE, $relay->status);
        $this->assertSame($public, $relay->public_key_base64);
        $this->assertNotNull($relay->enrolled_at);
        $this->assertSame('1.0.0.0', $relay->version);
        $this->assertTrue(AuditLog::query()->where('action', 'relay.enrol')->where('entity_id', $relay->id)->exists());

        // one-time: the same token again, even with the same key, is refused
        $this->enrol('branch-north', $token, $public)->assertStatus(401)->assertJsonPath('reason', 'enrolment_invalid');
    }

    public function test_only_the_hash_of_the_token_is_stored(): void
    {
        [, $token] = $this->pending();

        $this->assertStringStartsWith('dmsr_', $token);
        $row = RelayEnrolmentToken::query()->firstOrFail();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode(DB::table('relay_enrolment_tokens')->get()->all()));
    }

    public function test_an_expired_token_is_refused(): void
    {
        [$relay, $token] = $this->pending();
        $this->travel(config('relay.enrolment_token_ttl_hours') + 1)->hours();

        $this->enrol('branch-north', $token)->assertStatus(401)->assertJsonPath('reason', 'enrolment_invalid');
        $this->assertSame(Relay::STATUS_PENDING, $relay->refresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'relay.enrol.refused')->get()->contains(fn ($row) => ($row->after['reason'] ?? null) === 'token_expired'));
    }

    public function test_a_revoked_or_replaced_token_is_refused(): void
    {
        [$relay, $token] = $this->pending();
        $this->service()->revokeToken($relay, null);
        $this->enrol('branch-north', $token)->assertStatus(401);

        // a newer token replaces the open one
        $first = $this->service()->createToken($relay, null)['token'];
        $second = $this->service()->createToken($relay, null)['token'];
        $this->enrol('branch-north', $first)->assertStatus(401);
        $this->enrol('branch-north', $second)->assertOk();
    }

    public function test_the_token_is_bound_to_its_relay_id_and_a_malformed_key_does_not_burn_it(): void
    {
        [, $token] = $this->pending();

        $this->enrol('some-other-relay', $token)->assertStatus(401);
        $this->enrol('branch-north', $token, base64_encode('too short'))->assertStatus(401);
        $this->enrol('branch-north', $token, 'not base64 !!')->assertStatus(401);
        $this->enrol('branch-north', 'dmsr_unknown')->assertStatus(401);
        $this->assertNull(RelayEnrolmentToken::query()->firstOrFail()->used_at, 'refusals before the key check must not consume the token');
        $this->enrol('branch-north', $token)->assertOk();
    }

    public function test_a_revoked_relay_cannot_enrol_and_gets_no_new_token(): void
    {
        [$relay, $token] = $this->pending();
        $this->service()->revoke($relay, null, 'lost');

        $this->enrol('branch-north', $token)->assertStatus(401);
        $this->expectException(\DomainException::class);
        $this->service()->createToken($relay->refresh(), null);
    }

    public function test_enrolling_again_with_a_new_token_rotates_the_key(): void
    {
        [$relay] = $this->relay('branch-north');
        $token = $this->service()->createToken($relay, null)['token'];
        [$newPublic] = $this->newRequestSigningKeypair();

        $this->enrol('branch-north', $token, $newPublic)->assertOk();
        $this->assertSame($newPublic, $relay->refresh()->public_key_base64);
        $this->assertTrue(AuditLog::query()->where('action', 'relay.enrol')->get()->contains(fn ($row) => ($row->after['rekey'] ?? null) === true));
    }

    public function test_enrolment_validates_its_input_and_answers_json(): void
    {
        $this->post('/api/v1/relay/enroll', [], ['Content-Type' => 'application/json'])->assertStatus(422);
    }

    public function test_relay_api_routes_are_exempt_from_csrf_and_the_session(): void
    {
        foreach (['api/v1/relay/enroll', 'api/v1/relay/heartbeat'] as $uri) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertNotContains(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, $route->gatherMiddleware(), "{$uri} must not require a CSRF token");
        }
    }

    // ---- heartbeat ------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function relayStatus(array $override = []): array
    {
        return array_replace([
            'relay_id' => 'branch-north', 'version' => '1.2.3.4', 'mode' => 'relay', 'uptime_seconds' => 7200, 'upstream_online' => false,
            'queue' => ['pending' => 12, 'pending_bytes' => 4096, 'delivered' => 5, 'rejected' => 2, 'dropped' => 1, 'oldest_pending_received_at' => now()->subHour()->timestamp],
            'envelope_cache' => ['count' => 7],
            'content_cache' => ['objects' => 3, 'bytes' => 3 * 1024 * 1024, 'max_bytes' => 10 * 1024 * 1024 * 1024, 'hits' => 9, 'misses' => 1],
        ], $override);
    }

    private function heartbeat(Relay $relay, string $secret, array $status, array $o = [])
    {
        $uri = '/api/v1/relay/heartbeat';
        $json = json_encode($status, JSON_UNESCAPED_SLASHES);
        $ts = (string) ($o['timestamp'] ?? now()->timestamp);
        $nonce = (string) ($o['nonce'] ?? base64_encode(random_bytes(12)));
        $text = implode("\n", ['POST', $uri, $ts, $nonce, $relay->relay_id, hash('sha256', $json)]);
        $headers = [
            'HTTP_X_DMS_RELAY_ID' => $o['relay_id'] ?? $relay->relay_id, 'HTTP_X_DMS_RELAY_TIMESTAMP' => $ts, 'HTTP_X_DMS_RELAY_NONCE' => $nonce,
            'HTTP_X_DMS_RELAY_SIGNATURE' => $o['signature'] ?? base64_encode(sodium_crypto_sign_detached($text, $secret)),
        ];

        return $this->call('POST', $uri, [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $o['body'] ?? $json);
    }

    public function test_a_signed_heartbeat_stores_the_relay_status(): void
    {
        [$relay, $secret] = $this->relay('branch-north', null, ['site' => 'North']);

        $this->heartbeat($relay, $secret, $this->relayStatus())->assertOk()->assertJsonPath('ok', true);

        $relay->refresh();
        $this->assertTrue($relay->isOnline());
        $this->assertSame('1.2.3.4', $relay->version);
        $this->assertSame(12, $relay->queue_pending);
        $this->assertSame(2, $relay->queue_rejected);
        $this->assertSame(7200, (int) $relay->uptime_seconds);
        $this->assertSame(3 * 1024 * 1024, (int) $relay->cache_bytes);
        $this->assertFalse($relay->upstream_online);
        $this->assertSame(7, $relay->envelope_count);
        $this->assertSame(12, $relay->last_status['queue']['pending']);
        $this->assertTrue(AuditLog::query()->where('action', 'relay.queue.rejected')->exists(), 'a rise in rejected items is audited');
    }

    public function test_a_replayed_heartbeat_is_refused_and_the_nonce_survives_a_cache_flush(): void
    {
        [$relay, $secret] = $this->relay();
        $ts = now()->timestamp;

        $this->heartbeat($relay, $secret, $this->relayStatus(), ['nonce' => 'fixed-nonce-1', 'timestamp' => $ts])->assertOk();
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['nonce' => 'fixed-nonce-1', 'timestamp' => $ts])->assertStatus(401)->assertJsonPath('reason', 'replay_detected');

        \Illuminate\Support\Facades\Cache::flush();
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['nonce' => 'fixed-nonce-1', 'timestamp' => $ts])->assertStatus(401)->assertJsonPath('reason', 'replay_detected');
        $this->assertSame(1, DB::table('request_nonces')->where('scope', 'relay:branch-north')->count());
    }

    public function test_heartbeat_signature_timestamp_and_identity_are_enforced(): void
    {
        [$relay, $secret] = $this->relay();
        [, $otherSecret] = $this->newRequestSigningKeypair();

        $this->heartbeat($relay, $otherSecret, $this->relayStatus())->assertStatus(401)->assertJsonPath('reason', 'invalid_signature');
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['timestamp' => now()->subHour()->timestamp])->assertStatus(401)->assertJsonPath('reason', 'timestamp_out_of_window');
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['timestamp' => now()->addHour()->timestamp])->assertStatus(401)->assertJsonPath('reason', 'timestamp_out_of_window');
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['relay_id' => 'unknown-relay'])->assertStatus(401)->assertJsonPath('reason', 'unknown_relay');
        $this->heartbeat($relay, $secret, $this->relayStatus(), ['signature' => ''])->assertStatus(401)->assertJsonPath('reason', 'missing_relay_signature');
        $this->postJson('/api/v1/relay/heartbeat', $this->relayStatus())->assertStatus(401)->assertJsonPath('reason', 'missing_relay_signature');
    }

    public function test_a_tampered_heartbeat_body_is_refused(): void
    {
        [$relay, $secret] = $this->relay();
        $signed = json_encode($this->relayStatus(), JSON_UNESCAPED_SLASHES);
        $evil = str_replace('"pending":12', '"pending":0', $signed);

        $this->heartbeat($relay, $secret, $this->relayStatus(), ['body' => $evil])->assertStatus(401)->assertJsonPath('reason', 'invalid_signature');
        $this->assertNull($relay->refresh()->last_seen_at);
    }

    public function test_a_heartbeat_naming_another_relay_in_its_body_is_refused(): void
    {
        [$relay, $secret] = $this->relay();

        $this->heartbeat($relay, $secret, $this->relayStatus(['relay_id' => 'someone-else']))->assertStatus(422);
    }

    public function test_revoked_disabled_and_unenrolled_relays_cannot_send_heartbeats(): void
    {
        [$relay, $secret] = $this->relay();
        $this->service()->disable($relay, null);
        $this->heartbeat($relay, $secret, $this->relayStatus())->assertStatus(401)->assertJsonPath('reason', 'relay_disabled');
        $this->service()->enable($relay->refresh(), null);
        $this->heartbeat($relay, $secret, $this->relayStatus())->assertOk();
        $this->service()->revoke($relay->refresh(), null);
        $this->heartbeat($relay, $secret, $this->relayStatus())->assertStatus(401)->assertJsonPath('reason', 'relay_revoked');

        [$pending] = $this->pending('fresh-relay');
        [, $anySecret] = $this->newRequestSigningKeypair();
        $this->heartbeat($pending, $anySecret, $this->relayStatus(['relay_id' => 'fresh-relay']))->assertStatus(401)->assertJsonPath('reason', 'relay_not_enrolled');
    }
}
