<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use App\Models\ConnectorInstance;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One change DMS made to a GPO or a container (history). Written as "pending" before samba-tool runs; never holds a secret. */
class GpoChange extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    protected $table = 'gpo_changes';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'command' => 'array', 'duration_ms' => 'integer', 'finished_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['connector_instance_id' => ConnectorInstance::class];
    }
}
