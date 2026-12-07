<?php

namespace Tests\Feature\Backup;

use App\Models\AgentPolicy;
use App\Models\Backup\ConfigVersion;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Backup\ConfigVersionService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class ConfigHistoryTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function policyWithRule(array $config): array
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Baseline', 'slug' => 'baseline-'.Str::random(4), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        $rule = PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry', 'rule_config' => $config, 'enforce' => true]);

        return [$policy, $version, $rule];
    }

    public function test_a_policy_change_is_recorded_once_and_identical_content_is_not_stored_twice(): void
    {
        [$policy, , $rule] = $this->policyWithRule(['key' => 'A', 'value' => 1]);
        $versions = ConfigVersion::query()->where('entity_id', $policy->id)->orderBy('version')->get();
        $last = $versions->last();
        $this->assertSame('policy', $last->entity_type);
        $this->assertSame(['key' => 'A', 'value' => 1], $last->snapshot['rules'][0]['config']);
        $count = $versions->count();

        $rule->forceFill(['rule_config' => ['key' => 'A', 'value' => 1]])->save(); // same content
        $this->assertSame($count, ConfigVersion::query()->where('entity_id', $policy->id)->count());

        $rule->forceFill(['rule_config' => ['key' => 'A', 'value' => 2]])->save();
        $now = ConfigVersion::query()->where('entity_id', $policy->id)->orderByDesc('version')->first();
        $this->assertSame($count + 1, $now->version);

        $diff = app(ConfigVersionService::class)->diff((array) $last->snapshot, (array) $now->snapshot);
        $this->assertSame([['path' => 'rules.0.config.value', 'change' => 'changed', 'old' => 1, 'new' => 2]], $diff);
    }

    public function test_the_page_lists_versions_and_shows_a_diff(): void
    {
        [$policy, , $rule] = $this->policyWithRule(['key' => 'A', 'value' => 1]);
        $rule->forceFill(['rule_config' => ['key' => 'A', 'value' => 2]])->save();
        $viewer = $this->makeUser(['config.history.view']);
        $latest = ConfigVersion::query()->where('entity_id', $policy->id)->max('version');

        $this->actingAs($this->makeUser(['devices.read']))->get(route('admin.config-history.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.config-history.index'))->assertOk()->assertSee('Baseline');
        $this->actingAs($viewer)->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id, 'from' => $latest - 1, 'to' => $latest]))
            ->assertOk()->assertSee('rules.0.config.value')->assertDontSee('data-rollback', false);
    }

    public function test_rollback_creates_a_new_draft_version_with_the_old_rules_and_is_audited(): void
    {
        [$policy, , $rule] = $this->policyWithRule(['key' => 'A', 'value' => 1]);
        $oldVersion = ConfigVersion::query()->where('entity_id', $policy->id)->orderByDesc('version')->first();
        $rule->forceFill(['rule_config' => ['key' => 'A', 'value' => 2]])->save();
        $actor = $this->makeUser(['config.history.view', 'config.history.rollback', 'policies.write']);

        $this->actingAs($actor)->post(route('admin.config-history.rollback', ['id' => $oldVersion->id]))->assertSessionHas('status');

        $drafts = PolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'draft')->get();
        $this->assertCount(1, $drafts);
        $this->assertSame(2, (int) $drafts[0]->version_number);
        $this->assertSame(['key' => 'A', 'value' => 1], PolicyRule::query()->where('policy_version_id', $drafts[0]->id)->first()->rule_config);
        $newest = ConfigVersion::query()->where('entity_id', $policy->id)->orderByDesc('version')->first();
        $this->assertSame('rollback', $newest->source);
        $this->assertSame($oldVersion->id, $newest->rolled_back_from);
        $this->assertDatabaseHas('audit_logs', ['action' => 'config.rollback']);
        // the original active version is untouched: publishing the draft is the normal Policies flow
        $this->assertSame(['key' => 'A', 'value' => 2], PolicyRule::query()->where('policy_version_id', PolicyVersion::query()->where('policy_id', $policy->id)->where('version_number', 1)->first()->id)->first()->rule_config);
    }

    public function test_rollback_needs_both_the_history_and_the_module_permission(): void
    {
        [$policy] = $this->policyWithRule(['key' => 'A']);
        $v = ConfigVersion::query()->where('entity_id', $policy->id)->first();

        $this->actingAs($this->makeUser(['config.history.view']))->post(route('admin.config-history.rollback', ['id' => $v->id]))->assertForbidden();
        $this->actingAs($this->makeUser(['config.history.rollback']))->post(route('admin.config-history.rollback', ['id' => $v->id]))->assertSessionHasErrors('rollback');
        $this->assertSame(0, PolicyVersion::query()->where('status', 'draft')->count());
    }

    public function test_integration_snapshots_never_contain_secrets_and_rollback_keeps_the_stored_secret(): void
    {
        $manager = app(ConnectorManager::class);
        $i = $manager->create('webhook', 'Hook', ['url' => 'https://a.example.org/x', 'signing_secret' => 'TOPSECRET-0123456789']);
        $manager->update($i, 'Hook', ['url' => 'https://b.example.org/y'], null);

        $all = ConfigVersion::query()->where('entity_type', 'integration')->where('entity_id', $i->id)->orderBy('version')->get();
        $this->assertGreaterThanOrEqual(2, $all->count());
        foreach ($all as $v) {
            $this->assertStringNotContainsString('TOPSECRET-0123456789', json_encode($v->snapshot));
            $this->assertArrayNotHasKey('signing_secret', $v->snapshot['config']);
        }
        $first = $all->first(fn ($v) => ($v->snapshot['config']['url'] ?? '') === 'https://a.example.org/x');
        $actor = $this->makeUser(['config.history.rollback', 'settings.manage']);

        $this->actingAs($actor)->post(route('admin.config-history.rollback', ['id' => $first->id]))->assertSessionHas('status');

        $fresh = $i->refresh();
        $this->assertSame('https://a.example.org/x', $fresh->config['url']);
        $this->assertSame('TOPSECRET-0123456789', $fresh->secrets['signing_secret']);
    }

    public function test_an_agent_policy_rollback_asks_for_the_password_when_it_widens_run_command_and_applies_at_once(): void
    {
        $device = \App\Models\DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab']);
        $actor = $this->makeUser(['config.history.rollback', 'policies.write']);
        $service = app(\App\Services\AgentPolicy\AgentPolicyService::class);
        $p1 = $service->propose('group', $device->id, ['run_command_enabled' => true, 'run_command_allowlist_sha256' => [str_repeat('a', 64)]], $actor, 'password');
        $this->assertSame('active', $p1->status, 'the right password enables run_command at once');
        $service->propose('group', $device->id, ['run_command_enabled' => false], $actor);

        $old = ConfigVersion::query()->where('entity_type', 'agent_policy')->get()->first(fn ($v) => ($v->snapshot['settings']['run_command_enabled'] ?? false) === true);
        $this->assertNotNull($old);

        // Wrong or missing password: nothing changes.
        $this->actingAs($actor)->post(route('admin.config-history.rollback', ['id' => $old->id]), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($actor)->post(route('admin.config-history.rollback', ['id' => $old->id]))->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, AgentPolicy::query()->where('status', 'pending')->count());
        $this->assertFalse((bool) ($service->activeFor('group', $device->id)->settings['run_command_enabled'] ?? false));

        $this->actingAs($actor)->post(route('admin.config-history.rollback', ['id' => $old->id]), ['confirm_password' => 'password'])->assertSessionHas('status');
        $this->assertSame(0, AgentPolicy::query()->where('status', 'pending')->count());
        $this->assertTrue((bool) $service->activeFor('group', $device->id)->settings['run_command_enabled']);
    }
}
