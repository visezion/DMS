<?php

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\PrinterAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Level-triggered printing reconcile for the current organization. Several code paths change group membership without going through
 * a hook, so the tick looks at the state itself: PCs marked dirty first, then the PCs that have a sync row, oldest check first, and
 * PCs that are targets of an assignment but have no row yet. For each PC PrintSyncService::queueFor decides (refusal, same hash,
 * back-off, supersede). A refused PC is looked at again every run, so it is picked up as soon as its agent version, the module
 * switch or the decommission changes. Bounded per run.
 */
class PrintReconciler
{
    public const PER_RUN = 200;

    public function __construct(private readonly PrintingSettings $settings, private readonly PrintSyncService $sync)
    {
    }

    /** @return array{checked:int,queued:int,refused:int,discovered:int} */
    public function run(int $limit = self::PER_RUN): array
    {
        $stats = ['checked' => 0, 'queued' => 0, 'refused' => 0, 'discovered' => 0];
        if (! $this->settings->enabled()) {
            return $stats;
        }
        $stats['discovered'] = $this->discover();

        $rows = PrintDeviceSync::query()->orderByDesc('dirty')->orderBy('updated_at')->limit($limit)->get();
        $devices = Device::query()->whereIn('id', $rows->pluck('device_id')->all())->get()->keyBy('id');
        foreach ($rows as $row) {
            $device = $devices->get($row->device_id);
            if ($device === null) {
                continue;
            }
            $stats['checked']++;
            if ($this->sync->queueFor($device) !== null) {
                $stats['queued']++;
            }
            if ($row->fresh()?->status === 'refused') {
                $stats['refused']++;
            }
        }

        return $stats;
    }

    /**
     * Creates dirty rows for the PCs an assignment reaches that have none yet (so assignments made before the module was on are found),
     * and, when DMS manages the PaperCut client settings, for the PCs of the groups that got the PaperCut client package: with PaperCut
     * Print Deploy those PCs have no printer assignment at all and would never get the settings otherwise.
     */
    public function discover(): int
    {
        $targets = PrinterAssignment::query()->get(['target_type', 'target_id'])->concat(PrintSyncService::profileTargets());
        $papercutGroups = [];
        if (app(PrintDesiredState::class)->managesPaperCutClient()) {
            $deployment = app(PaperCutClientDeployment::class);
            $papercutGroups = $deployment->groupIdsFor(array_values(array_unique(array_filter(array_merge(
                $deployment->clientVersionIds(), [(string) $this->settings->papercutPackageVersionId()]
            )))));
        }
        if ($targets->isEmpty() && $papercutGroups === []) {
            return 0;
        }
        $ids = $targets->where('target_type', 'device')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        $groups = array_values(array_unique(array_merge(
            $targets->where('target_type', 'group')->pluck('target_id')->map(fn ($id) => (string) $id)->all(), $papercutGroups
        )));
        if ($groups !== []) {
            $tenant = \App\Support\Tenancy::currentId();
            $ids = array_merge($ids, DB::table('device_group_memberships')
                ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
                ->whereIn('device_group_memberships.device_group_id', $groups)
                ->when($tenant !== null, fn ($q) => $q->where('device_groups.tenant_id', $tenant))
                ->pluck('device_group_memberships.device_id')->map(fn ($id) => (string) $id)->all());
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return 0;
        }
        $have = PrintDeviceSync::query()->whereIn('device_id', $ids)->pluck('device_id')->map(fn ($id) => (string) $id)->all();
        $missing = array_slice(array_values(array_diff($ids, $have)), 0, self::PER_RUN);
        $created = 0;
        foreach (Device::query()->whereIn('id', $missing)->get(['id', 'tenant_id']) as $device) {
            PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'dirty' => true, 'status' => 'idle']);
            $created++;
        }

        return $created;
    }
}
