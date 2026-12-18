<?php

namespace Tests\Feature\Web;

use App\Models\Assets\Asset;
use App\Models\Assets\SoftwareLicense;
use App\Models\SoftwareUsage\LicensedProgram;
use App\Models\SoftwareUsage\SoftwareUsageDaily;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Assets and Software usage apps: each page has its own layout, the classic markup stays underneath, Turkish is complete. */
class ModernDeskAssetsAppsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function asset(array $over = []): Asset
    {
        return Asset::query()->create($over + ['asset_tag' => 'T-'.random_int(1000, 9999), 'name' => 'Lab PC', 'kind' => 'computer', 'status' => 'deployed', 'manufacturer' => 'DX', 'model' => 'X-100',
            'serial_number' => 'SN123', 'purchase_date' => now()->subYears(2), 'warranty_end' => now()->addMonths(5), 'assigned_label' => 'u.lovelace']);
    }

    private function untranslated(string $html): array
    {
        return array_values(array_filter(app(UiTextLocalizer::class)->untranslated($html, 'tr'), fn ($t) => ! str_contains((string) $t, 'PC-0009')));
    }

    private function page(string $route, array $params = [], string $locale = 'en'): string
    {
        return (string) $this->withSession(['locale' => $locale])->get(route($route, $params))->assertOk()->getContent();
    }

    private function program(): LicensedProgram
    {
        $device = $this->makeDevice();
        $path = 'C:\\Program Files\\IBM\\SPSS\\stats.exe';
        foreach ([0, 1, 2] as $ago) {
            SoftwareUsageDaily::query()->create(['device_id' => $device->id, 'day' => now()->utc()->subDays($ago)->toDateString(), 'exe' => 'stats.exe', 'path' => $path,
                'path_key' => SoftwareUsageDaily::pathKey($path), 'product' => 'IBM SPSS Statistics', 'publisher' => 'IBM Corp.', 'minutes' => 60 * ($ago + 1), 'launches' => 2]);
        }

        return LicensedProgram::query()->create(['name' => 'SPSS', 'match_exe' => ['stats.exe'], 'match_name_contains' => 'SPSS Statistics', 'seats_owned' => 5, 'cost_per_seat' => 100]);
    }

    public function test_the_register_is_a_shelf_of_tags_with_the_same_filters_and_actions(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->asset(['asset_tag' => 'PC-0001']);
        $this->asset(['asset_tag' => 'PC-0002', 'status' => 'in_repair', 'name' => 'Old PC']);

        $html = $this->page('admin.assets.register');
        $this->assertStringContainsString('mu-only mu-ak mu-areg', $html);
        $this->assertSame(2, substr_count($html, 'class="mu-areg-tag mu-lg"'));
        $this->assertStringContainsString('href="'.route('admin.assets.register.show', ['assetId' => $a->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.register.sync').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.assets.register.create').'"', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('status=in_repair', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-areg-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('data-asset-table', $html);

        $filtered = $this->page('admin.assets.register', ['status' => 'in_repair']);
        $this->assertSame(1, substr_count($filtered, 'class="mu-areg-tag mu-lg"'));
        $this->assertSame([], $this->untranslated($this->page('admin.assets.register', [])));
    }

    public function test_the_empty_register_and_an_empty_filter_say_so(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->assertStringContainsString('No assets yet', $this->page('admin.assets.register'));
        $this->assertStringContainsString('No asset matches this filter', $this->page('admin.assets.register', ['q' => 'zzz']));
    }

    public function test_one_asset_is_a_product_sheet_with_the_service_and_retire_forms_kept(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->asset(['asset_tag' => 'PC-0009']);

        $html = $this->page('admin.assets.register.show', ['assetId' => $a->id]);
        $this->assertStringContainsString('mu-only mu-ak mu-aprod', $html);
        $this->assertStringContainsString('class="mu-aprod-tag" translate="no">PC-0009', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.register.service', ['assetId' => $a->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.register.retire', ['assetId' => $a->id]).'"', $html);
        $this->assertStringContainsString('Retire or dispose of this asset?', $html);
        $this->assertStringContainsString('name="summary"', $html);
        $this->assertStringContainsString('data-asset-history', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-ashow-classic] { display: none !important; }', $html);
        $this->assertSame([], $this->untranslated($this->page('admin.assets.register.show', ['assetId' => $a->id])));

        $this->actingAs($this->makeUser(['assets.view']));
        $viewer = $this->page('admin.assets.register.show', ['assetId' => $a->id]);
        $this->assertStringNotContainsString('data-mu-service-form', $viewer);
        $this->assertStringNotContainsString('data-mu-retire-form', $viewer);
    }

    public function test_the_asset_forms_keep_their_fields(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->asset();

        $new = $this->page('admin.assets.register.create');
        $this->assertStringContainsString('mu-only mu-ak mu-aform', $new);
        $this->assertStringContainsString('action="'.route('admin.assets.register.store').'"', $new);
        foreach (['asset_tag', 'name', 'kind', 'manufacturer', 'model', 'serial_number', 'status', 'condition', 'assigned_to', 'site', 'building', 'room', 'supplier', 'purchase_date', 'purchase_cost', 'currency', 'invoice_ref', 'warranty_end', 'warranty_provider', 'notes'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $new, $f);
        }
        $edit = $this->page('admin.assets.register.edit', ['assetId' => $a->id]);
        $this->assertStringContainsString('action="'.route('admin.assets.register.update', ['assetId' => $a->id]).'"', $edit);
        $this->assertSame([], $this->untranslated($this->page('admin.assets.register.create', [])));
        $this->assertSame([], $this->untranslated($this->page('admin.assets.register.import', [])));
        $this->assertStringContainsString('mu-only mu-ak mu-aimp', $this->page('admin.assets.register.import'));
    }

    public function test_licenses_are_a_wallet_of_cards_with_edit_and_delete_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $l = SoftwareLicense::query()->create(['name' => 'Office', 'match_pattern' => 'office 365', 'seats' => 3, 'license_key' => 'AAAAA-BBBBB-CCCCC-12345']);

        $html = $this->page('admin.assets.licences');
        $this->assertStringContainsString('mu-only mu-ak mu-alic', $html);
        $this->assertStringContainsString('class="mu-alic-card mu-lg"', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.licences.update', ['licenseId' => $l->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.licences.delete', ['licenseId' => $l->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.assets.licences.store').'"', $html);
        $this->assertStringContainsString('<span translate="no">...2345</span>', $html);
        $this->assertStringNotContainsString('AAAAA-BBBBB', $html);
        $this->assertStringContainsString('type="password" name="license_key"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-alic-classic] { display: none !important; }', $html);
        $this->assertSame([], $this->untranslated($this->page('admin.assets.licences', [])));

        SoftwareLicense::query()->delete();
        $this->assertStringContainsString('No licenses recorded', $this->page('admin.assets.licences'));
    }

    public function test_inventory_pages_and_planning_have_their_own_layouts_in_both_languages(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->makeDevice();
        $this->asset();

        foreach (['admin.assets.hardware' => 'mu-ahw', 'admin.assets.clients' => 'mu-acl', 'admin.assets.software' => 'mu-asw', 'admin.assets.planning' => 'mu-apl'] as $route => $cls) {
            $html = $this->page($route);
            $this->assertStringContainsString('mu-only mu-ak '.$cls, $html, $route);
            $this->assertSame([], $this->untranslated($this->page($route, [])), $route);
        }
        $this->assertStringContainsString('action="'.route('admin.assets.planning.save').'"', $this->page('admin.assets.planning'));
        $this->assertStringContainsString('name="flag_expired_warranty"', $this->page('admin.assets.planning'));
    }

    public function test_software_usage_pages_are_a_rail_a_timeline_a_leaderboard_and_a_setup_sheet(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $p = $this->program();

        $index = $this->page('admin.software-usage.index');
        $this->assertStringContainsString('mu-only mu-ak mu-sui', $index);
        $this->assertStringContainsString('class="mu-sui-lane mu-lg"', $index);
        $this->assertStringContainsString('href="'.route('admin.software-usage.show', ['programId' => $p->id, 'days' => 30]).'"', $index);
        $this->assertStringContainsString('action="'.route('admin.software-usage.settings').'"', $index);
        $this->assertStringContainsString('html[data-ui="modern"] [data-suidx-classic] { display: none !important; }', $index);
        $this->assertStringContainsString('data-mu-period-link="90"', $index);

        $show = $this->page('admin.software-usage.show', ['programId' => $p->id]);
        $this->assertStringContainsString('mu-only mu-ak mu-sus', $show);
        $this->assertStringContainsString('class="mu-sus-cols"', $show);
        $this->assertStringContainsString('data-day="'.now()->utc()->toDateString().'"', $show);
        $this->assertStringContainsString('href="'.route('admin.software-usage.edit', ['programId' => $p->id]).'"', $show);

        $all = $this->page('admin.software-usage.all');
        $this->assertStringContainsString('mu-only mu-ak mu-sua', $all);
        $this->assertStringContainsString('mu-sua-row mu-lg', $all);
        $this->assertStringContainsString('name="q"', $all);

        $new = $this->page('admin.software-usage.create');
        $this->assertStringContainsString('action="'.route('admin.software-usage.store').'"', $new);
        foreach (['name', 'match_exe', 'match_path_contains', 'match_name_contains', 'seats_owned', 'cost_per_seat', 'notes'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $new, $f);
        }
        $edit = $this->page('admin.software-usage.edit', ['programId' => $p->id]);
        $this->assertStringContainsString('action="'.route('admin.software-usage.delete', ['programId' => $p->id]).'"', $edit);

        foreach ([['admin.software-usage.index', []], ['admin.software-usage.show', ['programId' => $p->id]], ['admin.software-usage.all', []], ['admin.software-usage.create', []], ['admin.software-usage.edit', ['programId' => $p->id]]] as [$r, $params]) {
            $this->assertSame([], $this->untranslated($this->page($r, $params)), $r);
        }
    }

    public function test_an_empty_software_usage_says_so_and_a_viewer_cannot_manage(): void
    {
        $this->actingAs($this->makeUser(['software_usage.view']));

        $index = $this->page('admin.software-usage.index');
        $this->assertStringContainsString('data-mu-no-programs', $index);
        $this->assertStringNotContainsString('action="'.route('admin.software-usage.settings').'"', $index);
        $this->assertStringContainsString('No PC has reported program usage in this period.', $this->page('admin.software-usage.all'));
    }
}
