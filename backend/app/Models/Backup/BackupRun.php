<?php

namespace App\Models\Backup;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One DMS server backup (platform-level: the server, not an organisation's data). The archive itself is encrypted; this row holds only metadata. */
class BackupRun extends Model
{
    use HasUuids;

    protected $table = 'backup_runs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'manifest' => 'array', 'destinations' => 'array', 'drill_report' => 'array', 'pruned' => 'boolean',
            'verified_at' => 'datetime', 'drill_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }
}
