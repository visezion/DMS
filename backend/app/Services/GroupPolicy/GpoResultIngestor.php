<?php

namespace App\Services\GroupPolicy;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\GroupPolicy\GpoDeviceReport;
use App\Models\GroupPolicy\GpoDeviceReportGpo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores the Group Policy report a PC sent back (gpo_report, or gpo_refresh with a report). Only for the PC the job was for;
 * sizes are capped and identifiers normalised. The latest report replaces the previous one.
 */
class GpoResultIngestor
{
    private const MAX_GPOS = 200;
    private const REASONS = ['security', 'wmi_filter', 'disabled_gpo', 'disabled_link', 'inaccessible', 'empty'];

    public function ingestJobResult(Device $device, DmsJob $job, array $result): void
    {
        if (! GpoJobs::isGpoJobType($job->job_type) || (string) $job->target_id !== (string) $device->id) {
            return;
        }
        if (! isset($result['computer']) && ! array_key_exists('domain_joined', $result)) {
            return; // a failed run without a report
        }
        $computer = is_array($result['computer'] ?? null) ? self::scope($result['computer']) : null;
        $user = is_array($result['user'] ?? null) ? self::scope($result['user']) : null;

        DB::transaction(function () use ($device, $job, $result, $computer, $user) {
            GpoDeviceReport::query()->updateOrCreate(['device_id' => $device->id], [
                'job_id' => $job->id,
                'collected_at' => self::time($result['collected_at'] ?? null) ?? now(),
                'computer' => $computer,
                'user' => $user,
                'user_account' => $user['account'] ?? null,
                'user_skipped_reason' => self::text($result['user_skipped_reason'] ?? null, 32),
                'last_refresh_at' => self::time($computer['last_refresh_at'] ?? null),
                'error_count' => count($computer['errors'] ?? []) + count($user['errors'] ?? []),
                'refresh' => is_array($result['refresh'] ?? null) ? array_intersect_key($result['refresh'], array_flip(['ran', 'exit_code', 'output_excerpt', 'duration_ms', 'timed_out'])) : null,
                'protection' => is_array($result['protection'] ?? null) ? $result['protection'] : null,
            ]);
            GpoDeviceReportGpo::query()->where('device_id', $device->id)->delete();
            foreach (['computer' => $computer, 'user' => $user] as $scope => $report) {
                foreach (['applied' => $report['applied'] ?? [], 'denied' => $report['denied'] ?? []] as $state => $gpos) {
                    foreach ($gpos as $gpo) {
                        GpoDeviceReportGpo::query()->create([
                            'device_id' => $device->id, 'gpo_guid' => $gpo['guid'], 'gpo_name' => $gpo['name'], 'scope' => $scope,
                            'state' => $state, 'reason' => $state === 'denied' ? $gpo['reason'] : null, 'link_som' => $gpo['link_som'],
                        ]);
                    }
                }
            }
        });
    }

    /** One scope (computer or user) of the report, cleaned. */
    private static function scope(array $s): array
    {
        $gpo = fn ($g, bool $denied) => is_array($g) ? [
            'guid' => GpoRules::normalizeGuid(is_string($g['guid'] ?? null) ? $g['guid'] : null),
            'name' => self::text($g['name'] ?? null, 255) ?? '(unnamed)',
            'link_som' => self::text($g['link_som'] ?? null, 500),
            'link_order' => is_numeric($g['link_order'] ?? null) ? (int) $g['link_order'] : null,
            'enforced' => (bool) ($g['enforced'] ?? false),
            'reason' => $denied ? (in_array($g['reason'] ?? null, self::REASONS, true) ? $g['reason'] : 'empty') : null,
        ] : null;

        return [
            'account' => self::text($s['account'] ?? null, 255),
            'som' => self::text($s['som'] ?? null, 500),
            'site' => self::text($s['site'] ?? null, 255),
            'read_time' => self::text($s['read_time'] ?? null, 40),
            'last_refresh_at' => self::text($s['last_refresh_at'] ?? null, 40),
            'slow_link' => (bool) ($s['slow_link'] ?? false),
            'applied' => array_values(array_filter(array_map(fn ($g) => $gpo($g, false), array_slice((array) ($s['applied'] ?? []), 0, self::MAX_GPOS)))),
            'denied' => array_values(array_filter(array_map(fn ($g) => $gpo($g, true), array_slice((array) ($s['denied'] ?? []), 0, self::MAX_GPOS)))),
            'extensions' => array_values(array_filter(array_map(fn ($x) => is_array($x) ? [
                'name' => self::text($x['name'] ?? null, 255), 'status' => ($x['status'] ?? '') === 'error' ? 'error' : 'ok',
                'error_code' => is_numeric($x['error_code'] ?? null) ? (int) $x['error_code'] : null, 'end_time' => self::text($x['end_time'] ?? null, 40),
            ] : null, array_slice((array) ($s['extensions'] ?? []), 0, 100)))),
            'errors' => array_values(array_filter(array_map(fn ($e) => self::text(is_string($e) ? $e : null, 512), array_slice((array) ($s['errors'] ?? []), 0, 50)))),
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $value)), 0, $max);
    }

    /** gpresult writes UTC times, sometimes without a "Z"; a time without an offset is read as UTC. */
    private static function time(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, 'UTC') : null;
        } catch (Throwable) {
            return null;
        }
    }
}
