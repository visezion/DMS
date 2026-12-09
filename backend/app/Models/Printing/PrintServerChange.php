<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\ConnectorInstance;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One change DMS made (or read) on a print server: import, create_queue, remove_queue. The error is scrubbed; never holds a secret. */
class PrintServerChange extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'print_server_changes';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'duration_ms' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['connector_instance_id' => ConnectorInstance::class];
    }
}
