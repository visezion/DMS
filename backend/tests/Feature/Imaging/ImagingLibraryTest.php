<?php

namespace Tests\Feature\Imaging;

use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\WimInspector;
use App\Services\Imaging\WimReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Imaging\Concerns\BuildsWimFiles;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;
use ZipArchive;

/** The image library: resumable uploads, server-side checks, versions and their approval rules, boot environments, driver packs. */
class ImagingLibraryTest extends TestCase
{
    use BuildsWimFiles;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const MIB = 1048576;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['imaging.chunk_bytes' => self::MIB, 'imaging.wimlib_path' => '', 'queue.default' => 'sync', 'imaging.x_accel_prefix' => '']);
    }

    /** Uploads $bytes through the HTTP API in 1 MiB chunks and returns the file id. */
    private function upload(string $kind, string $name, string $bytes): string
    {
        $start = $this->postJson(route('admin.imaging.uploads.start'), ['kind' => $kind, 'file_name' => $name, 'size_bytes' => strlen($bytes), 'fingerprint' => hash('sha256', $name.strlen($bytes))])
            ->assertCreated()->json();
        $offset = $start['received_bytes'];
        while ($offset < strlen($bytes)) {
            $chunk = substr($bytes, $offset, $start['chunk_bytes']);
            $this->putChunk($start['id'], $offset, $chunk, strlen($bytes))->assertOk();
            $offset += strlen($chunk);
        }

        return $start['id'];
    }

    private function putChunk(string $id, int $offset, string $chunk, int $total)
    {
        return $this->call('PUT', route('admin.imaging.uploads.append', $id), [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_CONTENT_RANGE' => 'bytes '.$offset.'-'.($offset + strlen($chunk) - 1).'/'.$total,
        ], $chunk);
    }

    private function processed(string $id): ImagingFile
    {
        $this->artisan('dms:imaging:process')->assertSuccessful();

        return ImagingFile::query()->findOrFail($id);
    }

    public function test_a_multi_chunk_image_upload_is_hashed_and_read_by_the_server(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $bytes = $this->wimBytes(['Windows 11 Education', 'Windows 11 Pro'], padding: (int) (2.5 * self::MIB));
        $id = $this->upload('image', 'install.wim', $bytes);

        $file = ImagingFile::query()->findOrFail($id);
        $this->assertSame(ImagingFile::STATUS_HASHING, $file->status);

        $file = $this->processed($id);
        $this->assertSame(ImagingFile::STATUS_READY, $file->status);
        $this->assertSame(hash('sha256', $bytes), $file->sha256);
        $this->assertCount((int) ceil(strlen($bytes) / self::MIB), $file->chunk_hashes);
        $this->assertSame(hash('sha256', substr($bytes, 0, self::MIB)), $file->chunk_hashes[0]);
        $this->assertSame('Windows 11 Pro', $file->metadata['images'][1]['name']);
        $this->assertSame('amd64', $file->metadata['images'][0]['architecture']);
        $this->assertSame('10.0.26100.1742', $file->metadata['images'][0]['build']);
        $this->assertSame(21474836480, $file->metadata['images'][0]['expanded_bytes']);
    }

    public function test_an_interrupted_upload_resumes_at_the_server_offset(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $bytes = $this->wimBytes(['Win'], padding: 2 * self::MIB);
        $body = ['kind' => 'image', 'file_name' => 'big.wim', 'size_bytes' => strlen($bytes), 'fingerprint' => str_repeat('a', 64)];
        $first = $this->postJson(route('admin.imaging.uploads.start'), $body)->assertCreated()->json();
        $this->putChunk($first['id'], 0, substr($bytes, 0, self::MIB), strlen($bytes))->assertOk()->assertJson(['received_bytes' => self::MIB]);

        // The browser was closed; the same person chooses the same file again: the upload continues, it does not restart.
        $again = $this->postJson(route('admin.imaging.uploads.start'), $body)->assertCreated()->json();
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(self::MIB, $again['received_bytes']);

        // A chunk sent for the wrong offset is refused with the offset to continue at.
        $this->putChunk($first['id'], 0, substr($bytes, 0, self::MIB), strlen($bytes))->assertStatus(409)->assertJson(['offset' => self::MIB]);
        // A chunk larger than the announced chunk size, or a different total, is refused.
        $this->putChunk($first['id'], self::MIB, str_repeat('x', self::MIB + 1), strlen($bytes))->assertStatus(422);
        $this->putChunk($first['id'], self::MIB, substr($bytes, self::MIB, self::MIB), strlen($bytes) + 1)->assertStatus(422);

        $this->putChunk($first['id'], self::MIB, substr($bytes, self::MIB, self::MIB), strlen($bytes))->assertOk();
        $this->putChunk($first['id'], 2 * self::MIB, substr($bytes, 2 * self::MIB), strlen($bytes))->assertOk()->assertJson(['status' => 'hashing']);
        $this->assertSame(hash('sha256', $bytes), $this->processed($first['id'])->sha256);
    }

    public function test_files_that_are_not_what_they_claim_fail_their_checks_with_the_reason(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->postJson(route('admin.imaging.uploads.start'), ['kind' => 'image', 'file_name' => 'evil.exe', 'size_bytes' => 10])->assertStatus(422);

        $notWim = $this->processed($this->upload('image', 'fake.wim', str_repeat('x', 4000)));
        $this->assertSame(ImagingFile::STATUS_FAILED, $notWim->status);
        $this->assertStringContainsString('not a WIM file', $notWim->error);

        $split = $this->processed($this->upload('image', 'part.wim', $this->wimBytes(['Win'], parts: 2)));
        $this->assertStringContainsString('Split WIM', (string) $split->error);

        $winpeAsImage = $this->processed($this->upload('boot_wim', 'boot.wim', $this->wimBytes(['Windows 11'], installationType: 'Client')));
        $this->assertStringContainsString('not a WinPE', (string) $winpeAsImage->error);
    }

    public function test_a_version_needs_a_known_generalized_state_before_it_can_be_approved(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $fileId = $this->upload('image', 'install.wim', $this->wimBytes(['Windows 11 Education', 'Windows 11 Pro']));
        $this->processed($fileId);

        $this->post(route('admin.imaging.store'), ['name' => 'Lab 2', 'architecture' => 'amd64'])->assertRedirect();
        $image = GoldenImage::query()->firstOrFail();
        $this->post(route('admin.imaging.versions.store', $image), ['source' => $fileId.':2', 'notes' => 'first'])->assertSessionHasNoErrors();
        $version = GoldenImageVersion::query()->firstOrFail();
        $this->assertSame(1, $version->version);
        $this->assertSame('Windows 11 Pro', $version->wim_image_name);
        $this->assertSame('unknown', $version->generalized);

        // Without wimlib DMS cannot tell, so approval waits for the admin to confirm what the image is.
        $this->post(route('admin.imaging.versions.approve', $version))->assertSessionHasErrors('imaging');
        $this->assertSame('draft', $version->fresh()->status);

        $this->post(route('admin.imaging.versions.attest', $version), ['generalized' => 'yes', 'contains_agent' => 'no', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.imaging.versions.approve', $version))->assertSessionHasNoErrors();
        $version->refresh();
        $this->assertSame('approved', $version->status);
        $this->assertSame($admin->id, $version->approved_by);

        // An approved version is never deleted; the same file cannot become a second version.
        $this->post(route('admin.imaging.versions.destroy', $version))->assertSessionHasErrors('imaging');
        $this->post(route('admin.imaging.versions.store', $image), ['source' => $fileId.':1'])->assertSessionHasErrors('imaging');

        $this->post(route('admin.imaging.versions.retire', $version))->assertSessionHasNoErrors();
        $this->post(route('admin.imaging.versions.destroy', $version))->assertSessionHasNoErrors();
        $this->assertNull(ImagingFile::query()->find($fileId), 'the unused file is deleted with its version');
        $this->assertDatabaseHas('audit_logs', ['action' => 'imaging.version.approved']);
    }

    public function test_an_image_the_admin_says_is_not_generalized_or_holds_the_agent_cannot_be_approved(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $fileId = $this->upload('image', 'copy.wim', $this->wimBytes(['Captured PC']));
        $this->processed($fileId);
        $image = GoldenImage::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'X', 'architecture' => 'amd64']);
        $this->post(route('admin.imaging.versions.store', $image), ['source' => $fileId.':1']);
        $version = GoldenImageVersion::query()->firstOrFail();

        $this->post(route('admin.imaging.versions.attest', $version), ['generalized' => 'yes', 'contains_agent' => 'yes', 'confirm' => '1']);
        $this->post(route('admin.imaging.versions.approve', $version))->assertSessionHasErrors('imaging');
        $this->assertStringContainsString('agent', (string) $version->fresh()->fleetBlocker());
    }

    public function test_an_arm64_edition_cannot_become_a_version_of_an_amd64_image(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $fileId = $this->upload('image', 'arm.wim', $this->wimBytes(['Windows 11 ARM'], arch: 12));
        $this->processed($fileId);
        $image = GoldenImage::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Intel lab', 'architecture' => 'amd64']);
        $this->post(route('admin.imaging.versions.store', $image), ['source' => $fileId.':1'])->assertSessionHasErrors('imaging');
    }

    public function test_downloads_support_ranges_and_hand_off_to_nginx_when_configured(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $bytes = $this->wimBytes(['Win']);
        $id = $this->upload('image', 'install.wim', $bytes);
        $this->processed($id);

        $partial = $this->get(route('admin.imaging.files.download', $id), ['Range' => 'bytes=0-7']);
        $partial->assertStatus(206);
        $this->assertSame('bytes 0-7/'.strlen($bytes), $partial->headers->get('Content-Range'));
        $this->assertSame(hash('sha256', $bytes), $partial->headers->get('X-Content-SHA256'));
        ob_start();
        $partial->baseResponse->sendContent();
        $this->assertSame("MSWIM\0\0\0", ob_get_clean());

        config(['imaging.x_accel_prefix' => '/protected-imaging/']);
        $handoff = $this->get(route('admin.imaging.files.download', $id))->assertOk();
        $this->assertStringStartsWith('/protected-imaging/image/'.$id.'_install.wim', (string) $handoff->headers->get('X-Accel-Redirect'));
        $this->assertSame('', $handoff->getContent());
    }

    public function test_boot_environments_one_active_per_architecture(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $make = function (string $label) {
            $wim = $this->upload('boot_wim', 'boot.wim', $this->wimBytes(['Microsoft Windows PE'], installationType: 'WindowsPE', padding: 100 + random_int(1, 999)));
            $sdi = $this->upload('boot_sdi', 'boot.sdi', '$SDI0001'.str_repeat("\0", 3000 + random_int(1, 999)));
            $this->artisan('dms:imaging:process', ['--limit' => 10]);
            $this->post(route('admin.imaging.boot.store'), ['label' => $label, 'wim_file_id' => $wim, 'sdi_file_id' => $sdi, 'boot_signer' => 'uefi2023', 'drivers' => "iaStorVD\nvmxnet3"])->assertSessionHasNoErrors();

            return BootEnvironment::query()->where('label', $label)->firstOrFail();
        };
        $first = $make('WinPE A');
        $second = $make('WinPE B');
        $this->assertSame(['iaStorVD', 'vmxnet3'], $first->drivers);

        $this->post(route('admin.imaging.boot.activate', $first))->assertSessionHasNoErrors();
        $this->post(route('admin.imaging.boot.activate', $second))->assertSessionHasNoErrors();
        $this->assertSame('retired', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->post(route('admin.imaging.boot.destroy', $second))->assertSessionHasErrors('imaging');
        $this->post(route('admin.imaging.boot.destroy', $first))->assertSessionHasNoErrors();
    }

    public function test_driver_packs_need_inf_files_and_safe_paths(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $zip = function (array $entries): string {
            $path = tempnam(sys_get_temp_dir(), 'drv');
            $z = new ZipArchive();
            $z->open($path, ZipArchive::OVERWRITE);
            foreach ($entries as $name => $content) {
                $z->addFromString($name, $content);
            }
            $z->close();
            $bytes = (string) file_get_contents($path);
            @unlink($path);

            return $bytes;
        };

        $good = $this->processed($this->upload('driver_pack', 'optiplex.zip', $zip(['net/e1d.inf' => '[Version]', 'net/e1d.sys' => 'MZ', 'storage/iastor.inf' => '[Version]'])));
        $this->assertSame(2, $good->metadata['inf_files']);
        $installer = $this->processed($this->upload('driver_pack', 'setup.zip', $zip(['setup.exe' => 'MZ'])));
        $this->assertStringContainsString('no .inf', (string) $installer->error);
        $unsafe = $this->processed($this->upload('driver_pack', 'bad.zip', $zip(['../../evil.inf' => 'x'])));
        $this->assertStringContainsString('unsafe path', (string) $unsafe->error);

        $this->post(route('admin.imaging.drivers.store'), ['label' => 'OptiPlex', 'manufacturer' => 'Dell Inc.', 'model' => 'OptiPlex 7010', 'architecture' => 'amd64', 'file_id' => $good->id])->assertSessionHasNoErrors();
        $pack = \App\Models\Imaging\DriverPack::query()->firstOrFail();
        $this->assertTrue($pack->matches('dell inc.', 'OPTIPLEX 7010', 'ABC'));
        $this->assertFalse($pack->matches('Dell Inc.', 'OptiPlex 7020', null));
    }

    public function test_registering_a_file_copied_to_the_server_moves_and_checks_it(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        Storage::disk('local')->put('imaging/incoming/win11.wim', $this->wimBytes(['Windows 11 Education']));
        $this->post(route('admin.imaging.files.register'), ['kind' => 'image', 'path' => 'win11.wim'])->assertSessionHasNoErrors();
        $this->assertFalse(Storage::disk('local')->exists('imaging/incoming/win11.wim'));
        $file = ImagingFile::query()->firstOrFail();
        $this->assertSame('registered', $file->origin);
        $this->assertSame(ImagingFile::STATUS_READY, $this->processed($file->id)->status);

        $this->post(route('admin.imaging.files.register'), ['kind' => 'image', 'path' => '../../.env'])->assertSessionHasErrors('imaging');
    }

    public function test_abandoned_uploads_are_deleted(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $start = $this->postJson(route('admin.imaging.uploads.start'), ['kind' => 'image', 'file_name' => 'x.wim', 'size_bytes' => 5000])->json();
        ImagingFile::query()->whereKey($start['id'])->update(['updated_at' => now()->subHours(49)]);
        $this->artisan('dms:imaging:process')->expectsOutputToContain('deleted 1 abandoned')->assertSuccessful();
        $this->assertNull(ImagingFile::query()->find($start['id']));
    }

    public function test_pages_render_and_permissions_are_enforced(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $image = GoldenImage::query()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Lab 1', 'architecture' => 'amd64']);
        $this->get(route('admin.imaging.index'))->assertOk()->assertSee('data-imaging-index', false)->assertSee('Lab 1')->assertSee('data-imaging-nav', false);
        $this->get(route('admin.imaging.show', $image))->assertOk()->assertSee('data-imaging-uploader', false);
        $this->get(route('admin.imaging.boot'))->assertOk()->assertSee('data-imaging-boot', false);
        $this->get(route('admin.imaging.drivers'))->assertOk()->assertSee('data-imaging-drivers', false);

        $this->actingAs($this->makeUser(['imaging.view']));
        $this->get(route('admin.imaging.index'))->assertOk()->assertDontSee('data-imaging-create', false);
        $this->post(route('admin.imaging.store'), ['name' => 'Nope', 'architecture' => 'amd64'])->assertForbidden();
        $this->postJson(route('admin.imaging.uploads.start'), ['kind' => 'image', 'file_name' => 'a.wim', 'size_bytes' => 10])->assertForbidden();

        $this->actingAs($this->makeUser(['devices.read']));
        $this->get(route('admin.imaging.index'))->assertForbidden();
    }

    public function test_reader_and_helpers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'wim');
        file_put_contents($path, $this->wimBytes(['A', 'B']));
        $wim = (new WimReader())->read($path);
        $this->assertSame(2, $wim['image_count']);
        $this->assertSame(['en-US'], $wim['images'][0]['languages']);
        @unlink($path);

        $this->assertSame('uefi2023', WimInspector::bootSigner('...Windows UEFI CA 2023...'));
        $this->assertSame('both', WimInspector::bootSigner('Microsoft Windows Production PCA 2011 / Windows UEFI CA 2023'));
        $this->assertSame('unknown', WimInspector::bootSigner('MZ'));
        $this->assertSame(110 * self::MIB, ChunkedUploadService::iniBytes('110M'));
        $this->assertSame(0, ChunkedUploadService::iniBytes('0'));
        $this->assertSame('6.5 GB', ChunkedUploadService::humanBytes((int) (6.5 * 1024 * self::MIB)));
    }

    public function test_a_description_with_a_doctype_is_refused(): void
    {
        $bytes = $this->wimBytes(['A']);
        // Swap the XML for one that declares an entity (same length is not needed: the header points at the end).
        $xml = "\xFF\xFE".mb_convert_encoding('<!DOCTYPE WIM [<!ENTITY x SYSTEM "file:///etc/passwd">]><WIM><IMAGE INDEX="1"><NAME>&x;</NAME></IMAGE></WIM>', 'UTF-16LE', 'UTF-8');
        $offset = unpack('P', substr($bytes, 80, 8))[1];
        $bytes = substr($bytes, 0, 72).substr(pack('P', strlen($xml)), 0, 7)."\x00".pack('P', $offset).pack('P', strlen($xml)).substr($bytes, 96, $offset - 96).$xml;
        $path = tempnam(sys_get_temp_dir(), 'wim');
        file_put_contents($path, $bytes);
        try {
            $this->expectException(ImagingException::class);
            (new WimReader())->read($path);
        } finally {
            @unlink($path);
        }
    }
}
