<?php

namespace App\Models\GroupPolicy;

use App\Models\Concerns\BelongsToTenant;
use App\Services\GroupPolicy\GpoSettingsCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A Group Policy setting the organisation added to the editor's list (shown under "Your own settings"). */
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

    /** The same shape as a built-in catalog entry. */
    public function definition(): array
    {
        $options = is_array($this->options) && $this->options !== [] ? $this->options : null;
        $range = $this->range_min !== null && $this->range_max !== null ? [$this->range_min, $this->range_max] : null;

        return GpoSettingsCatalog::e('custom_'.$this->id, $this->label, 'custom', $this->class, $this->keyname, $this->valuename, $this->type, $options, $this->help, in_array($this->type, ['REG_SZ', 'REG_EXPAND_SZ'], true) ? 2048 : null, null, $range, true);
    }
}
