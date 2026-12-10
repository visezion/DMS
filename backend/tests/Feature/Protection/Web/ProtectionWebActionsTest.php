<?php

namespace Tests\Feature\Protection\Web;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\MaintenanceExecution;
use App\Models\ProtectionCommand;
use App\Models\User;
use App\Services\Protection\LocalPasswordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The start -> review -> confirm flow behind every action button: it must create exactly the commands the service
 * would create for the REST API, only after the operator saw the device count, and only for permitted users.
 */
class ProtectionWebActionsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage', 'protection.releases', 'protection.recovery']);
        $this->actingAs($this->operator);
    }

    /**
     * @param  list<string>  $deviceIds
     * @param  array<string,mixed>  $extra
     */
    private function start(string $op, array $deviceIds, array $extra = []): TestResponse
    {
        return $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), array_merge([
            'op' => $op,
            'device_ids' => $deviceIds,
        ], $extra));
    }

    private function tokenOf(TestResponse $response): string
    {
        $response->assertRedirect();
        $this->assertMatchesRegularExpression('#/admin/protection/actions/review/[A-Za-z0-9]{40}$#', (string) $response->headers->get('Location'));

        return substr((string) $response->headers->get('Location'), -40);
    }

    /**
     * Review page, then confirm with the given inputs.
     *
     * @param  array<string,mixed>  $input
     */
    private function confirm(string $token, array $input = []): TestResponse
    {
        return $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), $input);
    }

    /**
     * @return array<string,mixed>
     */
    private function batchFlash(): array
    {
        $batch = session('protection_batch');
        $this->assertIsArray($batch, 'no batch result was flashed');

        return $batch;
    }

    private function twoDevices(): array
    {
        return [$this->deviceWithState('LAB-PC-001'), $this->deviceWithState('LAB-PC-002')];
    }

    // ------------------------------------------------------------------------------------------------
    // Operations without a review step
    // ------------------------------------------------------------------------------------------------

    public function test_several_devices_get_a_review_page_before_a_harmless_operation_is_sent(): void
    {
        [$a, $b] = $this->twoDevices();

        $token = $this->tokenOf($this->start('freeze_next', [$a->id, $b->id]));
        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing is sent before the review is confirmed');
        $this->get(route('admin.protection.actions.review', $token))->assertOk();

        $this->confirm($token, ['reason' => 'x'])->assertRedirect();
        $commands = ProtectionCommand::query()->where('action', 'set_mode')->get();
        $this->assertCount(2, $commands);
        foreach ($commands as $command) {
            $this->assertSame('frozen', $command->params['mode']);
            $this->assertSame('none', $command->params['restart']['when']);
            $this->assertSame('human', $command->origin);
            $this->assertSame($this->operator->id, (int) $command->requested_by);
            $this->assertSame('queued', $command->status);
        }
        $flash = $this->batchFlash();
        $this->assertSame('queued', $flash['status']);
        $this->assertSame(['requested' => 2, 'created' => 2, 'duplicates' => 0, 'skipped' => 0], $flash['summary']);
        $this->assertSame(2, DmsJob::query()->where('job_type', 'protection_set_mode')->count());
    }

    public function test_one_device_and_a_harmless_operation_run_at_once(): void
    {
        [$a] = $this->twoDevices();

        $this->start('freeze_next', [$a->id])->assertRedirect(route('admin.protection.devices'));

        $this->assertSame(1, ProtectionCommand::query()->where('action', 'set_mode')->count());
    }

    public function test_status_diagnostics_and_lock_need_no_review(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');

        foreach (['status' => 'protection_status', 'diagnostics' => 'protection_diagnostics', 'lock' => 'power_action'] as $op => $jobType) {
            $this->start($op, [$device->id])->assertRedirect(route('admin.protection.devices'));
            $this->assertSame(1, DmsJob::query()->where('job_type', $jobType)->count(), $op);
        }
        $lock = ProtectionCommand::query()->where('action', 'power')->firstOrFail();
        $this->assertSame('lock', $lock->params['action']);
    }

    public function test_wake_on_lan_skips_devices_that_are_already_online_and_says_so(): void
    {
        $device = $this->deviceWithState('LAB-PC-001'); // seen a minute ago = online

        $this->start('wake_on_lan', [$device->id])->assertRedirect();

        $flash = $this->batchFlash();
        $this->assertSame('unchanged', $flash['status']);
        $this->assertSame(1, $flash['summary']['skipped']);
        $this->assertSame('target_online', $flash['skipped'][0]['code']);
        $this->assertSame('LAB-PC-001', $flash['skipped'][0]['hostname']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Review and confirm
    // ------------------------------------------------------------------------------------------------

    public function test_a_disruptive_action_needs_a_review_that_shows_the_device_count_and_a_reason_field(): void
    {
        [$a, $b] = $this->twoDevices();

        $token = $this->tokenOf($this->start('thaw_now', [$a->id, $b->id]));
        $this->assertSame(0, ProtectionCommand::query()->count(), 'nothing may be created before the confirmation');

        $page = $this->get(route('admin.protection.actions.review', $token))->assertOk();
        $page->assertSee('data-target-count', false)
            ->assertSee('2 <span', false)
            ->assertSee('Thaw now (restart now) on 2 devices')
            ->assertSee('name="reason"', false)
            ->assertSee('LAB-PC-001')
            ->assertSee('LAB-PC-002')
            ->assertSee('stays unprotected afterwards');
    }

    public function test_confirming_thaw_now_submits_through_the_service_with_the_restart_and_the_reason(): void
    {
        [$a, $b] = $this->twoDevices();
        $token = $this->tokenOf($this->start('thaw_now', [$a->id, $b->id]));

        $response = $this->confirm($token, ['restart_when' => 'now', 'restart_delay' => 120, 'restart_message' => 'Maintenance restart', 'reason' => 'Install the teaching suite']);

        $response->assertRedirect(route('admin.protection.devices'));
        $commands = ProtectionCommand::query()->where('action', 'set_mode')->get();
        $this->assertCount(2, $commands);
        $params = $commands->first()->params;
        $this->assertSame('thawed', $params['mode']);
        $this->assertSame(['when' => 'now', 'delay_seconds' => 120, 'message' => 'Maintenance restart'], $params['restart']);
        $this->assertSame('Install the teaching suite', $commands->first()->reason);
        $this->assertSame('queued', $this->batchFlash()['status']);
        $this->assertSame(2, $this->batchFlash()['summary']['created']);

        $job = DmsJob::query()->where('job_type', 'protection_set_mode')->firstOrFail();
        $this->assertSame('thawed', $job->payload['mode']);
        $this->assertSame('Install the teaching suite', $job->payload['reason']);
    }

    public function test_a_review_token_is_single_use_and_unknown_tokens_are_refused(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('thaw_next', [$a->id]));

        $this->confirm($token, ['reason' => 'Test'])->assertRedirect();
        $this->assertSame(1, ProtectionCommand::query()->count());

        // The same page submitted again (back button, double click) finds nothing and creates nothing.
        $this->confirm($token, ['reason' => 'Test'])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame(1, ProtectionCommand::query()->count());
        $this->assertSame('review_expired', session('protection_error')['code']);

        $this->get(route('admin.protection.actions.review', Str::random(40)))->assertRedirect(route('admin.protection.devices'));
        $this->confirm(Str::random(40), [])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_a_review_belongs_to_the_operator_who_started_it(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('thaw_next', [$a->id]));

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $this->get(route('admin.protection.actions.review', $token))->assertRedirect(route('admin.protection.devices'));
        $this->confirm($token, [])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_thaw_for_n_restarts_accepts_one_to_fifty_only(): void
    {
        [$a] = $this->twoDevices();

        foreach ([0, 51, -3, 'many'] as $bad) {
            $token = $this->tokenOf($this->start('thaw_restarts', [$a->id]));
            $response = $this->confirm($token, ['restarts' => $bad, 'restart_when' => 'none']);
            $response->assertRedirect(route('admin.protection.actions.review', $token));
            $response->assertSessionHasErrors('restarts');
        }
        $this->assertSame(0, ProtectionCommand::query()->count());

        foreach ([1, 50] as $good) {
            $token = $this->tokenOf($this->start('thaw_restarts', [$a->id]));
            $this->confirm($token, ['restarts' => $good, 'restart_when' => 'none'])->assertSessionHasNoErrors();
        }
        $this->assertSame([1, 50], ProtectionCommand::query()->where('action', 'set_mode')->get()->pluck('params.restarts')->sort()->values()->all());
        $this->assertSame('thawed_restarts', ProtectionCommand::query()->first()->params['mode']);
    }

    public function test_unsupported_modes_are_shown_disabled_and_never_submitted(): void
    {
        [$a] = $this->twoDevices();

        $page = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="thaw_locked" disabled>Thaw with restricted use - not supported in this engine build/', $page);
        $this->assertMatchesRegularExpression('/<option value="audit_only" disabled>Audit only \(record changes\) - not supported in this engine build/', $page);

        foreach (['thaw_locked', 'audit_only'] as $op) {
            $response = $this->start($op, [$a->id]);
            $response->assertRedirect(route('admin.protection.devices'));
            $this->assertSame('unsupported_in_build', session('protection_error')['code'], $op);
        }
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_the_reason_is_required_where_the_catalog_requires_it(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('maintenance_now', [$a->id]));

        $response = $this->confirm($token, ['duration_minutes' => 60, 'task_inventory' => 1, 'reason' => '']);
        $response->assertSessionHasErrors('reason');
        $this->assertSame(0, ProtectionCommand::query()->count());

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('(required, at least 3 characters)');
    }

    // ------------------------------------------------------------------------------------------------
    // Maintenance
    // ------------------------------------------------------------------------------------------------

    public function test_ad_hoc_maintenance_creates_a_command_and_an_execution_and_never_requests_user_locking(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('maintenance_now', [$a->id]));

        $this->confirm($token, ['duration_minutes' => 90, 'restart_delay_seconds' => 30, 'task_inventory' => 1, 'reason' => 'Semester start'])->assertSessionHasNoErrors();

        $command = ProtectionCommand::query()->where('action', 'maintenance')->firstOrFail();
        $this->assertSame(90, $command->params['duration_minutes']);
        $this->assertFalse($command->params['lock_users'], 'the engine refuses lock_users in this build');
        $this->assertSame([['type' => 'inventory', 'continue_on_error' => false]], $command->params['tasks']);
        $this->assertSame('Semester start', $command->reason);
        $this->assertSame(1, MaintenanceExecution::query()->where('protection_command_id', $command->id)->count());
        $job = DmsJob::query()->where('job_type', 'protection_maintenance')->firstOrFail();
        $this->assertFalse($job->payload['lock_users']);
        $this->assertSame('reconcile_software_inventory', $job->payload['tasks'][0]['job_type']);
    }

    public function test_maintenance_without_a_task_is_refused_with_the_field_error(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('maintenance_now', [$a->id]));

        $response = $this->confirm($token, ['duration_minutes' => 60, 'reason' => 'No tasks']);

        $response->assertRedirect(route('admin.protection.actions.review', $token));
        $error = session('protection_error');
        $this->assertSame('validation_failed', $error['code']);
        $this->assertArrayHasKey('params.tasks', $error['errors']);
        $this->assertSame(0, ProtectionCommand::query()->count());
        // The review page is still there to correct it.
        $this->get(route('admin.protection.actions.review', $token))->assertOk();
    }

    public function test_cancelling_maintenance_targets_each_device_s_own_session_and_skips_devices_without_one(): void
    {
        $inMaintenance = $this->deviceWithState('LAB-PC-001', [
            'effective_state' => 'maintenance', 'display_status' => 'maintenance',
            'maintenance' => ['id' => '6f1c9b0e-7a43-4b0e-9b53-1d1f3d5f9a10', 'phase' => 'executing', 'started_at' => now()->toIso8601String(), 'deadline_at' => now()->addHour()->toIso8601String(), 'tasks_total' => 2, 'tasks_completed' => 1],
        ]);
        $other = $this->deviceWithState('LAB-PC-002', [
            'maintenance' => ['id' => 'aaaaaaaa-7a43-4b0e-9b53-1d1f3d5f9a10', 'phase' => 'executing'],
        ]);
        $idle = $this->deviceWithState('LAB-PC-003');
        $finished = $this->deviceWithState('LAB-PC-004', ['maintenance' => ['id' => 'bbbbbbbb-7a43-4b0e-9b53-1d1f3d5f9a10', 'phase' => 'completed']]);

        $token = $this->tokenOf($this->start('maintenance_cancel', [$inMaintenance->id, $other->id, $idle->id, $finished->id]));
        $this->confirm($token, [])->assertSessionHasNoErrors();

        $commands = ProtectionCommand::query()->where('action', 'maintenance_cancel')->get()->keyBy('device_id');
        $this->assertCount(2, $commands);
        $this->assertSame('6f1c9b0e-7a43-4b0e-9b53-1d1f3d5f9a10', $commands[$inMaintenance->id]->params['maintenance_id']);
        $this->assertSame('aaaaaaaa-7a43-4b0e-9b53-1d1f3d5f9a10', $commands[$other->id]->params['maintenance_id']);
        $flash = $this->batchFlash();
        $this->assertSame(['requested' => 4, 'created' => 2, 'duplicates' => 0, 'skipped' => 2], $flash['summary']);
        $this->assertSame(['no_active_maintenance'], array_values(array_unique(array_column($flash['skipped'], 'code'))));
    }

    // ------------------------------------------------------------------------------------------------
    // Power, messages
    // ------------------------------------------------------------------------------------------------

    public function test_restart_shutdown_and_logoff_go_through_the_power_action_with_their_options(): void
    {
        [$a] = $this->twoDevices();

        foreach (['restart', 'shutdown', 'logoff'] as $op) {
            $token = $this->tokenOf($this->start($op, [$a->id]));
            $this->confirm($token, ['power_delay' => 45, 'power_message' => 'Closing for the day', 'only_if_no_users' => 1])->assertSessionHasNoErrors();
        }

        $actions = ProtectionCommand::query()->where('action', 'power')->get()->pluck('params.action')->sort()->values()->all();
        $this->assertSame(['logoff', 'restart', 'shutdown'], $actions);
        $command = ProtectionCommand::query()->where('action', 'power')->first();
        $this->assertSame(45, $command->params['delay_seconds']);
        $this->assertTrue($command->params['only_if_no_users']);
        $this->assertFalse($command->params['force']);
        $this->assertSame('Closing for the day', $command->params['message']);

        $token = $this->tokenOf($this->start('restart', [$a->id]));
        $this->confirm($token, ['power_delay' => 4000])->assertSessionHasErrors('power_delay');
    }

    public function test_notify_needs_a_title_and_a_message(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('notify', [$a->id]));

        $this->confirm($token, ['notify_title' => '', 'notify_message' => ''])->assertSessionHasErrors(['notify_title', 'notify_message']);
        $this->assertSame(0, ProtectionCommand::query()->count());

        $this->confirm($token, ['notify_title' => 'Lab closing', 'notify_message' => 'Please save your work.', 'notify_timeout' => 120])->assertSessionHasNoErrors();
        $command = ProtectionCommand::query()->where('action', 'notify')->firstOrFail();
        $this->assertSame(['title' => 'Lab closing', 'message' => 'Please save your work.', 'timeout_seconds' => 120], $command->params);
    }

    // ------------------------------------------------------------------------------------------------
    // Engine
    // ------------------------------------------------------------------------------------------------

    public function test_deploying_the_engine_builds_a_signed_link_on_the_chosen_base_url(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.1.0']);
        $release = $this->makeRelease();
        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('0.2.0 (stable, windows-x64, draft)');
        $this->confirm($token, ['release_id' => $release->id, 'public_base_url' => 'http://dms.school.test'])->assertSessionHasNoErrors();

        $command = ProtectionCommand::query()->where('action', 'engine_install')->firstOrFail();
        $this->assertSame('queued', $command->status);
        $job = DmsJob::query()->where('job_type', 'protection_engine_install')->firstOrFail();
        $this->assertSame('0.2.0', $job->payload['version']);
        $this->assertStringStartsWith('http://dms.school.test/api/v1/protection/engine-releases/'.$release->id.'/download', $job->payload['artifact_url']);
        $this->assertSame($release->sha256, $job->payload['sha256']);
    }

    public function test_an_unreachable_base_url_is_reported_as_a_command_that_could_not_be_dispatched(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.1.0']);
        $release = $this->makeRelease();
        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));

        // APP_URL is http://localhost in the test environment: client PCs cannot reach that.
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('points at localhost');
        $this->confirm($token, ['release_id' => $release->id])->assertSessionHasNoErrors();

        $flash = $this->batchFlash();
        $this->assertCount(1, $flash['failed']);
        $this->assertSame('public_base_url_unreachable', $flash['failed'][0]['code']);
        $this->assertSame('failed', ProtectionCommand::query()->firstOrFail()->status);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_engine_install')->count());
    }

    public function test_devices_already_on_the_release_are_skipped_unless_forced(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.2.0']);
        $release = $this->makeRelease();

        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));
        $this->confirm($token, ['release_id' => $release->id, 'public_base_url' => 'http://dms.school.test']);
        $this->assertSame('already_current', $this->batchFlash()['skipped'][0]['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());

        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));
        $this->confirm($token, ['release_id' => $release->id, 'public_base_url' => 'http://dms.school.test', 'force' => 1]);
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_devices_on_a_newer_engine_are_skipped_unless_the_rollback_is_allowed(): void
    {
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.3.0']);
        $release = $this->makeRelease();

        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('Allow a rollback to an older release');
        $this->confirm($token, ['release_id' => $release->id, 'public_base_url' => 'http://dms.school.test']);
        $this->assertSame('downgrade_not_allowed', $this->batchFlash()['skipped'][0]['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());

        $token = $this->tokenOf($this->start('engine_install', [$device->id], ['release_id' => $release->id]));
        $this->confirm($token, ['release_id' => $release->id, 'public_base_url' => 'http://dms.school.test', 'allow_downgrade' => 1]);
        $this->assertTrue(DmsJob::query()->where('job_type', 'protection_engine_install')->firstOrFail()->payload['allow_downgrade']);
    }

    /** An uninstall that is still pending (an AI request, or one made before passwords replaced the second person). */
    private function pendingUninstall(Device $device): ApprovalRequest
    {
        $result = app(\App\Services\Protection\ProtectionCommandService::class)->submit(new \App\Services\Protection\CommandSubmission(
            action: 'engine_uninstall', deviceIds: [$device->id], reason: 'Cleanup', requestedBy: $this->operator->id,
        ));
        $this->assertTrue($result->pendingApproval());

        return $result->approval;
    }

    public function test_the_review_says_up_front_when_every_selected_pc_would_be_skipped_and_asks_for_no_password(): void
    {
        $device = $this->deviceWithState('LAB-PC-NOENGINE', ['engine_installed' => false, 'engine_reachable' => false, 'engine_version' => null, 'active_provider' => null]);

        foreach (['engine_uninstall', 'native_uninstall'] as $op) {
            $token = $this->tokenOf($this->start($op, [$device->id]));
            $this->get(route('admin.protection.actions.review', $token))->assertOk()
                ->assertSee('data-review-skipped', false)
                ->assertSee('Nothing to do: the selected PC would be skipped')
                ->assertSee('LAB-PC-NOENGINE')
                ->assertSee('Back to the computers')
                ->assertDontSee('name="confirm_password"', false)
                ->assertDontSee('data-confirm-action', false);
        }

        // If the form is posted anyway, the server still skips it and the result says nothing was sent.
        $this->confirm($token, ['reason' => 'Returning the PC', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->get(route('admin.protection.devices'))->assertOk()->assertSee('Nothing was sent: the selected devices were skipped');
    }

    public function test_the_review_lists_the_skipped_pcs_and_counts_only_the_others_on_the_button(): void
    {
        $ready = $this->deviceWithState('LAB-PC-READY');
        $missing = $this->deviceWithState('LAB-PC-NOENGINE', ['engine_installed' => false, 'engine_reachable' => false, 'engine_version' => null, 'active_provider' => null]);
        $token = $this->tokenOf($this->start('engine_uninstall', [$ready->id, $missing->id]));

        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('1 of 2 selected PCs will be skipped')
            ->assertSee('LAB-PC-NOENGINE')
            ->assertSee('The protection engine is not installed on this device.')
            ->assertSee('name="confirm_password"', false)
            ->assertSee('Uninstall engine on 1 device');
    }

    public function test_the_skip_notice_and_the_result_are_in_turkish(): void
    {
        $missing = $this->deviceWithState('LAB-PC-NOENGINE', ['engine_installed' => false, 'engine_reachable' => false, 'engine_version' => null, 'active_provider' => null]);
        $ready = $this->deviceWithState('LAB-PC-READY');
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $skipText = fn (string $phrase) => str_contains($phrase, 'skipped') || str_contains($phrase, 'Nothing') || str_contains($phrase, 'Back to the computers')
            || str_contains($phrase, 'cannot run') || str_contains($phrase, 'sent to the other') || str_contains($phrase, 'not installed');

        $one = (string) $this->get(route('admin.protection.actions.review', $this->tokenOf($this->start('engine_uninstall', [$missing->id]))))->getContent();
        $mixed = (string) $this->get(route('admin.protection.actions.review', $this->tokenOf($this->start('engine_uninstall', [$missing->id, $ready->id]))))->getContent();
        $this->confirm($this->tokenOf($this->start('engine_uninstall', [$missing->id])), ['reason' => 'Returning the PC', 'confirm_password' => 'password']);
        $result = (string) $this->get(route('admin.protection.devices'))->getContent();

        foreach ([$one, $mixed, $result] as $html) {
            $this->assertSame([], array_values(array_filter($localizer->untranslated($html, 'tr', ['DMS', 'PC']), $skipText)));
        }
        $this->assertStringContainsString('Seçili 2 PC\'den 1 tanesi atlanacak', html_entity_decode($localizer->translateHtml($mixed, 'tr'), ENT_QUOTES));
    }

    public function test_uninstalling_the_engine_asks_for_the_admins_own_password_and_runs_at_once(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $token = $this->tokenOf($this->start('engine_uninstall', [$device->id]));

        // The page asks for the password and no longer talks about a second person or an approval by someone else.
        $html = $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('name="confirm_password"', false)->assertSee('confirm it with your own password')->getContent();
        $this->assertStringNotContainsString('second person', strtolower($html));
        $this->assertStringNotContainsString('approve your own request', strtolower($html));
        $this->confirm($token, ['reason' => '', 'confirm_password' => 'password'])->assertSessionHasErrors('reason');

        // Missing or wrong password: nothing is created and nothing is sent.
        $this->confirm($token, ['reason' => 'Device is being returned'])->assertSessionHasErrors('confirm_password');
        $this->confirm($token, ['reason' => 'Device is being returned', 'confirm_password' => 'not-my-password'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'protection.engine_uninstall.denied')->exists());

        // Right password: the job exists at once, one step.
        $this->confirm($token, ['reason' => 'Device is being returned', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $flash = $this->batchFlash();
        $this->assertSame('queued', $flash['status']);
        $this->assertSame('queued', ProtectionCommand::query()->firstOrFail()->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame('approved', $approval->status, 'the approval record stays for the audit trail');
        $this->assertSame($this->operator->id, (int) $approval->decided_by);
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'protection.engine_uninstall.confirmed')->where('actor_user_id', $this->operator->id)->exists());
    }

    public function test_a_pending_uninstall_is_approved_with_the_deciders_password_and_the_requester_may_do_it(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $approval = $this->pendingUninstall($device);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());

        $this->get(route('admin.protection.recovery'))->assertOk()->assertSee('Engine uninstall on 1 device')->assertSee('name="confirm_password"', false);

        $this->from(route('admin.protection.recovery'))->post(route('admin.protection.approvals.approve', $approval->id), ['note' => 'ok'])->assertSessionHasErrors('confirm_password');
        $this->from(route('admin.protection.recovery'))->post(route('admin.protection.approvals.approve', $approval->id), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending_approval', ProtectionCommand::query()->firstOrFail()->status);

        // The requester (this operator) approves their own request.
        $this->post(route('admin.protection.approvals.approve', $approval->id), ['note' => 'ok', 'confirm_password' => 'password'])->assertSessionHasNoErrors();

        $this->assertSame('queued', ProtectionCommand::query()->firstOrFail()->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());
    }

    public function test_a_rejected_uninstall_never_becomes_a_job(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $approval = $this->pendingUninstall($device);

        $this->post(route('admin.protection.approvals.reject', $approval->id), ['note' => 'not now'])->assertSessionHasNoErrors();

        $this->assertSame('rejected', ProtectionCommand::query()->firstOrFail()->status);
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_approvals_can_only_be_decided_with_the_permission_they_name(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $approval = $this->pendingUninstall($device);

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage']));
        $this->post(route('admin.protection.approvals.approve', $approval->id), ['confirm_password' => 'password'])->assertForbidden();
        $this->post(route('admin.protection.approvals.reject', $approval->id))->assertForbidden();
        $this->assertSame('pending_approval', ProtectionCommand::query()->firstOrFail()->status);
    }

    // ------------------------------------------------------------------------------------------------
    // Console password
    // ------------------------------------------------------------------------------------------------

    public function test_pushing_the_console_password_needs_a_stored_password_and_sends_only_its_hash(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');

        $this->start('set_local_password', [$device->id])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame('local_password_not_configured', session('protection_error')['code']);

        app(LocalPasswordService::class)->set('correct horse battery', $this->operator->id);
        $token = $this->tokenOf($this->start('set_local_password', [$device->id]));
        $this->confirm($token, [])->assertSessionHasNoErrors();

        $job = DmsJob::query()->where('job_type', 'protection_set_local_password')->firstOrFail();
        $this->assertStringStartsWith('pbkdf2-sha256$600000$', $job->payload['password_hash']);
        $this->assertTrue(LocalPasswordService::verify('correct horse battery', $job->payload['password_hash']));
        $this->assertStringNotContainsString('correct horse battery', json_encode(session()->all()));
    }

    // ------------------------------------------------------------------------------------------------
    // Targets and permissions
    // ------------------------------------------------------------------------------------------------

    public function test_all_matching_devices_uses_the_filters_that_were_on_screen(): void
    {
        $offline = $this->deviceWithState('LAB-PC-OFF', [], ['last_seen_at' => now()->subHours(3)]);
        $this->deviceWithState('LAB-PC-ON');

        $response = $this->from(route('admin.protection.devices', ['status' => 'offline']))->post(route('admin.protection.actions.start'), [
            'op' => 'thaw_next',
            'all_matching' => 1,
            'filters' => ['status' => 'offline'],
        ]);
        $token = $this->tokenOf($response);

        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('1 <span', false)->assertSee('Devices matching status: Offline')->assertSee('LAB-PC-OFF');
        $this->confirm($token, ['reason' => 'x'])->assertSessionHasNoErrors();

        $this->assertSame([$offline->id], ProtectionCommand::query()->pluck('device_id')->all());
    }

    public function test_all_matching_is_refused_beyond_the_limit_of_one_request(): void
    {
        $rows = [];
        $tenantId = app(\App\Support\TenantContext::class)->tenantId(); // raw inserts bypass the model: set the tenant explicitly
        for ($i = 0; $i < 5001; $i++) {
            $rows[] = ['tenant_id' => $tenantId, 'id' => (string) Str::uuid(), 'hostname' => 'BULK-'.$i, 'os_name' => 'Windows 11', 'os_version' => '10.0.26100', 'agent_version' => '2.0.0', 'status' => 'online', 'last_seen_at' => now(), 'tags' => '[]', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 400) as $chunk) {
            DB::table('devices')->insert($chunk);
        }

        $response = $this->post(route('admin.protection.actions.start'), ['op' => 'freeze_next', 'all_matching' => 1, 'filters' => ['search' => 'BULK-']]);

        $response->assertRedirect();
        $this->assertSame('too_many_targets', session('protection_error')['code']);
        $this->assertStringContainsString('at most 5000', session('protection_error')['message']);
        $this->assertSame(0, ProtectionCommand::query()->count());

        // Narrowed to the limit it is accepted again.
        $this->post(route('admin.protection.actions.start'), ['op' => 'freeze_next', 'all_matching' => 1, 'filters' => ['search' => 'BULK-4999']])->assertRedirect();
        $this->assertSame(1, ProtectionCommand::query()->count());
    }

    public function test_starting_without_any_device_or_with_an_unknown_one_is_refused(): void
    {
        $this->start('freeze_next', [])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame('validation_failed', session('protection_error')['code']);

        $this->start('freeze_next', [(string) Str::uuid()])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame('unknown_devices', session('protection_error')['code']);

        $this->start('freeze_next', ['not-a-uuid'])->assertRedirect(route('admin.protection.devices'));
        $this->start('', [])->assertRedirect(route('admin.protection.devices'));
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_a_group_is_submitted_as_the_target_and_a_membership_change_after_the_review_is_refused(): void
    {
        [$a, $b] = $this->twoDevices();
        $group = $this->makeGroup([$a->id, $b->id], 'Lab 1');

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'group', 'group_id' => $group->id]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('Group: '.$group->name)->assertSee('2 <span', false);
        $this->confirm($token, ['reason' => 'x'])->assertSessionHasNoErrors();

        $commands = ProtectionCommand::query()->get();
        $this->assertCount(2, $commands);
        $this->assertSame([$group->id], $commands->first()->target_scope['targets']['group_ids']);

        // A member joins between review and confirmation: nothing is sent.
        ProtectionCommand::query()->delete();
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'group', 'group_id' => $group->id]));
        $c = $this->deviceWithState('LAB-PC-003');
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $c->id, 'created_at' => now()]);

        $this->confirm($token, ['reason' => 'x']);
        $this->assertSame('group_changed', session('protection_error')['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_the_target_picker_scopes_and_the_return_address_are_validated(): void
    {
        [$a] = $this->twoDevices();

        $this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'group', 'group_id' => ''])->assertRedirect();
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'filter'])->assertRedirect();
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'filter', 'status' => 'definitely-not-a-status'])->assertRedirect();
        $this->assertSame('validation_failed', session('protection_error')['code']);

        // "All enrolled devices" must be an explicit choice.
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'thaw_next', 'scope' => 'all']));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('All enrolled devices');
        $this->assertNotEmpty($a->id);
    }

    public function test_an_external_return_address_is_ignored(): void
    {
        [$a] = $this->twoDevices();

        $response = $this->post(route('admin.protection.actions.start'), ['op' => 'freeze_next', 'device_ids' => [$a->id], 'return_to' => 'https://evil.example/admin/protection']);
        $response->assertRedirect(route('admin.protection.devices'));

        $local = route('admin.protection.groups');
        $response = $this->post(route('admin.protection.actions.start'), ['op' => 'freeze_next', 'device_ids' => [$a->id], 'return_to' => $local]);
        $response->assertRedirect($local);
    }

    public function test_every_action_checks_the_permission_of_its_own_action_in_the_controller(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');

        $viewer = $this->makeUser(['protection.view']);
        $operatorOnly = $this->makeUser(['protection.view', 'protection.operate']);
        $managerOnly = $this->makeUser(['protection.view', 'protection.manage']);
        $matrix = [
            // user => [allowed ops, forbidden ops]
            'viewer' => [$viewer, [], ['freeze_next', 'status', 'thaw_now', 'maintenance_now', 'engine_install', 'engine_uninstall', 'set_local_password']],
            'operator' => [$operatorOnly, ['freeze_next', 'status', 'thaw_now', 'notify'], ['maintenance_now', 'engine_install', 'engine_uninstall', 'set_local_password', 'configure_volume']],
            'manager' => [$managerOnly, ['maintenance_now', 'set_local_password', 'configure_volume'], ['freeze_next', 'status', 'engine_install', 'engine_uninstall']],
        ];

        app(LocalPasswordService::class)->set('correct horse battery', $this->operator->id);
        foreach ($matrix as $label => [$user, $allowed, $forbidden]) {
            $this->actingAs($user);
            foreach ($forbidden as $op) {
                $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => $op, 'device_ids' => [$device->id]])
                    ->assertForbidden("$label must not start $op");
            }
            foreach ($allowed as $op) {
                $response = $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => $op, 'device_ids' => [$device->id]]);
                $this->assertNotSame(403, $response->getStatusCode(), "$label should be allowed to start $op");
            }
        }
        // The forbidden attempts created nothing; only direct operations of permitted users did.
        $this->assertSame(0, ProtectionCommand::query()->whereIn('action', ['engine_install', 'engine_uninstall', 'maintenance'])->count());
    }

    public function test_the_action_picker_only_offers_what_the_user_may_do(): void
    {
        $this->deviceWithState('LAB-PC-001');

        $this->actingAs($this->makeUser(['protection.view']));
        $this->get(route('admin.protection.devices'))->assertOk()->assertDontSee('data-action-bar', false)->assertDontSee('Freeze on next restart');

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('Freeze on next restart', $html);
        $this->assertStringNotContainsString('Deploy engine', $html);
        $this->assertStringNotContainsString('Uninstall engine', $html);
        $this->assertStringNotContainsString('Start maintenance now', $html);
        $this->assertStringNotContainsString('Push console password', $html);

        $this->actingAs($this->makeUser(['protection.view', 'protection.releases']));
        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('Deploy engine', $html);
        $this->assertStringNotContainsString('Freeze on next restart', $html);
    }

    // ------------------------------------------------------------------------------------------------
    // Results and follow-up
    // ------------------------------------------------------------------------------------------------

    public function test_devices_without_the_engine_are_skipped_and_the_result_lists_why(): void
    {
        $with = $this->deviceWithState('LAB-PC-001');
        $without = $this->deviceWithState('LAB-PC-002', ['engine_installed' => false, 'engine_version' => null]);

        $token = $this->tokenOf($this->start('thaw_next', [$with->id, $without->id]));
        $this->confirm($token, ['reason' => 'x']);

        $flash = $this->batchFlash();
        $this->assertSame(['requested' => 2, 'created' => 1, 'duplicates' => 0, 'skipped' => 1], $flash['summary']);
        $this->assertSame('engine_not_installed', $flash['skipped'][0]['code']);
        $this->assertSame([$with->id], ProtectionCommand::query()->pluck('device_id')->all());
    }

    public function test_the_result_is_shown_on_the_next_page_with_a_link_to_the_batch(): void
    {
        $a = $this->deviceWithState('LAB-PC-001');
        $without = $this->deviceWithState('LAB-PC-002', ['engine_installed' => false]);

        $token = $this->tokenOf($this->start('freeze_next', [$a->id, $without->id]));
        $response = $this->followingRedirects()->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), ['reason' => 'x']);

        $response->assertOk()
            ->assertSee('data-protection-batch', false)
            ->assertSeeInOrder(['Freeze on next restart', 'Queued for delivery'])
            ->assertSee('data-batch-created>1<', false)
            ->assertSee('data-batch-skipped>1<', false)
            ->assertSee('engine_not_installed')
            ->assertSee('LAB-PC-002')
            ->assertSee('Follow this batch');
    }

    public function test_identical_open_commands_come_back_as_duplicates(): void
    {
        [$a] = $this->twoDevices();

        $this->start('freeze_next', [$a->id]);
        $this->start('freeze_next', [$a->id]);

        $this->assertSame(1, ProtectionCommand::query()->count());
        $this->assertSame(1, $this->batchFlash()['summary']['duplicates']);
        $this->assertSame('unchanged', $this->batchFlash()['status']);
    }

    public function test_a_queued_command_can_be_cancelled_by_someone_who_may_run_it(): void
    {
        [$a] = $this->twoDevices();
        $this->start('freeze_next', [$a->id]);
        $command = ProtectionCommand::query()->firstOrFail();

        $this->actingAs($this->makeUser(['protection.view']));
        $this->post(route('admin.protection.commands.cancel', $command->id))->assertForbidden();

        $this->actingAs($this->operator);
        $this->from(route('admin.protection.devices.show', $a->id))->post(route('admin.protection.commands.cancel', $command->id), ['reason' => 'Wrong lab'])->assertRedirect(route('admin.protection.devices.show', $a->id));
        $this->assertSame('cancelled', $command->refresh()->status);

        // A finished command cannot be cancelled: the service refuses and the page says so.
        $this->post(route('admin.protection.commands.cancel', $command->id))->assertRedirect();
        $this->assertSame('command_not_cancellable', session('protection_error')['code']);
    }

    public function test_the_batch_page_shows_the_commands_and_cancel_buttons_only_to_those_who_may_cancel(): void
    {
        [$a, $b] = $this->twoDevices();
        $batch = $this->makeBatch([$a->id, $b->id], $this->operator);

        $this->get(route('admin.protection.batches.show', $batch))->assertOk()->assertSee('LAB-PC-001')->assertSee('LAB-PC-002')->assertSee('Queued: 2')->assertSee('Cancel');

        $this->actingAs($this->makeUser(['protection.view']));
        $this->get(route('admin.protection.batches.show', $batch))->assertOk()->assertSee('LAB-PC-001')->assertDontSee('commands/'.ProtectionCommand::query()->first()->id.'/cancel', false);
        $this->get(route('admin.protection.batches.show', (string) Str::uuid()))->assertNotFound();
    }

    public function test_a_command_for_a_missing_device_is_never_created_from_a_stale_token(): void
    {
        [$a] = $this->twoDevices();
        $token = $this->tokenOf($this->start('thaw_next', [$a->id]));
        Device::query()->whereKey($a->id)->delete();

        $this->confirm($token, ['reason' => 'x']);

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertArrayHasKey('code', session('protection_error'));
    }

    public function test_an_abandoned_review_creates_nothing(): void
    {
        [$a] = $this->twoDevices();

        $this->tokenOf($this->start('thaw_now', [$a->id]));

        $this->assertSame(0, ProtectionCommand::query()->count());
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
    }
}
