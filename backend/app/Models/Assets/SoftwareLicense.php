<?php

namespace App\Models\Assets;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SoftwareLicense extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'software_licenses';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected $hidden = ['license_key'];

    protected function casts(): array
    {
        return ['license_key' => 'encrypted', 'expires_at' => 'date', 'cost' => 'decimal:2'];
    }

}
