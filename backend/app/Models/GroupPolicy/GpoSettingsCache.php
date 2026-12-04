<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\ConnectorInstance;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The registry settings of one GPO as DMS last read (samba-tool gpo show) or wrote them. version_number is the GPO's
 * versionNumber at that moment, so a later change made outside DMS (GPMC) is visible as a newer version in the directory.
 */
class GpoSettingsCache extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'gpo_settings';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['entries' => 'array', 'version_number' => 'integer', 'read_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['connector_instance_id' => ConnectorInstance::class];
    }
}
