<?php

namespace Tests\Feature\Relay;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesRelayFixtures;
use Tests\TestCase;

/** A rejected address on one relay's edit form shows its error (and the typed value) on that relay only, not on every card. */
class RelayEditErrorScopeTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesRelayFixtures;
    use RefreshDatabase;

    public function test_the_address_error_shows_only_on_the_relay_that_was_edited(): void
    {
        [$north] = $this->relay('branch-north', null, ['name' => 'North branch']);
        [$south] = $this->relay('branch-south', null, ['name' => 'South branch']);
        $manager = $this->makeUser(['relays.manage']);

        $this->actingAs($manager)->from(route('admin.relays.index'))
            ->post(route('admin.relays.update', ['relayId' => $north->id]), ['name' => 'North branch', 'url' => 'http://plain.example', 'edited_relay' => $north->id])
            ->assertSessionHasErrors('url');

        $html = $this->actingAs($manager)->get(route('admin.relays.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-field-error>The address devices use must start with https://'), 'the inline error appears once, on the edited relay');
        $this->assertStringContainsString('value="http://plain.example"', $html);
        $this->assertStringNotContainsString('value="http://plain.example" class="mt-1 w-full rounded border-slate-300 text-sm @', $html);
        $this->assertNotNull($south);
    }
}
