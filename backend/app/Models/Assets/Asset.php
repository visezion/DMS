<?php

namespace App\Models\Assets;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Asset extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'assets';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    public const STATUSES = ['in_stock' => 'In stock', 'deployed' => 'Deployed', 'in_repair' => 'In repair', 'retired' => 'Retired', 'disposed' => 'Disposed'];
    public const CONDITIONS = ['new' => 'New', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'broken' => 'Broken'];
    public const KINDS = ['computer' => 'Computer', 'server' => 'Server', 'monitor' => 'Monitor', 'printer' => 'Printer', 'projector' => 'Projector', 'network' => 'Network equipment', 'phone' => 'Phone or tablet', 'peripheral' => 'Peripheral', 'other' => 'Other'];

    protected function casts(): array
    {
        return [
            'specs' => 'array', 'manual_overrides' => 'array', 'purchase_date' => 'date', 'warranty_end' => 'date',
            'last_inventory_at' => 'datetime', 'retired_at' => 'datetime', 'purchase_cost' => 'decimal:2',
        ];
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AssetEvent::class, 'asset_id')->orderByDesc('occurred_at');
    }

    public function device(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Device::class, 'device_id');
    }

    public function assignee(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Identity\DirectoryUser::class, 'assigned_directory_user_id');
    }

    public function locationLabel(): string
    {
        return collect([$this->site, $this->building, $this->room])->filter(fn ($v) => trim((string) $v) !== '')->implode(' / ');
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return [
            'device_id' => \App\Models\Device::class,
        ];
    }
}
