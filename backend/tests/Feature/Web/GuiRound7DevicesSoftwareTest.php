<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Browser test findings of round 7 on the devices, groups, jobs, packages and policies pages. */
class GuiRound7DevicesSoftwareTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private function admin(): User
    {
        $user = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($user);

        return $user;
    }

    /** @return array{0:DeviceGroup,1:Device} */
    private function groupWithPc(): array
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'R7-PC-01', 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'last_seen_at' => now()]);
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Round 7 group']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id, 'created_at' => now()]);

        return [$group, $device];
    }

    private function wingetVersion(): PackageVersion
    {
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'Round Seven App', 'slug' => 'vendor.round7', 'publisher' => 'Vendor', 'package_type' => 'winget', 'is_active' => true]);

        return PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0.0', 'channel' => 'stable',
            'install_args' => ['winget_id' => 'Vendor.Round7'], 'uninstall_args' => ['winget_id' => 'Vendor.Round7'],
            'detection_rules' => ['type' => 'version', 'value' => '1.0.0'], 'is_deprecated' => false,
        ]);
    }

    public function test_a_rerun_of_a_group_install_job_keeps_one_package_row_and_removal_uninstalls_once(): void
    {
        $this->admin();
        [$group, $device] = $this->groupWithPc();
        $version = $this->wingetVersion();

        $this->post(route('admin.groups.packages.add', $group->id), ['package_version_id' => $version->id, 'public_base_url' => 'http://10.10.10.10'])->assertRedirect();
        $first = DmsJob::query()->where('target_type', 'group')->where('target_id', $group->id)->firstOrFail();

        // "Re-run" on the job page clones the job with the same group target.
        $this->post(route('admin.jobs.rerun', $first->id))->assertRedirect();
        $this->assertSame(2, DmsJob::query()->where('target_type', 'group')->where('target_id', $group->id)->count());

        $html = $this->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '/groups/'.$group->id.'/package-assignments/'), 'the package is listed once');

        $newest = DmsJob::query()->where('target_type', 'group')->where('target_id', $group->id)->latest('created_at')->latest('id')->firstOrFail();
        $this->delete(route('admin.groups.packages.remove', [$group->id, $newest->id]))->assertRedirect();

        $this->assertSame(0, DmsJob::query()->where('target_type', 'group')->where('target_id', $group->id)->count(), 'every group job of the version is removed');
        $this->assertSame(1, DmsJob::query()->where('target_type', 'device')->where('target_id', $device->id)->where('job_type', 'uninstall_package')->count(), 'one uninstall per PC');
    }

    public function test_group_can_be_created_dynamic_in_one_step(): void
    {
        $this->admin();
        $matching = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB-PC-1', 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online']);
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'OFFICE-PC-1', 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online']);

        $this->get(route('admin.groups.create-page'))->assertOk()->assertSee('Dynamic: PCs join by a rule')->assertSee('class="ds-card"', false);

        $this->post(route('admin.groups.create'), [
            'name' => 'Lab PCs by rule', 'mode' => 'dynamic', 'match' => 'all',
            'rule_attribute' => ['hostname', '', ''], 'rule_op' => ['starts_with', 'equals', 'equals'], 'rule_value' => ['LAB-', '', ''],
        ])->assertRedirect(route('admin.groups'));

        $group = DeviceGroup::query()->where('name', 'Lab PCs by rule')->firstOrFail();
        $this->assertTrue(\App\Services\Groups\DynamicDeviceGroups::isDynamic($group));
        $this->assertSame([$matching->id], DB::table('device_group_memberships')->where('device_group_id', $group->id)->pluck('device_id')->all());

        $this->post(route('admin.groups.create'), ['name' => 'Static one'])->assertRedirect(route('admin.groups'));
        $this->assertFalse(\App\Services\Groups\DynamicDeviceGroups::isDynamic(DeviceGroup::query()->where('name', 'Static one')->firstOrFail()));
    }

    public function test_group_page_has_tabs_confirmations_and_inline_errors(): void
    {
        $this->admin();
        [$group] = $this->groupWithPc();
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'R7 policy', 'slug' => 'r7-policy', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        $pv = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $pv->id, 'target_type' => 'group', 'target_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);

        $html = $this->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringContainsString('Remove this policy from the group?', $html);
        $this->assertStringContainsString('Remove this PC from the group?', $html);
        $this->assertStringContainsString('data-gd-panel', $html);
        $this->assertStringContainsString('Dynamic: PCs join by a rule', $html);
        $this->assertStringNotContainsString('Dynamic: when', $html);

        // Missing field: the message names the field as the page labels it and shows under the field.
        $response = $this->from(route('admin.groups.show', $group->id))->post(route('admin.groups.members.add', $group->id), [])->assertRedirect(route('admin.groups.show', $group->id));
        $this->assertStringContainsString('PC to add', (string) session('errors')->first('device_id'));
        $page = $this->get(route('admin.groups.show', $group->id))->getContent();
        $this->assertStringContainsString('border-red-500', $page);
    }

    public function test_job_detail_names_the_group_and_jobs_page_has_no_fixed_sample_payload(): void
    {
        $user = $this->admin();
        [$group] = $this->groupWithPc();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'install_package', 'status' => 'queued', 'priority' => 100, 'payload' => ['winget_id' => 'A.B'], 'target_type' => 'group', 'target_id' => $group->id, 'created_by' => $user->id]);

        $this->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('Round 7 group')->assertSee(route('admin.groups.show', ['groupId' => $group->id]), false);
        $this->get(route('admin.jobs'))->assertOk()->assertDontSee('whoami', false)->assertSee('install_package:', false);
    }

    public function test_counts_use_singular_and_lists_say_on_this_page(): void
    {
        $this->admin();
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Single', 'slug' => 'single', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);

        $this->get(route('admin.policies'))->assertOk()->assertSee('1 version<', false)->assertDontSee('1 versions', false);
        $this->get(route('admin.devices'))->assertOk()->assertSee('Online on this page')->assertDontSee('Online (page)');
        $this->get(route('admin.policies.show', $policy->id))->assertOk()->assertSee('The policy stays a draft until you change its status here.');
    }

    public function test_package_page_prefills_the_server_address_and_policy_forms_name_their_fields(): void
    {
        $this->admin();
        $version = $this->wingetVersion();
        $this->get(route('admin.packages.show', $version->package_id))->assertOk()
            ->assertSee('Server address PCs download from')->assertSee('value="http://localhost"', false);

        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pol', 'slug' => 'pol-r7', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        $this->from(route('admin.policies.show', $policy->id))->post(route('admin.policies.versions.create', $policy->id), ['version_number' => 1, 'rule_type' => 'registry', 'rule_json' => '{bad', '_form' => 'publish'])
            ->assertSessionHasErrors('rule_json');
        $this->assertStringContainsString('apply JSON', (string) session('errors')->first('rule_json'));
    }

    public function test_policy_and_group_pages_are_properly_turkish(): void
    {
        $this->admin();
        [$group] = $this->groupWithPc();
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pol tr', 'slug' => 'pol-tr', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        $pv = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $pv->id, 'target_type' => 'group', 'target_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
        $version = $this->wingetVersion();
        $this->post(route('admin.groups.packages.add', $group->id), ['package_version_id' => $version->id, 'public_base_url' => 'http://10.10.10.10']);

        $policyPage = html_entity_decode($this->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $policy->id))->assertOk()->getContent(), ENT_QUOTES);
        $this->assertStringContainsString('Uygulama modu', $policyPage);
        $this->assertStringContainsString("Uygulama JSON'u", $policyPage);
        $this->assertStringNotContainsString('Uygula Mod', $policyPage);
        $this->assertStringNotContainsString('Uygula Katalog', $policyPage);
        $this->assertStringContainsString('taslak kalır', $policyPage);

        $groupPage = $this->withSession(['locale' => 'tr'])->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('Remove this', $groupPage);
        $this->assertStringContainsString('Bu ilke gruptan kaldırılsın mı?', $groupPage);
        $this->assertStringContainsString('Bu paket gruptan kaldırılsın', $groupPage);
        $this->assertStringContainsString('Bu bilgisayar gruptan çıkarılsın mı?', $groupPage);

        $status = app(UiTextLocalizer::class)->translatePlain('Agent policy re-sent to 3 device(s) (revision 2).', 'tr')['text'];
        $this->assertSame('Ajan ilkesi 3 cihaza yeniden gönderildi (revizyon 2).', $status);
    }

    public function test_duplicate_policy_slug_message_is_turkish(): void
    {
        $this->admin();
        Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'First', 'slug' => 'taken-slug', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        $response = $this->withSession(['locale' => 'tr'])->from(route('admin.policies'))->post(route('admin.policies.create'), ['name' => 'Second', 'slug' => 'taken-slug', 'category' => 'general'])->assertRedirect(route('admin.policies'));
        $html = $this->withSession(['locale' => 'tr', 'errors' => session('errors')])->get(route('admin.policies'))->getContent();
        $this->assertStringContainsString('zaten kullanılıyor', $html);
        $this->assertStringNotContainsString('is already used', $html);
    }
}
