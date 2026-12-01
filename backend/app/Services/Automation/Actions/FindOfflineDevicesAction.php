<?php

namespace App\Services\Automation\Actions;

use App\Models\Device;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;

/** devices.find_offline: sets the run's devices to those not seen for N hours (optionally within a group). Read-only; capped by limit. */
final class FindOfflineDevicesAction extends BaseAction
{
    public function key(): string { return 'devices.find_offline'; }
    public function label(): string { return 'Find devices that have not checked in'; }
    public function risk(): string { return 'read'; }
    public function describe(): string { return 'Params: hours (1 to 8760), group_id (optional), limit (default 25). Replaces the run\'s device list; nothing found ends the run early.'; }

    public function validate(array $params): array
    {
        $hours = (int) ($params['hours'] ?? 0);

        return $hours < 1 || $hours > 8760 ? ['devices.find_offline: hours must be between 1 and 8760.'] : [];
    }

    public function safeInDryRun(): bool
    {
        return true;
    }

    public function execute(ActionContext $context): ActionResult
    {
        $limit = max(1, min((int) config('automation.max_devices_per_run', 200), (int) $context->param('limit', config('automation.default_max_devices', 25))));
        $cutoff = now()->subHours((int) $context->param('hours', 24));
        $query = Device::query()
            ->whereNotNull('last_seen_at')->where('last_seen_at', '<', $cutoff)
            ->whereNotIn('status', ['retired', 'quarantined', 'decommissioned']);
        if ($context->param('group_id')) {
            $query->whereIn('id', fn ($q) => $q->from('device_group_memberships')->select('device_id')->where('device_group_id', (string) $context->param('group_id')));
        }
        $total = (clone $query)->count();
        $ids = $query->orderBy('last_seen_at')->limit($limit)->pluck('id')->all();
        $hosts = Device::query()->whereIn('id', $ids)->pluck('hostname')->take(20)->all();

        return ActionResult::done(
            ['found' => $total, 'device_ids' => $ids, 'hostnames' => $hosts, 'truncated' => $total > count($ids), 'any' => $ids !== []],
            $total === 0 ? 'No device has been offline that long.' : $total.' device(s) offline'.($total > count($ids) ? ' (showing '.count($ids).')' : '').'.',
            count($ids), 0, null, $ids,
        );
    }
}
