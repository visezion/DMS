<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the third GUI test round (devices, groups, jobs, policies, packages, updates, lockdown, home, history). */
class GuiRound3DevicesSoftwareTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    private function tr(string $english): array
    {
        return app(UiTextLocalizer::class)->translatePlain($english, 'tr');
    }

    public function test_job_run_section_texts_and_ring_and_lockdown_flashes_are_turkish_with_names_unchanged(): void
    {
        $this->assertSame('4 çalıştırma', $this->tr('4 runs')['text']);
        $this->assertSame('1 çalıştırma', $this->tr('1 run')['text']);
        $this->assertSame('başarılı', $this->tr('success')['text']);
        $this->assertSame('Bu Çalıştırmayı Yeniden Çalıştır', $this->tr('Re-run This Run')['text']);
        $this->assertSame('Hata Tanılama', $this->tr('Failure Diagnostics')['text']);
        $this->assertSame('"QA Ring" halkası kaydedildi.', $this->tr('Saved ring "QA Ring".')['text']);
        $this->assertSame('Geniş', $this->tr('Broad')['text']);
        $name = 'Block USB storage (device control) - QA Group';
        $this->assertSame('"'.$name.'" ilkesi oluşturuldu ve PC\'lere gönderildi.', $this->tr('Policy "'.$name.'" created and sent to the PCs.')['text']);
        $this->assertSame('Aramanızla eşleşen grup yok', $this->tr('No groups match your search')['text']);
    }

    public function test_invalid_payload_json_names_the_payload_not_a_json_field(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1']);
        $this->post(route('admin.jobs.create'), ['job_type' => 'apply_policy', 'target_type' => 'group', 'target_id' => $group->id, 'payload_json' => '{bad json'])
            ->assertSessionHasErrors(['payload_json' => 'The payload is not valid JSON.']);
    }

    public function test_dashboard_percentages_and_dates_follow_the_page_language(): void
    {
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'whoami'], 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'created_by' => null]);
        foreach (range(1, 13) as $i) {
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => (string) Str::uuid(), 'status' => $i <= 10 ? 'success' : 'failed']);
        }
        $tr = $this->withSession(['locale' => 'tr'])->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('%76,9', $tr);
        $this->assertStringContainsString(\Carbon\Carbon::now()->locale('tr')->translatedFormat('M d'), $tr);
        $this->assertDoesNotMatchRegularExpression('/%\d+\.\d/', $tr);
        $this->assertStringNotContainsString('<th>Active</th>', $tr);
    }

    public function test_device_page_explains_that_group_policies_are_listed_above(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-R3', 'os_name' => 'Windows 11', 'agent_version' => '1.0', 'status' => 'online', 'tags' => []]);
        $page = $this->get(route('admin.devices.show', $device->id))->assertOk();
        $page->assertSee('No assignments.');
        $page->assertDontSee('data-no-direct-assignments', false);

        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab R3']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $group->id, 'device_id' => $device->id, 'created_at' => now()]);
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Group policy R3', 'slug' => 'group-policy-r3', 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'group', 'target_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
        $page = $this->get(route('admin.devices.show', $device->id))->assertOk();
        $page->assertSee('data-no-direct-assignments', false);
        $page->assertDontSee('No assignments.');
        $this->assertSame('', $this->tr('No policy is assigned to this device directly. The policies it gets from its groups are listed under Policies On This Device.')['untranslated']);
    }
}
