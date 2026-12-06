<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Support\Protection\Navigation;
use App\Support\Protection\PlainStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The task-first dashboard: Overview counts and tasks, five-item navigation, the plain status card and pending-restart notices.
 * Presentation only: the statuses themselves are tested elsewhere.
 */
class SimplifiedDashboardTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private function deferredCommand(Device $device, string $reason): void
    {
        $now = now();
        ProtectionCommand::query()->create([
            'id' => (string) Str::orderedUuid(), 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'set_mode', 'job_type' => 'protection_set_mode',
            'params' => ['mode' => 'frozen'], 'status' => 'succeeded', 'origin' => 'human', 'requested_by' => null, 'request_hash' => hash('sha256', $reason.$device->id),
            'created_at' => $now, 'updated_at' => $now, 'finished_at' => $now,
            'result_summary' => ['status' => 'success', 'restart' => ['requested' => 'now', 'scheduled' => false, 'deferred_reason' => $reason]],
        ]);
    }

    public function test_overview_shows_four_plain_counts_that_add_up_to_every_computer(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $this->deviceWithState('LAB-OK-1');
        $this->deviceWithState('LAB-OK-2');
        $this->deviceWithState('LAB-MAINT', ['display_status' => 'maintenance', 'effective_state' => 'maintenance']);
        $this->deviceWithState('LAB-OFF', ['display_status' => 'protected'], ['last_seen_at' => now()->subDays(3)]);
        $this->deviceWithState('LAB-BAD', ['display_status' => 'unprotected', 'effective_state' => 'unprotected']);

        $html = $this->get(route('admin.protection.overview'))->assertOk()->getContent();

        foreach (['In maintenance', 'Needs attention', 'Offline'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        // An offline PC is never counted as protected, even though its last report said so: 2 protected, not 3.
        foreach (['protected' => 2, 'maintenance' => 1, 'attention' => 1, 'offline' => 1] as $group => $count) {
            $this->assertMatchesRegularExpression('/data-count-group="'.$group.'".*?text-3xl[^>]*>'.$count.'</s', $html, $group);
        }
        $this->assertStringContainsString('data-needs-attention', $html);
        $this->assertStringContainsString('LAB-BAD', $html);
    }

    public function test_overview_task_buttons_follow_the_permissions(): void
    {
        $this->actingAs($this->makeUser(['protection.view']));
        $this->deviceWithState('LAB-1');
        $this->assertStringNotContainsString('data-overview-tasks', $this->get(route('admin.protection.overview'))->assertOk()->getContent());

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage']));
        $tech = $this->get(route('admin.protection.overview'))->assertOk()->getContent();
        foreach (['Restart PCs', 'Start maintenance', 'Refreeze', 'Install protection on a PC'] as $task) {
            $this->assertStringContainsString($task, $tech);
        }
        $this->assertStringNotContainsString('Get a recovery code', $tech);
    }

    public function test_navigation_has_five_items_and_every_page_stays_reachable_from_a_group(): void
    {
        $this->assertCount(5, Navigation::items());
        $reachable = [];
        foreach (Navigation::items() as $item) {
            $reachable[] = $item['route'];
            foreach ($item['children'] as $child) {
                $reachable[] = $child['route'];
            }
        }
        foreach (['overview', 'devices', 'groups', 'policies', 'volumes', 'storage', 'schedules', 'events', 'recovery', 'releases', 'reports', 'settings'] as $name) {
            $this->assertContains('admin.protection.'.$name, $reachable, $name);
        }

        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('Engine updates', $html);
        $this->assertStringContainsString('Protected drives', $html);
    }

    public function test_device_status_card_uses_plain_words_and_keeps_technical_details_closed(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage']));
        $device = $this->deviceWithState('LAB-PC-7', ['active_provider' => 'vhdx']);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('Protected: changes are erased at restart', $html);
        $this->assertStringContainsString('data-quick-action="maintenance_now"', $html);
        $this->assertMatchesRegularExpression('/<details class="pr-tech[^"]*"[^>]*>\s*<summary[^>]*>Protection engine and types/', $html);
        $this->assertDoesNotMatchRegularExpression('/<details class="pr-tech[^"]*"[^>]* open[^>]*>\s*<summary[^>]*>Protection engine and types/', $html);
    }

    public function test_only_a_confirmed_protected_status_says_protected(): void
    {
        foreach (['unprotected', 'pending_restart', 'offline', 'unknown', 'error', 'unsupported', 'maintenance'] as $status) {
            $this->assertStringNotContainsString('Protected', PlainStatus::headline($status));
        }
        $this->assertStringStartsWith('Protected', PlainStatus::headline('protected'));
        $this->assertSame('attention', PlainStatus::group('pending_restart'));
        $this->assertSame('offline', PlainStatus::group('offline'));
    }

    public function test_a_freeze_that_waits_for_a_restart_is_shown_as_refreeze_pending(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $device = $this->deviceWithState('LAB-PEND', ['display_status' => 'pending_restart', 'effective_state' => 'unprotected', 'requested_mode' => 'frozen', 'restart_required' => true]);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('Refreeze pending: applies at the next restart', $html);
        $this->assertStringNotContainsString('Protected: changes are erased', $html);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function deferrals(): array
    {
        return [
            'loop guard' => ['restart_loop_guard', 'restarted several times in the last hour'],
            'users' => ['users_signed_in', 'Waiting until nobody is signed in'],
            'executor' => ['executor_unavailable', 'restart helper was not available'],
        ];
    }

    /**
     * @dataProvider deferrals
     */
    public function test_a_command_whose_restart_was_not_scheduled_is_not_shown_as_a_plain_success(string $reason, string $text): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $device = $this->deviceWithState('LAB-WAIT', ['display_status' => 'pending_restart', 'requested_mode' => 'frozen', 'restart_required' => true]);
        $this->deferredCommand($device, $reason);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-status-waiting="'.$reason.'"', $html);
        $this->assertStringContainsString($text, $html);
        $this->assertStringContainsString('data-command-waiting="'.$reason.'"', $html);
        // The override is the normal Restart action with the force box ticked: it still goes through the review page.
        $this->assertStringContainsString('data-restart-override', $html);
        $this->assertStringContainsString('Restart now (override)', $html);
        $this->assertStringContainsString('name="force" value="1"', $html);
    }

    public function test_the_override_button_is_hidden_without_the_operate_permission(): void
    {
        $this->actingAs($this->makeUser(['protection.view']));
        $device = $this->deviceWithState('LAB-RO', ['display_status' => 'pending_restart', 'restart_required' => true]);
        $this->deferredCommand($device, 'restart_loop_guard');

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();

        $this->assertStringContainsString('data-status-waiting', $html);
        $this->assertStringNotContainsString('Restart now (override)', $html);
    }

    public function test_a_pending_restart_in_the_report_shows_waiting_for_restart_on_the_card_and_the_attention_list(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $device = $this->deviceWithState('LAB-PENDING', [
            'display_status' => 'pending_restart', 'requested_mode' => 'frozen', 'restart_required' => true, 'active_provider' => 'vhdx',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['pending_restart' => ['reason' => 'refreeze', 'blocked_by' => 'users_signed_in', 'since' => now()->subMinutes(5)->toIso8601String()]]]],
        ]);

        $card = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-status-waiting="users_signed_in"', $card);
        $this->assertStringContainsString('Waiting until nobody is signed in', $card);
        $this->assertStringContainsString('Restart now (override)', $card);
        $this->assertStringContainsString('name="force" value="1"', $card);

        $list = $this->get(route('admin.protection.overview'))->assertOk()->getContent();
        $this->assertStringContainsString('data-attention-waiting="users_signed_in"', $list);
        $this->assertStringContainsString('Restart now', $list);
    }

    public function test_a_restart_pending_error_code_is_a_known_warning_and_shows_waiting_for_restart(): void
    {
        $this->assertContains('restart_pending', \App\Services\Protection\ProtectionStatus::REPORT_ONLY_ERROR_CODES);
        $this->assertNotNull(\App\Support\Protection\ProtectionFormat::errorHint('restart_pending'));

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $device = $this->deviceWithState('LAB-ERR', [
            'display_status' => 'pending_restart', 'restart_required' => true,
            'errors' => [['code' => 'restart_pending', 'severity' => 'warning', 'message' => 'The PC must restart to finish refreeze.']],
        ]);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-status-waiting=""', $html);
        $this->assertStringContainsString('Waiting for restart', $html);
    }

    public function test_an_offline_pc_does_not_offer_a_restart(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $device = $this->deviceWithState('LAB-GONE', [
            'display_status' => 'pending_restart', 'restart_required' => true, 'active_provider' => 'vhdx',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['pending_restart' => ['reason' => 'refreeze', 'blocked_by' => 'restart_loop_guard']]]],
        ], ['last_seen_at' => now()->subDays(2)]);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-status-waiting="restart_loop_guard"', $html);
        $this->assertStringNotContainsString('Restart now (override)', $html);
    }
}
