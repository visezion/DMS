<?php

namespace Tests\Feature\Protection;

use App\Models\DmsJob;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The workstation_protection rule type through the existing policy system (web forms, API, dispatch).
 */
class WorkstationProtectionPolicyTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /**
     * @return array<string,mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'auto',
            'volumes' => [['volume' => 'C:', 'protect' => true]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
            'file_exclusions' => ['C:\\ProgramData\\Vendor\\Cache'],
            'registry_exclusions' => ['HKLM\\SOFTWARE\\DMS'],
            'exclusion_presets' => ['dms_agent_state', 'domain_trust'],
            'disable_fast_startup' => true,
            'initial_mode' => 'frozen',
        ], $overrides);
    }

    private function makePolicy(): Policy
    {
        return Policy::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Lab protection',
            'slug' => 'lab-protection-'.Str::lower(Str::random(5)),
            'category' => 'education/non_persistent',
            'status' => 'active',
        ]);
    }

    // ------------------------------------------------------------------------------------------------
    // Existing web policy forms
    // ------------------------------------------------------------------------------------------------

    public function test_a_version_with_a_workstation_protection_rule_can_be_created_through_the_web_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy();

        $response = $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1,
            'apply_mode' => 'json',
            'rule_type' => 'workstation_protection',
            'rule_json' => json_encode($this->config()),
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $version = PolicyVersion::query()->where('policy_id', $policy->id)->firstOrFail();
        $rule = PolicyRule::query()->where('policy_version_id', $version->id)->firstOrFail();
        $this->assertSame('workstation_protection', $rule->rule_type);
        $this->assertSame($this->config(), $rule->rule_config);
        $this->assertTrue($rule->enforce);
    }

    public function test_the_web_form_rejects_denied_exclusions_and_invalid_settings_without_creating_anything(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy();

        foreach ([
            ['file_exclusions' => ['C:\\Windows\\System32']],
            ['registry_exclusions' => ['HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Run']],
            ['file_exclusions' => ['C:\\']],
            ['overlay' => ['max_size_mb' => 10]],
            ['provider' => 'nonsense'],
        ] as $overrides) {
            $response = $this->post(route('admin.policies.versions.create', $policy->id), [
                'version_number' => 1,
                'apply_mode' => 'json',
                'rule_type' => 'workstation_protection',
                'rule_json' => json_encode($this->config($overrides)),
            ]);

            $response->assertRedirect();
            $response->assertSessionHasErrors('policy_version');
            $this->assertStringContainsString('workstation_protection', session('errors')->first('policy_version'));
        }

        $this->assertSame(0, PolicyVersion::query()->count());
        $this->assertSame(0, PolicyRule::query()->count());
    }

    public function test_an_existing_version_can_be_updated_to_a_workstation_protection_rule_but_not_to_an_unsafe_one(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy();
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active', 'published_at' => now()]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'time', 'rule_config' => ['timezone' => 'UTC'], 'enforce' => true]);

        $this->patch(route('admin.policies.versions.update', [$policy->id, $version->id]), [
            'version_number' => 1, 'status' => 'active', 'apply_mode' => 'json',
            'rule_type' => 'workstation_protection', 'rule_json' => json_encode($this->config(['file_exclusions' => ['C:\\Users']])),
        ])->assertSessionHasErrors('policy_version_update');
        $this->assertSame('time', PolicyRule::query()->where('policy_version_id', $version->id)->value('rule_type'));

        $this->patch(route('admin.policies.versions.update', [$policy->id, $version->id]), [
            'version_number' => 1, 'status' => 'active', 'apply_mode' => 'json',
            'rule_type' => 'workstation_protection', 'rule_json' => json_encode($this->config()),
        ])->assertSessionHasNoErrors();
        $this->assertSame('workstation_protection', PolicyRule::query()->where('policy_version_id', $version->id)->value('rule_type'));
    }

    public function test_other_rule_types_still_validate_as_before(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy();

        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1, 'apply_mode' => 'json', 'rule_type' => 'bogus_type', 'rule_json' => '{"a":1}',
        ])->assertSessionHasErrors('rule_type');

        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1, 'apply_mode' => 'json', 'rule_type' => 'time',
            'rule_json' => json_encode(['timezone' => 'UTC', 'sync_mode' => 'manual', 'ntp_servers' => ['pool.ntp.org']]),
        ])->assertSessionHasNoErrors();
        $this->assertSame('time', PolicyRule::query()->value('rule_type'));
    }

    public function test_the_policy_catalog_offers_a_valid_workstation_protection_preset(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $page = $this->get(route('admin.catalog'));

        $page->assertOk();
        $page->assertSee('Workstation Protection Baseline');

        // The preset itself must pass the same validator it is offered through.
        $preset = [
            'provider' => 'auto', 'volumes' => [['volume' => 'C:', 'protect' => true]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
            'exclusion_presets' => ['dms_agent_state', 'domain_trust'], 'disable_fast_startup' => true, 'initial_mode' => 'frozen',
        ];
        $this->assertNull(app(\App\Services\Protection\WorkstationProtectionRuleValidator::class)->firstError($preset));
    }

    // ------------------------------------------------------------------------------------------------
    // Assignment and dispatch through the existing apply_policy path
    // ------------------------------------------------------------------------------------------------

    public function test_an_assigned_workstation_protection_policy_is_dispatched_unchanged_as_configuration_only(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $policy = $this->makePolicy();
        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1, 'apply_mode' => 'json', 'rule_type' => 'workstation_protection', 'rule_json' => json_encode($this->config()),
            'assign_now' => 1, 'target_type' => 'device', 'target_id' => $device->id,
        ])->assertSessionHasNoErrors();

        $job = DmsJob::query()->where('job_type', 'apply_policy')->where('target_id', $device->id)->firstOrFail();
        $rules = $job->payload['rules'];
        $this->assertCount(1, $rules);
        $this->assertSame('workstation_protection', $rules[0]['type']);
        $this->assertSame($this->config(), $rules[0]['config'], 'configuration reaches the agent exactly as stored');
        $this->assertTrue($rules[0]['enforce']);
        $this->assertArrayNotHasKey('mode', $rules[0]['config'], 'a policy never carries a freeze/thaw mode change');
        $this->assertArrayNotHasKey('requested_mode', $rules[0]['config']);

        // ... and the agent's policy fetch returns the same rule.
        $fetched = $this->getJson('/api/v1/device/policies?device_id='.$device->id)->assertOk()->json('policies.0.rules.0');
        $this->assertSame('workstation_protection', $fetched['type']);
        $this->assertSame($this->config(), $fetched['config']);
    }

    public function test_removing_the_assignment_never_queues_a_thaw_or_uninstall(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $device = $this->makeDevice();
        $policy = $this->makePolicy();
        $this->post(route('admin.policies.versions.create', $policy->id), [
            'version_number' => 1, 'apply_mode' => 'json', 'rule_type' => 'workstation_protection', 'rule_json' => json_encode($this->config()),
            'assign_now' => 1, 'target_type' => 'device', 'target_id' => $device->id,
        ])->assertSessionHasNoErrors();
        $version = PolicyVersion::query()->firstOrFail();
        $assignmentId = (string) DB::table('policy_assignments')->where('policy_version_id', $version->id)->value('id');
        $jobsBefore = DmsJob::query()->count();

        $this->delete(route('admin.policies.versions.assignments.delete', [$policy->id, $version->id, $assignmentId]))->assertRedirect();

        // Re-applying or removing a protection policy must not undo an operator's freeze/thaw decision.
        $newJobs = DmsJob::query()->orderBy('created_at')->get()->slice($jobsBefore);
        foreach ($newJobs as $job) {
            $this->assertStringNotContainsString('protection', strtolower((string) $job->job_type));
            foreach ((array) ($job->payload['rules'] ?? []) as $rule) {
                $this->assertNotSame('workstation_protection', $rule['type'] ?? null);
                $this->assertNotSame('uwf', $rule['type'] ?? null);
                $this->assertNotSame('command', $rule['type'] ?? null);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------
    // REST API
    // ------------------------------------------------------------------------------------------------

    public function test_the_policy_api_validates_workstation_protection_rules(): void
    {
        $user = $this->makeUser(['policies.write', 'policies.read']);
        $policy = $this->makePolicy();
        $headers = $this->bearer($user);

        $valid = $this->postJson("/api/v1/admin/policies/{$policy->id}/versions", [
            'version_number' => 1,
            'rules' => [['type' => 'workstation_protection', 'mode' => 'enforce', 'config' => $this->config()]],
        ], $headers);
        $valid->assertCreated();
        $this->assertSame('workstation_protection', PolicyRule::query()->value('rule_type'));
        $this->assertSame($this->config(), PolicyRule::query()->value('rule_config'));

        $invalid = $this->postJson("/api/v1/admin/policies/{$policy->id}/versions", [
            'version_number' => 2,
            'rules' => [
                ['type' => 'time', 'mode' => 'enforce', 'config' => ['timezone' => 'UTC']],
                ['type' => 'workstation_protection', 'mode' => 'enforce', 'config' => $this->config(['file_exclusions' => ['C:\\Windows'], 'overlay' => ['max_size_mb' => 5]])],
            ],
        ], $headers);
        $invalid->assertStatus(422);
        $invalid->assertJsonPath('code', 'validation_failed');
        $invalid->assertJsonStructure(['message', 'code', 'errors' => ['rules.1.config.file_exclusions.0', 'rules.1.config.overlay.max_size_mb']]);
        $this->assertSame(1, PolicyVersion::query()->count(), 'the rejected version was not created');
        $this->assertSame(1, PolicyRule::query()->count());
    }
}
