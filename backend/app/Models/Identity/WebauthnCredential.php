<?php

namespace App\Models\Identity;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;


class WebauthnCredential extends Model
{
    use HasUuids;

    protected $table = 'webauthn_credentials';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['transports' => 'array', 'last_used_at' => 'datetime'];
    }
}
