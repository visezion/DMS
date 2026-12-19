<?php

namespace App\Services\Patch;

use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchUpdate;

/**
 * Suggestions shown on the Updates pages ("worth a look"). Read only by design: AI assistants and this class may recommend,
 * but approving an update or running a patch window is a person's action (PatchRules::assertHuman, ProtectionJobGuard).
 */
class PatchRecommendations
{
    /** @return list<array{text:string,label:string,devices:int,update_id:?string}> */
    public function suggestions(int $limit = 5): array
    {
        $out = [];
        $missing = PatchDeviceUpdate::query()->where('state', 'missing')->selectRaw('patch_update_id, count(*) as devices')->groupBy('patch_update_id')->pluck('devices', 'patch_update_id');
        $updates = PatchUpdate::query()->whereIn('id', $missing->keys())->where('status', 'pending')
            ->where(fn ($q) => $q->where('severity', 'critical')->orWhere('classification', 'critical'))->get();
        foreach ($updates as $update) {
            $devices = (int) $missing[$update->id];
            // The KB number is added only when the title does not already carry it ("... (KB5034441) (KB5034441)" before).
            $kb = trim((string) ($update->kb ?? ''));
            $label = ($kb === '' || stripos((string) $update->title, $kb) !== false) ? (string) $update->title : $update->title.' ('.$kb.')';
            $out[] = [
                'text' => sprintf('%s is rated critical and missing on %d %s. Suggestion: approve it for the pilot ring first.', $label, $devices, $devices === 1 ? 'PC' : 'PCs'),
                'label' => $label,
                'devices' => $devices,
                'update_id' => $update->id,
            ];
        }

        return array_slice($out, 0, $limit);
    }
}
