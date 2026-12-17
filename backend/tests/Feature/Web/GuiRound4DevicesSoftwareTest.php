<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Permission;
use App\Models\Policy;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentBuildService;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownCatalog;
use App\Services\Lockdown\LockdownPolicyService;
use App\Support\Admin\JobTypeLabel;
use App\Support\Admin\PackageVersionLabel;
use App\Support\Admin\PolicyCategoryLabel;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the fourth GUI test round (devices, groups, jobs, policies, packages, lockdown, agent build form). */
class GuiRound4DevicesSoftwareTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    private function tr(string $english): string
    {
        return app(UiTextLocalizer::class)->translatePlain($english, 'tr')['text'];
    }

    private function agentAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Agent Admin', 'slug' => 'agent-admin-'.Str::lower(Str::random(6))]);
        $ids = collect(['platform.admin', 'jobs.write', 'jobs.read'])->map(fn (string $slug) => Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['id' => (string) Str::uuid(), 'name' => $slug]
        )->id);
        $role->permissions()->sync($ids->all());
        $user->roles()->sync([$role->id]);

        return $user;
    }

    public function test_a_bad_agent_version_is_refused_before_any_build_starts(): void
    {
        $calls = 0;
        $this->app->instance(AgentBuildService::class, new class($calls) extends AgentBuildService
        {
            public function __construct(private int &$calls)
            {
            }

            public function build(string $version, string $runtime = 'win-x64'): array
            {
                $this->calls++;

                return [];
            }
        });

        $this->actingAs($this->agentAdmin());
        foreach (['bad version!', 'v1.2', '1.2', '1.2.3-beta', '../1.2.3'] as $bad) {
            $this->post(route('admin.agent.releases.autobuild'), ['version' => $bad, 'runtime' => 'win-x64'])
                ->assertSessionHasErrors(['version' => 'The version must look like 1.2.3 (numbers separated by dots). No build was started.']);
        }
        $this->post(route('admin.agent.releases.autobuild'), ['version' => '1.15.10', 'runtime' => 'win x64; calc'])->assertSessionHasErrors('runtime');
        // A number below the agent source's feature level made PCs look too old for printing and imaging (TESTPC, 1.0.0).
        $this->post(route('admin.agent.releases.autobuild'), ['version' => '1.0.0', 'runtime' => 'win-x64'])->assertSessionHasErrors('version');
        $this->assertSame(0, $calls);
    }

    public function test_a_failed_build_shows_a_short_message_and_keeps_the_technical_output_in_details(): void
    {
        $this->app->instance(AgentBuildService::class, new class extends AgentBuildService
        {
            public function build(string $version, string $runtime = 'win-x64'): array
            {
                throw new \RuntimeException('At E:\\DMS\\build-agent.ps1:269 char:30 NETSDK1018: Invalid NuGet version string');
            }
        });

        $this->actingAs($this->agentAdmin());
        $this->post(route('admin.agent.releases.autobuild'), ['version' => '1.15.10'])
            ->assertSessionHasErrors(['agent_build' => 'The agent build failed. Open the technical details below the form for the cause.'])
            ->assertSessionHas('agent_build_error_details', fn ($d) => str_contains($d, 'NETSDK1018'));

        $page = $this->withSession(['agent_build_error_details' => 'At E:\\DMS\\build-agent.ps1:269 NETSDK1018'])->get(route('admin.agent'))->assertOk();
        $page->assertSee('<details', false)->assertSee('Technical details');
    }

    public function test_the_total_fleet_tile_ignores_the_search_and_an_empty_search_says_no_device_matches(): void
    {
        foreach (['A-PC1', 'A-PC2'] as $name) {
            Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'agent_version' => '1', 'status' => 'online', 'tags' => []]);
        }

        $page = $this->get(route('admin.devices', ['q' => 'zzz']))->assertOk()->assertViewHas('fleetTotal', 2);
        $page->assertSee('No device matches your search');
        $page->assertDontSee('Use Enroll Devices to onboard your first endpoint.');
        $this->assertStringContainsString('Aramanıza uyan cihaz yok', $this->withSession(['locale' => 'tr'])->get(route('admin.devices', ['q' => 'zzz']))->getContent());
    }

    public function test_the_failed_jobs_filter_lists_what_the_failed_tile_counts_and_an_empty_filter_says_so(): void
    {
        // Stored status is stale ("completed") but its only run failed: the tile counts it and so does the filter.
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'completed', 'priority' => 100,
            'payload' => [], 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'created_by' => null]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => (string) Str::uuid(), 'status' => 'failed']);
        // A job with a failed and a still pending run is active, not failed.
        $mixed = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'pending', 'priority' => 100,
            'payload' => [], 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'created_by' => null]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $mixed->id, 'device_id' => (string) Str::uuid(), 'status' => 'failed']);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $mixed->id, 'device_id' => (string) Str::uuid(), 'status' => 'pending']);

        $all = $this->get(route('admin.jobs'))->assertOk();
        $this->assertSame(1, $all->viewData('job_summary')['failed']);

        $failed = $this->get(route('admin.jobs', ['status' => 'failed']))->assertOk();
        $this->assertSame([$job->id], $failed->viewData('jobs')->getCollection()->pluck('id')->all());
        $this->assertSame(1, $failed->viewData('job_summary')['total']);
        $this->assertSame(1, $failed->viewData('job_summary')['failed']);
        $failed->assertDontSee('No jobs match this filter.');

        DmsJob::query()->delete();
        $this->get(route('admin.jobs', ['status' => 'failed']))->assertSee('No jobs match this filter.');
        $this->get(route('admin.jobs'))->assertSee('No jobs have been queued yet.');
    }

    public function test_job_types_read_as_words_and_the_typed_job_form_survives_a_validation_error(): void
    {
        $this->assertSame('Install package', JobTypeLabel::label('install_package'));
        $this->assertSame('Reconcile software inventory', JobTypeLabel::label('reconcile_software_inventory'));
        $this->assertSame('Not compliant', JobTypeLabel::statusLabel('non_compliant'));
        $this->assertSame('Yazılım envanterini eşitle', $this->tr(JobTypeLabel::label('reconcile_software_inventory')));

        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1']);
        $this->from(route('admin.jobs'))
            ->post(route('admin.jobs.create'), ['job_type' => 'apply_policy', 'target_type' => 'group', 'target_id' => $group->id, 'priority' => 250, 'payload_json' => '{bad json'])
            ->assertRedirect(route('admin.jobs'));

        $page = $this->get(route('admin.jobs'))->assertOk();
        $page->assertSee('<option value="apply_policy" selected', false);
        $page->assertSee('{bad json', false);
        $page->assertSee('data-keep="1"', false);
        $page->assertSee('value="250"', false);
        $page->assertDontSee('<option value="install_package" selected', false);
        // The raw key is not what the select shows.
        $page->assertDontSee('>install_package</option>', false);
        $page->assertSee('>Apply policy</option>', false);
        $page->assertSee('Archive and clear completed');
        $page->assertDontSee('Store + Clear');
    }

    public function test_the_policy_version_form_keeps_the_typed_rule_json_after_an_error(): void
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'slug' => 'p-'.Str::lower(Str::random(5)), 'category' => 'security/network', 'status' => 'draft']);
        $this->from(route('admin.policies.show', $policy->id))
            ->post(route('admin.policies.versions.create', $policy->id), ['version_number' => 1, 'apply_mode' => 'json', 'rule_type' => 'dns', 'rule_json' => '{bad'])
            ->assertRedirect(route('admin.policies.show', $policy->id));

        $page = $this->get(route('admin.policies.show', $policy->id))->assertOk();
        $page->assertSee('required>{bad</textarea>', false);
        $page->assertSee('<option value="dns" selected', false);
        $page->assertSee('class="custom-json-toggle" checked', false);
    }

    public function test_policy_categories_are_words_in_both_languages_and_never_the_raw_path(): void
    {
        $this->assertSame('Security / device control', PolicyCategoryLabel::label('security/device_control'));
        $this->assertSame('Update / Windows Update', PolicyCategoryLabel::label('update/windows_update'));
        $this->assertTrue(PolicyCategoryLabel::isShipped('education/lab_lockdown'));
        $this->assertFalse(PolicyCategoryLabel::isShipped('my/own'));
        $this->assertSame('translate="no"', PolicyCategoryLabel::translateAttribute('my/own'));
        foreach (['Education / lab lockdown' => 'Eğitim / laboratuvar kilitleme', 'Security / device control' => 'Güvenlik / aygıt denetimi', 'Update / Windows Update' => 'Güncelleme / Windows Update'] as $en => $tr) {
            $this->assertSame($tr, $this->tr($en));
        }

        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Usb', 'slug' => 'usb-x', 'category' => 'security/device_control', 'status' => 'active']);
        foreach ([route('admin.policies'), route('admin.policies.show', $policy->id)] as $url) {
            $en = $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('Security / device control', $en);
            $this->assertStringNotContainsString('>security/device_control<', $en);
            $trPage = $this->withSession(['locale' => 'tr'])->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('Güvenlik / aygıt denetimi', $trPage);
            $this->assertStringNotContainsString('>security/device_control<', $trPage);
        }
    }

    public function test_a_custom_policy_category_tile_is_protected_from_translation_but_a_shipped_one_is_not(): void
    {
        $custom = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Own', 'slug' => 'own-x', 'category' => 'lab/stuff', 'status' => 'active']);
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $custom->id))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="ds-stat__value" translate="no">Lab / stuff</p>', $page);

        $shipped = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Usb2', 'slug' => 'usb-y', 'category' => 'security/device_control', 'status' => 'active']);
        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $shipped->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('<p class="ds-stat__value" translate="no">Güvenlik', $page);
    }

    public function test_group_delete_confirm_and_agent_policy_title_keep_the_admin_group_name_in_turkish(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'QA Group <b>x</b>']);

        $list = $this->withSession(['locale' => 'tr'])->get(route('admin.groups'))->assertOk()->getContent();
        $this->assertStringContainsString('grubu silinsin mi?', $list);
        $this->assertStringContainsString('QA Group &lt;b&gt;x&lt;/b&gt;', $list);
        $this->assertStringNotContainsString('Members will be detached', $list);
        $this->assertStringNotContainsString('<b>x</b>', $list);
        // No empty bordered bar under a single page of cards.
        $this->assertStringNotContainsString('class="panel rounded-3xl p-4"', $list);

        $detail = $this->withSession(['locale' => 'tr'])->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringContainsString('<span translate="no">QA Group &lt;b&gt;x&lt;/b&gt;</span>', $detail);
        $this->assertStringNotContainsString('QA Grup', $detail);
        $this->assertStringContainsString('Ajan ilkesi (', $detail);
    }

    public function test_group_and_package_flash_messages_are_turkish(): void
    {
        $this->assertSame('Cihaz gruba eklendi. 0 ilke görevi ve 0 paket çalıştırması kuyruğa alındı.', $this->tr('Device added to group. Queued 0 policy job(s) and 0 package run(s).'));
        $this->assertSame('Paket gruba atandı ve dağıtım kuyruğa alındı. Çalıştırma sayısı: 1.', $this->tr('Package assigned to group and deployment queued. Runs: 1.'));
        $this->assertSame('Paket oluşturuldu.', $this->tr('Package created.'));
        $this->assertSame('"QA Group" grubu silinsin mi? Üyeler gruptan ayrılacak ve temizleme görevleri kuyruğa alınacak.', $this->tr('Delete group "QA Group"? Members will be detached and cleanup jobs will be queued.'));
    }

    public function test_the_device_page_labels_and_run_list_are_turkish_and_the_security_note_names_no_raw_key(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB1-PC01', 'os_name' => 'Windows 11', 'agent_version' => '1.0', 'status' => 'online', 'tags' => []]);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'pending', 'priority' => 100,
            'payload' => [], 'target_type' => 'device', 'target_id' => $device->id, 'created_by' => null]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('Derleme:', $page);
        $this->assertStringContainsString('Son bağlantı:', $page);
        $this->assertStringContainsString('Deneme:', $page);
        $this->assertStringContainsString('Son Hata:', $page);
        $this->assertStringContainsString('Eşitlendi:', $page);
        $this->assertStringNotContainsString('Build:</span>', $page);
        $this->assertStringNotContainsString('<code>agent_security</code>', $page);
        $this->assertStringNotContainsString('>Attempt:<', $page);
    }

    public function test_package_versions_read_latest_not_vlatest(): void
    {
        $this->assertSame('v1.2.3', PackageVersionLabel::format('1.2.3'));
        $this->assertSame('latest', PackageVersionLabel::format('latest'));
        $this->assertSame('-', PackageVersionLabel::format(null));
        $this->assertSame('en son', $this->tr('latest'));
    }

    public function test_lockdown_policies_made_from_a_preset_are_named_in_the_page_language(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'QA Group']);
        $user = User::query()->first();

        app()->setLocale('tr');
        $policy = app(LockdownPolicyService::class)->createFromPreset(LockdownCatalog::KEY_USB_BLOCK, 'group', $group->id, $user, LockdownActor::HUMAN);
        $this->assertSame('USB depolamayı engelle (aygıt denetimi) - QA Group', $policy->name);

        app()->setLocale('en');
        $other = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 2']);
        $english = app(LockdownPolicyService::class)->createFromPreset(LockdownCatalog::KEY_USB_BLOCK, 'group', $other->id, $user, LockdownActor::HUMAN);
        $this->assertSame('Block USB storage (device control) - Lab 2', $english->name);
    }

    public function test_the_dynamic_group_error_example_is_written_as_the_form_labels_it(): void
    {
        $this->assertStringNotContainsString('ou within', (string) file_get_contents(app_path('Services/Groups/DynamicDeviceGroups.php')));
    }
}
