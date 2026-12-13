<?php

namespace App\Models\Printing;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A print profile: printers with their settings, a default printer and the PaperCut client choice, assigned to groups and PCs.
 * Holds no secret (the PaperCut server block has only the three client values). See docs/strategy/PRINTING.md, "Print profiles".
 */
class PrintProfile extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const DEFAULT_MODES = ['none', 'set_once', 'always'];
    public const PAPERCUT_MODES = ['inherit', 'on', 'off'];

    protected $table = 'print_profiles';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['priority' => 'integer', 'enabled' => 'boolean', 'papercut_server' => 'array'];
    }

    /** @return array<string,class-string> */
    public function tenantParents(): array
    {
        return ['default_printer_id' => Printer::class];
    }
}
