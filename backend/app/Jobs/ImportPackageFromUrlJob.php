<?php

namespace App\Jobs;

use App\Services\Packages\PackageUrlImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Downloads, hashes and inspects one "Import from a download URL" (a large installer must not hold up the web request). */
class ImportPackageFromUrlJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly string $importId)
    {
    }

    public function handle(PackageUrlImportService $imports): void
    {
        $imports->run($this->importId);
    }
}
