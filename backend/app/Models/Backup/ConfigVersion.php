<?php

namespace App\Models\Backup;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ConfigVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'config_versions';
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
        return ['snapshot' => 'array'];
    }
}
