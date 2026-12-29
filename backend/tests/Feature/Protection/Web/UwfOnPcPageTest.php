<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * Microsoft UWF on the PC page: a PC that UWF can protect is told how, a PC without any protection type is not offered Refreeze, a
 * PC that UWF protects is not offered (and cannot get) DMS Native Protection on top, and its page does not show the Native card.
 */
class UwfOnPcPageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage']);
        $this->actingAs($this->manager);
    }

    private function uwfCapable(string $reason = 'feature_not_installed'): Device
    {
        return $this->deviceWithState('EDU-PC-01', [
            'active_provider' => null, 'requested_mode' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected', 'engine_version' => '0.7.4',
            'providers' => [['id' => 'uwf', 'available' => $reason === 'ok', 'reason' => $reason, 'details' => ['edition_id' => 'Education']]],
        ]);
    }

    private function uwfProtected(): Device
    {
        return $this->deviceWithState('EDU-PC-02', [
            'active_provider' => 'uwf', 'effective_state' => 'protected', 'display_status' => 'protected', 'engine_version' => '0.7.4',
            'providers' => [
                ['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => []],
                ['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['implemented' => true]],
            ],
        ]);
    }

    private function passingPreflight(Device $device): void
    {
        ProtectionCommand::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id,
            'action' => 'native_preflight', 'job_type' => 'protection_native_preflight', 'params' => [], 'origin' => 'human',
            'request_hash' => hash('sha256', Str::random()), 'status' => 'succeeded', 'finished_at' => now(), 'target_scope' => [],
            'result_summary' => ['status' => 'success', 'native' => ['checks' => [['id' => 'free_space', 'status' => 'pass', 'detail' => 'ok']], 'can_convert' => true, 'estimate' => ['temp_mb' => 20480, 'minutes' => 40]]],
        ]);
    }

    private function start(string $op, array $deviceIds, array $extra = []): TestResponse
    {
        return $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), array_merge(['op' => $op, 'device_ids' => $deviceIds], $extra));
    }

    public function test_a_pc_that_uwf_can_protect_is_told_to_assign_the_uwf_policy_and_is_not_offered_refreeze(): void
    {
        foreach (['feature_not_installed', 'ok'] as $reason) {
            $device = $this->uwfCapable($reason);
            $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
                ->assertSee('data-uwf-ready', false)
                ->assertSee('Assign the policy "Microsoft UWF: Freeze C:" to this PC or to its group.', false)
                ->assertSee('Nothing protects this PC yet.')
                ->assertDontSee('Refreeze (restarts the PC)');
            $device->delete();
        }
    }

    public function test_a_pc_whose_edition_has_no_uwf_gets_no_uwf_card(): void
    {
        $device = $this->deviceWithState('PRO-PC-01', [
            'active_provider' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected', 'engine_version' => '0.7.4',
            'providers' => [['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => ['edition_id' => 'Professional']]],
        ]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-uwf-ready', false);
    }

    public function test_a_pc_that_uwf_protects_cannot_get_native_protection_on_top(): void
    {
        $device = $this->uwfProtected();
        $this->passingPreflight($device);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-block-code="other_provider_active"', false)
            ->assertSee('Microsoft UWF already protects this PC.')
            ->assertDontSee('data-uwf-ready', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/data-native-install="convert"[^>]*disabled/', $html);
        // The Native card is folded on a UWF PC and the "Install protection" shortcut is gone.
        $this->assertDoesNotMatchRegularExpression('/id="native-wrap"[^>]*\sopen[\s>]/', $html);
        $this->assertStringNotContainsString('href="#native-protection"', $html);

        // The server refuses it too, whatever the page shows.
        $response = $this->start('native_install', [$device->id], ['mode' => 'convert']);
        $response->assertRedirect();
        $this->assertSame(0, ProtectionCommand::query()->where('action', 'native_install')->count());
    }
}
