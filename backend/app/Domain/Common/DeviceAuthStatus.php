<?php

namespace App\Domain\Common;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the "unsigned devices" warning (dashboard + dms:device-auth status).
 */
class DeviceAuthStatus
{
    public function __construct(private readonly DeviceRequestAuthService $auth)
    {
    }

    /**
     * @return array{mode:string,legacy_allowed:bool,compat_until:?string,unsigned_count:int,unsigned:array<int,array{id:string,hostname:?string,last_seen_at:?string}>}
     */
    public function summary(int $listLimit = 25): array
    {
        $mode = $this->auth->resolveMode();

        $query = Device::query()
            ->withoutGlobalScopes()
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('device_identities')
                    ->whereColumn('device_identities.device_id', 'devices.id')
                    ->where('device_identities.identity_type', 'request_signing_ed25519');
            });

        $count = (clone $query)->count();
        $list = $query->orderByDesc('last_seen_at')->limit($listLimit)->get(['id', 'hostname', 'last_seen_at'])
            ->map(fn (Device $device): array => [
                'id' => (string) $device->id,
                'hostname' => $device->hostname,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ])->all();

        return [
            'mode' => $mode['mode'],
            'legacy_allowed' => $mode['legacy_allowed'],
            'compat_until' => $mode['compat_until']?->toIso8601String(),
            'unsigned_count' => $count,
            'unsigned' => $list,
        ];
    }
}
