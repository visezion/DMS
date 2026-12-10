<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\User;
use App\Services\Patch\PatchException;
use App\Services\Patch\PatchRingService;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** GUI test round 6: devices, groups, jobs, policies and update rings. */
class GuiRound6DevicesSoftwareTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($this->admin);
    }

    public function test_a_second_group_with_the_same_name_is_refused_and_the_input_is_kept(): void
    {
        DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1 - Floor 2']);

        $this->from(route('admin.groups.create'))->post(route('admin.groups.create'), ['name' => ' lab 1 - floor 2 ', 'description' => 'Again'])
            ->assertRedirect(route('admin.groups.create'))
            ->assertSessionHasErrors('name');
        $this->assertSame(1, DeviceGroup::query()->count());

        $this->post(route('admin.groups.create'), ['name' => 'Lab 2'])->assertSessionHasNoErrors();
        $this->assertSame(2, DeviceGroup::query()->count());
    }

    public function test_the_ring_validation_error_names_the_field_in_both_languages(): void
    {
        try {
            app(PatchRingService::class)->normalize(['name' => 'R', 'quality_deferral_days' => -5]);
            $this->fail('must reject');
        } catch (PatchException $e) {
            $this->assertStringContainsString('Wait before quality updates (days) must be a number from 0 to 30.', $e->getMessage());
            $text = (new UiTextLocalizer)->translatePlain($e->getMessage(), 'tr')['text'];
            $this->assertSame('Halka ayarları geçerli değil: Kalite güncellemelerinden önce bekleme (gün) 0 ile 30 arasında bir sayı olmalıdır.', $text);
        }
    }

    public function test_the_job_run_row_says_deneme_in_turkish(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'R6-PC', 'os_name' => 'Windows 11', 'agent_version' => '1.9.6', 'status' => 'online', 'tags' => []]);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'target_type' => 'device', 'target_id' => $device->id, 'payload' => [], 'created_by' => $this->admin->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.jobs.show', $job->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Deneme<\/span>\s*0/u', $html);
        $this->assertStringNotContainsString('Attempt 0', $html);
    }

    public function test_policy_page_preset_headings_and_scope_options_are_words(): void
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P6', 'slug' => 'p6', 'category' => 'custom']);

        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $policy->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('>network_adapter<', $html);
        $this->assertStringNotContainsString('>bitlocker<', $html);
        $this->assertStringContainsString('>Cihaz</option>', $html);
        $this->assertStringContainsString('>Grup</option>', $html);
    }

    public function test_the_groups_page_has_no_os_dependent_dark_text_class_and_english_uses_us_spelling(): void
    {
        DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'G6', 'description' => 'Sandbox demo group']);

        $html = $this->get(route('admin.groups'))->assertOk()->getContent();
        $this->assertStringNotContainsString('dark:text-slate-300', $html);
        $this->assertStringContainsString('Organize devices into groups', $html);
        $this->assertStringNotContainsString('Organise', $html);
    }

    public function test_the_api_refuses_a_duplicate_group_name_like_the_dashboard(): void
    {
        DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1']);

        $this->postJson('/api/v1/admin/groups', ['name' => ' LAB 1 '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, DeviceGroup::query()->count());
        $this->postJson('/api/v1/admin/groups', ['name' => 'Lab 2'])->assertCreated();
    }

    public function test_several_ring_errors_are_all_translated_in_turkish(): void
    {
        try {
            app(PatchRingService::class)->normalize(['name' => '', 'quality_deferral_days' => -5, 'active_hours_start' => 3]);
            $this->fail('must reject');
        } catch (PatchException $e) {
            $text = (new UiTextLocalizer)->translatePlain($e->getMessage(), 'tr')['text'];
            $this->assertStringStartsWith('Halka ayarları geçerli değil:', $text);
            $this->assertStringContainsString('Halkaya bir ad verin', $text);
            $this->assertStringContainsString('Kalite güncellemelerinden önce bekleme (gün) 0 ile 30 arasında bir sayı olmalıdır.', $text);
            $this->assertStringContainsString('Etkin saatler hem başlangıç hem bitiş gerektirir.', $text);
            $this->assertStringNotContainsString('must be', $text);
        }
    }

    public function test_the_device_page_hands_the_live_script_the_unknown_value_word(): void
    {
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'R6-UNK', 'os_name' => 'Windows 11', 'agent_version' => '1.9.6', 'status' => 'online', 'tags' => []]);

        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/window\.dmsDeviceI18n = \{[^;]*"unknown_value":"bilinmiyor"/u', $html);
    }

    public function test_the_config_history_note_is_translated(): void
    {
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.config-history.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Buradaki sürüm numaraları', $html);
        $this->assertStringNotContainsString('Version numbers here count', $html);
    }
}
