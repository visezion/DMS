<?php

namespace App\Console\Commands;

use App\Http\Controllers\Web\AdminConsoleController;
use App\Models\PackageFile;
use App\Services\AuditLogger;
use App\Services\Packages\PackageIntegrity;
use Illuminate\Console\Command;
use ReflectionMethod;

class HashPackagesCommand extends Command
{
    protected $signature = 'dms:packages:hash
        {--remote : Also download and hash artifacts that only have an http(s) source URI (SSRF-safe fetch; trust-on-first-use of what the URL serves today)}
        {--dry-run : Only list what would be hashed}';

    protected $description = 'Backfill the SHA-256 of package versions that have none (agents refuse downloads without a hash).';

    public function handle(AuditLogger $audit): int
    {
        $missing = PackageFile::query()->get()->filter(fn (PackageFile $f) => ! PackageIntegrity::isValidSha256($f->sha256));
        if ($missing->isEmpty()) {
            $this->info('Every package artifact already has a SHA-256.');

            return self::SUCCESS;
        }

        $done = 0;
        $skipped = 0;
        foreach ($missing as $file) {
            $hash = $this->hashFor($file);
            $label = $file->id.' '.$file->file_name;
            if ($hash === null) {
                $this->warn("skip  {$label} (no local file; use --remote for http(s) sources, or re-upload)");
                $skipped++;
                continue;
            }
            if ($this->option('dry-run')) {
                $this->line("would hash {$label} -> {$hash}");
                continue;
            }
            $file->forceFill(['sha256' => $hash])->save();
            $audit->log('package.file.hash_backfill.cli', 'package_file', (string) $file->id, ['sha256' => null], ['sha256' => $hash], null);
            $this->line("hashed {$label} -> {$hash}");
            $done++;
        }

        $this->info("Hashed: {$done}, skipped: {$skipped}.");

        return $skipped > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function hashFor(PackageFile $file): ?string
    {
        $controller = app(AdminConsoleController::class);

        $resolve = new ReflectionMethod($controller, 'resolvePackageArtifactStoragePath');
        $stored = $resolve->invoke($controller, $file);
        if (is_string($stored) && $stored !== '') {
            $path = storage_path('app'.DIRECTORY_SEPARATOR.$stored);
            if (is_file($path)) {
                return strtolower((string) hash_file('sha256', $path));
            }
        }

        $uri = trim((string) $file->source_uri);
        if ($this->option('remote') && preg_match('/^https?:\/\//i', $uri) === 1) {
            try {
                $remote = new ReflectionMethod($controller, 'computeRemoteArtifactSha256');
                $result = $remote->invoke($controller, $uri);
                $sha = strtolower((string) ($result['sha256'] ?? ''));

                return PackageIntegrity::isValidSha256($sha) ? $sha : null;
            } catch (\Throwable $exception) {
                $this->warn('remote hash failed: '.$exception->getMessage());
            }
        }

        return null;
    }
}
