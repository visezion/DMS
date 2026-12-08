<?php

namespace Tests\Feature\Relay;

use App\Models\AuditLog;
use App\Models\Relay;
use App\Models\RelayEnrolmentToken;
use App\Support\Navigation\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesRelayFixtures;
use Tests\TestCase;

/** The Branch relays page: list with status from heartbeats, register, one-time token, disable, revoke. Permissions relays.view / relays.manage. */
class RelayAdminTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesRelayFixtures;
    use RefreshDatabase;

    public function test_the_page_needs_a_relay_permission(): void
    {
        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.relays.index'))->assertForbidden();
        $this->actingAs($this->makeUser(['relays.view']))->get(route('admin.relays.index'))->assertOk();
        $this->actingAs($this->makeUser(['relays.manage']))->get(route('admin.relays.index'))->assertOk();
        auth()->logout();
        $this->get(route('admin.relays.index'))->assertRedirect();
    }

    public function test_a_viewer_sees_status_but_cannot_change_anything(): void
    {
        [$relay] = $this->relay('branch-north', null, [
            'name' => 'North branch', 'site' => 'North', 'version' => '1.2.3.4', 'last_seen_at' => now()->subSeconds(20), 'queue_pending' => 12, 'queue_rejected' => 3,
            'cache_bytes' => 5 * 1024 * 1024, 'uptime_seconds' => 90000, 'upstream_online' => false, 'queue_pending_bytes' => 2048,
            'oldest_pending_received_at' => now()->subHours(3)->timestamp,
        ]);
        $viewer = $this->makeUser(['relays.view']);

        $page = $this->actingAs($viewer)->get(route('admin.relays.index'))->assertOk();
        $page->assertSee('North branch')->assertSee('1.2.3.4')->assertSee('Online')->assertSee('data-relay-queue', false)->assertSee('1 d 1 h')->assertSee('5 MB')
            ->assertSee('data-relay-alert', false)->assertDontSee('data-new-relay', false);

        $this->actingAs($viewer)->post(route('admin.relays.store'), ['relay_id' => 'x', 'name' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.relays.revoke', ['relayId' => $relay->id]))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.relays.token', ['relayId' => $relay->id]))->assertForbidden();
        $this->assertSame(Relay::STATUS_ACTIVE, $relay->refresh()->status);
    }

    public function test_a_relay_that_stopped_sending_heartbeats_is_shown_as_such(): void
    {
        $this->relay('branch-quiet', null, ['name' => 'Quiet relay', 'last_seen_at' => now()->subHour()]);

        $this->actingAs($this->makeUser(['relays.view']))->get(route('admin.relays.index'))->assertOk()->assertSee('No heartbeat');
    }

    public function test_a_manager_registers_a_relay_and_gets_the_token_once(): void
    {
        $manager = $this->makeUser(['relays.view', 'relays.manage']);

        $response = $this->actingAs($manager)->followingRedirects()->post(route('admin.relays.store'), [
            'relay_id' => 'branch-east', 'name' => 'East branch', 'site' => 'East', 'url' => 'https://relay-east.school.example', 'notes' => 'rack 2',
            'client_cert_serial' => '0A:BC', 'client_cert_fingerprint' => 'AA:BB',
        ]);
        $response->assertOk()->assertSee('East branch')->assertSee('data-relay-token', false)->assertSee('dmsr_');

        $relay = Relay::query()->where('relay_id', 'branch-east')->firstOrFail();
        $this->assertSame(Relay::STATUS_PENDING, $relay->status);
        $this->assertSame('abc', $relay->client_cert_serial);
        $this->assertSame('aabb', $relay->client_cert_fingerprint);
        $this->assertSame($manager->id, (int) $relay->created_by);
        $this->assertSame(1, RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->count());

        // the token is shown once: a reload has no trace of it, and the database holds only its hash
        $this->actingAs($manager)->get(route('admin.relays.index'))->assertOk()->assertDontSee('dmsr_')->assertSee('Waiting for enrolment');
        $this->assertStringNotContainsString('dmsr_', json_encode(DB::table('relay_enrolment_tokens')->get()->all()));

        foreach (['relay.create', 'relay.token.create'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->where('entity_id', $relay->id)->where('actor_user_id', $manager->id)->exists(), $action);
        }
    }

    public function test_registering_validates_the_relay_id_and_rejects_duplicates(): void
    {
        $manager = $this->makeUser(['relays.manage']);
        $this->relay('branch-north');

        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'branch-north', 'name' => 'Dup'])->assertSessionHasErrors('relay_id');
        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'bad id!', 'name' => 'Bad'])->assertSessionHasErrors('relay_id');
        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'ok-id', 'name' => 'Ok', 'url' => 'not a url'])->assertSessionHasErrors('url');
        // Only http(s): an ftp:// address was registered (GUI test).
        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'ok-id', 'name' => 'Ok', 'url' => 'ftp://x'])->assertSessionHasErrors('url');
    }

    public function test_disable_enable_revoke_and_token_actions_are_audited(): void
    {
        [$relay] = $this->relay('branch-north');
        $manager = $this->makeUser(['relays.manage']);

        $this->actingAs($manager)->post(route('admin.relays.disable', ['relayId' => $relay->id]))->assertRedirect();
        $this->assertSame(Relay::STATUS_DISABLED, $relay->refresh()->status);
        $this->actingAs($manager)->post(route('admin.relays.enable', ['relayId' => $relay->id]))->assertRedirect();
        $this->assertSame(Relay::STATUS_ACTIVE, $relay->refresh()->status);

        $this->actingAs($manager)->post(route('admin.relays.token', ['relayId' => $relay->id]))->assertRedirect()->assertSessionHas('relay_token');
        $this->actingAs($manager)->post(route('admin.relays.token.revoke', ['relayId' => $relay->id]))->assertRedirect();
        $this->assertNull(RelayEnrolmentToken::query()->whereNull('revoked_at')->first());

        $this->actingAs($manager)->post(route('admin.relays.update', ['relayId' => $relay->id]), ['name' => 'Renamed', 'site' => 'West', 'url' => 'https://w.example'])->assertRedirect();
        $this->assertSame('Renamed', $relay->refresh()->name);

        $this->actingAs($manager)->post(route('admin.relays.revoke', ['relayId' => $relay->id]), ['reason' => 'machine retired'])->assertRedirect();
        $relay->refresh();
        $this->assertSame(Relay::STATUS_REVOKED, $relay->status);
        $this->assertSame('machine retired', $relay->revoked_reason);
        $this->assertNotNull($relay->revoked_at);

        // a revoked relay cannot be re-enabled or given a token
        $this->actingAs($manager)->post(route('admin.relays.enable', ['relayId' => $relay->id]))->assertRedirect();
        $this->assertSame(Relay::STATUS_REVOKED, $relay->refresh()->status);
        $this->actingAs($manager)->post(route('admin.relays.token', ['relayId' => $relay->id]))->assertSessionHasErrors('relay');

        foreach (['relay.disable', 'relay.enable', 'relay.token.create', 'relay.token.revoke', 'relay.update', 'relay.revoke'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->where('entity_id', $relay->id)->where('actor_user_id', $manager->id)->exists(), $action);
        }
    }

    public function test_the_navigation_entry_is_gated_by_the_relay_permissions(): void
    {
        $labels = fn (callable $can) => collect(AdminNavigation::visible($can, [], fn (string ...$p) => false))->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();

        $this->assertNotContains('relays', $labels(fn ($p) => false));
        $this->assertContains('relays', $labels(fn ($p) => (bool) array_intersect((array) $p, ['relays.view'])));
        $this->assertContains('relays', $labels(fn ($p) => (bool) array_intersect((array) $p, ['relays.manage'])));
        $this->assertContains('admin.relays.index', AdminNavigation::routeNames());
    }
}
