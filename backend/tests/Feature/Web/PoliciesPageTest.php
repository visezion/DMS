<?php

namespace Tests\Feature\Web;

use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** The Policies page: your policies first with what each one reaches, then the preset gallery and the create form. */
class PoliciesPageTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private function policy(string $name, string $status = 'active'): PolicyVersion
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name), 'category' => 'security/network', 'status' => $status, 'priority' => 50]);

        return PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
    }

    private function assign(PolicyVersion $version, string $type, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => $type,
                'target_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_each_policy_shows_what_it_reaches_and_the_totals_cover_every_policy(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $assigned = $this->policy('Firewall on');
        $this->assign($assigned, 'group', 2);
        $this->assign($assigned, 'device', 1);
        $this->policy('Lonely draft', 'draft');

        $html = $this->get(route('admin.policies'))->assertOk()->getContent();

        $row = substr($html, (int) strpos($html, '>Firewall on</a>'), 3000);
        // The page has two copies of the roster: the Modern deck (first, a "groups" / "PCs" definition list) and the classic table (a "2 groups" / "1 PC" chip).
        $this->assertMatchesRegularExpression('#<dt>groups</dt>\s*<dd[^>]*>2</dd>#', $row);
        $this->assertMatchesRegularExpression('#<dt>PCs</dt>\s*<dd[^>]*>1</dd>#', $row);
        $this->assertStringContainsString('<span>2 groups</span>', $html);
        $this->assertStringContainsString('<span>1 PC</span>', $html);
        $lonely = substr($html, (int) strpos($html, '>Lonely draft</a>'), 3000);
        $this->assertStringContainsString('Not assigned yet', $lonely);

        $this->assertStringContainsString('data-policy-status="draft"', $html);
        $this->assertStringContainsString('data-status-filter="active"', $html);
        // Stat tiles: one active policy, one assigned, out of two.
        $this->assertMatchesRegularExpression('/Active<\/span>.*?>\s*1\s*</s', $html);
        $this->assertMatchesRegularExpression('/Assigned<\/span>.*?>\s*1\s*</s', $html);
    }

    public function test_presets_are_a_searchable_gallery_grouped_by_area_with_a_blank_start(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));

        $html = $this->get(route('admin.policies'))->assertOk()->getContent();

        $this->assertStringContainsString('id="preset-search"', $html);
        $this->assertStringContainsString('data-area-filter="security"', $html);
        $this->assertStringContainsString('class="pol-preset quick-blank-btn"', $html);
        $this->assertMatchesRegularExpression('/class="pol-preset quick-catalog-btn"[^>]*data-area="security"/', $html);
        $this->assertStringContainsString('No preset matches this search.', $html);
        // Rows and cards set their own display, so the filters' hidden class must win explicitly, and the removal chips sit in plain wrappers.
        $this->assertStringContainsString('.pol-row.hidden, .pol-preset.hidden { display: none; }', $html);
        $this->assertStringContainsString('<span class="hidden" data-removal="1"><span class="ds-chip">', $html);
        // The delete prompt reads the name from a data attribute, so a quote in a name cannot break the script.
        $this->assertStringNotContainsString("onsubmit=\"return confirm('Delete policy", $html);
    }

    public function test_a_policy_on_another_tenant_is_not_counted(): void
    {
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
        $this->policy('Mine');
        $other = Policy::query()->withoutGlobalScopes()->create(['id' => (string) Str::uuid(), 'tenant_id' => (string) Str::uuid(), 'name' => 'Theirs', 'slug' => 'theirs', 'category' => 'security/network', 'status' => 'active', 'priority' => 50]);

        $html = $this->get(route('admin.policies'))->assertOk()->getContent();

        $this->assertStringNotContainsString('>Theirs</a>', $html);
        $this->assertStringContainsString('1 total', $html);
        $this->assertNotNull($other->id);
    }
}
