<?php

namespace App\Domain\EndpointIntelligence;

use App\Models\DeviceHealthScore;
use App\Models\DeviceHealthSnapshot;
use App\Models\DeviceRiskScore;
use App\Models\FeatureSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Deletes endpoint-intelligence history (health snapshots, health and risk scores, feature snapshots) older than the
 * retention period. Every check-in adds a row to each table, so without this the database grows without limit.
 * The newest row of each table is always kept for every PC, so current posture pages keep working for PCs that
 * stopped checking in. Findings, incidents, decisions and audit records are not touched.
 */
class IntelligenceHistoryPruner
{
    /** @var array<class-string<Model>, string> model => time column */
    private const TABLES = [
        DeviceHealthSnapshot::class => 'snapshot_at',
        DeviceHealthScore::class => 'scored_at',
        DeviceRiskScore::class => 'scored_at',
        FeatureSnapshot::class => 'window_end',
    ];

    public function retentionDays(): int
    {
        return max(1, min(3650, (int) config('services.endpoint_intelligence.history_retention_days', 30)));
    }

    /** @return array<string,int> table => rows deleted, plus raw_payloads_trimmed */
    public function prune(?int $days = null): array
    {
        $days = $days !== null ? max(1, min(3650, $days)) : $this->retentionDays();
        $cutoff = Carbon::now()->subDays($days);
        $deleted = [];

        foreach (self::TABLES as $model => $column) {
            $count = 0;
            $deviceIds = $model::query()->withoutGlobalScopes()
                ->where($column, '<', $cutoff)
                ->distinct()
                ->pluck('device_id');

            foreach ($deviceIds as $deviceId) {
                $newestId = $model::query()->withoutGlobalScopes()
                    ->where('device_id', $deviceId)
                    ->orderByDesc($column)
                    ->orderByDesc('created_at')
                    ->value('id');

                $count += $model::query()->withoutGlobalScopes()
                    ->where('device_id', $deviceId)
                    ->where($column, '<', $cutoff)
                    ->when($newestId !== null, fn ($q) => $q->whereKeyNot($newestId))
                    ->delete();
            }

            $deleted[(new $model)->getTable()] = $count;
        }

        $deleted['raw_payloads_trimmed'] = $this->trimRawPayloads();

        return $deleted;
    }

    /**
     * Keeps the raw telemetry only on the newest snapshot of each PC (the build job does the same for every new snapshot);
     * this also covers PCs that stopped checking in and history stored before that rule. @return int snapshots trimmed
     */
    public function trimRawPayloads(): int
    {
        $trimmed = 0;
        $deviceIds = DeviceHealthSnapshot::query()->withoutGlobalScopes()
            ->whereNotNull('raw_payload')
            ->groupBy('device_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('device_id');

        foreach ($deviceIds as $deviceId) {
            $newestAt = DeviceHealthSnapshot::query()->withoutGlobalScopes()->where('device_id', $deviceId)->max('snapshot_at');
            if ($newestAt === null) {
                continue;
            }
            $trimmed += DeviceHealthSnapshot::query()->withoutGlobalScopes()
                ->where('device_id', $deviceId)
                ->where('snapshot_at', '<', $newestAt)
                ->whereNotNull('raw_payload')
                ->update(['raw_payload' => null]);
        }

        return $trimmed;
    }
}
