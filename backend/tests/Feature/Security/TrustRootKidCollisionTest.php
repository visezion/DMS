<?php

namespace Tests\Feature\Security;

use App\Services\Trust\TrustRootService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrustRootKidCollisionTest extends TestCase
{
    use RefreshDatabase;

    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-root-kid-'.Str::random(8);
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

    public function test_rotating_with_an_existing_or_look_alike_kid_never_overwrites_a_root_key_file(): void
    {
        $trust = app(TrustRootService::class);
        $trust->init('root-a b');
        $keyFile = $this->keyDir.DIRECTORY_SEPARATOR.'root-root-a_b.sk';
        $before = file_get_contents($keyFile);
        $signatureBefore = $trust->sign('hello');

        foreach (['root-a b', 'root-a_b'] as $kid) {
            try {
                $trust->rotate($kid);
                $this->fail("rotate({$kid}) must be refused");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('already exists', $e->getMessage());
            }
        }

        $this->assertSame($before, file_get_contents($keyFile));
        $this->assertSame($signatureBefore, $trust->sign('hello'));
        $this->assertSame('root-a b', $trust->active()->kid);
    }
}
