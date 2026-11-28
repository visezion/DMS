<?php

namespace App\Services\Protection\Queries;

use App\Models\DeviceProtectionState;
use App\Models\ProtectionEngineRelease;
use App\Services\Protection\EngineReleaseService;
use App\Services\Protection\ProtectionPresenter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Data behind the Engine and Driver Releases page: the registered engine releases and how many devices run each
 * version. (The kernel driver itself is not shipped yet: releases are engine packages only.)
 *
 * Release filters: status (draft|active|retired), channel (stable|beta|canary), platform.
 *
 * Registering, activating, retiring, deleting and deploying go through EngineReleaseService and
 * ProtectionCommandService (action `engine_install`).
 */
class ProtectionReleaseQuery
{
    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function releases(array $filters = [], int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $query = ProtectionEngineRelease::query();
        foreach (['status', 'channel', 'platform'] as $filter) {
            if (! empty($filters[$filter])) {
                $query->where($filter, (string) $filters[$filter]);
            }
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(max(1, min(200, $perPage)), ['*'], 'page', $page);
        $installed = $this->installedByVersion();

        $paginator->setCollection($paginator->getCollection()->map(
            fn (ProtectionEngineRelease $r) => ProtectionPresenter::release($r) + ['installed_devices' => $installed[$r->version] ?? 0]
        ));

        return $paginator;
    }

    /**
     * The active release per channel and platform (what "update to latest" would install).
     *
     * @return list<array<string,mixed>>
     */
    public function active(): array
    {
        $installed = $this->installedByVersion();

        return ProtectionEngineRelease::query()
            ->where('status', ProtectionEngineRelease::STATUS_ACTIVE)
            ->orderBy('channel')
            ->orderBy('platform')
            ->get()
            ->map(fn (ProtectionEngineRelease $r) => ProtectionPresenter::release($r) + ['installed_devices' => $installed[$r->version] ?? 0])
            ->all();
    }

    /**
     * Device count per reported engine version.
     *
     * @return array<string,int>
     */
    private function installedByVersion(): array
    {
        return DeviceProtectionState::query()
            ->where('engine_installed', true)
            ->whereNotNull('engine_version')
            ->selectRaw('engine_version, count(*) as total')
            ->groupBy('engine_version')
            ->pluck('total', 'engine_version')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * @return list<string>
     */
    public static function channels(): array
    {
        return EngineReleaseService::CHANNELS;
    }

    /**
     * @return list<string>
     */
    public static function platforms(): array
    {
        return EngineReleaseService::PLATFORMS;
    }
}
