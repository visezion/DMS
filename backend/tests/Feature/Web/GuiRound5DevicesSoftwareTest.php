<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Policy;
use App\Models\User;
use App\Support\Admin\JobTypeLabel;
use App\Support\Admin\RuleTypeLabel;
use App\Support\Admin\UiText;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Findings of the fifth GUI test round (devices, groups, jobs, policies, catalog, updates). */
class GuiRound5DevicesSoftwareTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    private function device(string $name = 'LAB1-PC01'): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => $name, 'os_name' => 'Windows 11', 'agent_version' => '1.9.6', 'status' => 'online', 'tags' => []]);
    }

    public function test_statuses_and_target_types_are_capitalised_words(): void
    {
        $this->assertSame('Pending', JobTypeLabel::statusLabel('pending'));
        $this->assertSame('Received', JobTypeLabel::statusLabel('acked'));
        $this->assertSame('Cancelled', JobTypeLabel::statusLabel('cancelled'));
        $this->assertSame('Not compliant', JobTypeLabel::statusLabel('non_compliant'));
        $this->assertSame('Offline', JobTypeLabel::statusLabel('offline'));
        $this->assertSame('Device', JobTypeLabel::targetTypeLabel('device'));
        $this->assertSame('Group', JobTypeLabel::targetTypeLabel('group'));
        $this->assertSame('Network adapter', RuleTypeLabel::label('network_adapter'));
        $this->assertSame('Automatic', RuleTypeLabel::removeModeLabel('auto'));
        $this->assertSame('Both', RuleTypeLabel::appliesToLabel('both'));
    }

    public function test_the_devices_list_reads_statuses_as_words_and_a_page_past_the_end_goes_to_the_last_page(): void
    {
        foreach (['A-PC1', 'A-PC2'] as $name) {
            $this->device($name);
        }

        $page = $this->get(route('admin.devices'))->assertOk();
        $page->assertSee('>Offline<', false)->assertDontSee('>offline<', false);

        $this->get(route('admin.devices', ['page' => 99, 'q' => 'A-PC']))->assertRedirect(route('admin.devices', ['page' => 1, 'q' => 'A-PC']));

        // A fleet without devices keeps its first-run message on page 1.
        Device::query()->delete();
        $this->get(route('admin.devices'))->assertOk()->assertSee('Use Enroll Devices to onboard your first endpoint.');
    }

    public function test_the_group_description_is_readable(): void
    {
        DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab 1', 'description' => 'Açıklama x']);

        $html = $this->get(route('admin.groups'))->assertOk()->assertSee('Açıklama x')->getContent();
        $this->assertStringNotContainsString('text-[1px]', $html);
    }

    public function test_the_add_ring_form_keeps_what_was_typed_after_a_refused_save(): void
    {
        $url = route('admin.patch.rings');
        $this->from($url)->post(route('admin.patch.rings.store'), [
            '_ring_key' => 'new', 'name' => 'Lab ring', 'kind' => 'late', 'quality_deferral_days' => -5, 'feature_deferral_days' => 7, 'sort_order' => 3,
            'auto_enabled' => '1', 'auto_classifications' => ['security'], 'auto_soak_days' => 4,
        ])->assertRedirect($url)->assertSessionHas('patch_error');

        $page = $this->get($url)->assertOk();
        $page->assertSee('value="Lab ring"', false);
        $page->assertSee('name="quality_deferral_days" value="-5"', false);
        $page->assertSee('name="feature_deferral_days" value="7"', false);
        $page->assertSee('name="sort_order" value="3"', false);
        $page->assertSee('name="auto_soak_days" value="4"', false);
        $this->assertMatchesRegularExpression('/value="late"\s+selected/', $page->getContent());
    }

    public function test_a_refused_patch_action_never_flashes_the_typed_confirmation_password(): void
    {
        $url = route('admin.patch.rings');
        $this->from($url)->post(route('admin.patch.rings.store'), [
            '_ring_key' => 'new', 'name' => 'Lab ring', 'kind' => 'late', 'quality_deferral_days' => -5, 'feature_deferral_days' => 7, 'sort_order' => 3,
            'confirm_password' => 'Secret-123', 'admin_password' => 'Secret-123',
        ])->assertRedirect($url)->assertSessionHas('patch_error');

        $this->assertNull(session()->getOldInput('confirm_password'));
        $this->assertNull(session()->getOldInput('admin_password'));
        $this->assertSame('Lab ring', session()->getOldInput('name'));
    }

    public function test_the_device_page_says_agent_in_turkish_and_the_live_script_has_turkish_toasts_and_statuses(): void
    {
        $device = $this->device();

        $page = $this->withSession(['locale' => 'tr'])->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('Ajan', $page);
        $this->assertStringNotContainsString('Aracı', $page);
        $this->assertStringContainsString('Görev başarılı', $page);
        $this->assertStringContainsString('Görev başarısız', $page);
        $this->assertStringContainsString('"pending":"Bekliyor"', str_replace(' ', '', $page));
        $this->assertStringContainsString('"unknown":"Bilinmeyen"', str_replace(' ', '', $page));
    }

    public function test_policy_form_placeholders_are_turkish_even_inside_a_textarea(): void
    {
        $this->assertSame('Bu grubun ne için olduğunu anlatan kısa not.', $this->tr('Short note about what this group is for.'));
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'P1', 'slug' => 'p1', 'category' => 'custom']);

        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $policy->id))->assertOk()->getContent();
        $this->assertStringContainsString('placeholder="Uygulama komutu (örnek: reg add HKLM\...)"', $html);
        $this->assertStringContainsString('placeholder="Kaldırma komutu (örnek: reg delete HKLM\... /v NoDrives /f)"', $html);
        $this->assertStringContainsString('placeholder="örn. 4096"', $html);
        $this->assertStringNotContainsString('placeholder="Apply command', $html);
        $this->assertStringNotContainsString('>network_adapter</option>', $html);
        $this->assertSame('Uygulama komutu', $this->tr('Apply command'));
    }

    private function tr(string $english): string
    {
        $previous = app()->getLocale();
        app()->setLocale('tr');
        try {
            return UiText::t($english);
        } finally {
            app()->setLocale($previous);
        }
    }

    public function test_the_catalog_cards_read_in_one_language(): void
    {
        $html = $this->withSession(['locale' => 'tr'])->get(route('admin.catalog'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/remove:\s*(auto|json|command)/i', $html);
        $this->assertStringNotContainsString('uygulanır: her ikisi', $html);
        $this->assertStringNotContainsString('>network_adapter</', $html);
        $this->assertStringContainsString('Kaldırma:', $html);
    }
}
