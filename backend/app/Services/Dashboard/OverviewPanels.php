<?php

namespace App\Services\Dashboard;

use App\Models\AuditLog;
use App\Models\ComplianceResult;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Power\PowerSchedule;
use App\Models\Relay;
use App\Models\User;
use App\Services\Health\HealthCheckVisibility;
use App\Services\Power\PowerScheduleTimes;
use App\Services\Power\PowerTargets;
use App\Services\Security\HardeningControls;
use App\Support\Admin\AuditEventText;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The panels of the Overview page. Every figure is read from the database or from the service that owns it (hardening score,
 * health check results, power schedules, audit log); nothing is estimated or made up. Aggregates run in SQL and lists are short.
 */
final class OverviewPanels
{
    /** The window of the "new devices" line. */
    public const GROWTH_DAYS = 30;

    /**
     * Devices that were enrolled (created) in the last GROWTH_DAYS days, and that as a share of the fleet as it was before them.
     * The share is null when the fleet had no devices before the window (a share of nothing is not a number).
     *
     * @return array{new:int,percent:?float,days:int}
     */
    public function growth(int $total): array
    {
        $new = Device::query()->where('created_at', '>=', now()->subDays(self::GROWTH_DAYS))->count();
        $before = $total - $new;

        return ['new' => $new, 'percent' => $before > 0 ? round($new / $before * 100, 1) : null, 'days' => self::GROWTH_DAYS];
    }

    /** The score of Security hardening, cached like the one in the top bar (same key), so both always show the same number. */
    public function securityScore(): int
    {
        $context = app(TenantContext::class);
        $ready = $context->tenantId() !== null || $context->isPlatform();
        $scope = (string) ($context->tenantId() ?? ($context->isPlatform() ? 'platform-all' : 'none'));
        $ttl = max(15, min(300, (int) config('dms.layout_metrics_ttl_seconds', 45)));

        return (int) Cache::remember(
            'admin.layout.metrics.'.$scope.'.security-score',
            now()->addSeconds($ttl),
            fn () => $ready ? app(HardeningControls::class)->score() : 100
        );
    }

    /** Job runs that failed (last updated) in the last 7 days. */
    public function failedRuns7d(): int
    {
        return JobRun::query()->where('status', 'failed')->where('updated_at', '>=', now()->subDays(7)->startOfDay())->count();
    }

    /**
     * Where the fleet stands: every device is counted once. Online devices split into compliant and non-compliant (they have a
     * non-compliant policy result). Quarantined devices are their own count. $groupId limits it to the members of one group.
     *
     * @return array{total:int,online:int,online_noncompliant:int,online_compliant:int,offline:int,pending:int,quarantined:int}
     */
    public function deviceHealth(?string $groupId = null): array
    {
        $base = fn () => Device::query()->when($groupId !== null, fn ($q) => $q->whereIn(
            'devices.id',
            DB::table('device_group_memberships')->where('device_group_id', $groupId)->select('device_id')
        ));
        $threshold = now()->subMinutes(Device::onlineWindowMinutes());
        $online = fn () => $base()->whereNotIn('status', ['pending', 'quarantined'])->whereNotNull('last_seen_at')->where('last_seen_at', '>', $threshold);

        $total = $base()->count();
        $pending = $base()->where('status', 'pending')->count();
        $quarantined = $base()->where('status', 'quarantined')->count();
        $onlineCount = $online()->count();
        $noncompliant = $online()->whereIn('devices.id', ComplianceResult::query()->where('status', 'non_compliant')->select('device_id'))->count();

        return [
            'total' => $total,
            'online' => $onlineCount,
            'online_noncompliant' => $noncompliant,
            'online_compliant' => max(0, $onlineCount - $noncompliant),
            'offline' => max(0, $total - $onlineCount - $pending - $quarantined),
            'pending' => $pending,
            'quarantined' => $quarantined,
        ];
    }

