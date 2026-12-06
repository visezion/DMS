<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PolicyRule extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuids;

    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'rule_config' => 'array',
            'enforce' => 'boolean',
        ];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'policy_version_id' => \App\Models\PolicyVersion::class,
        ];
    }
}
