<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One "Remove from DMS and the domain" run (App\Services\Devices\DeviceDecommissionService). steps is a list of
 * {key, status, started_at, finished_at, run_ids, message}; status is running, failed, completed or cancelled.
 */
class DeviceDecommission extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'device_decommissions';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['steps' => 'array', 'finished_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['running', 'failed'], true);
    }
}
