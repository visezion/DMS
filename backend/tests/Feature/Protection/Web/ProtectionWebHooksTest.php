<?php

namespace Tests\Feature\Protection\Web;

use App\Services\Policies\PolicyDispatchService;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The small additive hooks into pages that already existed: the device page card, the job page notice, the docs page,
 * and the neutral name of the reboot_restore_mode profile.
 */
class ProtectionWebHooksTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    // ------------------------------------------------------------------------------------------------
    // Device page card
    // ------------------------------------------------------------------------------------------------

    public function test_the_device_page_shows_a_compact_protection_card_with_the_real_status(): void
    {
        $this->actingAs($this->makeUser(['devices.read', 'protection.view']));
        $device = $this->deviceWithState('LAB-PC-001', [
            'requested_mode' => 'frozen', 'restart_required' => true, 'display_status' => 'pending_restart',
            'pending' => ['mode' => 'thawed', 'reason' => 'operator request'],
        ]);

        $html = $this->get(route('admin.devices.show', $device->id))->assertOk()
            ->assertSee('id="workstation-protection-card"', false)
            ->assertSee('Workstation Protection')
            ->assertSee('data-status="pending_restart"', false)
            ->assertSee('Pending restart')
            ->assertSee('uwf')
            ->assertSee('Frozen')
            ->assertSee('Thawed next boot')
            ->assertSee('Open protection details')
            ->getContent();

        $this->assertStringContainsString(route('admin.protection.devices.show', $device->id), $html);
        $this->assertStringNotContainsString('data-status="protected"', $html);
    }

    public function test_the_card_never_calls_an_offline_or_unreported_device_protected(): void
    {
        $this->actingAs($this->makeUser(['devices.read', 'protection.view']));
        $offline = $this->deviceWithState('LAB-PC-OFF', [], ['last_seen_at' => now()->subHours(3)]);
        $never = $this->makeDevice(['hostname' => 'LAB-PC-NEW']);

        $page = $this->get(route('admin.devices.show', $offline->id))->assertOk()->assertSee('data-status="offline"', false)->getContent();
        $this->assertStringNotContainsString('data-status="protected"', $page);

        $page = $this->get(route('admin.devices.show', $never->id))->assertOk()->assertSee('data-status="unknown"', false)->assertSee('never')->getContent();
        $this->assertStringNotContainsString('data-status="protected"', $page);
    }

    public function test_a_protected_device_is_shown_as_protected_on_the_card_only_because_its_status_says_so(): void
    {
        $this->actingAs($this->makeUser(['devices.read', 'protection.view']));
        $device = $this->deviceWithState('LAB-PC-001');

        $this->get(route('admin.devices.show', $device->id))->assertOk()->assertSee('data-status="protected"', false);
    }

    public function test_the_card_is_hidden_without_the_view_permission(): void
    {
        $this->actingAs($this->makeUser(['devices.read']));
        $device = $this->deviceWithState('LAB-PC-001');

        $this->get(route('admin.devices.show', $device->id))->assertOk()
            ->assertDontSee('workstation-protection-card', false)
            ->assertDontSee('Open protection details');
    }

    // ------------------------------------------------------------------------------------------------
    // Job page notice
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>|null  $result
     */
    private function jobWithRun(?array $result, string $jobType = 'install_msi'): DmsJob
    {
        $device = $this->deviceWithState('LAB-PC-'.Str::upper(Str::random(3)));
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => $jobType, 'status' => 'completed', 'priority' => 50,
            'payload' => ['package_version_id' => (string) Str::uuid()], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'success', 'result_payload' => $result]);

        return $job;
    }

    public function test_the_job_page_warns_that_a_change_made_on_a_protected_device_will_be_discarded(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'protection.view']));
        $job = $this->jobWithRun(['status' => 'success', 'protection_notice' => [
            'code' => 'changes_discarded_on_restart', 'effective_state' => 'protected', 'message' => 'Everything written to C: is discarded at restart.',
        ]]);

        $html = $this->get(route('admin.jobs.show', $job->id))->assertOk()
            ->assertSee('data-protection-notice', false)
            ->assertSee('This change will be discarded at restart. Use a maintenance window.')
            ->assertSee('Everything written to C: is discarded at restart.')
            ->assertSee('changes_discarded_on_restart')
            ->assertSee('discarded at restart')
            ->assertSee('id="protection-notice-banner"', false)
            ->assertSee('1 of 1 run')
            ->getContent();

        $this->assertStringContainsString(route('admin.protection.schedules', ['tab' => 'now']), $html);
    }

    public function test_the_job_page_notice_needs_an_actual_notice_and_hides_the_link_without_the_view_permission(): void
    {
        $this->actingAs($this->makeUser(['jobs.read']));
        $plain = $this->jobWithRun(['status' => 'success', 'message' => 'installed']);
        $noisy = $this->jobWithRun(['protection_notice' => 'not an object']);
        $withNotice = $this->jobWithRun(['protection_notice' => ['code' => 'changes_discarded_on_restart', 'message' => 'Discarded.']]);

        foreach ([$plain, $noisy] as $job) {
            $this->get(route('admin.jobs.show', $job->id))->assertOk()->assertDontSee('data-protection-notice', false)->assertDontSee('protection-notice-banner', false);
        }
        $html = $this->get(route('admin.jobs.show', $withNotice->id))->assertOk()->assertSee('data-protection-notice', false)->assertSee('Discarded.')->getContent();
        $this->assertStringNotContainsString('tab=now', $html, 'no link to a page the viewer cannot open');
    }

    public function test_a_protection_job_is_never_re_run_from_the_generic_job_pages(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']));
        $protection = $this->jobWithRun(['status' => 'failed'], 'protection_engine_uninstall');
        $plain = $this->jobWithRun(['status' => 'failed']);
        $protectionRun = JobRun::query()->where('job_id', $protection->id)->firstOrFail();

        $this->get(route('admin.jobs.show', $protection->id))->assertOk()
            ->assertDontSee(route('admin.jobs.rerun', $protection->id), false)
            ->assertDontSee(route('admin.job-runs.rerun', $protectionRun->id), false);
        $this->get(route('admin.jobs'))->assertOk()
            ->assertDontSee(route('admin.jobs.rerun', $protection->id), false)
            ->assertSee(route('admin.jobs.rerun', $plain->id), false);

        // Cloning would resend the old payload without the protection permission, approval or a new expiry.
        $this->post(route('admin.jobs.rerun', $protection->id))->assertSessionHasErrors('job');
        $this->post(route('admin.job-runs.rerun', $protectionRun->id))->assertSessionHasErrors('job');
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_engine_uninstall')->count());

        $this->post(route('admin.jobs.rerun', $plain->id))->assertSessionHasNoErrors()->assertSessionHas('status', 'Job re-run queued.');
        $this->assertSame(2, DmsJob::query()->where('job_type', 'install_msi')->count());
    }

    public function test_the_console_password_hash_is_never_shown_on_the_job_page_or_listed_by_the_jobs_api(): void
    {
        $user = $this->makeUser(['jobs.read']);
        $hash = 'pbkdf2-sha256$600000$c2FsdHNhbHRzYWx0$aGFzaGhhc2hoYXNoaGFzaA';
        $device = $this->deviceWithState('LAB-PC-PWD');
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'protection_set_local_password', 'status' => 'completed', 'priority' => 100,
            'payload' => ['password_hash' => $hash], 'target_type' => 'device', 'target_id' => $device->id,
        ]);
        $plain = $this->jobWithRun(['status' => 'success']);

        $this->actingAs($user);
        $this->get(route('admin.jobs.show', $job->id))->assertOk()->assertDontSee($hash, false)->assertSee('[redacted]');

        $listed = collect($this->getJson('/api/v1/admin/jobs', $this->bearer($user))->assertOk()->assertDontSee($hash, false)->json('data'))->keyBy('id');
        $this->assertSame('[redacted]', $listed[$job->id]['payload']['password_hash']);
        $this->assertSame($plain->payload, $listed[$plain->id]['payload'], 'other payloads are listed unchanged');
        $this->assertSame($hash, $job->fresh()->payload['password_hash'], 'the device still receives the hash');
    }

    // ------------------------------------------------------------------------------------------------
    // Docs page
    // ------------------------------------------------------------------------------------------------

    public function test_the_docs_page_documents_the_module_and_its_update_log_entry(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $html = $this->get(route('admin.docs'))->assertOk()
            ->assertSee('id="workstation-protection"', false)
            ->assertSee('Workstation Protection (DMS Freeze)')
            ->assertSee('php artisan migrate')
            ->assertSee('php artisan schedule:run')
            ->assertSee('every minute')
            ->assertSee('The native kernel driver is test-signed and lab only.')
            ->assertSee('Workstation Protection (DMS Freeze) pages added.')
            ->assertSee('Workstation Protection: native kernel driver provider (Phase 5).')
            ->assertSee('Last update: 2026-12-06')
            ->assertSee('href="#workstation-protection"', false)
            ->getContent();

        foreach (['/admin/protection/devices', '/admin/protection/recovery', '/admin/protection/releases', '/admin/protection/settings', 'protection.view', 'protection.operate', 'protection.manage', 'protection.recovery', 'protection.releases', 'shown once'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle.' is missing from the docs page');
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Neutral reboot_restore_mode profile name
    // ------------------------------------------------------------------------------------------------

    private function policy(): Policy
    {
        return Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab restore', 'slug' => 'lab-restore-'.Str::lower(Str::random(5)), 'category' => 'education/non_persistent', 'status' => 'active']);
    }

    private function createVersion(Policy $policy, int $number, string $profile): \Illuminate\Testing\TestResponse
    {
        return $this->from('/admin/policies')->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => $number,
            'apply_mode' => 'json',
            'rule_type' => 'reboot_restore_mode',
            'rule_json' => json_encode(['ensure' => 'present', 'profile' => $profile]),
        ]);
    }

    public function test_the_neutral_profile_name_is_accepted_and_so_is_the_retired_one(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->policy();

        foreach (['full_restore_fast', 'lab_fast', 'school_fast', 'deepfreeze_fast'] as $number => $profile) {
            $this->createVersion($policy, $number + 1, $profile)->assertSessionHasNoErrors();
        }

        $this->assertSame(4, PolicyVersion::query()->where('policy_id', $policy->id)->count());
        $this->assertSame(
            ['deepfreeze_fast', 'full_restore_fast', 'lab_fast', 'school_fast'],
            PolicyRule::query()->where('rule_type', 'reboot_restore_mode')->get()->pluck('rule_config.profile')->sort()->values()->all(),
            'a stored policy keeps the name it was saved with'
        );
    }

    public function test_an_unknown_profile_is_refused_and_the_message_lists_only_the_neutral_names(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->policy();

        $this->createVersion($policy, 1, 'turbo_restore')->assertSessionHasErrors('policy_version');

        $message = session('errors')->first('policy_version');
        $this->assertStringContainsString('must be one of: lab_fast, full_restore_fast, school_fast.', $message);
        $this->assertStringNotContainsString('deepfreeze', strtolower($message));
        $this->assertSame(0, PolicyVersion::query()->count());
    }

    public function test_a_policy_with_the_retired_profile_name_dispatches_exactly_like_the_neutral_one(): void
    {
        $controller = app(PolicyDispatchService::class);
        $normalize = new \ReflectionMethod($controller, 'normalizeRebootRestoreModeConfigForDispatch');
        $normalize->setAccessible(true);

        $retired = $normalize->invoke($controller, ['ensure' => 'present', 'profile' => 'deepfreeze_fast', 'clean_downloads' => true]);
        $neutral = $normalize->invoke($controller, ['ensure' => 'present', 'profile' => 'full_restore_fast', 'clean_downloads' => true]);
        $unknown = $normalize->invoke($controller, ['ensure' => 'present', 'profile' => 'turbo_restore', 'clean_downloads' => true]);

        $this->assertNotEmpty($neutral['steps'] ?? [], 'the profile is expanded into explicit steps');
        $this->assertSame($neutral['steps'], $retired['steps']);
        $this->assertSame($neutral['cleanup_paths'] ?? null, $retired['cleanup_paths'] ?? null);
        $this->assertArrayNotHasKey('steps', $unknown, 'an unknown profile is not expanded');
    }

    // ------------------------------------------------------------------------------------------------
    // Naming
    // ------------------------------------------------------------------------------------------------

    public function test_no_third_party_product_name_appears_in_the_protection_ui_files_or_routes(): void
    {
        $forbidden = ['deepfreeze', 'deep freeze', 'faronics', 'reboot restore rx', 'steadystate', 'shadow defender', 'toolwiz', 'returnil', 'horizon datasys'];
        $roots = [resource_path('views/admin/protection'), resource_path('views/components/protection'), app_path('Http/Controllers/Web/Protection'), app_path('Support/Protection')];
        $files = [resource_path('views/components/admin-layout.blade.php'), resource_path('views/admin/docs.blade.php'), resource_path('views/admin/device-detail.blade.php'), resource_path('views/admin/job-detail.blade.php')];
        foreach ($roots as $root) {
            $this->assertDirectoryExists($root);
            foreach (File::allFiles($root) as $file) {
                $files[] = $file->getPathname();
            }
        }

        foreach ($files as $file) {
            $content = strtolower((string) file_get_contents($file));
            foreach ($forbidden as $name) {
                $this->assertStringNotContainsString($name, $content, basename($file).' mentions '.$name);
            }
        }

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'admin.protection.')) {
                foreach ($forbidden as $name) {
                    $this->assertStringNotContainsString($name, strtolower($route->uri().' '.$route->getName()));
                }
            }
        }

        // The only place the retired profile name may still appear is the compatibility alias in the controller.
        $validator = strtolower((string) file_get_contents(app_path('Services/Policies/PolicyRuleValidator.php')));
        $this->assertSame(1, substr_count($validator, 'deepfreeze'), 'one alias, nothing else');
        foreach (array_merge(glob(app_path('Http/Controllers/Web/Policies/*.php')), glob(app_path('Services/Policies/*.php'))) as $file) {
            if (basename($file) === 'PolicyRuleValidator.php') {
                continue;
            }
            $this->assertStringNotContainsString('deepfreeze', strtolower((string) file_get_contents($file)), basename($file));
        }
    }
}
