<?php

namespace App\Models\Backup;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DeviceBackupKey extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'device_backup_keys';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';


    /** NULL tenant = a platform-level row (a platform policy or connector). */
    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [];
    }
}
