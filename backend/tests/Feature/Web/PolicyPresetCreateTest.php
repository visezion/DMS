<?php

namespace Tests\Feature\Web;

use App\Models\Policy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Creating a policy from a preset opens it with the preset's rule filled in (it used to come back with no rule). */
class PolicyPresetCreateTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_create_form_carries_the_chosen_preset(): void
    {
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('name="preset" id="policy-preset"', $html);
        $this->assertStringContainsString("presetInput.value = item.key || ''", $html);
        $this->assertStringContainsString("if (presetInput) presetInput.value = '';", $html);
    }

    public function test_a_policy_made_from_a_preset_opens_with_that_preset(): void
    {
        $response = $this->actingAs($this->makeSuperAdmin())->from(route('admin.policies'))->post(route('admin.policies.create'), [
            'name' => 'Disable Control Panel', 'slug' => 'disable-control-panel', 'category' => 'security', 'preset' => 'disable_control_panel',
        ]);
        $policy = Policy::query()->where('slug', 'disable-control-panel')->firstOrFail();
        $response->assertRedirect(route('admin.policies.show', $policy->id).'?preset=disable_control_panel#publish-version');
        $response->assertSessionHas('status', 'Policy created. The rule of the preset is filled in below: choose where it goes, then publish the version.');
        $this->assertArrayNotHasKey('preset', $policy->getAttributes());

        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $policy->id).'?preset=disable_control_panel')->assertOk()->getContent();
        $this->assertStringContainsString("new URLSearchParams(window.location.search).get('preset')", $html);
    }

    public function test_a_blank_policy_still_returns_to_the_list(): void
    {
        $this->actingAs($this->makeSuperAdmin())->from(route('admin.policies'))->post(route('admin.policies.create'), [
            'name' => 'Blank', 'slug' => 'blank', 'category' => 'security', 'preset' => '',
        ])->assertRedirect(route('admin.policies'))->assertSessionHas('status', 'Policy created.');
    }

    public function test_a_bad_preset_key_is_refused(): void
    {
        $this->actingAs($this->makeSuperAdmin())->from(route('admin.policies'))->post(route('admin.policies.create'), [
            'name' => 'X', 'slug' => 'x-policy', 'category' => 'security', 'preset' => '"><script>',
        ])->assertRedirect(route('admin.policies'))->assertSessionHasErrors('preset');
        $this->assertSame(0, Policy::query()->where('slug', 'x-policy')->count());
    }

    public function test_deleting_a_policy_from_its_own_page_returns_to_the_list(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->from(route('admin.policies'))->post(route('admin.policies.create'), ['name' => 'Gone', 'slug' => 'gone-policy', 'category' => 'security']);
        $policy = Policy::query()->where('slug', 'gone-policy')->firstOrFail();
        $this->actingAs($admin)->from(route('admin.policies.show', $policy->id))->delete(route('admin.policies.delete', $policy->id))
            ->assertRedirect(route('admin.policies'))->assertSessionHas('status', 'Policy deleted.');
        $this->assertNull(Policy::query()->find($policy->id));
    }
}
