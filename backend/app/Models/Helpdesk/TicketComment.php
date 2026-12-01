<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TicketComment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'ticket_comments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['ai_draft' => 'boolean'];
    }

}
