<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\NormalizesDatesToAppTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProtectionRecoveryOperation extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use NormalizesDatesToAppTimezone;

    public const STATUS_ISSUED = 'issued';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'protection_recovery_operations';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
