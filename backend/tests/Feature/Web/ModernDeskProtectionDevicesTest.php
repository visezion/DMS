<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * Modern view, Workstation Protection (computers, one PC, batch, review, recovery): the glass partials carry the same links, forms and
 * field names as the classic markup, which stays in the page and is hidden only in the modern view.
 */
class ModernDeskProtectionDevicesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private function fleet(): array
    {
        return [
            'protected' => $this->deviceWithState('PC-PROTECTED-1'),
            'maintenance' => $this->deviceWithState('PC-MAINT', ['effective_state' => 'maintenance', 'display_status' => 'maintenance', 'maintenance_phase' => 'executing']),
            'pending' => $this->deviceWithState('PC-RESTART', ['restart_required' => true, 'display_status' => 'pending_restart']),
            'error' => $this->deviceWithState('PC-ERROR', ['effective_state' => 'error', 'display_status' => 'error', 'overlay_status' => 'warning']),
            'offline' => $this->deviceWithState('PC-OFFLINE', [], ['last_seen_at' => now()->subHours(3)]),
        ];
    }

    public function test_the_computers_page_has_a_tile_per_pc_with_the_same_checkbox_name_and_status_links(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $fleet = $this->fleet();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.devices'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="devices"', $html);
        $this->assertStringContainsString('data-pd-tiles', $html);
        foreach ($fleet as $device) {
            $this->assertSame(1, preg_match_all('/data-pd-tile="'.$device->id.'"/', $html), $device->hostname);
            $this->assertStringContainsString('href="'.route('admin.protection.devices.show', ['deviceId' => $device->id]).'"', $html);
        }
        // Two sets of checkboxes (classic table, modern tiles) share one name; the script keeps exactly one set enabled.
        $this->assertSame(2 * count($fleet), preg_match_all('/<input type="checkbox" name="device_ids\[\]"/', $html));
        $this->assertSame(count($fleet), preg_match_all('/data-pd-tile="[^"]+"/', $html));
        foreach (['protected', 'maintenance', 'pending_restart', 'error', 'offline'] as $status) {
            $this->assertStringContainsString('data-pd-tab="'.$status.'"', $html);
        }
        $this->assertStringContainsString('data-pd-seg="protected"', $html);
        $this->assertStringContainsString('data-pd-sort="last_seen_at"', $html);
        // The bulk form, its action bar and the classic table are still there.
        $this->assertStringContainsString('id="bulk-devices"', $html);
        $this->assertStringContainsString('name="all_matching"', $html);
        $this->assertStringContainsString('data-pr-device-table', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-pd-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
    }

    public function test_one_pc_gets_the_machine_bay_and_keeps_every_action_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->deviceWithState('PC-BAY', ['restart_required' => true, 'display_status' => 'pending_restart']);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="device"', $html);
        $this->assertStringContainsString('data-pd-back', $html);
        $this->assertStringContainsString('data-pd-device-page', $html);
        // The classic status card, with its quick actions and its start form, is still in the page.
        $this->assertStringContainsString('data-device-status-card', $html);
        $this->assertStringContainsString('data-quick-action="restart"', $html);
        $this->assertStringContainsString('id="device-actions"', $html);
        $this->assertStringContainsString('name="op"', $html);
        $this->assertStringContainsString('id="native-wrap"', $html);
        $this->assertStringContainsString('experimental', $html);
    }

    public function test_a_batch_gets_a_delivery_receipt_and_keeps_its_commands(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        $a = $this->deviceWithState('PC-BATCH-1');
        $b = $this->deviceWithState('PC-BATCH-2');
        $batch = $this->makeBatch([$a->id, $b->id], $user);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.batches.show', $batch))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="batch"', $html);
        $this->assertStringContainsString('pb-ring', $html);
        $this->assertSame(2, preg_match_all('/data-command-row="/', $html));
        $this->assertStringContainsString('data-pd-status=', $html);
        $this->assertStringContainsString('data-pd-classic', $html);
    }

    public function test_the_review_page_gets_the_confirmation_sheet_and_keeps_its_safety_flow(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->deviceWithState('PC-REVIEW-1');
        $b = $this->deviceWithState('PC-REVIEW-2');

        $response = $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => 'discard_maintenance', 'device_ids' => [$a->id, $b->id]]);
        $token = substr((string) $response->headers->get('Location'), -40);
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.actions.review', $token))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="review"', $html);
        $this->assertStringContainsString('data-pd-target-count', $html);
        $this->assertStringContainsString('PC-REVIEW-1', $html);
        // A dangerous action still needs the password, the reason and the confirm button; nothing was sent by viewing it.
        $this->assertStringContainsString('action="'.route('admin.protection.actions.confirm', ['token' => $token]).'"', $html);
        $this->assertStringContainsString('name="reason"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('data-confirm-action', $html);
        $this->assertStringContainsString('data-review-targets data-pd-classic', $html);
        $this->assertSame(0, \App\Models\ProtectionCommand::query()->count());
    }

    public function test_the_recovery_page_gets_the_key_rack_and_keeps_its_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->fleet();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.protection.recovery'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="recovery"', $html);
        $this->assertSame(5, preg_match_all('/class="pr-key"/', $html));
        $this->assertStringContainsString('href="#approvals"', $html);
        $this->assertStringContainsString('action="'.route('admin.protection.recovery.respond').'"', $html);
        $this->assertStringContainsString('name="challenge"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('name="op" value="engine_uninstall"', $html);
    }

    public function test_the_recovery_response_keeps_the_code_panel_and_the_hide_button(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $device = $this->deviceWithState('LAB-PC-001', [
            'recovery_key_id' => 'key-1',
            'recovery_secret_encrypted' => Crypt::encryptString(base64_encode(implode('', array_map('chr', range(0, 31))))),
            'recovery_key_received_at' => now(),
        ]);

        $html = (string) $this->post(route('admin.protection.recovery.respond'), [
            'device' => 'LAB-PC-001', 'challenge' => '123-456-789', 'purpose' => 'thaw_next_restart', 'reason' => 'Technician locked out of the console',
        ])->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-pd="recovery-response"', $html);
        $this->assertSame(1, substr_count($html, '2687275063'));
        $this->assertStringContainsString('data-recovery-code-panel', $html);
        $this->assertStringContainsString('id="hide-recovery-code"', $html);
        $this->assertInstanceOf(Device::class, $device);
    }

    public function test_the_pages_are_translated_to_turkish(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        $this->fleet();
        $device = $this->deviceWithState('PC-TR', ['restart_required' => true, 'display_status' => 'pending_restart']);
        $batch = $this->makeBatch([$device->id], $user);
        $localizer = app(UiTextLocalizer::class);

        foreach ([
            route('admin.protection.devices'),
            route('admin.protection.devices.show', $device->id),
            route('admin.protection.batches.show', $batch),
            route('admin.protection.recovery'),
        ] as $url) {
            $en = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            // The "Select <hostname>" checkbox labels are translated at render time by UiText::t() (the classic table does the same); the overlay line is the classic detail section's.
            $missing = array_filter($localizer->untranslated($en, 'tr', ['DMS', 'PC']), fn ($text) => ! str_starts_with($text, 'Select PC-') && ! str_contains($text, ' used of '));
            $this->assertSame([], array_values($missing), $url);
        }

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.protection.devices'))->getContent();
        $this->assertStringContainsString('Sırala', $tr);
        $this->assertStringContainsString('Bu sayfadaki tüm cihazları seç', $tr);
    }
}
