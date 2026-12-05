<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A person in the organisation (not a console administrator; optionally linked to one via console_user_id). */
class DirectoryUser extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'directory_users';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    public const STATES = ['active', 'suspended', 'disabled', 'deleted'];

    protected function casts(): array
    {
        return ['custom_attributes' => 'array', 'state_changed_at' => 'datetime', 'suspended_at' => 'datetime', 'disabled_at' => 'datetime', 'deleted_at' => 'datetime', 'last_synced_at' => 'datetime'];
    }
}
