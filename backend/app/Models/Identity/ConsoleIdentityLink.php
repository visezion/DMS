<?php

namespace App\Models\Identity;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;


class ConsoleIdentityLink extends Model
{
    use HasUuids;

    protected $table = 'console_identity_links';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['managed_roles' => 'array', 'jit_created' => 'boolean', 'last_login_at' => 'datetime'];
    }
}
