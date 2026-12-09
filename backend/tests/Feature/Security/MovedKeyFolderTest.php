<?php

namespace Tests\Feature\Security;

use App\Models\KeyMaterial;
use App\Services\Trust\TrustRootService;
use App\Support\KeyFileLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A DMS install moved to another drive keeps the old absolute key paths in key_materials. The keys must still be found in the key
 * folder, otherwise the keyset cannot be signed and no agent runs a job any more (seen in the lab after the F: to E: move).
 */
class MovedKeyFolderTest extends TestCase
{
    use RefreshDatabase;

    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-moved-keys-'.Str::random(8);
        config(['dms.trust.key_dir' => $this->keyDir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->keyDir);
        parent::tearDown();
    }

    public function test_the_trust_root_still_signs_after_the_install_moved_to_another_drive(): void
    {
        $trust = app(TrustRootService::class);
        $root = $trust->init('root-moved');
        $this->assertNotNull($trust->sign('hello'));

        $metadata = $root->metadata;
        $metadata['private_key_path'] = 'Z:\\old-drive\\DMS\\storage\\app\\keys\\'.basename((string) $metadata['private_key_path']);
        KeyMaterial::query()->withoutGlobalScope('tenant')->whereKey($root->id)->update(['metadata' => json_encode($metadata)]);

        $this->assertNotNull(app(TrustRootService::class)->sign('hello'));
    }

    public function test_the_fallback_never_reads_outside_the_key_folder(): void
    {
        @mkdir($this->keyDir, 0700, true);
        file_put_contents($this->keyDir.DIRECTORY_SEPARATOR.'k1.sk', 'x');

        $this->assertSame($this->keyDir.DIRECTORY_SEPARATOR.'k1.sk', KeyFileLocator::resolve('Z:/gone/k1.sk', $this->keyDir));
        $this->assertSame($this->keyDir.DIRECTORY_SEPARATOR.'k1.sk', KeyFileLocator::resolve('Z:\\gone\\k1.sk', $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve('Z:/gone/other.sk', $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve('Z:/gone/k1.txt', $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve('Z:/gone/..', $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve('', $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve(null, $this->keyDir));
        $this->assertNull(KeyFileLocator::resolve(['k1.sk'], $this->keyDir));
    }
}
