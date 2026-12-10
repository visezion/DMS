<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceGroup extends Model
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
            'dynamic_rule' => 'array',
        ];
    }

    /**
     * Whether a group of the current tenant (the model is tenant scoped) already has this name, ignoring case and surrounding
     * spaces. Compared in PHP with mb_strtolower so Turkish letters behave the same on every database.
     */
    public static function nameTaken(string $name): bool
    {
        $wanted = mb_strtolower(trim($name));

        return static::query()->pluck('name')->contains(fn ($existing) => mb_strtolower(trim((string) $existing)) === $wanted);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
