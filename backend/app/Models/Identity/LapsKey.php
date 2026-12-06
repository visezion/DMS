<?php

namespace App\Models\Identity;

use Illuminate\Database\Eloquent\Model;

/** A server key pair for sealing local-admin passwords. private_encrypted is Crypt (APP_KEY) ciphertext. */
class LapsKey extends Model
{
    protected $table = 'identity_laps_keys';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';
    protected $hidden = ['private_encrypted'];

    protected function casts(): array
    {
        return ['retired_at' => 'datetime'];
    }
}