    /**
     * Devices by operating system family, from devices.os_name (grouped in SQL). A device that has not reported an OS yet is "Not reported".
     *
     * @return list<array{key:string,label:string,icon:string,count:int,percent:float}>
     */
    public function osDistribution(): array
    {
        $name = "lower(coalesce(os_name, ''))";
        $rows = Device::query()
            ->selectRaw("case when {$name} = '' then 'unknown'"
                ." when {$name} like '%windows%' then 'windows'"
                ." when {$name} like '%macos%' or {$name} like '%mac os%' or {$name} like '%darwin%' or {$name} like '%os x%' then 'macos'"
                ." when {$name} like '%linux%' or {$name} like '%ubuntu%' or {$name} like '%debian%' or {$name} like '%fedora%' or {$name} like '%centos%' or {$name} like '%red hat%' or {$name} like '%suse%' then 'linux'"
                ." else 'other' end as family, count(*) as total")
            ->groupBy('family')
            ->pluck('total', 'family');
        $meta = [
            'windows' => ['Windows', 'monitor'],
            'macos' => ['macOS', 'laptop'],
            'linux' => ['Linux', 'server'],
            'other' => ['Other', 'cpu'],
            'unknown' => ['Not reported', 'circle-help'],
        ];
        $sum = (int) $rows->sum();
        $out = [];
        foreach ($meta as $key => [$label, $icon]) {
            $count = (int) ($rows[$key] ?? 0);
            if ($count > 0) {
                $out[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'count' => $count, 'percent' => round($count / max(1, $sum) * 100, 1)];
            }
        }
        usort($out, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $out;
    }

    /** Groups for the scope select of the health card (name and id only). */
    public function groupOptions(): array
    {
        return \App\Models\DeviceGroup::query()->orderBy('name')->limit(100)->get(['id', 'name'])->map(fn ($g) => ['id' => (string) $g->id, 'name' => (string) $g->name])->all();
    }

    /**
     * The newest audit events as short sentences: what happened (when the event has a readable sentence), who did it, when.
     * Events in a row with the same action and actor (a scheduled job that runs every few minutes) are one row with a count.
     *
     * @return list<array{label:?string,action:string,icon:string,actor:?string,at:\Illuminate\Support\Carbon|null,count:int}>
     */
    public function recentActivity(int $limit = 6): array
    {
        $logs = AuditLog::query()->whereNotIn('action', AuditEventText::AGENT_NOISE)->latest('id')->limit($limit * 10)->get(['id', 'action', 'actor_user_id', 'actor_device_id', 'created_at']);
        $users = User::query()->whereIn('id', $logs->pluck('actor_user_id')->filter()->unique())->pluck('name', 'id');
        $devices = Device::query()->whereIn('id', $logs->pluck('actor_device_id')->filter()->unique())->pluck('hostname', 'id');

        $rows = [];
        $lastKey = null;
        foreach ($logs as $log) {
            $key = $log->action.'|'.$log->actor_user_id.'|'.$log->actor_device_id;
            if ($key === $lastKey) {
                $rows[count($rows) - 1]['count']++;

                continue;
            }
            if (count($rows) === $limit) {
                break;
            }
            $lastKey = $key;
            [$label, $icon] = AuditEventText::describe((string) $log->action);
            $rows[] = [
                'label' => $label,
                'action' => (string) $log->action,
                'icon' => $icon,
                'actor' => $log->actor_user_id ? ($users[$log->actor_user_id] ?? null) : ($log->actor_device_id ? ($devices[$log->actor_device_id] ?? null) : null),
                'at' => $log->created_at,
                'count' => 1,
            ];
        }

        return $rows;
    }

    /**
     * The newest job runs with what they did (job type and package) and on which PC, instead of raw ids.
     *
     * @return list<array{id:string,job_id:?string,title:string,detail:?string,device:?string,status:string,at:\Illuminate\Support\Carbon|null}>
     */
    public function latestRuns(int $limit = 8): array
    {
        $runs = JobRun::query()->latest('updated_at')->limit($limit)->get(['id', 'job_id', 'device_id', 'status', 'updated_at']);
        $jobs = DmsJob::query()->whereIn('id', $runs->pluck('job_id')->filter()->unique())->get(['id', 'job_type', 'payload'])->keyBy('id');
        $devices = Device::query()->whereIn('id', $runs->pluck('device_id')->filter()->unique())->pluck('hostname', 'id');

        $versionIds = $jobs->map(fn ($j) => is_array($j->payload) ? ($j->payload['package_version_id'] ?? null) : null)->filter(fn ($v) => is_string($v) && $v !== '')->unique();
        $versionPackage = $versionIds->isEmpty() ? collect() : PackageVersion::query()->whereIn('id', $versionIds)->pluck('package_id', 'id');
        $packageNames = $versionPackage->isEmpty() ? collect() : PackageModel::query()->whereIn('id', $versionPackage->unique())->pluck('name', 'id');

        return $runs->map(function ($run) use ($jobs, $devices, $versionPackage, $packageNames) {
            $job = $jobs[$run->job_id] ?? null;
            $payload = $job && is_array($job->payload) ? $job->payload : [];
            $detail = null;
            foreach (['package_name', 'display_name'] as $key) {
                if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
                    $detail = trim($payload[$key]);
                    break;
                }
            }
            if ($detail === null && is_string($payload['package_version_id'] ?? null)) {
                $detail = $packageNames[$versionPackage[$payload['package_version_id']] ?? ''] ?? null;
            }
            if ($detail === null && is_string($payload['winget_id'] ?? null) && trim($payload['winget_id']) !== '') {
                $detail = trim($payload['winget_id']);
            }

            return [
                'id' => (string) $run->id,
                'job_id' => $run->job_id ? (string) $run->job_id : null,
                'title' => $job ? \App\Support\Admin\JobTypeLabel::label((string) $job->job_type) : 'Job run',
                'detail' => $detail,
                'device' => $devices[$run->device_id] ?? null,
                'status' => (string) $run->status,
                'at' => $run->updated_at,
            ];
        })->all();
    }

