<?php

namespace Tests\Feature\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Permission;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Printing\PaperCutHealth;
use App\Services\Printing\PrintingSettings;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** The PaperCut "works end to end" check list: on the card, the PaperCut client page, the setup checklist and the PC page. */
class PaperCutHealthTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private const ALL = ['printing.view', 'printing.manage', 'printing.deploy', 'settings.manage', 'devices.read', 'groups.read'];

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
    }

    private function user(Tenant $tenant): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach (self::ALL as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    private function connector(bool $enabled = true): ConnectorInstance
    {
        $i = new ConnectorInstance(['id' => (string) Str::uuid(), 'connector' => 'papercut', 'name' => 'PaperCut', 'enabled' => $enabled, 'scope' => 'tenant',
            'config' => ['server_host' => 'pc.example.org', 'allow_private_network' => true, 'licence_confirmed' => true],
            'secrets' => ['xmlrpc_token' => 'xr-token-SECRET-1', 'health_key' => 'health-key-SECRET-2']]);
        $i->state = $enabled ? ConnectorInstance::STATE_ENABLED : ConnectorInstance::STATE_DISABLED;
        $i->save();

        return $i;
    }

    /** Everything set up: connector, cached status, client package on one group with one installed PC that applied its sync. */
    private function everything(Tenant $t, array $client = ['server-name' => 'pc.example.org', 'server-ip' => '', 'server-port' => '9191']): array
    {
        $instance = $this->connector();
        Cache::forever('printing:papercut:status:'.$t->id, ['ok' => true, 'total_users' => 5, 'printers_total' => 2, 'printers_in_error' => 0, 'checked_at' => now()->toIso8601String(), 'error' => null]);
        $settings = app(PrintingSettings::class);
        $settings->setEnabled(true);
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'PaperCut MF Client', 'slug' => 'papercut-mf-client', 'publisher' => 'x', 'package_type' => 'archive', 'is_active' => true]);
        $version = PackageVersion::query()->create(['id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '24.1', 'channel' => 'stable', 'install_args' => [], 'uninstall_args' => [], 'detection_rules' => [], 'is_deprecated' => false]);
        $settings->setPapercutPackageVersionId($version->id);
        $settings->setPapercutClientServer($client);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id]);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_archive', 'status' => 'queued', 'priority' => 100, 'payload' => ['package_version_id' => $version->id], 'target_type' => 'group', 'target_id' => $group->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'success']);
        PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'dirty' => false, 'status' => 'applied', 'last_result_at' => now(), 'papercut_status' => 'configured', 'papercut_at' => now()]);

        return compact('instance', 'group', 'device', 'version');
    }

    public function test_nothing_set_up_starts_with_the_connector(): void
    {
        $t = $this->tenant('org-a');
        $health = Tenancy::runForTenant($t, fn () => app(PaperCutHealth::class)->build());

        $this->assertFalse($health['ok']);
        $this->assertSame('connector', $health['checks'][0]['key']);
        $this->assertFalse($health['checks'][0]['ok']);
        $this->assertSame('connector', $health['next']['key']);
        $this->assertStringContainsString('papercut', (string) $health['next']['fix_url']);
        $this->assertNull(collect($health['checks'])->firstWhere('key', 'server')['ok']);
    }

    public function test_fully_set_up_is_all_ok(): void
    {
        $t = $this->tenant('org-a');
        $health = Tenancy::runForTenant($t, function () use ($t) {
            $this->everything($t);

            return app(PaperCutHealth::class)->build();
        });

        $this->assertSame([], collect($health['checks'])->where('ok', false)->pluck('key')->all());
        $this->assertTrue($health['ok']);
        $this->assertNull($health['next']);
        $this->assertSame(true, collect($health['checks'])->firstWhere('key', 'installed')['ok']);
        $this->assertSame(true, collect($health['checks'])->firstWhere('key', 'settings')['ok']);
    }

    public function test_settings_written_uses_what_each_pc_reported_and_pcs_where_papercut_is_off_do_not_wait(): void
    {
        $t = $this->tenant('org-a');
        $read = fn () => collect(app(PaperCutHealth::class)->build()['checks'])->firstWhere('key', 'settings');
        $check = Tenancy::runForTenant($t, function () use ($t, $read) {
            $all = $this->everything($t);
            // A second PC in the group where a profile turns PaperCut off: it reported "removed".
            $off = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC08', 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
            DB::table('device_group_memberships')->insert(['device_group_id' => $all['group']->id, 'device_id' => $off->id]);
            PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $off->id, 'dirty' => false, 'status' => 'applied', 'last_result_at' => now(), 'papercut_status' => 'removed']);
            $first = $read();
            // The first PC now says the client is missing: failed, with the PC's own result.
            PrintDeviceSync::query()->where('device_id', $all['device']->id)->update(['papercut_status' => 'not_installed']);

            return [$first, $read(), app(PaperCutHealth::class)->forDevice($all['device'])];
        });

        $this->assertTrue($check[0]['ok']);
        $this->assertStringContainsString('1 done, 0 failed, 0 waiting', $check[0]['detail']);
        $this->assertFalse($check[1]['ok']);
        $this->assertSame('failed', $check[2]['settings']);
        $this->assertStringContainsString('not installed', $check[2]['settings_message']);
    }

    public function test_pcs_a_print_profile_sent_papercut_to_count_without_a_client_group(): void
    {
        $t = $this->tenant('org-a');
        $check = Tenancy::runForTenant($t, function () {
            app(PrintingSettings::class)->setEnabled(true);
            app(PrintingSettings::class)->setPapercutClientServer(['server-name' => 'papercut', 'server-ip' => '', 'server-port' => '9191']);
            $read = fn () => collect(app(PaperCutHealth::class)->build()['checks'])->firstWhere('key', 'settings');
            $before = $read();
            // No client package and no client group: a profile with PaperCut on reached this PC, which wrote the settings.
            $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'TESTPC', 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
            PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'dirty' => false, 'status' => 'applied', 'last_result_at' => now(), 'papercut_status' => 'configured', 'papercut_at' => now()]);

            return [$before, $read()];
        });

        $this->assertNull($check[0]['ok']);
        $this->assertStringContainsString('No group gets the client yet.', $check[0]['detail']);
        $this->assertTrue($check[1]['ok']);
        $this->assertStringContainsString('1 done, 0 failed, 0 waiting', $check[1]['detail']);
    }

    public function test_a_client_address_that_differs_from_the_connector_gets_a_neutral_note(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        Tenancy::runForTenant($t, fn () => $this->everything($t, ['server-name' => 'print.school.example', 'server-ip' => '', 'server-port' => '9191']));

        $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.printing.papercut-client'))->assertOk()
            ->assertSee('data-papercut-health', false)->assertSee('PaperCut works end to end')
            ->assertSee('This differs from the connector address. That is fine if the PCs reach PaperCut another way.')->getContent();
        $this->assertStringNotContainsString('SECRET', $html);
        $this->actingAs($admin)->get(route('admin.printing.index'))->assertOk()->assertSee('data-papercut-health', false);
    }

    public function test_a_successful_rerun_on_the_pc_counts_over_the_failed_group_run(): void
    {
        $t = $this->tenant('org-a');
        $read = fn () => collect(app(PaperCutHealth::class)->build()['checks'])->firstWhere('key', 'installed');
        $checks = Tenancy::runForTenant($t, function () use ($t, $read) {
            $d = $this->everything($t);
            JobRun::query()->where('device_id', $d['device']->id)->update(['status' => 'failed', 'updated_at' => now()->subMinutes(10)]);
            $failed = [$read(), app(PaperCutHealth::class)->forDevice($d['device'])['install']];
            // "Re-run" on the PC page clones the group job as a job aimed at the PC.
            $rerun = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_archive', 'status' => 'queued', 'priority' => 100, 'payload' => ['package_version_id' => $d['version']->id], 'target_type' => 'device', 'target_id' => $d['device']->id]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $rerun->id, 'device_id' => $d['device']->id, 'status' => 'success']);
            // A re-run of another version, or on a PC outside the group, changes nothing.
            $other = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_archive', 'status' => 'queued', 'priority' => 100, 'payload' => ['package_version_id' => (string) Str::uuid()], 'target_type' => 'device', 'target_id' => $d['device']->id]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $other->id, 'device_id' => $d['device']->id, 'status' => 'failed']);

            return [$failed[0], $read(), $failed[1], app(PaperCutHealth::class)->forDevice($d['device'])['install']];
        });

        $this->assertStringContainsString('0 installed, 1 failed', $checks[0]['detail']);
        // The PC page agrees with the checklist, before and after the re-run.
        $this->assertSame('failed', $checks[2]);
        $this->assertSame('installed', $checks[3]);
        $this->assertTrue($checks[1]['ok']);
        $this->assertStringContainsString('1 installed, 0 failed, 0 waiting', $checks[1]['detail']);
    }

    public function test_a_failed_install_is_the_next_step_and_the_checklist_uses_it(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        Tenancy::runForTenant($t, function () use ($t) {
            $d = $this->everything($t);
            JobRun::query()->where('device_id', $d['device']->id)->update(['status' => 'failed']);
        });

        $health = Tenancy::runForTenant($t, fn () => app(PaperCutHealth::class)->build());
        $this->assertSame('installed', $health['next']['key']);
        $step = collect(Tenancy::runForTenant($t, fn () => app(\App\Services\Printing\PrintingSetupChecklist::class)->build())['steps'])->firstWhere('key', 'papercut');
        $this->assertFalse($step['done']);
        $this->assertSame($health['next']['fix_url'], $step['url']);
        $this->assertContains('The client is installed on the PCs', $step['items']);
    }

    public function test_the_pc_block_and_the_pages_render_in_turkish_without_missing_words(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $d = Tenancy::runForTenant($t, fn () => $this->everything($t));

        $localizer = app(\App\Support\UiTextLocalizer::class);
        foreach ([route('admin.devices.show', ['deviceId' => $d['device']->id]), route('admin.printing.index'), route('admin.printing.papercut-client')] as $url) {
            $html = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            $missing = $localizer->untranslated($html, 'tr', ['Lab', 'LAB', 'LAB2-PC07', 'Org', 'org-a', 'CUPS', 'example', 'Super', 'Admin', 'PaperCut', 'jsmith']);
            // The software panel of the PC page lists the made-up package; only the PaperCut texts matter here.
            $missing = array_values(array_filter($missing, fn (string $p) => ! preg_match('/MF Client|papercut-mf-client|^ok: |^installed$|^Open package$|^Uninstall$/', $p)));
            $this->assertSame([], $missing, $url);
        }

        $en = (string) $this->actingAs($admin)->withSession(['locale' => 'en'])->get(route('admin.devices.show', ['deviceId' => $d['device']->id]))->getContent();
        $this->assertStringContainsString('data-device-papercut', $en);
        $this->assertStringContainsString('PaperCut on this PC', $en);
        $this->assertStringContainsString('from the PaperCut client page', $en);
        $tr = (string) $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.devices.show', ['deviceId' => $d['device']->id]))->getContent();
        $this->assertStringContainsString('Bu PC\'de PaperCut', html_entity_decode($tr, ENT_QUOTES));
    }

    public function test_the_pc_block_is_absent_when_papercut_is_not_used(): void
    {
        $t = $this->tenant('org-a');
        $admin = $this->user($t);
        $device = Tenancy::runForTenant($t, function () {
            app(PrintingSettings::class)->setEnabled(true);

            return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC1', 'os_name' => 'Windows 11', 'agent_version' => '1.13.0', 'status' => 'online', 'last_seen_at' => now()]);
        });

        $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertDontSee('data-device-papercut', false);
    }
}
