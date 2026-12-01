<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public $timestamps = false;
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function tenantAllowsPlatformRows(): bool
    {
        return true;
    }

    public function tenantPlatformRowsWithoutContext(): bool
    {
        return true;
    }
}
