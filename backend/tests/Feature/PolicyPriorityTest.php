<?php

namespace Tests\Feature;

use App\Models\DmsJob;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Policies\PolicyConflictDetector;
use App\Services\Policies\PolicyDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Priority between DMS policies: the agent lets the higher priority win (PolicyPrecedence); the server sends and shows it. */
class PolicyPriorityTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function policy(int $value, int $priority, string $deviceId): Policy
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Wallpaper '.$value, 'slug' => 'wp-'.Str::random(5), 'category' => 'security', 'status' => 'active', 'priority' => $priority]);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry',
            'rule_config' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'Wallpaper', 'type' => 'DWORD', 'value' => $value], 'enforce' => true]);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'device', 'target_id' => $deviceId, 'created_at' => now(), 'updated_at' => now()]);

        return $policy;
    }

    public function test_apply_jobs_carry_the_priority_and_existing_policies_default_to_50(): void
    {
        $pc = $this->makeDevice();
        $policy = $this->policy(1, 80, $pc->id);
        $version = PolicyVersion::query()->where('policy_id', $policy->id)->firstOrFail();
        app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $pc->id, null);
        $this->assertSame(80, DmsJob::query()->where('job_type', 'apply_policy')->latest()->first()->payload['policy_priority']);

        $plain = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Plain', 'slug' => 'plain', 'category' => 'security', 'status' => 'active']);
        $this->assertSame(50, (int) $plain->fresh()->priority);
    }

    public function test_changing_the_priority_sends_the_policy_again_and_is_audited(): void
    {
        $pc = $this->makeDevice();
        $policy = $this->policy(1, 50, $pc->id);
        $admin = $this->makeSuperAdmin();

        $this->actingAs($admin)->patch(route('admin.policies.update', $policy->id), ['name' => $policy->name, 'slug' => $policy->slug, 'category' => 'security', 'priority' => 90])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Policy updated. The new priority was sent to 1 assignment(s).');
        $this->assertSame(90, (int) $policy->fresh()->priority);
        $this->assertSame(90, DmsJob::query()->where('job_type', 'apply_policy')->latest()->first()->payload['policy_priority']);

        // Saving without a change of priority sends nothing.
        $jobs = DmsJob::query()->count();
        $this->actingAs($admin)->patch(route('admin.policies.update', $policy->id), ['name' => 'Renamed', 'slug' => $policy->slug, 'category' => 'security', 'priority' => 90])
            ->assertSessionHas('status', 'Policy updated.');
        $this->assertSame($jobs, DmsJob::query()->count());

        $this->actingAs($admin)->patch(route('admin.policies.update', $policy->id), ['name' => 'Renamed', 'slug' => $policy->slug, 'category' => 'security', 'priority' => 5000])
            ->assertSessionHasErrors('priority');
    }

    public function test_the_conflict_warning_names_the_winner(): void
    {
        $pc = $this->makeDevice();
        $high = $this->policy(1, 80, $pc->id);
        $low = $this->policy(2, 20, $pc->id);
        $tie = $this->policy(3, 80, (string) Str::uuid());

        $conflicts = collect(app(PolicyConflictDetector::class)->forPolicy($high->id))->keyBy('other_policy_id');
        $this->assertSame('this', $conflicts[$low->id]['winner']);
        $this->assertSame('none', $conflicts[$tie->id]['winner']);
        $this->assertSame('other', collect(app(PolicyConflictDetector::class)->forPolicy($low->id))->firstWhere('other_policy_id', $high->id)['winner']);

        $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $low->id))->assertOk()
            ->assertSee('data-dms-conflict-winner="other"', false)
            ->assertSee('data-policy-priority', false);
    }

    public function test_the_policy_page_priority_texts_are_turkish(): void
    {
        $pc = $this->makeDevice();
        $high = $this->policy(1, 80, $pc->id);
        $this->policy(2, 20, $pc->id);
        $html = (string) $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $high->id))->assertOk()->getContent();
        $missing = array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', ['DMS', 'PC']),
            fn ($p) => str_contains($p, 'riority') || str_contains($p, 'wins'));
        $this->assertSame([], array_values($missing));
    }
}
