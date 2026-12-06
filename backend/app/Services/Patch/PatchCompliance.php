<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\Patch\PatchDeviceScan;
use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchUpdate;

/** Compliance numbers for the Updates overview and the device card. A device that was never scanned is "not scanned", never "compliant". */
class PatchCompliance
{
    public const STALE_AFTER_DAYS = 7;

    /** @return array<string,mixed> */
    public function overview(): array
    {
        $deviceTotal = Device::query()->count();
        $scans = PatchDeviceScan::query()->get();
        $scanned = $scans->count();
        $stale = $scans->filter(fn ($s) => $s->scanned_at === null || $s->scanned_at->lt(now()->subDays(self::STALE_AFTER_DAYS)))->count();

        return [
            'devices_total' => $deviceTotal,
            'devices_scanned' => $scanned,
            'devices_not_scanned' => max(0, $deviceTotal - $scanned),
            'devices_stale' => $stale,
            'missing_by_severity' => [
                'critical' => (int) $scans->sum('missing_critical'),
                'important' => (int) $scans->sum('missing_important'),
                'moderate' => (int) $scans->sum('missing_moderate'),
                'low' => (int) $scans->sum('missing_low'),
                'unrated' => (int) $scans->sum('missing_unrated'),
            ],
            'devices_missing_critical' => $scans->where('missing_critical', '>', 0)->count(),
            'devices_up_to_date' => $scans->where('missing_total', 0)->count(),
            'devices_reboot_required' => $scans->where('reboot_required', true)->count(),
            'pending_approval' => PatchUpdate::query()->where('status', 'pending')
                ->whereIn('id', PatchDeviceUpdate::query()->where('state', 'missing')->select('patch_update_id'))->count(),
            'last_scan_at' => $scans->max('scanned_at'),
        ];
    }

    /** @return list<array<string,mixed>> devices missing critical updates, worst first */
    public function devicesMissingCritical(int $limit = 20): array
    {
        $scans = PatchDeviceScan::query()->where('missing_critical', '>', 0)->orderByDesc('missing_critical')->limit($limit)->get();
        $devices = Device::query()->whereIn('id', $scans->pluck('device_id'))->get()->keyBy('id');

        return $scans->map(fn ($s) => [
            'device_id' => $s->device_id,
            'hostname' => $devices->get($s->device_id)?->hostname ?? 'Unknown device',
            'missing_critical' => $s->missing_critical,
            'missing_total' => $s->missing_total,
            'scanned_at' => $s->scanned_at,
            'frozen_session' => $s->frozen_session,
        ])->all();
    }

    /** @return array<string,mixed> */
    public function device(Device $device): array
    {
        $scan = PatchDeviceScan::query()->where('device_id', $device->id)->first();
        $missing = PatchDeviceUpdate::query()->where('device_id', $device->id)->whereIn('state', ['missing', 'failed'])->get();
        $updates = PatchUpdate::query()->whereIn('id', $missing->pluck('patch_update_id'))->get()->keyBy('id');
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();

        return [
            'scan' => $scan,
            'protected' => PatchEligibility::isProtected($state),
            'missing' => $missing->map(fn ($m) => ['row' => $m, 'update' => $updates->get($m->patch_update_id)])->filter(fn ($x) => $x['update'] !== null)->values(),
            'status' => $scan === null ? 'not_scanned'
                : ($scan->missing_critical > 0 ? 'missing_critical' : ($scan->missing_total > 0 ? 'missing_updates' : 'up_to_date')),
        ];
    }
}
