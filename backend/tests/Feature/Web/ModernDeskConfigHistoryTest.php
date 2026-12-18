<?php

namespace Tests\Feature\Web;

use App\Models\Backup\ConfigVersion;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Configuration history: the version tape with commits, a code-review diff and the same filter, links and rollback form as the classic page. */
class ModernDeskConfigHistoryTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    /** @return array{0:Policy,1:PolicyRule} */
    private function policyWithTwoVersions(string $name = 'Baseline'): array
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => 'bl-'.Str::random(4), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        $rule = PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry', 'rule_config' => ['key' => 'A', 'value' => 1], 'enforce' => true]);
        $rule->forceFill(['rule_config' => ['key' => 'A', 'value' => 2]])->save();

        return [$policy, $rule];
    }

    public function test_the_tape_shows_commits_a_review_diff_and_keeps_the_classic_routes(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$policy] = $this->policyWithTwoVersions();
        $latest = (int) ConfigVersion::query()->where('entity_id', $policy->id)->max('version');
        $older = ConfigVersion::query()->where('entity_id', $policy->id)->where('version', $latest - 1)->firstOrFail();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id]))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-confhist', $html);
        $this->assertStringContainsString('data-ch-version="'.$latest.'"', $html);
        $this->assertStringContainsString('class="ch-line ch-line--del"', $html);
        $this->assertStringContainsString('class="ch-line ch-line--add"', $html);
        // Filter, items and diff links use the same query as the classic page.
        $this->assertStringContainsString('<select name="type" onchange="this.form.submit()">', $html);
        $this->assertStringContainsString(route('admin.config-history.index', ['type' => 'policy']), $html);
        $this->assertStringContainsString(e(route('admin.config-history.index', ['type' => '', 'entity' => 'policy|'.$policy->id, 'from' => max(1, $latest - 1), 'to' => $latest])), $html);
        // The rollback form posts to the same route, with the same confirmation, and only on non-current versions.
        $this->assertStringContainsString('action="'.route('admin.config-history.rollback', ['id' => $older->id]).'" class="ch-roll" onsubmit="return confirm(\'Create a new version from this one?\')"', $html);
        // The classic page stays underneath and is hidden only in the modern view.
        $this->assertStringContainsString('data-config-history-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-config-history-classic] { display: none !important; }', $html);
    }

    public function test_a_viewer_without_the_rollback_permission_gets_no_rollback_button(): void
    {
        [$policy] = $this->policyWithTwoVersions();
        $this->actingAs($this->makeUser(['config.history.view']));

        $html = (string) $this->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id]))->assertOk()->getContent();

        $this->assertStringContainsString('data-ch-version', $html);
        $this->assertStringNotContainsString('class="ch-roll"', $html);
    }

    public function test_labels_and_values_are_escaped(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        [$policy, $rule] = $this->policyWithTwoVersions('<script>alert(1)</script>');
        $rule->forceFill(['rule_config' => ['key' => '<script>alert(2)</script>', 'value' => 3]])->save();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id]))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
    }

    public function test_the_empty_state_and_the_tape_are_in_turkish(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $empty = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.config-history.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Her ayarın sürümleri', $empty);

        [$policy] = $this->policyWithTwoVersions();
        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id]))->assertOk()->getContent();
        $this->assertStringContainsString('Değişti', $tr);
        $this->assertStringContainsString('Öncekiyle karşılaştır', $tr);

        $en = (string) $this->withSession(['locale' => 'en'])->get(route('admin.config-history.index', ['entity' => 'policy|'.$policy->id]))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($en, 'tr')));
        $enEmpty = (string) $this->withSession(['locale' => 'en'])->get(route('admin.config-history.index'))->getContent();
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($enEmpty, 'tr')));
    }
}
