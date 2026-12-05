<?php

namespace App\Http\Controllers\Web\Devices;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\JobRun;
use App\Services\Assets\SoftwareInventorySummaryService;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AssetInventoryController extends Controller
{
    use ReadsControlPlaneSettings;

    public function assetsOverview(): View
    {
        $activeThreshold = now()->subMinutes(5);
        $recentSnapshotThreshold = now()->subDays(7);
        $devices = Device::query()->select(['id', 'last_seen_at', 'tags'])->get();

        $totalDevices = $devices->count();
        $activeDevices = $devices->filter(fn (Device $device) => $device->last_seen_at !== null && $device->last_seen_at->gte($activeThreshold))->count();
        $inactiveDevices = max(0, $totalDevices - $activeDevices);

        $hardwareSnapshots = 0;
        $recentHardwareSnapshots = 0;
        foreach ($devices as $device) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $inventory = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
            if ($inventory !== []) {
                $hardwareSnapshots++;
            }

            $inventoryUpdatedAt = trim((string) ($tags['inventory_updated_at'] ?? ''));
            if ($inventoryUpdatedAt === '') {
                continue;
            }

            try {
                if (\Carbon\Carbon::parse($inventoryUpdatedAt)->gte($recentSnapshotThreshold)) {
                    $recentHardwareSnapshots++;
                }
            } catch (\Throwable) {
                // Ignore malformed inventory timestamps.
            }
        }

        $softwareSummary = app(SoftwareInventorySummaryService::class)->collectSoftwareInventorySummary();
        $softwareRows = $softwareSummary['rows'];
        $topSoftware = $softwareRows->take(8)->values();

        $deploymentLinkedAssets = JobRun::query()
            ->join('jobs', 'jobs.id', '=', 'job_runs.job_id')
            ->whereIn('jobs.job_type', [
                'install_package',
                'install_msi',
                'install_exe',
                'install_custom',
                'install_archive',
                'uninstall_package',
                'uninstall_msi',
                'uninstall_exe',
                'uninstall_archive',
                'update_agent',
                'reconcile_software_inventory',
            ])
            ->distinct('job_runs.device_id')
            ->count('job_runs.device_id');

        return view('admin.assets.overview', [
            'metrics' => [
                'devices_total' => $totalDevices,
                'devices_active' => $activeDevices,
                'devices_inactive' => $inactiveDevices,
                'hardware_snapshots' => $hardwareSnapshots,
                'hardware_snapshots_recent' => $recentHardwareSnapshots,
                'software_titles_total' => $softwareRows->count(),
                'software_installations_total' => (int) $softwareSummary['total_installations'],
                'software_unauthorized_total' => $softwareRows->where('managed', false)->count(),
                'deployment_linked_assets' => (int) $deploymentLinkedAssets,
            ],
            'topSoftware' => $topSoftware,
            'endpointIntelligenceEnabled' => $this->settingBool('endpoint_intelligence.enabled', true),
        ]);
    }

    public function assetsHardwareInventory(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $query = Device::query()->select([
            'id',
            'hostname',
            'os_name',
            'os_version',
            'agent_version',
            'serial_number',
            'status',
            'last_seen_at',
            'tags',
            'updated_at',
        ]);

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $like = '%'.$search.'%';
                $builder->where('hostname', 'like', $like)
                    ->orWhere('id', 'like', $like)
                    ->orWhere('serial_number', 'like', $like)
                    ->orWhere('os_name', 'like', $like)
                    ->orWhere('os_version', 'like', $like);
            });
        }

        $devices = $query->latest('updated_at')->paginate(25)->withQueryString();
        $devices->getCollection()->transform(function (Device $device) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $inventory = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
            $disks = collect(data_get($inventory, 'disks', []))->filter(fn ($disk) => is_array($disk))->values();

            return (object) [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'os_name' => $device->os_name,
                'os_version' => $device->os_version,
                'agent_version' => $device->agent_version,
                'serial_number' => $device->serial_number,
                'status' => $device->status,
                'last_seen_at' => $device->last_seen_at,
                'inventory_updated_at' => trim((string) ($tags['inventory_updated_at'] ?? '')),
                'has_inventory' => $inventory !== [],
                'cpu_model' => trim((string) data_get($inventory, 'cpu.model', '')),
                'cpu_cores' => (int) data_get($inventory, 'cpu.logical_cores', 0),
                'memory_total_bytes' => (int) data_get($inventory, 'memory.total_bytes', 0),
                'disk_count' => $disks->count(),
                'disk_total_bytes' => (int) $disks->sum(fn (array $disk) => (int) ($disk['total_bytes'] ?? 0)),
            ];
        });

        return view('admin.assets.hardware-inventory', [
            'devices' => $devices,
            'searchQuery' => $search,
        ]);
    }

    public function assetsSoftwareInventory(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $summary = app(SoftwareInventorySummaryService::class)->collectSoftwareInventorySummary($search);

        $rows = $summary['rows'];
        $devicesBySoftwareCount = Device::query()
            ->select(['id', 'hostname', 'status', 'last_seen_at', 'tags'])
            ->latest('updated_at')
            ->limit(50)
            ->get()
            ->map(function (Device $device) {
                $tags = is_array($device->tags) ? $device->tags : [];
                $inventory = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
                $software = collect(data_get($inventory, 'installed_software', []))->filter(fn ($row) => is_array($row))->values();

                return (object) [
                    'id' => $device->id,
                    'hostname' => $device->hostname,
                    'status' => $device->status,
                    'last_seen_at' => $device->last_seen_at,
                    'software_count' => $software->count(),
                    'inventory_updated_at' => trim((string) ($tags['inventory_updated_at'] ?? '')),
                ];
            })
            ->sortByDesc('software_count')
            ->take(20)
            ->values();

        return view('admin.assets.software-inventory', [
            'searchQuery' => $search,
            'softwareRows' => $rows->take(250)->values(),
            'unauthorizedRows' => $rows->where('managed', false)->take(120)->values(),
            'devicesBySoftwareCount' => $devicesBySoftwareCount,
            'metrics' => [
                'software_titles_total' => $rows->count(),
                'software_installations_total' => (int) $summary['total_installations'],
                'software_devices_total' => (int) $summary['devices_with_software'],
                'software_unauthorized_total' => $rows->where('managed', false)->count(),
            ],
        ]);
    }

    public function assetsClientManagement(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $activeThreshold = now()->subMinutes(5);

        $baseQuery = Device::query()->select([
            'id',
            'hostname',
            'os_name',
            'os_version',
            'agent_version',
            'serial_number',
            'status',
            'last_seen_at',
            'tags',
            'updated_at',
        ]);

        if ($search !== '') {
            $baseQuery->where(function ($builder) use ($search) {
                $like = '%'.$search.'%';
                $builder->where('hostname', 'like', $like)
                    ->orWhere('id', 'like', $like)
                    ->orWhere('serial_number', 'like', $like)
                    ->orWhere('os_name', 'like', $like)
                    ->orWhere('os_version', 'like', $like);
            });
        }

        $matchedTotal = (clone $baseQuery)->count();
        $activeCount = (clone $baseQuery)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', $activeThreshold)
            ->count();
        $inactiveCount = max(0, $matchedTotal - $activeCount);

        $clients = (clone $baseQuery)->latest('updated_at')->paginate(25)->withQueryString();
        $deviceIds = $clients->getCollection()->pluck('id')->values();

        $deploymentRunsByDevice = JobRun::query()
            ->join('jobs', 'jobs.id', '=', 'job_runs.job_id')
            ->whereIn('job_runs.device_id', $deviceIds)
            ->whereIn('jobs.job_type', [
                'install_package',
                'install_msi',
                'install_exe',
                'install_custom',
                'install_archive',
                'uninstall_package',
                'uninstall_msi',
                'uninstall_exe',
                'uninstall_archive',
                'update_agent',
                'reconcile_software_inventory',
            ])
            ->orderByDesc('job_runs.updated_at')
            ->get([
                'job_runs.device_id',
                'job_runs.status',
                'job_runs.updated_at',
                'jobs.job_type',
            ])
            ->groupBy('device_id')
            ->map(fn ($runs) => $runs->first());

        $clients->getCollection()->transform(function (Device $device) use ($activeThreshold, $deploymentRunsByDevice) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $inventory = is_array($tags['inventory'] ?? null) ? $tags['inventory'] : [];
            $softwareCount = collect(data_get($inventory, 'installed_software', []))
                ->filter(fn ($row) => is_array($row))
                ->count();
            $lastDeployment = $deploymentRunsByDevice->get($device->id);

            return (object) [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'os_name' => $device->os_name,
                'os_version' => $device->os_version,
                'agent_version' => $device->agent_version,
                'serial_number' => $device->serial_number,
                'status' => $device->status,
                'last_seen_at' => $device->last_seen_at,
                'is_active' => $device->last_seen_at !== null && $device->last_seen_at->gte($activeThreshold),
                'inventory_updated_at' => trim((string) ($tags['inventory_updated_at'] ?? '')),
                'software_count' => $softwareCount,
                'last_deployment_type' => (string) ($lastDeployment?->job_type ?? ''),
                'last_deployment_status' => (string) ($lastDeployment?->status ?? ''),
                'last_deployment_at' => $lastDeployment?->updated_at,
            ];
        });

        return view('admin.assets.client-management', [
            'clients' => $clients,
            'searchQuery' => $search,
            'metrics' => [
                'matched_total' => $matchedTotal,
                'active_total' => $activeCount,
                'inactive_total' => $inactiveCount,
            ],
        ]);
    }
}
