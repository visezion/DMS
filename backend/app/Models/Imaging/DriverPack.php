<?php

namespace App\Models\Imaging;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A zip of Windows drivers (INF folders) added offline to an applied image on computers of one model. */
class DriverPack extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'driver_packs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public function file(): BelongsTo
    {
        return $this->belongsTo(ImagingFile::class, 'file_id');
    }

    /** Whether this pack is meant for a computer with the given inventory (case-insensitive; an empty SKU matches every SKU). */
    public function matches(?string $manufacturer, ?string $model, ?string $sku): bool
    {
        $norm = fn (?string $v): string => mb_strtolower(trim((string) $v));

        return $this->status === 'active'
            && $norm($this->manufacturer) === $norm($manufacturer)
            && $norm($this->model) === $norm($model)
            && ($norm($this->sku) === '' || $norm($this->sku) === $norm($sku));
    }
}
