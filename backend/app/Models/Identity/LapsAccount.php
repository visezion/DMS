<?php

namespace App\Models\Identity;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Escrowed local-admin password. `sealed` is ECIES ciphertext for the server key; it is never serialised. */
class LapsAccount extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'laps_accounts';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['sealed'];

    protected function casts(): array
    {
        return ['rotated_at' => 'datetime', 'next_rotation_at' => 'datetime', 'last_revealed_at' => 'datetime', 'reveal_rotation_due_at' => 'datetime', 'rotate_after_reveal' => 'boolean'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
