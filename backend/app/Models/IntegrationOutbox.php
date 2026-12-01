<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class IntegrationOutbox extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';
    public const DELIVERED = 'delivered';
    public const DEAD = 'dead';

    protected $table = 'integration_outbox';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
