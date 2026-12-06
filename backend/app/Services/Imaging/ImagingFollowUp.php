<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;

/**
 * What happens after a PC was re-imaged: the DMS protection engine is not in a fresh image, so it is installed again (the active
 * engine release, through the normal protection command path with its audit trail). Without it the PC could not be re-imaged again.
 */
class ImagingFollowUp
{
    public function __construct(private readonly ProtectionCommandService $commands)
    {
    }

    public function reinstallEngine(Device $device): bool
    {
        $release = ProtectionEngineRelease::query()->where('status', ProtectionEngineRelease::STATUS_ACTIVE)->latest('activated_at')->first();
        if ($release === null) {
            return false;
        }
        $this->commands->submit(new CommandSubmission(
            ProtectionActionCatalog::ENGINE_INSTALL,
            ['release_id' => $release->id],
            [$device->id],
            reason: 'Re-imaged by DMS Imaging: install the protection engine again.',
            origin: 'system',
            idempotencyKey: 'imaging-engine-'.$device->id.'-'.now()->format('YmdHi'),
        ));

        return true;
    }
}
