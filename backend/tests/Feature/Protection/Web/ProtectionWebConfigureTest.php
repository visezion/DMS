<?php

namespace Tests\Feature\Protection\Web;

use App\Models\DmsJob;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionCommand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The three pages that push configuration (policies, volume management, persistent storage) go through the same review
 * and the same `configure` command as everything else.
 */
class ProtectionWebConfigureTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.manage']);
        $this->actingAs($this->manager);
    }

    private function tokenOf(TestResponse $response): string
    {
        $response->assertRedirect();
        $this->assertMatchesRegularExpression('#/admin/protection/actions/review/[A-Za-z0-9]{40}$#', (string) $response->headers->get('Location'));

        return substr((string) $response->headers->get('Location'), -40);
    }

    /**
     * @param  array<string,mixed>  $input
     */
    private function confirm(string $token, array $input = []): TestResponse
    {
        return $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), $input);
    }

    /**
     * @return array{0:Policy,1:PolicyVersion,2:array<string,mixed>}
     */
    private function protectionPolicy(): array
    {
        $config = [
            'provider' => 'auto', 'volumes' => [['volume' => 'C:', 'protect' => true]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
            'file_exclusions' => ['C:\\ProgramData\\Vendor\\Cache'], 'exclusion_presets' => ['dms_agent_state', 'domain_trust'],
            'disable_fast_startup' => true, 'initial_mode' => 'frozen',
        ];
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab protection', 'slug' => 'lab-protection', 'category' => 'education/non_persistent', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 2, 'status' => 'active', 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'workstation_protection', 'rule_config' => $config, 'enforce' => true]);

        return [$policy, $version, $config];
    }

    // ------------------------------------------------------------------------------------------------
    // Policies
    // ------------------------------------------------------------------------------------------------

    public function test_a_policy_version_is_pushed_as_a_configure_command_with_its_own_configuration(): void
    {
        [, $version, $config] = $this->protectionPolicy();
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002');
        $group = $this->makeGroup([$a->id, $b->id], 'Lab 1');

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_policy', 'policy_version_id' => $version->id, 'scope' => 'group', 'group_id' => $group->id]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('Configuration to push')
            ->assertSee('Lab protection - version 2')
            ->assertSee('never changes the current freeze or thaw mode')
            ->assertSee('2 <span', false);

        $this->confirm($token, ['policy_version_id' => $version->id, 'restart_when' => 'none', 'reason' => 'Roll out the baseline'])->assertSessionHasNoErrors();

        $commands = ProtectionCommand::query()->where('action', 'configure')->get();
        $this->assertCount(2, $commands);
        $params = $commands->first()->params;
        $this->assertSame('C:', $params['volumes'][0]['volume']);
        $this->assertSame(4096, $params['overlay']['max_size_mb']);
        $this->assertSame(['dms_agent_state', 'domain_trust'], $params['exclusion_presets']);
        $this->assertSame('frozen', $params['initial_mode']);
        $this->assertSame(['when' => 'none', 'delay_seconds' => 0, 'message' => ''], $params['restart']);
        $this->assertSame('Roll out the baseline', $commands->first()->reason);
        $this->assertSame([$group->id], $commands->first()->target_scope['targets']['group_ids']);
        $this->assertSame(2, DmsJob::query()->where('job_type', 'protection_configure')->count());
        $this->assertSame($config['file_exclusions'], DmsJob::query()->where('job_type', 'protection_configure')->first()->payload['file_exclusions']);
    }

    public function test_a_version_without_a_protection_rule_cannot_be_pushed(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Ordinary', 'slug' => 'ordinary', 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active', 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'time', 'rule_config' => ['timezone' => 'UTC'], 'enforce' => true]);

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_policy', 'policy_version_id' => $version->id, 'device_ids' => [$device->id]]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('has no workstation_protection rule');

        $this->confirm($token, ['policy_version_id' => $version->id, 'restart_when' => 'none']);

        $this->assertArrayHasKey('policy_version_id', session('protection_error')['errors']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    public function test_pushing_a_policy_needs_the_manage_permission(): void
    {
        [, $version] = $this->protectionPolicy();
        $device = $this->deviceWithState('LAB-PC-001');

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $this->post(route('admin.protection.actions.start'), ['op' => 'configure_policy', 'policy_version_id' => $version->id, 'device_ids' => [$device->id]])->assertForbidden();

        // The policies page shows the push form to managers only.
        $this->get(route('admin.protection.policies'))->assertOk()->assertDontSee('Push this configuration now');
        $this->actingAs($this->manager);
        $this->get(route('admin.protection.policies'))->assertOk()->assertSee('Push this configuration now');
    }

    // ------------------------------------------------------------------------------------------------
    // Volumes
    // ------------------------------------------------------------------------------------------------

    public function test_a_volume_change_is_sent_as_a_configure_command_that_lists_only_that_setting(): void
    {
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002');

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), [
            'op' => 'configure_volume', 'device_ids' => [$a->id, $b->id], 'volume' => 'd:', 'protect' => '0', 'overlay_type' => 'disk', 'overlay_max_mb' => '2048',
        ]));
        $review = $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('value="d:"', false)->getContent();
        $this->assertStringContainsString('name="overlay_max_mb"', $review);

        $this->confirm($token, ['volume' => 'd:', 'protect' => '0', 'overlay_type' => 'disk', 'overlay_max_mb' => '2048', 'overlay_warning_mb' => '', 'overlay_critical_mb' => '', 'restart_when' => 'if_no_users', 'restart_delay' => '300', 'restart_message' => 'Applying volume settings'])->assertSessionHasNoErrors();

        $commands = ProtectionCommand::query()->where('action', 'configure')->get();
        $this->assertCount(2, $commands);
        $params = $commands->first()->params;
        $this->assertSame([['volume' => 'D:', 'protect' => false]], $params['volumes'], 'only the chosen volume is listed, upper-cased');
        $this->assertSame(['type' => 'disk', 'max_size_mb' => 2048], $params['overlay']);
        $this->assertSame(['when' => 'if_no_users', 'delay_seconds' => 300, 'message' => 'Applying volume settings'], $params['restart']);
        $this->assertArrayNotHasKey('provider', $params);
        $this->assertArrayNotHasKey('exclusion_presets', $params);
    }

    public function test_a_volume_change_with_inconsistent_values_is_refused_with_the_rule_message(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_volume', 'device_ids' => [$device->id], 'volume' => 'C:', 'protect' => '1']));

        $response = $this->confirm($token, ['volume' => 'C:', 'protect' => '1', 'overlay_warning_mb' => '3600', 'overlay_critical_mb' => '3000', 'restart_when' => 'none']);
        $response->assertRedirect(route('admin.protection.actions.review', $token));
        $this->assertArrayHasKey('params.overlay.warning_threshold_mb', session('protection_error')['errors']);

        $this->confirm($token, ['volume' => 'CD', 'protect' => '1', 'restart_when' => 'none'])->assertSessionHasErrors('volume');
        $this->confirm($token, ['volume' => 'C:', 'protect' => '1', 'overlay_max_mb' => '64', 'restart_when' => 'none'])->assertSessionHasErrors('overlay_max_mb');
        $this->assertSame(0, ProtectionCommand::query()->count());
    }

    // ------------------------------------------------------------------------------------------------
    // Persistent storage
    // ------------------------------------------------------------------------------------------------

    public function test_a_persistent_space_request_is_sent_and_the_review_says_the_engine_will_refuse_it(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');

        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_persistent', 'device_ids' => [$device->id], 'ps_mode' => 'set', 'ps_label' => 'Student files']));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()->assertSee('refuses any non-empty list of persistent spaces')->assertSee('provider_unavailable');

        $this->confirm($token, ['ps_mode' => 'set', 'ps_label' => 'Student files', 'ps_drive_letter' => 'p:', 'ps_size_mb' => '2048', 'ps_hidden' => '1', 'restart_when' => 'none'])->assertSessionHasNoErrors();

        $params = ProtectionCommand::query()->where('action', 'configure')->firstOrFail()->params;
        $this->assertSame([['label' => 'Student files', 'drive_letter' => 'P:', 'size_mb' => 2048, 'hidden' => true]], $params['persistent_spaces']);
    }

    public function test_removing_all_persistent_spaces_sends_an_empty_list_which_the_engine_accepts(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_persistent', 'device_ids' => [$device->id], 'ps_mode' => 'clear']));

        $this->confirm($token, ['ps_mode' => 'clear', 'restart_when' => 'none'])->assertSessionHasNoErrors();

        $this->assertSame([], ProtectionCommand::query()->where('action', 'configure')->firstOrFail()->params['persistent_spaces']);
    }

    public function test_creating_a_space_needs_a_label_and_a_valid_drive_letter(): void
    {
        $device = $this->deviceWithState('LAB-PC-001');
        $token = $this->tokenOf($this->post(route('admin.protection.actions.start'), ['op' => 'configure_persistent', 'device_ids' => [$device->id], 'ps_mode' => 'set']));

        $this->confirm($token, ['ps_mode' => 'set', 'ps_label' => '', 'restart_when' => 'none'])->assertSessionHasErrors('ps_label');
        $this->confirm($token, ['ps_mode' => 'set', 'ps_label' => 'X', 'ps_drive_letter' => '12', 'restart_when' => 'none'])->assertSessionHasErrors('ps_drive_letter');

        // C: is the system volume: the rule validator refuses it and the message comes back on the review page.
        $this->confirm($token, ['ps_mode' => 'set', 'ps_label' => 'X', 'ps_drive_letter' => 'C:', 'restart_when' => 'none']);
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->assertSame(0, ProtectionCommand::query()->count());
    }
}
