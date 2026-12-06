<?php

namespace App\Models\Helpdesk;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SlaPolicy extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'sla_policies';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

}
