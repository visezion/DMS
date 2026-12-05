<?php

namespace App\Console\Commands;

use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImagingFileProcessor;
use Illuminate\Console\Command;

/**
 * Imaging housekeeping: hashes and inspects complete uploads that no queue worker took (the "sync" queue of small installs, or
 * a stopped worker), and deletes uploads nobody continued for imaging.abandon_after_hours.
 */
class ImagingProcessCommand extends Command
{
    protected $signature = 'dms:imaging:process {--limit=3 : Files to hash in this run}';
    protected $description = 'Hash and inspect complete Imaging uploads and delete abandoned ones';

    public function handle(ImagingFileProcessor $processor, ChunkedUploadService $uploads): int
    {
        $done = 0;
        foreach (ImagingFile::query()->where('status', ImagingFile::STATUS_HASHING)->orderBy('updated_at')->limit(max(1, (int) $this->option('limit')))->get() as $file) {
            $file = $processor->process($file);
            $this->line(sprintf('%s %s: %s%s', $file->kind, $file->file_name, $file->status, $file->error ? ' ('.$file->error.')' : ''));
            $done++;
        }
        $abandoned = $uploads->sweepAbandoned();
        $this->info("Processed {$done} file(s); deleted {$abandoned} abandoned upload(s).");

        return self::SUCCESS;
    }
}
