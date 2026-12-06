<?php

namespace App\Models\Assets;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AssetEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'asset_events';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public $timestamps = false;
    public const TYPES = ['created', 'inventory', 'assigned', 'unassigned', 'moved', 'status', 'condition', 'repair', 'maintenance', 'retired', 'disposed', 'purchase', 'note', 'linked'];

    protected function casts(): array
    {
        return ['details' => 'array', 'occurred_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** The history is append-only: rows are never changed or removed through the application. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Asset history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Asset history is append-only.'));
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'asset_id' => \App\Models\Assets\Asset::class,
        ];
    }
}
