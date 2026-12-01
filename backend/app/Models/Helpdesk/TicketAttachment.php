<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TicketAttachment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'ticket_attachments';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

}
