<?php

namespace App\Models\Backup;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EndpointBackupPolicy extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'endpoint_backup_policies';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['credentials'];

    /** NULL tenant = a platform-level row (a platform policy or connector). */
    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['paths' => 'array', 'excludes' => 'array', 'enabled' => 'boolean', 'credentials' => 'encrypted:array'];
    }
}
