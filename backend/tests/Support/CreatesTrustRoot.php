<?php

namespace Tests\Support;

use App\Services\Trust\TrustRootService;
use Illuminate\Support\Str;

/**
 * Gives a test an agent trust root in a throw-away key folder (installers cannot be built without one).
 */
trait CreatesTrustRoot
{
    protected function createTrustRoot(int $offerDays = 0): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-test-trust-'.Str::random(8);
        config(['dms.trust.key_dir' => $dir]);
        app(TrustRootService::class)->init(null, $offerDays);
        $this->beforeApplicationDestroyed(function () use ($dir): void {
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        });

        return $dir;
    }
}
