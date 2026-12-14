<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Schema;

/**
 * What is deployed right now, to notice an upgrade: the release number from the VERSION file of the DMS source (when the app can see
 * it; the web container only holds backend/, so the code itself is also fingerprinted by the number and the name of the newest
 * database migration), plus the git commit when a checkout is present. A new fingerprint after a restart means "upgraded".
 *
 * State (PlatformSetting health_check.deployed, platform level): {fingerprint, detected_at, ran}. The upgrade run starts SETTLE_SECONDS
 * after the change was first seen, so containers that restart during the upgrade are up again, and only once per change.
 */
final class DeployedVersion
{
    public const KEY = 'health_check.deployed';
    public const SETTLE_SECONDS = 120;

    /** The release number for people ("0.13.0"), or "unknown". */
    public function label(): string
    {
        foreach ([base_path('VERSION'), base_path('..'.DIRECTORY_SEPARATOR.'VERSION')] as $file) {
            if (is_file($file)) {
                $v = trim((string) @file_get_contents($file));
                if ($v !== '' && strlen($v) <= 40 && preg_match('/^[0-9A-Za-z._+-]+$/', $v) === 1) {
                    return $v;
                }
            }
        }

        return 'unknown';
    }

    /** A short text that changes whenever the deployed code changes. */
    public function fingerprint(): string
    {
        $files = glob(database_path('migrations'.DIRECTORY_SEPARATOR.'*.php')) ?: [];
        sort($files);
        $newest = $files === [] ? '' : basename((string) end($files), '.php');
        $parts = [$this->label(), count($files).' migrations', $newest];
        $sha = $this->gitSha();
        if ($sha !== null) {
            $parts[] = $sha;
        }

        return implode(' | ', $parts);
    }

    /**
     * The upgrade tick: true exactly once per change of the fingerprint, once it has settled. Never true twice for the same fingerprint.
     */
    public function upgradeDue(): bool
    {
        if (! Schema::hasTable('platform_settings')) {
            return false;
        }
        $now = $this->fingerprint();
        $row = PlatformSetting::query()->find(self::KEY);
        $state = $row !== null ? json_decode((string) $row->value, true) : null;
        $state = is_array($state) ? $state : [];

        if (($state['fingerprint'] ?? null) !== $now) {
            $state = ['fingerprint' => $now, 'detected_at' => time(), 'ran' => false];
            $this->save($state);
        }
        if (($state['ran'] ?? false) === true || time() - (int) ($state['detected_at'] ?? time()) < self::SETTLE_SECONDS) {
            return false;
        }
        $state['ran'] = true;
        $this->save($state);

        return true;
    }

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => json_encode($state), 'is_secret' => false, 'updated_by' => null]);
    }

    private function gitSha(): ?string
    {
        foreach ([base_path('.git'), base_path('..'.DIRECTORY_SEPARATOR.'.git')] as $git) {
            $head = $git.DIRECTORY_SEPARATOR.'HEAD';
            if (! is_file($head)) {
                continue;
            }
            $text = trim((string) @file_get_contents($head));
            if (str_starts_with($text, 'ref:')) {
                $ref = $git.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, trim(substr($text, 4)));
                $text = is_file($ref) ? trim((string) @file_get_contents($ref)) : '';
            }

            return preg_match('/^[0-9a-f]{40}$/', $text) === 1 ? substr($text, 0, 12) : null;
        }

        return null;
    }
}
