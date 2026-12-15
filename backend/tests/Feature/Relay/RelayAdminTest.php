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

    public function test_a_malformed_client_certificate_serial_or_fingerprint_is_rejected(): void
    {
        $manager = $this->makeUser(['relays.view', 'relays.manage']);

        $this->actingAs($manager)->post(route('admin.relays.store'), [
            'relay_id' => 'qa-relay', 'name' => 'QA', 'client_cert_serial' => 'zz', 'client_cert_fingerprint' => 'zz',
        ])->assertSessionHasErrors(['client_cert_serial', 'client_cert_fingerprint']);
        $this->assertFalse(Relay::query()->where('relay_id', 'qa-relay')->exists());

        $this->actingAs($manager)->post(route('admin.relays.store'), [
            'relay_id' => 'qa-relay', 'name' => 'QA', 'client_cert_serial' => '0a:bc', 'client_cert_fingerprint' => str_repeat('ab', 31),
        ])->assertSessionHasErrors(['client_cert_fingerprint'])->assertSessionDoesntHaveErrors(['client_cert_serial']);
    }

    public function test_a_manager_registers_a_relay_and_gets_the_token_once(): void
    {
        $manager = $this->makeUser(['relays.view', 'relays.manage']);

        $response = $this->actingAs($manager)->followingRedirects()->post(route('admin.relays.store'), [
            'relay_id' => 'branch-east', 'name' => 'East branch', 'site' => 'East', 'url' => 'https://relay-east.school.example', 'notes' => 'rack 2',
            'client_cert_serial' => '0A:BC', 'client_cert_fingerprint' => implode(':', array_fill(0, 32, 'AA')),
        ]);
        $response->assertOk()->assertSee('East branch')->assertSee('data-relay-token', false)->assertSee('dmsr_');

        $relay = Relay::query()->where('relay_id', 'branch-east')->firstOrFail();
        $this->assertSame(Relay::STATUS_PENDING, $relay->status);
        $this->assertSame('abc', $relay->client_cert_serial);
        $this->assertSame(str_repeat('aa', 32), $relay->client_cert_fingerprint);
        $this->assertSame($manager->id, (int) $relay->created_by);
        $this->assertSame(1, RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->count());

        // the token is shown once: a reload has no trace of it, and the database holds only its hash
        $this->actingAs($manager)->get(route('admin.relays.index'))->assertOk()->assertDontSee('dmsr_')->assertSee('Waiting for enrollment');
        $this->assertStringNotContainsString('dmsr_', json_encode(DB::table('relay_enrolment_tokens')->get()->all()));

        foreach (['relay.create', 'relay.token.create'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->where('entity_id', $relay->id)->where('actor_user_id', $manager->id)->exists(), $action);
        }
    }

    public function test_updating_a_relay_validates_the_serial_and_fingerprint_and_normalises_them(): void
    {
        [$relay] = $this->relay('branch-north');
        $manager = $this->makeUser(['relays.manage']);
        $url = route('admin.relays.update', ['relayId' => $relay->id]);

        $this->actingAs($manager)->post($url, ['name' => 'North', 'client_cert_serial' => 'zz', 'client_cert_fingerprint' => 'zz'])
            ->assertSessionHasErrors(['client_cert_serial', 'client_cert_fingerprint']);

        $this->actingAs($manager)->post($url, ['name' => 'North', 'client_cert_serial' => '0A:BC', 'client_cert_fingerprint' => implode(':', array_fill(0, 32, 'AA'))])
            ->assertSessionHasNoErrors();
        $relay->refresh();
        $this->assertSame('abc', $relay->client_cert_serial);
        $this->assertSame(str_repeat('aa', 32), $relay->client_cert_fingerprint);
    }

    public function test_the_turkish_validation_message_names_the_field_in_turkish(): void
    {
        $manager = $this->makeUser(['relays.manage']);

        $this->actingAs($manager)->withSession(['locale' => 'tr'])->post(route('admin.relays.store'), ['relay_id' => 'x'])
            ->assertSessionHasErrors('name');
        $message = session('errors')->first('name');
        $this->assertStringContainsString('zorunludur', $message);
        $this->assertStringNotContainsString('name', $message);
    }

    public function test_the_sealed_agent_page_is_turkish_without_the_english_label(): void
    {
        $viewer = $this->makeSuperAdmin();
        $html = (string) $this->actingAs($viewer)->withSession(['locale' => 'tr'])->get(route('admin.imaging.sealed'))->assertOk()->getContent();
        $this->assertStringNotContainsString('(agent ', $html);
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

    public function test_the_address_must_be_https_with_a_host(): void
    {
        $manager = $this->makeUser(['relays.manage']);
        foreach (['http://foo', 'http://relay.example', 'https://', 'ftp://x'] as $bad) {
            $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'ok-id', 'name' => 'Ok', 'url' => $bad])->assertSessionHasErrors('url');
        }
        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'ok-id', 'name' => 'Ok', 'url' => 'https://relay.example'])->assertSessionHasNoErrors();
    }

    public function test_only_a_revoked_relay_can_be_removed_and_its_id_is_then_free_and_the_removal_is_audited(): void
    {
        [$relay] = $this->relay('branch-gone');
        $manager = $this->makeUser(['relays.manage']);
        $url = route('admin.relays.remove', ['relayId' => $relay->id]);

        $this->actingAs($manager)->post($url)->assertSessionHasErrors('relay');
        $this->assertNotNull(Relay::query()->find($relay->id));

        $this->actingAs($manager)->post(route('admin.relays.revoke', ['relayId' => $relay->id]), ['reason' => 'retired']);
        $this->actingAs($manager)->get(route('admin.relays.index'))->assertSee('data-relay-remove', false);
        $this->actingAs($manager)->post($url)->assertSessionHas('status');
        $this->assertNull(Relay::query()->find($relay->id));
        $this->assertTrue(AuditLog::query()->where('action', 'relay.remove')->exists());

        $this->actingAs($manager)->post(route('admin.relays.store'), ['relay_id' => 'branch-gone', 'name' => 'Again'])->assertSessionHasNoErrors();
        $this->actingAs($this->makeUser(['relays.view']))->post($url)->assertForbidden();
    }
}
