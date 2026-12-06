<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Samba AD account in the managed OU and the person from OpenLDAP it belongs to (null: orphan). Kept by the account lifecycle. */
class DirectoryAdAccount extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_ad_accounts';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    public const STATES = ['enabled', 'disabled', 'missing', 'deleted'];

    protected function casts(): array
    {
        return ['disabled_by_dms_at' => 'datetime', 'orphan_since' => 'datetime', 'last_seen_at' => 'datetime', 'last_changed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(DirectoryUser::class, 'directory_user_id');
    }
}
