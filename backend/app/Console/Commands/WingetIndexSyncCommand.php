<?php

namespace App\Console\Commands;

use App\Services\Packages\WingetIndex;
use Illuminate\Console\Command;
use RuntimeException;

/** Downloads the public winget catalog index for the App catalog search (once a day; the old index stays when it fails). */
class WingetIndexSyncCommand extends Command
{
    protected $signature = 'dms:packages:winget-index {--if-stale : Only when the index is older than 20 hours or missing}';

    protected $description = 'Update the winget catalog search index (App catalog)';

    public function handle(WingetIndex $index): int
    {
        if (! WingetIndex::enabled()) {
            $this->line('The winget catalog search is turned off (DMS_WINGET_INDEX_ENABLED=false).');

            return self::SUCCESS;
        }
        $status = $index->status();
        if ($this->option('if-stale') && $status['available'] && $status['synced_at'] !== null && now()->diffInHours($status['synced_at'], true) < 20) {
            $this->line('The winget catalog index is up to date ('.$status['apps'].' apps).');

            return self::SUCCESS;
        }
        try {
            $apps = $index->sync();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("The winget catalog index now lists {$apps} apps.");

        return self::SUCCESS;
    }
}
