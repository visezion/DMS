<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\ConnectorInstance;
use App\Models\PackageVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One printer DMS deploys to PCs (kind ipp, smb or tcpip). See docs/strategy/PRINTING.md. Holds no secret. */
class Printer extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'printers';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['port' => 'integer', 'enabled' => 'boolean'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['connector_instance_id' => ConnectorInstance::class, 'driver_package_version_id' => PackageVersion::class];
    }
}