    /**
     * The checks of the last finished health check (the ones this person may see) plus the branch relays, each as ok / warn / fail / skip.
     * Null when this person may not look after settings. 'rows' is empty when no check has run yet.
     *
     * @param  array{results:array<int,array<string,mixed>>,at:mixed}|null  $last
     * @return array{rows:list<array{label:string,status:string,detail:?string}>,at:mixed}
     */
    public function systemHealth(?array $last, ?User $user): array
    {
        $rows = [];
        foreach ((array) ($last['results'] ?? []) as $r) {
            $rows[] = ['label' => (string) ($r['label'] ?? ''), 'status' => (string) ($r['status'] ?? 'skip'), 'detail' => isset($r['detail']) ? (string) $r['detail'] : null];
        }
        if ($rows !== [] || $last !== null) {
            $relays = Relay::query()->where('status', Relay::STATUS_ACTIVE)->get(['id', 'status', 'public_key_base64', 'last_seen_at']);
            if ($relays->isNotEmpty()) {
                $online = $relays->filter(fn (Relay $r) => $r->isOnline())->count();
                $rows[] = [
                    'label' => 'Branch relays',
                    'status' => $online === $relays->count() ? 'pass' : ($online === 0 ? 'fail' : 'warn'),
                    'detail' => $online.' of '.$relays->count().' relay(s) answered recently.',
                ];
            }
        }

        $rank = ['fail' => 0, 'warn' => 1, 'pass' => 2];
        $order = array_keys($rows);
        array_multisort(array_map(fn (array $r) => $rank[$r['status']] ?? 3, $rows), $order, $rows);

        return ['rows' => array_values($rows), 'at' => $last['at'] ?? null];
    }

    /**
     * Power schedules: how many are on, how many PCs they cover, the next wake or shutdown, and a few schedules to list.
     *
     * @return array{total:int,active:int,pcs:int,next:?array<string,mixed>,list:list<array<string,mixed>>}
     */
    public function power(): array
    {
        $schedules = PowerSchedule::query()->orderBy('name')->limit(200)->get();
        $targets = app(PowerTargets::class);
        $now = CarbonImmutable::now();
        $covered = [];
        $soonest = null;
        foreach ($schedules->where('enabled', true) as $s) {
            foreach ($targets->deviceIds($s) as $id) {
                $covered[$id] = true;
            }
            foreach (PowerScheduleTimes::ACTIONS as $action) {
                $at = PowerScheduleTimes::next($s, $action, $now);
                if ($at !== null && ($soonest === null || $at->lt($soonest['at']))) {
                    $soonest = ['action' => $action, 'at' => $at, 'schedule' => $s];
                }
            }
        }
        if ($soonest !== null) {
            $zone = PowerScheduleTimes::zone($soonest['schedule']);
            $local = $soonest['at']->setTimezone($zone);
            $soonest = ['action' => $soonest['action'], 'day' => (int) $local->dayOfWeekIso, 'time' => $local->format('H:i'), 'name' => (string) $soonest['schedule']->name];
        }
        $list = $schedules->sortBy(fn ($s) => [$s->enabled ? 0 : 1, $s->name])->take(5)->map(fn (PowerSchedule $s) => [
            'id' => (string) $s->id, 'name' => (string) $s->name, 'enabled' => (bool) $s->enabled, 'days' => $s->dayList(),
            'wake' => $s->wake_at ? substr((string) $s->wake_at, 0, 5) : null, 'shutdown' => $s->shutdown_at ? substr((string) $s->shutdown_at, 0, 5) : null,
        ])->values()->all();

        return ['total' => $schedules->count(), 'active' => $schedules->where('enabled', true)->count(), 'pcs' => count($covered), 'next' => $soonest, 'list' => $list];
    }
}
