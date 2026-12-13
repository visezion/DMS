<?php

namespace App\Services\Printing;

use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\AuditLogger;
use App\Services\Packages\PackagePayloadBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts the PaperCut client package on groups: an ordinary group package assignment (one group job, a run per member; PCs that join
 * the group later get a run too, see DeviceGroupMembership), so the Software and group pages show it like any other package.
 */
final class PaperCutClientDeployment
{
    public const INSTALL_TYPES = ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'];

    public function __construct(private readonly PackagePayloadBuilder $payloads, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  list<string>  $groupIds
     * @return array{groups:int,runs:int,skipped:int}
     *
     * @throws \App\Services\Packages\PackagePayloadException
     */
    public function deploy(PackageVersion $version, array $groupIds, string $publicBaseUrl, ?int $by): array
    {
        $built = $this->payloads->buildInstall($version, $publicBaseUrl, 24, 'group');
        $assigned = array_fill_keys($this->groupIdsFor([$version->id]), true);
        $stats = ['groups' => 0, 'runs' => 0, 'skipped' => 0];

        foreach (DeviceGroup::query()->whereIn('id', $groupIds)->get() as $group) {
            if (isset($assigned[$group->id])) {
                $stats['skipped']++;

                continue;
            }
            DB::transaction(function () use ($built, $group, $by, $version, &$stats): void {
                $job = DmsJob::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_type' => $built['job_type'],
                    'status' => 'queued',
                    'priority' => 100,
                    'payload' => $built['payload'],
                    'target_type' => 'group',
                    'target_id' => $group->id,
                    'created_by' => $by,
                ]);
                $runs = 0;
                foreach (DB::table('device_group_memberships')->where('device_group_id', $group->id)->pluck('device_id') as $deviceId) {
                    JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending', 'next_retry_at' => null]);
                    $runs++;
                }
                $this->audit->log('printing.papercut_client.deploy', 'job', $job->id, null, [
                    'group_id' => $group->id, 'package_version_id' => $version->id, 'created_runs' => $runs,
                ], $by);
                $stats['groups']++;
                $stats['runs'] += $runs;
            });
        }

        return $stats;
    }

    /**
     * The groups that have one of these package versions assigned.
     *
     * @param  list<string>  $versionIds
     * @return list<string>
     */
    public function groupIdsFor(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }
        $wanted = array_fill_keys($versionIds, true);

        return DmsJob::query()->where('target_type', 'group')->whereIn('job_type', self::INSTALL_TYPES)->get(['target_id', 'payload'])
            ->filter(fn (DmsJob $j) => isset($wanted[(string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '')]))
            ->pluck('target_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** @return list<string> every version of the PaperCut client packages made on the PaperCut client page */
    public function clientVersionIds(): array
    {
        $packages = PackageModel::query()->whereIn('slug', array_map(fn ($p) => 'papercut-'.strtolower($p).'-client', PaperCutClientBundle::PRODUCTS))->pluck('id');

        return PackageVersion::query()->whereIn('package_id', $packages)->get()
            ->filter(fn (PackageVersion $v) => PaperCutClientBundle::isClientVersion($v))
            ->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * Where the version is assigned and how its install runs went, per group (newest run per PC).
     *
     * @return list<array{group:DeviceGroup,installed:int,failed:int,waiting:int,failures:list<string>}>
     */
    public function status(PackageVersion $version): array
    {
        $forVersion = fn (DmsJob $j) => (string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '') === $version->id;
        $jobs = DmsJob::query()->where('target_type', 'group')->whereIn('job_type', self::INSTALL_TYPES)->get(['id', 'target_id', 'payload'])->filter($forVersion);
        if ($jobs->isEmpty()) {
            return [];
        }
        // "Re-run" on a PC makes a new job aimed at that PC: its run counts for the PC too (the newest run wins), otherwise a
        // failed first try stays "failed" after the re-run installed the client (seen on the TESTPC lab).
        $rerunJobIds = DmsJob::query()->where('target_type', 'device')->whereIn('job_type', self::INSTALL_TYPES)->get(['id', 'payload'])
            ->filter($forVersion)->pluck('id')->all();
        $groups = DeviceGroup::query()->whereIn('id', $jobs->pluck('target_id')->all())->get()->keyBy('id');
        $out = [];
        foreach ($jobs as $job) {
            $group = $groups->get($job->target_id);
            if ($group === null) {
                continue;
            }
            $row = ['group' => $group, 'installed' => 0, 'failed' => 0, 'waiting' => 0, 'failures' => []];
            $runs = JobRun::query()->where('job_id', $job->id)->get(['device_id', 'status', 'result_payload', 'updated_at']);
            if ($rerunJobIds !== [] && $runs->isNotEmpty()) {
                $runs = $runs->concat(JobRun::query()->whereIn('job_id', $rerunJobIds)->whereIn('device_id', $runs->pluck('device_id')->unique()->all())
                    ->get(['device_id', 'status', 'result_payload', 'updated_at']));
            }
            $runs = $runs->sortByDesc(fn (JobRun $r) => (string) $r->updated_at)->unique('device_id');
            foreach ($runs as $run) {
                $status = strtolower((string) $run->status);
                if ($status === 'success') {
                    $row['installed']++;
                } elseif (in_array($status, ['failed', 'timeout', 'cancelled', 'expired'], true)) {
                    $row['failed']++;
                    $message = self::failureText(is_array($run->result_payload) ? $run->result_payload : []);
                    if ($message !== '' && count($row['failures']) < 3 && ! in_array($message, $row['failures'], true)) {
                        $row['failures'][] = $message;
                    }
                } else {
                    $row['waiting']++;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /** A short reason from an install_archive result (the post-install output first: it says "older client installed"). */
    public static function failureText(array $result): string
    {
        foreach (['post_install_stdout', 'error'] as $key) {
            $text = trim(preg_replace('/\s+/', ' ', str_replace("\0", '', (string) ($result[$key] ?? ''))) ?? '');
            if ($text !== '') {
                return mb_substr($text, 0, 200);
            }
        }

        return '';
    }
}
