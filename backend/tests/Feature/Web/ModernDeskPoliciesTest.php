<?php

namespace Tests\Feature\Web;

use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Software and updates > Policies: the rules deck, the rule sheet (detail) and the settings list (categories). */
class ModernDeskPoliciesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function makePolicy(string $name, string $status, bool $assigned): Policy
    {
        $policy = Policy::query()->create([
            'id' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name), 'category' => 'security/device_control', 'status' => $status, 'priority' => 70,
        ]);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => $status === 'active' ? 'active' : 'draft']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry', 'rule_config' => ['path' => 'HKLM\\Software\\Test', 'name' => 'X', 'type' => 'DWORD', 'value' => 1], 'enforce' => true]);
        if ($assigned) {
            $groupId = (string) Str::uuid();
            DB::table('device_groups')->insert(['id' => $groupId, 'name' => 'Lab '.$name, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'group', 'target_id' => $groupId, 'rollout_strategy' => 'immediate', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $policy;
    }

    public function test_the_list_is_a_rules_deck_with_the_same_forms_and_routes_as_the_classic_page(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $live = $this->makePolicy('Block USB Alpha', 'active', true);
        $idle = $this->makePolicy('Idle Beta', 'active', false);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.policies'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-pol', $html);
        $this->assertSame(2, preg_match_all('/data-mu-pol data-status=/', $html));
        $this->assertStringContainsString('href="'.route('admin.policies.show', $live->id).'"', $html);
        // Delete keeps its route, method override, CSRF token and the confirmation attribute the page script asks with.
        $this->assertMatchesRegularExpression('/action="'.preg_quote(route('admin.policies.delete', $idle->id), '/').'" data-confirm-delete="Idle Beta">\s*<input type="hidden" name="_token"/', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $html);
        // An active policy that reaches nothing is flagged; the create form is untouched.
        $this->assertStringContainsString('data-idle="1"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.create').'"', $html);
        $this->assertStringContainsString('name="preset"', $html);
        $this->assertStringContainsString('data-pol-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-pol-classic] { display: none !important; }', $html);
    }

    public function test_an_empty_list_shows_the_empty_deck_and_the_create_card(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-pol-empty', $html);
        $this->assertStringContainsString('id="create-policy"', $html);
    }

    public function test_the_detail_page_is_an_object_view_and_keeps_every_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy('Rule Sheet Gamma', 'active', true);
        $version = PolicyVersion::query()->where('policy_id', $policy->id)->firstOrFail();

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.policies.show', $policy->id))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-pd', $html);
        $this->assertStringContainsString('data-mu-pd-version="1"', $html);
        $this->assertStringContainsString('id="policy-version-1"', $html);
        foreach (['policy-settings', 'publish-version', 'policy-versions', 'policy-danger'] as $anchor) {
            $this->assertStringContainsString('id="'.$anchor.'"', $html, $anchor);
            $this->assertStringContainsString('data-mu-pd-nav="'.$anchor.'"', $html, $anchor);
        }
        // The dock saves through the settings form's own id.
        $this->assertStringContainsString('form="policy-settings-form"', $html);
        $this->assertStringContainsString('id="policy-settings-form" method="POST" action="'.route('admin.policies.update', $policy->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.versions.create', $policy->id).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.versions.update', [$policy->id, $version->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.versions.assignments.create', [$policy->id, $version->id]).'"', $html);
        $this->assertStringContainsString("confirm('Delete this policy? Versions must be deleted first.')", $html);
        $this->assertStringContainsString('data-pd-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-pd-classic] { display: none !important; }', $html);
    }

    public function test_categories_are_an_inset_list_with_inline_add_rename_and_delete(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makePolicy('Category User', 'draft', false);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.policy-categories'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-desk-pcat', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.categories.create').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.categories.update').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.policies.categories.delete').'"', $html);
        $this->assertStringContainsString('name="current_category" value="security/device_control"', $html);
        $this->assertStringContainsString('name="new_category"', $html);
        $this->assertStringContainsString('name="replace_with"', $html);
        // Deleting asks first, through the layout's confirm attribute.
        $this->assertMatchesRegularExpression('/data-mu-pcat-panel="delete"[^>]*data-confirm-message="[^"]+"/', $html);
        $this->assertStringContainsString('data-pcat-classic', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-pcat-classic] { display: none !important; }', $html);
    }

    public function test_the_pages_are_translated(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $policy = $this->makePolicy('Turkish Delta', 'active', true);
        $this->makePolicy('Turkish Idle', 'active', false);

        $tr = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('Her ilke bir kural kartıdır', $tr);
        $this->assertStringContainsString('Hiçbir bilgisayara ulaşmıyor', $tr);

        foreach ([
            route('admin.policies'),
            route('admin.policies.show', $policy->id),
            route('admin.policy-categories'),
        ] as $url) {
            $page = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            // Data stays as it is: the policy name, the rule JSON of the preset library and the sample names of the classic forms.
            $left = array_values(array_filter(
                app(UiTextLocalizer::class)->untranslated($page, 'tr'),
                fn (string $text) => ! str_starts_with($text, '{') && ! in_array($text, ['Turkish Delta', 'Intel(R) Ethernet Connection', 'Pacific Standard Time', 'Accounting-Laptops'], true),
            ));
            $this->assertSame([], $left, $url);
        }

        $empty = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.policy-categories'))->getContent();
        $this->assertStringContainsString('Her ilke ve hazır ayar bir kategoride durur', $empty);
    }
}
