<?php

namespace App\Models\SoftwareUsage;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One program on one PC on one day: the cumulative minutes and launches the agent reports (replaced on every report).
 * No user names are stored. See docs/SOFTWARE_USAGE.md.
 */
class SoftwareUsageDaily extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const CREATED_AT = null;

    protected $table = 'software_usage_daily';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['minutes' => 'integer', 'launches' => 'integer'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['device_id' => Device::class];
    }

    /** The lookup key of a program path: case-insensitive, one kind of slash. */
    public static function pathKey(string $path): string
    {
        return hash('sha256', mb_strtolower(str_replace('/', '\\', trim($path))));
    }
}
