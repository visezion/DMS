<?php

namespace App\Services\Protection\Queries;

use App\Models\DeviceProtectionState;
use App\Models\ProtectionRecoveryOperation;
use App\Services\Protection\ProtectionPresenter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Recovery Management page data: issued recovery operations (audit view) and key coverage.
 *
 * Operation filters: device_id, purpose, status, requested_by.
 */
class ProtectionRecoveryQuery
{
    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function operations(array $filters = [], int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $query = ProtectionRecoveryOperation::query();
        foreach (['device_id', 'purpose', 'status'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, (string) $filters[$column]);
            }
        }
        if (! empty($filters['requested_by'])) {
            $query->where('requested_by', (int) $filters['requested_by']);
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(max(1, min(200, $perPage)), ['*'], 'page', $page);
        $paginator->setCollection($paginator->getCollection()->map(fn (ProtectionRecoveryOperation $o) => ProtectionPresenter::recoveryOperation($o)));

        return $paginator;
    }

    /**
     * Devices with / without a stored recovery key (recovery codes can only be produced for the former).
     *
     * @return array<string,int>
     */
    public function keyCoverage(): array
    {
        $withKey = DeviceProtectionState::query()->whereNotNull('recovery_key_id')->count();
        $enginesInstalled = DeviceProtectionState::query()->where('engine_installed', true)->count();
        $installedWithKey = DeviceProtectionState::query()->where('engine_installed', true)->whereNotNull('recovery_key_id')->count();

        return [
            'devices_with_recovery_key' => $withKey,
            'engines_installed' => $enginesInstalled,
            'engines_installed_without_key' => max(0, $enginesInstalled - $installedWithKey),
            'pending_approvals' => ProtectionRecoveryOperation::query()->where('status', ProtectionRecoveryOperation::STATUS_PENDING_APPROVAL)->count(),
            'issued_last_24h' => ProtectionRecoveryOperation::query()->where('status', ProtectionRecoveryOperation::STATUS_ISSUED)->where('issued_at', '>=', now()->subDay())->count(),
        ];
    }
}
