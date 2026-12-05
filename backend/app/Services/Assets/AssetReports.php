<?php

namespace App\Services\Assets;

use App\Models\Assets\Asset;

/** Asset counts by status, kind, age and warranty state, computed from the register. */
class AssetReports
{
    /** @return array<string,mixed> */
    public function summary(): array
    {
        $assets = Asset::query()->get(['id', 'kind', 'status', 'purchase_date', 'warranty_end', 'device_id']);
        $today = now()->startOfDay();
        $age = [];
        $warranty = ['valid' => 0, 'expired' => 0, 'unknown' => 0];
        $live = $assets->whereNotIn('status', ['retired', 'disposed']);
        foreach ($live as $a) {
            if ($a->purchase_date === null) {
                $age['unknown'] = ($age['unknown'] ?? 0) + 1;
            } else {
                $years = (int) floor($a->purchase_date->copy()->startOfDay()->diffInDays($today) / 365.25);
                $label = $years.'-'.($years + 1).' years';
                $age[$label] = ($age[$label] ?? 0) + 1;
            }
            if ($a->warranty_end === null) {
                $warranty['unknown']++;
            } elseif ($a->warranty_end->copy()->startOfDay()->lt($today)) {
                $warranty['expired']++;
            } else {
                $warranty['valid']++;
            }
        }
        ksort($age, SORT_NATURAL);

        return [
            'total' => $assets->count(),
            'managed' => $assets->whereNotNull('device_id')->count(),
            'unmanaged' => $assets->whereNull('device_id')->count(),
            'by_status' => $assets->countBy('status')->all(),
            'by_kind' => $assets->countBy('kind')->all(),
            'age' => $age,
            'warranty' => $warranty,
        ];
    }
}
