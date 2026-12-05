<?php

namespace App\Services\Backup;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Schema;

/**
 * Backup settings in platform_settings under "backup.*". Nothing stored here can decrypt a backup: the recipient is a PUBLIC key.
 * (SettingsService only accepts keys declared in its catalogue, which belongs to another module, so this small reader/writer owns its keys.)
 */
final class BackupSettings
{
    public const DEFAULTS = [
        'enabled' => false,
        'recipient' => '',          // dmsr1:... (built-in) or age1... (age binary)
        'key_id' => '',
        'frequency' => 'daily',     // hourly | daily | weekly
        'time' => '02:30',          // HH:MM local server time (daily/weekly)
        'weekday' => 0,             // 0 = Sunday (weekly)
        'keep_last' => 14,
        'keep_days' => 30,
        'include_env' => true,
        'include_artifacts' => false,
        'inline_drill' => true,
        'destinations' => [],       // connector instance ids
    ];

    /** @return array<string,mixed> */
    public function all(): array
    {
        $out = self::DEFAULTS;
        if (! Schema::hasTable('platform_settings')) {
            return $out;
        }
        foreach (PlatformSetting::query()->where('key', 'like', 'backup.%')->get() as $row) {
            $k = substr((string) $row->key, 7);
            if (array_key_exists($k, self::DEFAULTS)) {
                $decoded = json_decode((string) $row->value, true);
                $out[$k] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row->value;
            }
        }

        return $out;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** @param array<string,mixed> $values */
    public function set(array $values, ?int $userId = null): void
    {
        foreach ($values as $k => $v) {
            if (! array_key_exists($k, self::DEFAULTS)) {
                continue;
            }
            PlatformSetting::query()->updateOrCreate(['key' => 'backup.'.$k], ['value' => json_encode($v), 'is_secret' => false, 'updated_by' => $userId]);
        }
    }

    public function directory(): string
    {
        $dir = (string) (config('backup.dir') ?: storage_path('app'.DIRECTORY_SEPARATOR.'backups'));
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }
}
