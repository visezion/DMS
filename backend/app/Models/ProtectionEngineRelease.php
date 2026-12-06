<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NormalizesDatesToAppTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProtectionEngineRelease extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use NormalizesDatesToAppTimezone;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_RETIRED = 'retired';

    protected $table = 'protection_engine_releases';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'driver_capabilities' => 'array',
            'activated_at' => 'datetime',
        ];
    }

    /** NULL tenant = platform-level row (shared release / platform key / platform connector). */
    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }
}
