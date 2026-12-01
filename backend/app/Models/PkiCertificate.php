<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PkiCertificate extends Model
{
    use HasUuids;

    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sans' => 'array',
            'not_before' => 'datetime',
            'not_after' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
