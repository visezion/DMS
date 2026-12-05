<?php

namespace App\Jobs;

use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ImagingFileProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Hashes and inspects one complete Imaging upload. The scheduler (dms:imaging:process) does the same work, so a stopped worker
 * only delays it. Hashing a 10 GB image takes about a minute, hence the long timeout.
 */
class ProcessImagingFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly string $fileId)
    {
    }

    public function handle(ImagingFileProcessor $processor): void
    {
        $file = ImagingFile::query()->find($this->fileId);
        if ($file !== null && $file->status === ImagingFile::STATUS_HASHING) {
            $processor->process($file);
        }
    }
}
