<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Imaging\AgentSealProfile;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageAssignment;
use App\Models\Imaging\ImagingFile;
use App\Models\Imaging\ImagingKit;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Imaging: the disc label (image show), the lab roster (group images), the stick tray (USB kits) and the vault (sealed agent). */
class ModernDeskImagingPagesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function version(string $status = 'approved'): GoldenImageVersion
    {
        $image = GoldenImage::query()->create(['id' => (string) Str::uuid(), 'name' => 'win11.lab', 'architecture' => 'amd64', 'description' => 'the lab image']);
        $file = ImagingFile::query()->create(['id' => (string) Str::uuid(), 'kind' => 'image', 'origin' => 'upload', 'file_name' => 'install.wim', 'expected_bytes' => 1048576, 'received_bytes' => 1048576, 'status' => 'ready', 'sha256' => str_repeat('ab', 32), 'metadata' => ['images' => [['index' => 1, 'name' => 'Windows 11 Pro', 'architecture' => 'amd64', 'build' => '26100']]]]);

        return GoldenImageVersion::query()->create(['id' => (string) Str::uuid(), 'golden_image_id' => $image->id, 'version' => 1, 'file_id' => $file->id, 'wim_image_name' => 'win11.pro', 'edition_id' => 'Professional', 'os_build' => '26100', 'status' => $status, 'generalized' => 'yes', 'generalized_source' => 'attested', 'boot_signer' => 'uefi2023', 'pilot_required' => 1, 'pilot_succeeded' => 1])->fresh();
    }

    private function assertTurkish(string $html, string $label): void
    {
        // The page up to the hidden classic copy underneath (that copy keeps its own, older, Turkish gaps).
        $start = strpos($html, 'data-img-modern=');
        $end = strpos($html, 'data-img-classic', (int) $start);
        $modern = $end === false ? $html : substr($html, 0, (int) strrpos(substr($html, 0, $end), '<div'));
        $this->assertSame([], array_values(app(UiTextLocalizer::class)->untranslated($modern, 'tr')), $label);
    }

    private function page(string $url): string
    {
        return (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
    }

    public function test_the_disc_label_shows_the_versions_as_a_timeline_with_the_same_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $draft = $this->version('draft');
        $image = $draft->image;
        ImagingFile::query()->create(['id' => (string) Str::uuid(), 'kind' => 'image', 'origin' => 'upload', 'file_name' => 'spare.wim', 'expected_bytes' => 1048576, 'received_bytes' => 1048576, 'status' => 'ready', 'sha256' => str_repeat('cd', 32), 'metadata' => ['images' => [['index' => 1, 'name' => 'Windows 11 Edu', 'architecture' => 'amd64', 'build' => '26100']]]]);
        $html = $this->page(route('admin.imaging.show', $image));

        $this->assertStringContainsString('data-img-modern="show"', $html);
        $this->assertStringContainsString('data-imaging-version-card="'.$draft->id.'"', $html);
        $this->assertStringContainsString('translate="no">win11.lab', $html);
        foreach ([route('admin.imaging.versions.approve', $draft), route('admin.imaging.versions.retire', $draft), route('admin.imaging.versions.destroy', $draft), route('admin.imaging.versions.update', $draft), route('admin.imaging.versions.attest', $draft), route('admin.imaging.versions.store', $image), route('admin.imaging.update', $image)] as $url) {
            $this->assertStringContainsString('action="'.$url.'"', $html, $url);
        }
        foreach (['name="source"', 'name="notes"', 'name="pilot_required"', 'name="generalized"', 'name="contains_agent"', 'name="confirm"', 'name="name"', 'name="description"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('data-imaging-versions', $html, 'the classic table stays underneath');
        $this->assertStringContainsString('data-img-classic', $html);
        $this->assertTurkish($html, 'show');
    }

    public function test_the_lab_roster_keeps_the_assignment_form_and_remove_form(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $v = $this->version();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab2.group']);
        $a = ImageAssignment::query()->create(['id' => (string) Str::uuid(), 'group_id' => $group->id, 'golden_image_id' => $v->golden_image_id, 'auto_replace' => true, 'replace_weekday' => 1, 'replace_time' => '22:00', 'wave_size' => 5]);
        $html = $this->page(route('admin.imaging.assignments'));

        $this->assertStringContainsString('data-img-modern="assignments"', $html);
        $this->assertStringContainsString('data-imaging-lab="'.$a->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.assignments.destroy', $a).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.assignments.store').'"', $html);
        foreach (['group_id', 'golden_image_id', 'pinned_version_id', 'auto_replace', 'replace_weekday', 'replace_time', 'wave_size'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $html, $f);
        }
        $this->assertTurkish($html, 'assignments');
    }

    public function test_the_stick_tray_lists_kits_with_their_forms(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $v = $this->version();
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab2.group']);
        $k = ImagingKit::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab.kit', 'golden_image_version_id' => $v->id, 'group_id' => $group->id, 'name_pattern' => 'LAB2-{serial}', 'max_uses' => 30, 'expires_at' => now()->addDays(10)]);
        $html = $this->page(route('admin.imaging.kits'));

        $this->assertStringContainsString('data-img-modern="kits"', $html);
        $this->assertStringContainsString('data-imaging-kit-card="'.$k->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.kits.configuration', $k).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.kits.revoke', $k).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.kits.store').'"', $html);
        foreach (['name', 'golden_image_version_id', 'group_id', 'name_pattern', 'max_uses', 'days', 'domain_join', 'unattended_wipe'] as $f) {
            $this->assertStringContainsString('name="'.$f.'"', $html, $f);
        }
        $this->assertTurkish($html, 'kits');
    }

    public function test_the_vault_lists_profiles_and_keeps_the_seal_confirmation(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab2.group']);
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'LAB2-PC07', 'os_name' => 'Windows 11', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.15.0']);
        $p = AgentSealProfile::query()->create(['id' => (string) Str::uuid(), 'name' => 'lab.seal', 'group_id' => $group->id, 'token_encrypted' => 'tok', 'max_uses' => 50, 'expires_at' => now()->addDays(100)]);
        $html = $this->page(route('admin.imaging.sealed'));

        $this->assertStringContainsString('data-img-modern="sealed"', $html);
        $this->assertStringContainsString('data-imaging-seal-card="'.$p->id.'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.sealed.token', $p).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.sealed.revoke', $p).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.imaging.sealed.store').'"', $html);
        $this->assertStringContainsString('data-imaging-seal-pc-modern', $html);
        foreach (['name="device_id"', 'name="profile"', 'name="reason"', 'name="confirm"', 'name="max_uses"', 'name="days"', 'name="domain_join"', 'name="reuse_records"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertTurkish($html, 'sealed');
    }

    public function test_no_turkish_key_carries_a_hostname(): void
    {
        foreach (glob(base_path('lang/tr/runtime/modern-imaging*.php')) as $file) {
            foreach (array_keys(require $file) as $key) {
                $this->assertDoesNotMatchRegularExpression('/\b[A-Z]{2,}\d*-[A-Z]{2,}\d+\b/', (string) $key, basename($file).': '.$key);
            }
        }
    }
}
