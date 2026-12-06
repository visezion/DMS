<?php

namespace App\Services\Groups;

use App\Models\DeviceGroup;
use App\Models\Identity\DirectoryOu;
use Illuminate\Support\Str;

/**
 * A DMS policy assigned to an OU. DMS keeps one dynamic device group per OU (system_kind 'ou_target', rule "ou within <path>"), so
 * the policy reaches every PC whose computer account is in that OU or below it, including PCs that move in later, through exactly
 * the same delivery and removal paths as any group (DynamicDeviceGroups keeps the members in line with the directory sync).
 */
class OuTargetGroups
{
    public const KIND = 'ou_target';

    public function __construct(private readonly DynamicDeviceGroups $dynamic)
    {
    }

    /** The group for the OU (created and filled on first use). */
    public function groupFor(DirectoryOu $ou, ?int $actor = null): DeviceGroup
    {
        $rule = ['match' => 'all', 'conditions' => [['attribute' => 'ou', 'op' => 'within', 'value' => (string) $ou->path]]];
        $group = DeviceGroup::query()->where('system_kind', self::KIND)->get()
            ->first(fn (DeviceGroup $g) => mb_strtolower((string) ($g->dynamic_rule['conditions'][0]['value'] ?? '')) === mb_strtolower((string) $ou->path));
        if ($group === null) {
            $group = DeviceGroup::query()->create([
                'id' => (string) Str::uuid(),
                'name' => 'OU '.$ou->path,
                'description' => 'Kept by DMS for policies assigned to this OU and the OUs below it. Its members follow the directory sync.',
                'dynamic_rule' => $rule,
                'system_kind' => self::KIND,
            ]);
            $this->dynamic->sync($group, false, $actor);
        }

        return $group;
    }

    public static function isOuGroup(?DeviceGroup $group): bool
    {
        return $group !== null && $group->system_kind === self::KIND;
    }
}
