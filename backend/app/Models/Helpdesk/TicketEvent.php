<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TicketEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'ticket_events';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Ticket history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Ticket history is append-only.'));
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'ticket_id' => \App\Models\Helpdesk\Ticket::class,
        ];
    }
}
