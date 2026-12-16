<?php

namespace Tests\Feature\Protection\Web;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * DMS Native Protection (experimental) on the pages: the Device Detail section (check, results, install buttons, approval,
 * progress, recovery boot, uninstall), the confirmation screen, the polling endpoint and the fleet actions.
 */
class NativeInstallPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private const SHA = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage']);
        $this->actingAs($this->manager);
    }

    private function pc(string $name = 'LAB-PC-001', array $state = []): Device
    {
        return $this->deviceWithState($name, array_merge(['active_provider' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected', 'providers' => [], 'engine_version' => '0.6.5-preview'], $state));
    }

    private function protectedPc(string $name = 'LAB-PC-002'): Device
    {
        return $this->deviceWithState($name, [
            'active_provider' => 'vhdx',
            'providers' => [['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['native_boot' => true]]],
            'boot' => ['provider' => 'vhdx', 'booted_from' => 'child_a', 'session' => 'frozen', 'next_boot' => 'child_b', 'next_child_ready' => true, 'host_free_mb' => 48000],
        ]);
    }

    /** Stores a finished pre-flight the way the job lifecycle does. */
    private function storePreflight(Device $device, array $checks, bool $canConvert, string $status = 'succeeded', array $estimate = ['temp_mb' => 20480, 'minutes' => 40]): ProtectionCommand
    {
        return ProtectionCommand::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id,
            'action' => 'native_preflight', 'job_type' => 'protection_native_preflight', 'params' => [], 'origin' => 'human',
            'request_hash' => hash('sha256', Str::random()), 'status' => $status, 'finished_at' => now(), 'target_scope' => [],
            'result_summary' => ['status' => 'success', 'native' => ['checks' => $checks, 'can_convert' => $canConvert, 'estimate' => $estimate]],
        ]);
    }

    private function passing(Device $device): ProtectionCommand
    {
        return $this->storePreflight($device, [
            ['id' => 'bitlocker', 'status' => 'pass', 'detail' => 'BitLocker is off on C:.'],
            ['id' => 'free_space', 'status' => 'pass', 'detail' => '180 GB free, 62 GB needed.'],
            ['id' => 'fast_startup', 'status' => 'warn', 'detail' => 'Fast Startup will be turned off.'],
        ], true);
    }

    private function start(string $op, array $deviceIds, array $extra = []): TestResponse
    {
        return $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), array_merge(['op' => $op, 'device_ids' => $deviceIds], $extra));
    }

    private function token(TestResponse $response): string
    {
        $response->assertRedirect();
        $this->assertMatchesRegularExpression('#/actions/review/[A-Za-z0-9]{40}$#', (string) $response->headers->get('Location'));

        return substr((string) $response->headers->get('Location'), -40);
    }

    private function confirm(string $token, array $input): TestResponse
    {
        return $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), $input);
    }

    /** The written confirmations of an install, plus the admin's own password (the one confirmation that replaced the second person). */
    private function acks(): array
    {
        return ['ack_backup' => '1', 'ack_bitlocker' => '1', 'ack_experimental' => '1', 'confirm_password' => 'password'];
    }

    // ------------------------------------------------------------------------------------------------
    // Device Detail: a PC without a layout
    // ------------------------------------------------------------------------------------------------

    public function test_an_unchecked_pc_offers_the_check_and_keeps_install_disabled(): void
    {
        $device = $this->pc();

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-card', false)
            ->assertSee('Install DMS Native Protection on this PC')
            ->assertSee('Experimental: test on a spare lab PC with a full disk backup first.')
            ->assertSee('data-native-check', false)
            ->assertSee('Check this PC')
            ->assertSee('not checked yet')
            ->assertSee('Install (convert this PC)')
            ->assertSee('Install from image')
            ->getContent();

        $this->assertMatchesRegularExpression('/data-native-install="convert"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/data-native-install="image"[^>]*disabled/', $html);
        $this->assertStringContainsString('preflight_missing', $html);
    }

    public function test_the_check_button_runs_the_preflight_job_at_once(): void
    {
        $device = $this->pc();

        $this->start('native_preflight', [$device->id])->assertRedirect();

        $command = ProtectionCommand::query()->firstOrFail();
        $this->assertSame('native_preflight', $command->action);
        $this->assertSame('queued', $command->status);
        $this->assertSame('protection_native_preflight', DmsJob::query()->firstOrFail()->job_type);

        $page = $this->get(route('admin.protection.devices.show', $device->id))->assertOk();
        $page->assertSee('Checking...')->assertSee('data-native-poll', false);
    }

    public function test_a_passing_preflight_shows_the_table_and_enables_both_install_buttons(): void
    {
        $device = $this->pc();
        $this->passing($device);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('ready to install')
            ->assertSee('data-native-checks', false)
            ->assertSee('BitLocker')
            ->assertSee('BitLocker is off on C:.')
            ->assertSee('Fast Startup will be turned off.')
            ->assertSee('2 passed, 1 warning(s), 0 failed.')
            ->assertSee('about 40 minutes')
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/data-native-install="convert"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-native-install="image"[^>]*disabled/', $html);
    }

    public function test_a_failing_preflight_explains_why_and_blocks_the_install(): void
    {
        $device = $this->pc();
        $this->storePreflight($device, [['id' => 'bitlocker', 'status' => 'fail', 'detail' => 'BitLocker is on for C:. Turn it off first.']], false);

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('not ready')
            ->assertSee('BitLocker is on for C:. Turn it off first.')
            ->assertSee('data-block-code="preflight_failed"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/data-native-install="convert"[^>]*disabled/', $html);
        // The server refuses it as well, whatever the buttons say.
        $this->start('native_install', [$device->id], ['mode' => 'convert'])->assertRedirect();
        $token = $this->token($this->start('native_install', [$device->id], ['mode' => 'convert']));
        $this->confirm($token, ['mode' => 'convert', 'restart_when' => 'none'] + $this->acks());
        $this->assertSame(0, ProtectionCommand::query()->where('action', 'native_install')->count());
        $this->assertSame('preflight_failed', session('protection_batch')['skipped'][0]['code']);
    }

    public function test_a_pc_without_the_engine_is_told_to_deploy_it_first(): void
    {
        $device = $this->pc('NO-ENGINE', ['engine_installed' => false, 'engine_version' => null]);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertSee('data-native-engine-missing', false);
    }

    public function test_view_only_users_see_the_results_but_no_action_buttons(): void
    {
        $device = $this->pc();
        $this->passing($device);
        $this->actingAs($this->makeUser(['protection.view']));

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-checks', false)
            ->assertDontSee('data-native-check ', false)
            ->assertDontSee('data-native-install="convert"', false)
            ->assertSee('Installing needs the protection.manage permission');
        $this->get(route('admin.protection.devices.native', $device->id))->assertOk();
    }

    // ------------------------------------------------------------------------------------------------
    // Confirmation screen, approval, outcome
    // ------------------------------------------------------------------------------------------------

    public function test_the_confirmation_screen_says_exactly_what_happens(): void
    {
        $device = $this->pc();
        $this->passing($device);

        $token = $this->token($this->start('native_install', [$device->id], ['mode' => 'convert']));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('Experimental: test on a spare lab PC with a full disk backup first.')
            ->assertSee('What will happen on each PC')
            ->assertSee('The original Windows is kept.', false)
            ->assertSee('recovery system')
            ->assertSee('BitLocker is turned off')
            ->assertSee('about 40 minutes')
            ->assertSee('temporary, plus the new disk')
            ->assertSee('The PC restarts and from then on boots from the protected disk.')
            ->assertSee('1 of 1')
            ->assertSee('confirm it with your own password')
            ->assertSee('name="confirm_password"', false)
            ->assertSee('name="ack_backup"', false)
            ->assertDontSee('data-native-waves', false);
    }

    public function test_the_install_needs_the_written_confirmations_and_an_image_reference_in_image_mode(): void
    {
        $device = $this->pc();
        $this->passing($device);
        $token = $this->token($this->start('native_install', [$device->id], ['mode' => 'convert']));

        $this->confirm($token, ['mode' => 'convert', 'restart_when' => 'none'])->assertSessionHasErrors(['ack_backup', 'ack_bitlocker', 'ack_experimental']);
        $this->confirm($token, ['mode' => 'image', 'restart_when' => 'none'] + $this->acks())->assertSessionHasErrors(['image_url', 'image_sha256']);
        $this->confirm($token, ['mode' => 'image', 'restart_when' => 'none', 'image_url' => 'https://lab/x.wim', 'image_sha256' => 'short'] + $this->acks())->assertSessionHasErrors(['image_sha256']);
        $this->confirm($token, ['mode' => 'convert', 'restart_when' => 'none', 'wave_size' => '3'] + $this->acks())->assertSessionHasErrors(['wave_gap_minutes']);
        $this->assertSame(0, ProtectionCommand::query()->where('action', 'native_install')->count());
    }

    public function test_confirming_with_the_password_sends_the_install_at_once_and_the_page_shows_progress_and_the_outcome(): void
    {
        $device = $this->pc();
        $this->passing($device);
        $token = $this->token($this->start('native_install', [$device->id], ['mode' => 'convert']));
        $input = ['mode' => 'convert', 'restart_when' => 'if_no_users', 'restart_delay' => '120', 'restart_message' => 'Installing', 'fixed_vhdx' => '1', 'reason' => 'Lab PC 1'] + $this->acks();

        // A missing or wrong password sends nothing.
        $this->confirm($token, array_diff_key($input, ['confirm_password' => 1]))->assertSessionHasErrors('confirm_password');
        $this->confirm($token, ['confirm_password' => 'not-my-password'] + $input)->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, ProtectionCommand::query()->where('action', 'native_install')->count());
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_native_install')->count());

        $this->confirm($token, $input)->assertSessionHasNoErrors();

        $flash = session('protection_batch');
        $this->assertSame('queued', $flash['status']);
        $command = ProtectionCommand::query()->where('action', 'native_install')->firstOrFail();
        $this->assertSame('queued', $command->status);
        $this->assertSame(['mode' => 'convert', 'fixed_vhdx' => true, 'restart' => ['when' => 'if_no_users', 'delay_seconds' => 120, 'message' => 'Installing']], $command->params);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_native_install')->count());
        $this->assertSame('approved', ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail()->status);
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'protection.native_install.confirmed')->where('actor_user_id', $this->manager->id)->exists());

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-native-progress', false)
            ->assertSee('Waiting for the PC to pick the job up');

        // Running: progress from the events, shown in the page and on the polling endpoint.
        $command->refresh()->forceFill(['status' => 'running'])->save();
        ProtectionEvent::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'engine_event_id' => (string) Str::uuid(),
            'type' => 'native_install_progress', 'severity' => 'info', 'source' => 'engine', 'details' => ['phase' => 'capture', 'percent' => 42],
            'occurred_at' => now()->addSecond(), 'received_at' => now(),
        ]);
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('Running on the PC')
            ->assertSee('Copying Windows into an image')
            ->assertSee('42%')
            ->assertSee('aria-valuenow="42"', false)
            ->assertSee('data-native-poll', false);
        $this->getJson(route('admin.protection.devices.native', $device->id))->assertOk()
            ->assertJsonPath('install.state', 'running')
            ->assertJsonPath('install.phase', 'capture')
            ->assertJsonPath('install.percent', 42)
            ->assertJsonPath('active', true);

        // Finished.
        $command->forceFill(['status' => 'succeeded', 'finished_at' => now(), 'result_summary' => ['native' => ['restart_scheduled' => true]]])->save();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('The install finished on the PC.')
            ->assertSee('The PC is restarting into the protected disk.')
            ->assertSee('aria-valuenow="100"', false)
            ->assertDontSee('data-native-poll', false);

        // Failed instead.
        $command->forceFill(['status' => 'failed', 'error_code' => 'state_conflict', 'result_summary' => ['message' => 'BitLocker is on for C:.']])->save();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('The install did not finish.')
            ->assertSee('BitLocker is on for C:.')
            ->assertSee('leaves the PC exactly as it was');
    }

    public function test_image_mode_carries_the_image_reference_into_the_command(): void
    {
        $device = $this->pc();
        $this->passing($device);
        $token = $this->token($this->start('native_install', [$device->id], ['mode' => 'image']));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('name="image_url"', false)->assertSee('downloads the Windows image you name');
        $this->confirm($token, ['mode' => 'image', 'image_url' => 'https://lab.example/win11.wim', 'image_sha256' => strtoupper(self::SHA), 'image_index' => '2', 'restart_when' => 'none'] + $this->acks())->assertSessionHasNoErrors();

        $params = ProtectionCommand::query()->where('action', 'native_install')->firstOrFail()->params;
        $this->assertSame(['url' => 'https://lab.example/win11.wim', 'sha256' => self::SHA, 'index' => 2], $params['image']);
    }

    // ------------------------------------------------------------------------------------------------
    // A protected PC: recovery boot and uninstall
    // ------------------------------------------------------------------------------------------------

    public function test_a_protected_pc_offers_recovery_boot_and_uninstall_and_no_install(): void
    {
        $device = $this->protectedPc();

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('Manage DMS Native Protection on this PC')
            ->assertSee('Recovery boot (once)')
            ->assertSee('Uninstall DMS Native Protection')
            ->assertDontSee('data-native-install="convert"', false);
    }

    public function test_recovery_boot_asks_for_the_restart_timing_then_dispatches_the_exact_payload(): void
    {
        $device = $this->protectedPc();
        $token = $this->token($this->start('native_boot_once', [$device->id]));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('data-restart-timing', false)->assertSee('The PC is not protected while it runs the recovery system, and DMS cannot reach it there')->assertSee('Someone has to restart the PC locally');
        $this->confirm($token, ['restart_when' => 'none'])->assertSessionHasNoErrors();

        $job = DmsJob::query()->where('job_type', 'protection_native_boot_once')->firstOrFail();
        $command = ProtectionCommand::query()->firstOrFail();
        $this->assertSame(['target' => 'service-os', 'command_id' => $command->id], $job->payload);
    }

    public function test_a_pc_that_went_silent_right_after_a_recovery_boot_is_shown_as_probably_in_the_recovery_system(): void
    {
        $device = $this->protectedPc();
        $finished = now()->subMinutes(90);
        $command = ProtectionCommand::query()->create([
            'device_id' => $device->id, 'action' => 'native_boot_once', 'job_type' => 'protection_native_boot_once',
            'status' => ProtectionCommand::STATUS_SUCCEEDED, 'finished_at' => $finished, 'origin' => 'human',
        ]);

        // Silent since two minutes after the command (longer ago than the offline limit): the original Windows does not run the agent.
        $device->forceFill(['last_seen_at' => $finished->copy()->addMinutes(2)])->save();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-recovery-boot-silent', false)
            ->assertSee('Offline: probably running the recovery system')
            ->assertSee('restart the PC locally (at the PC or through Remote Desktop)');

        // It checked in long after the recovery boot and then went offline for another reason: the ordinary offline advice.
        $device->forceFill(['last_seen_at' => $finished->copy()->addMinutes(35)])->save();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertDontSee('data-recovery-boot-silent', false)
            ->assertSee('Switch the PC on and connect it to the network');

        // Online again: no recovery hint at all.
        $device->forceFill(['last_seen_at' => now()])->save();
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-recovery-boot-silent', false);
        $this->assertNotNull($command->id);
    }

    public function test_a_pending_install_is_approved_with_the_requesters_own_password(): void
    {
        $device = $this->pc();
        $this->passing($device);
        // Left pending by an earlier version: submitted without the password confirmation.
        app(\App\Services\Protection\ProtectionCommandService::class)->submit(new \App\Services\Protection\CommandSubmission(
            action: 'native_install', params: ['mode' => 'convert'], deviceIds: [$device->id], reason: 'Spare lab PC', requestedBy: $this->manager->id,
        ));
        $command = ProtectionCommand::query()->where('action', 'native_install')->firstOrFail();
        $this->assertSame('pending_approval', $command->status);
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertSee('Waiting for approval')->assertSee('Nothing has been sent to the PC.');
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();

        $this->post(route('admin.protection.approvals.approve', $approval->id), ['note' => 'backup taken'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending_approval', $command->fresh()->status);
        $this->post(route('admin.protection.approvals.approve', $approval->id), ['note' => 'backup taken', 'confirm_password' => 'password'])->assertSessionHasNoErrors()->assertSessionMissing('protection_error');

        $this->assertSame('queued', $command->fresh()->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_native_install')->count());
    }

    public function test_uninstall_needs_a_reason_and_the_admins_password_and_then_runs_at_once(): void
    {
        $device = $this->protectedPc();
        $token = $this->token($this->start('native_uninstall', [$device->id]));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('confirm it with your own password')->assertSee('name="confirm_password"', false);
        $this->confirm($token, ['reason' => '', 'confirm_password' => 'password'])->assertSessionHasErrors('reason');
        $this->confirm($token, ['reason' => 'Returning the PC to class use'])->assertSessionHasErrors('confirm_password');
        $this->confirm($token, ['reason' => 'Returning the PC to class use', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_native_uninstall')->count());

        $this->confirm($token, ['reason' => 'Returning the PC to class use', 'confirm_password' => 'password'])->assertSessionHasNoErrors();

        $this->assertSame('queued', session('protection_batch')['status']);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_native_uninstall')->count());
    }

    public function test_uninstall_and_recovery_boot_are_skipped_on_a_pc_without_the_layout(): void
    {
        $device = $this->pc();
        $token = $this->token($this->start('native_boot_once', [$device->id]));
        $this->confirm($token, ['restart_when' => 'none']);

        $this->assertSame('native_layout_missing', session('protection_batch')['skipped'][0]['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Permissions and fleet
    // ------------------------------------------------------------------------------------------------

    public function test_the_controller_checks_the_permission_of_each_native_action(): void
    {
        $device = $this->pc();
        $this->passing($device);
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));

        $this->start('native_preflight', [$device->id])->assertRedirect();
        $this->start('native_install', [$device->id], ['mode' => 'convert'])->assertForbidden();
        $this->start('native_uninstall', [$device->id])->assertForbidden();
        $this->actingAs($this->makeUser(['protection.view']));
        $this->start('native_preflight', [$device->id])->assertForbidden();
    }

    public function test_the_action_picker_offers_the_native_group_by_permission(): void
    {
        $this->pc();
        $this->get(route('admin.protection.devices'))->assertOk()
            ->assertSee('DMS Native Protection (experimental)')
            ->assertSee('Check PC for DMS Native Protection')
            ->assertSee('Install DMS Native Protection')
            ->assertSee('Recovery boot (once)');

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $this->get(route('admin.protection.devices'))->assertOk()
            ->assertSee('Check PC for DMS Native Protection')
            ->assertDontSee('Install DMS Native Protection');
    }

    public function test_a_fleet_preflight_and_a_staged_install_reuse_the_bulk_flow(): void
    {
        $devices = [];
        foreach (['L4-01', 'L4-02', 'L4-03', 'L4-04'] as $name) {
            $devices[] = $this->pc($name);
        }
        $group = $this->makeGroup(array_map(fn ($d) => $d->id, $devices), 'Lab 4');
        // Three passed their check, one did not.
        foreach (array_slice($devices, 0, 3) as $d) {
            $this->passing($d);
        }
        $this->storePreflight($devices[3], [['id' => 'bitlocker', 'status' => 'fail', 'detail' => 'BitLocker is on.']], false);

        // Bulk preflight: the review comes first, then every device gets its own job.
        $preflightToken = $this->token($this->from(route('admin.protection.groups.show', $group->id))->post(route('admin.protection.actions.start'), ['op' => 'native_preflight', 'device_ids' => array_map(fn ($d) => $d->id, $devices)]));
        $before = ProtectionCommand::query()->where('action', 'native_preflight')->where('status', 'queued')->count();
        $this->post(route('admin.protection.actions.confirm', ['token' => $preflightToken]), ['reason' => 'fleet check'])->assertRedirect();
        $this->assertSame(4, ProtectionCommand::query()->where('action', 'native_preflight')->where('status', 'queued')->count() - $before);

        // Staged install: the review shows the waves block and which PCs are skipped.
        $token = $this->token($this->start('native_install', array_map(fn ($d) => $d->id, $devices), ['mode' => 'convert']));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('data-native-waves', false)
            ->assertSee('3 of 4')
            ->assertSee('1 of these PCs will be skipped')
            ->assertSee('L4-04');
        $this->confirm($token, ['mode' => 'convert', 'restart_when' => 'none', 'wave_size' => '2', 'wave_gap_minutes' => '45'] + $this->acks())->assertSessionHasNoErrors();

        $flash = session('protection_batch');
        $this->assertSame(3, $flash['summary']['created']);
        $this->assertSame(1, $flash['summary']['skipped']);
        $this->assertSame('preflight_failed', $flash['skipped'][0]['code']);
        $this->assertSame(3, ProtectionCommand::query()->where('action', 'native_install')->where('status', 'queued')->count());
        $this->assertSame(['wave_size' => 2, 'wave_gap_minutes' => 45], collect(ProtectionCommand::query()->where('action', 'native_install')->firstOrFail()->target_scope['delivery'])->only(['wave_size', 'wave_gap_minutes'])->all());
    }

    public function test_the_command_history_names_the_native_actions(): void
    {
        $device = $this->pc();
        $this->start('native_preflight', [$device->id])->assertRedirect();

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('Native Protection check')
            ->assertSee('Check whether this PC can be converted');
        $this->assertSame('native_preflight', ProtectionCommand::query()->firstOrFail()->action);
    }

    public function test_the_docs_page_has_the_update_log_entry(): void
    {
        $this->get(route('admin.docs'))->assertOk()
            ->assertSee('ui-update-native-install', false)
            ->assertSee('install DMS Native Protection from the dashboard (experimental)');
    }

    public function test_the_polling_endpoint_is_for_viewers_only_and_unknown_devices_are_404(): void
    {
        $device = $this->pc();

        $this->actingAs($this->makeUser([]));
        $this->get(route('admin.protection.devices.native', $device->id))->assertForbidden();
        $this->actingAs($this->manager);
        $this->get(route('admin.protection.devices.native', (string) Str::uuid()))->assertNotFound();
        $this->get(route('admin.protection.devices.native', 'not-a-uuid'))->assertNotFound();
    }
}
