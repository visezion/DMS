<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A Group Policy setting the organisation added to the editor's list ("Your own settings"), or imported from an ADMX template.
 * GpoSettingsCatalog::fromEntry() turns it into the shape of a built-in catalog entry.
 */
class GpoCatalogEntry extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'gpo_catalog_entries';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['options' => 'array', 'range_min' => 'integer', 'range_max' => 'integer'];
    }
}
