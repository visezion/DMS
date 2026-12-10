<?php

namespace Tests\Feature\Assets;

use App\Models\Assets\Asset;
use App\Models\Assets\AssetEvent;
use App\Models\Assets\SoftwareLicense;
use App\Models\Device;
use App\Models\Identity\DirectoryUser;
use App\Services\Assets\AssetCsv;
use App\Services\Assets\AssetInventorySync;
use App\Services\Assets\AssetRegistry;
use App\Services\Assets\ReplacementPlanner;
use App\Services\Assets\SoftwareCompliance;
use App\Support\Code39;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class AssetsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function inventory(array $over = []): array
    {
        return array_replace_recursive([
            'device_identity' => ['manufacturer' => 'Dell Inc.', 'model' => 'OptiPlex 7090', 'serial_number' => 'SN-12345', 'bios_uefi_version' => 'A12'],
            'cpu' => ['model' => 'Intel i5-10500', 'logical_cores' => 12],
            'memory' => ['total_bytes' => 16 * 1073741824],
            'disks' => [['name' => 'C:\\', 'total_bytes' => 512 * 1073741824, 'free_bytes' => 1]],
            'network' => ['adapters' => [['name' => 'Ethernet', 'mac' => 'aabbccddeeff'], ['name' => 'Lo', 'mac' => '000000000000']]],
            'installed_software' => [['name' => 'Microsoft Office 365', 'version' => '16.0', 'publisher' => 'Microsoft'], ['name' => 'Firefox', 'version' => '120']],
        ], $over);
    }

    public function test_device_creation_auto_creates_asset_and_checkin_updates_it(): void
    {
        $device = $this->makeDevice(['tags' => ['inventory' => $this->inventory(), 'inventory_updated_at' => now()->toIso8601String()]]);

        $asset = Asset::query()->where('device_id', $device->id)->first();
        $this->assertNotNull($asset, 'asset created from inventory');
        $this->assertSame('Dell Inc.', $asset->manufacturer);
        $this->assertSame('OptiPlex 7090', $asset->model);
        $this->assertSame('SN-12345', $asset->serial_number);
        $this->assertSame(16.0, (float) $asset->specs['ram_gb']);
        $this->assertSame(512.0, (float) $asset->specs['disk_gb']);
        $this->assertSame(['AA:BB:CC:DD:EE:FF'], $asset->specs['macs']);
        $this->assertSame('A12', $asset->specs['bios']);
        $this->assertStringStartsWith('AST-', $asset->asset_tag);

        // A later check-in with more RAM updates the same asset (1:1) and records a history entry.
        $device->update(['tags' => ['inventory' => $this->inventory(['memory' => ['total_bytes' => 32 * 1073741824]]), 'inventory_updated_at' => now()->toIso8601String()]]);
        $this->assertSame(1, Asset::query()->where('device_id', $device->id)->count());
        $asset->refresh();
        $this->assertSame(32.0, (float) $asset->specs['ram_gb']);
        $this->assertTrue(AssetEvent::query()->where('asset_id', $asset->id)->where('type', 'inventory')->exists());

        // An identical report changes nothing and adds no event.
        $count = AssetEvent::query()->where('asset_id', $asset->id)->count();
        $device->update(['tags' => ['inventory' => $this->inventory(['memory' => ['total_bytes' => 32 * 1073741824]]), 'inventory_updated_at' => now()->addMinute()->toIso8601String()]]);
        $this->assertSame($count, AssetEvent::query()->where('asset_id', $asset->id)->count());
    }

    public function test_manual_override_of_inventory_field_is_kept_and_backfill_works(): void
    {
        $device = $this->makeDevice(['tags' => ['inventory' => $this->inventory()]]);
        $asset = Asset::query()->where('device_id', $device->id)->firstOrFail();
        app(AssetRegistry::class)->update($asset, ['model' => 'Custom Name'], null);
        $device->update(['tags' => ['inventory' => $this->inventory(['device_identity' => ['model' => 'OptiPlex 9999']]), 'inventory_updated_at' => now()->toIso8601String()]]);
        $this->assertSame('Custom Name', $asset->refresh()->model);

        Asset::query()->delete();
        $r = app(AssetInventorySync::class)->syncAll();
        $this->assertGreaterThanOrEqual(1, $r['created']);
        $this->assertSame(1, Asset::query()->where('device_id', $device->id)->count());
    }

    public function test_lifecycle_history_is_append_only_and_records_changes(): void
    {
        $reg = app(AssetRegistry::class);
        $user = $this->makeSuperAdmin();
        $asset = $reg->create(['name' => 'Projector A', 'kind' => 'projector', 'serial_number' => 'PJ-1'], $user);
        $person = DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => 'ann', 'display_name' => 'Ann Teacher', 'state' => 'active', 'source' => 'local']);

        $reg->assign($asset, $person->id, null, $user);
        $reg->update($asset->refresh(), ['room' => 'Room 12', 'building' => 'Science', 'condition' => 'good'], $user);
        $reg->logService($asset->refresh(), 'repair', 'Lamp replaced', 'started', $user);
        $this->assertSame('in_repair', $asset->refresh()->status);
        $reg->logService($asset, 'repair', 'Lamp replaced, tested', 'completed', $user);
        $this->assertSame('deployed', $asset->refresh()->status);
        $reg->retire($asset, 'retired', 'recycled', 'end of life', $user);

        $types = AssetEvent::query()->where('asset_id', $asset->id)->pluck('type')->all();
        foreach (['created', 'assigned', 'moved', 'condition', 'repair', 'status', 'retired'] as $t) {
            $this->assertContains($t, $types, "missing {$t}");
        }
        $asset->refresh();
        $this->assertSame('retired', $asset->status);
        $this->assertNull($asset->assigned_label);
        $this->assertNotNull($asset->retired_at);

        $event = AssetEvent::query()->where('asset_id', $asset->id)->first();
        $this->expectException(\LogicException::class);
        $event->update(['summary' => 'tampered']);
    }

    public function test_history_rows_cannot_be_deleted(): void
    {
        $asset = app(AssetRegistry::class)->create(['name' => 'X'], null);
        $this->expectException(\LogicException::class);
        AssetEvent::query()->where('asset_id', $asset->id)->first()->delete();
    }

    public function test_license_compliance_counts_installs_against_seats(): void
    {
        $this->makeDevice(['tags' => ['inventory' => $this->inventory()]]);
        $this->makeDevice(['tags' => ['inventory' => $this->inventory()]]);
        $this->makeDevice(['tags' => ['inventory' => $this->inventory(['installed_software' => [['name' => 'Firefox']]])]]);

        SoftwareLicense::query()->create(['name' => 'Office', 'match_pattern' => 'office 365', 'seats' => 1, 'license_key' => 'AAAAA-BBBBB-CCCCC-12345']);
        SoftwareLicense::query()->create(['name' => 'Enough', 'match_pattern' => 'firefox', 'seats' => 10]);
        SoftwareLicense::query()->create(['name' => 'Old', 'match_pattern' => 'firefox', 'seats' => 10, 'expires_at' => now()->subDay()->toDateString()]);

        $rows = app(SoftwareCompliance::class)->compliance()->keyBy(fn ($r) => $r['license']->name);
        $this->assertSame(2, $rows['Office']['installed']);
        $this->assertSame('over', $rows['Office']['status']);
        $this->assertSame(1, $rows['Office']['over_by']);
        $this->assertSame('compliant', $rows['Enough']['status']);
        $this->assertSame(3, $rows['Enough']['installed']);
        $this->assertSame('expired', $rows['Old']['status']);

        // The key is encrypted at rest and hidden from serialisation.
        $raw = \DB::table('software_licenses')->where('name', 'Office')->value('license_key');
        $this->assertStringNotContainsString('AAAAA', (string) $raw);
        $this->assertArrayNotHasKey('license_key', SoftwareLicense::query()->where('name', 'Office')->first()->toArray());

        $titles = app(SoftwareCompliance::class)->installed()['titles'];
        $this->assertSame(3, $titles->firstWhere('name', 'Firefox')['installs']);
    }

    public function test_replacement_planning_uses_only_configured_thresholds(): void
    {
        $reg = app(AssetRegistry::class);
        $old = $reg->create(['name' => 'Old PC', 'kind' => 'computer', 'status' => 'deployed', 'purchase_date' => now()->subYears(6)->toDateString(), 'warranty_end' => now()->subYear()->toDateString()]);
        $old->forceFill(['specs' => ['ram_gb' => 4, 'disk_gb' => 128]])->save();
        $new = $reg->create(['name' => 'New PC', 'kind' => 'computer', 'status' => 'deployed', 'purchase_date' => now()->subMonths(6)->toDateString(), 'warranty_end' => now()->addYears(2)->toDateString()]);
        $new->forceFill(['specs' => ['ram_gb' => 16, 'disk_gb' => 512]])->save();
        $reg->create(['name' => 'No data', 'kind' => 'computer', 'status' => 'deployed']);

        $planner = app(ReplacementPlanner::class);
        $this->assertSame([], $planner->plan()->filter(fn ($p) => $p['reasons'] !== [])->all(), 'nothing flagged without thresholds');

        $planner->save(['max_age_years' => 5, 'min_ram_gb' => 8, 'flag_expired_warranty' => '1']);
        $plan = $planner->plan()->keyBy(fn ($p) => $p['asset']->name);
        $this->assertCount(3, $plan['Old PC']['reasons']);
        $this->assertSame([], $plan['New PC']['reasons']);
        $this->assertSame([], $plan['No data']['reasons']);
        $this->assertNotEmpty($plan['No data']['unknown']);
    }

    public function test_csv_import_export_roundtrip_and_formula_neutralised(): void
    {
        $csv = "asset_tag,name,kind,serial_number,status,purchase_date,warranty_end,purchase_cost,assigned_to\n".
               "MON-001,=cmd|' /C calc'!A0,monitor,SER1,deployed,2024-01-05,2027-01-05,\"1,200.50\",Bob\n".
               ",Printer 2,printer,SER2,in_stock,,,,\n".
               "BAD tag!,x,monitor,,,,,,\n";
        $csvSvc = app(AssetCsv::class);
        $parsed = $csvSvc->parse($csv);
        $this->assertCount(2, $parsed['rows']);
        $this->assertNotEmpty($parsed['errors']);
        $res = $csvSvc->apply($parsed['rows'], $this->makeSuperAdmin());
        $this->assertSame(2, $res['created']);

        $mon = Asset::query()->where('asset_tag', 'MON-001')->firstOrFail();
        $this->assertSame('1200.50', (string) $mon->purchase_cost);
        $this->assertSame('Bob', $mon->assigned_label);

        $out = stream_get_contents($csvSvc->export());
        $this->assertStringContainsString("'=cmd", $out, 'formula prefix neutralised');
        $this->assertStringContainsString('MON-001', $out);

        // Re-import matches by tag and updates instead of duplicating.
        $again = $csvSvc->parse("asset_tag,room\nMON-001,Hall\n");
        $this->assertSame('update', $again['rows'][0]['__action']);
        $csvSvc->apply($again['rows'], null);
        $this->assertSame('Hall', $mon->refresh()->room);
        $this->assertSame(2, Asset::query()->count());
    }

    public function test_code39_barcode_and_label_page(): void
    {
        $this->assertTrue(Code39::supports('AST-00001'));
        $this->assertFalse(Code39::supports('AST_00001'));
        $this->assertStringContainsString('<svg', Code39::svg('ast-00001'));
        $this->assertSame('', Code39::svg('bad_tag'));

        $asset = app(AssetRegistry::class)->create(['name' => 'L']);
        $r = $this->actingAs($this->makeUser(['assets.view']))->get(route('admin.assets.register.label', ['assetId' => $asset->id]));
        $r->assertOk()->assertSee($asset->asset_tag)->assertSee('<svg', false);
    }

    public function test_permissions_and_pages(): void
    {
        $asset = app(AssetRegistry::class)->create(['name' => 'Page test', 'kind' => 'printer']);
        $viewer = $this->makeUser(['assets.view']);
        $manager = $this->makeUser(['assets.view', 'assets.manage']);
        $nobody = $this->makeUser(['devices.read']);

        foreach (['admin.assets.register', 'admin.assets.licences', 'admin.assets.planning', 'admin.assets.reports'] as $route) {
            $this->actingAs($viewer)->get(route($route))->assertOk();
            $this->actingAs($nobody)->get(route($route))->assertForbidden();
        }
        $this->actingAs($viewer)->get(route('admin.assets.register.show', ['assetId' => $asset->id]))->assertOk()->assertSee('Page test');
        $this->actingAs($viewer)->get(route('admin.assets.register.export'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.assets.register.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.assets.register.store'), ['name' => 'nope'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.assets.register.retire', ['assetId' => $asset->id]), ['final' => 'retired'])->assertForbidden();

        $this->actingAs($manager)->get(route('admin.assets.register.create'))->assertOk();
        $this->actingAs($manager)->post(route('admin.assets.register.store'), ['name' => 'Projector 9', 'kind' => 'projector', 'serial_number' => 'P9'])->assertRedirect();
        $created = Asset::query()->where('name', 'Projector 9')->firstOrFail();
        $this->actingAs($manager)->post(route('admin.assets.register.update', ['assetId' => $created->id]), ['name' => 'Projector 9', 'room' => 'Lab 3', 'status' => 'deployed', 'assigned_to' => 'Free Text Person'])->assertRedirect();
        $created->refresh();
        $this->assertSame('Lab 3', $created->room);
        $this->assertSame('Free Text Person', $created->assigned_label);
        $this->actingAs($manager)->get(route('admin.assets.register', ['q' => 'Projector']))->assertOk()->assertSee('Projector 9');
        $this->actingAs($manager)->post(route('admin.assets.licences.store'), ['name' => 'Office', 'match_pattern' => 'office', 'seats' => 5, 'license_key' => 'KEY-SECRET-9999'])->assertRedirect();
        $this->actingAs($manager)->get(route('admin.assets.licences'))->assertOk()->assertSee('9999')->assertDontSee('KEY-SECRET');
        $this->actingAs($manager)->post(route('admin.assets.planning.save'), ['max_age_years' => 4])->assertRedirect();
    }

    public function test_csv_import_preview_then_apply_via_ui(): void
    {
        $manager = $this->makeUser(['assets.view', 'assets.manage']);
        $file = UploadedFile::fake()->createWithContent('a.csv', "asset_tag,name,kind\nTV-1,Hall TV,monitor\n");
        $r = $this->actingAs($manager)->post(route('admin.assets.register.import.preview'), ['file' => $file]);
        $r->assertOk()->assertSee('1 to create');
        $this->assertSame(0, Asset::query()->count());
        preg_match('/name="token" value="([A-Za-z0-9]{40})"/', $r->getContent(), $m);
        $this->actingAs($manager)->post(route('admin.assets.register.import.apply'), ['token' => $m[1]])->assertRedirect(route('admin.assets.register'));
        $this->assertSame('Hall TV', Asset::query()->where('asset_tag', 'TV-1')->value('name'));
        // The token is single use and bound to the user.
        $this->actingAs($manager)->post(route('admin.assets.register.import.apply'), ['token' => $m[1]])->assertSessionHasErrors('file');
    }

    public function test_device_page_shows_asset_panel_and_overview_card(): void
    {
        $device = $this->makeDevice(['tags' => ['inventory' => $this->inventory()]]);
        $user = $this->makeSuperAdmin();
        $this->actingAs($user)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertSee('data-device-helpdesk-panel', false);
        $this->actingAs($user)->get(route('admin.assets'))->assertOk()->assertSee('data-asset-register-card', false);
    }

    public function test_history_and_client_management_show_words_not_raw_keys(): void
    {
        $asset = app(AssetRegistry::class)->create(['name' => 'Words test', 'kind' => 'printer']);
        $viewer = $this->makeUser(['assets.view', 'devices.read']);
        $this->actingAs($viewer)->get(route('admin.assets.register.show', ['assetId' => $asset->id]))
            ->assertOk()->assertSee('>Created</span>', false)->assertDontSee('>created</span>', false);
        $this->assertSame('Reconcile software inventory', \App\Support\Admin\JobTypeLabel::label('reconcile_software_inventory'));
    }

    public function test_client_management_page_renders_the_last_deployment_as_words(): void
    {
        $device = $this->makeDevice();
        $job = \App\Models\DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => 'reconcile_software_inventory', 'status' => 'queued', 'priority' => 100,
            'payload' => [], 'target_type' => 'device', 'target_id' => $device->id, 'created_by' => null,
        ]);
        \App\Models\JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.assets.clients'))->assertOk()->getContent();

        $this->assertStringContainsString('Reconcile software inventory', $html);
        $this->assertStringContainsString('<span>Pending</span>', $html);
        $this->assertStringNotContainsString('reconcile_software_inventory', $html);
    }
}
