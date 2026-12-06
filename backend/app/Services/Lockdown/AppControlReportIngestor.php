<?php

namespace App\Services\Lockdown;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Lockdown\AppControlObservation;
use App\Models\Lockdown\AppControlReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores the App Control report an agent sends (docs/strategy/APP_CONTROL_LOCKDOWN.md section 5) and the files it saw.
 *
 * Reports arrive in three places: the `app_control` row of an `apply_policy` result (`rules[].app_control_report`), the
 * result of an `app_control_report` job (the report itself) and the result of the kill switch / remove jobs
 * (`details.app_control_report`). Everything is clamped: a device cannot make the table grow without bound.
 */
class AppControlReportIngestor
{
    public const MAX_TOP = 25;
    public const MAX_ACTIVE_POLICIES = 64;

    /**
     * Looks for a report in a job result and stores it. Returns true when one was stored.
     */
    public function ingestJobResult(Device $device, ?DmsJob $job, mixed $result): bool
    {
        if (! is_array($result)) {
            return false;
        }

        $report = null;
        $message = null;
        $refusal = null;

        if ($job !== null && $job->job_type === 'app_control_report' && isset($result['collected_at'])) {
            $report = $result;
        } elseif (is_array($result['details']['app_control_report'] ?? null)) {
            $report = $result['details']['app_control_report'];
            $message = is_string($result['message'] ?? null) ? $result['message'] : null;
        } elseif (is_array($result['rules'] ?? null)) {
            foreach ($result['rules'] as $row) {
                if (is_array($row) && ($row['type'] ?? null) === 'app_control' && is_array($row['app_control_report'] ?? null)) {
                    $report = $row['app_control_report'];
                    $message = is_string($row['message'] ?? null) ? $row['message'] : null;
                    $refusal = is_string($row['refusal'] ?? null) ? $row['refusal'] : null;
                }
            }
        }

        if ($report === null) {
            return false;
        }

        $this->store($device, $report, $message, $refusal);

        return true;
    }

    /**
     * @param  array<string,mixed>  $report
     */
    public function store(Device $device, array $report, ?string $message = null, ?string $refusal = null): AppControlReport
    {
        $events = is_array($report['events'] ?? null) ? $report['events'] : null;
        $mode = in_array($report['mode'] ?? null, ['none', 'audit', 'enforce'], true) ? $report['mode'] : 'none';

        $clean = [
            'collected_at' => $this->text($report['collected_at'] ?? null, 40),
            'os_build' => $this->text($report['os_build'] ?? null, 20),
            'edition' => $this->text($report['edition'] ?? null, 40),
            'display_version' => $this->text($report['display_version'] ?? null, 20),
            'secure_boot' => is_bool($report['secure_boot'] ?? null) ? $report['secure_boot'] : null,
            'deploy_method' => $this->text($report['deploy_method'] ?? null, 24),
            'compiler_expected' => is_bool($report['compiler_expected'] ?? null) ? $report['compiler_expected'] : null,
            'mode' => $mode,
            'policy_id' => $this->text($report['policy_id'] ?? null, 64),
            'supplemental_policy_id' => $this->text($report['supplemental_policy_id'] ?? null, 64),
            'revision' => $this->int($report['revision'] ?? null),
            'policy_version' => $this->text($report['policy_version'] ?? null, 40),
            'deployed_at_utc' => $this->text($report['deployed_at_utc'] ?? null, 40),
            'audit_started_utc' => $this->text($report['audit_started_utc'] ?? null, 40),
            'audit_hours' => $this->int($report['audit_hours'] ?? null),
            'enforced_since_utc' => $this->text($report['enforced_since_utc'] ?? null, 40),
            'kill_switch_at_utc' => $this->text($report['kill_switch_at_utc'] ?? null, 40),
            'reboot_required' => (bool) ($report['reboot_required'] ?? false),
            'signed' => false,
            'tamper_boundary' => $this->text($report['tamper_boundary'] ?? null, 200),
            'dms_policy_present' => (bool) ($report['dms_policy_present'] ?? false),
            'active_policies' => $this->activePolicies($report['active_policies'] ?? null),
            'events' => $events === null ? null : $this->events($events),
        ];

        $row = AppControlReport::query()->firstOrNew(['device_id' => $device->id]);
        if (! $row->exists) {
            $row->id = (string) Str::uuid();
        }
        $row->tenant_id = $device->tenant_id ?? null;
        $ev = $clean['events'];
        $row->fill([
            'mode' => $mode,
            'policy_id' => $clean['policy_id'],
            'revision' => $clean['revision'],
            'policy_version' => $clean['policy_version'],
            'audit_hours' => $clean['audit_hours'],
            'audit_started_at' => $this->time($clean['audit_started_utc']),
            'enforced_since_at' => $this->time($clean['enforced_since_utc']),
            'kill_switch_at' => $this->time($clean['kill_switch_at_utc']),
            'reboot_required' => $clean['reboot_required'],
            'dms_policy_present' => $clean['dms_policy_present'],
            'events_available' => $ev !== null,
            'would_block_total' => $ev['would_block_total'] ?? 0,
            'blocked_total' => $ev['blocked_total'] ?? 0,
            'distinct_files' => $ev['distinct_files'] ?? 0,
            'dms_would_block' => $ev['dms_component_would_block'] ?? 0,
            'dms_blocked' => $ev['dms_component_blocked'] ?? 0,
            'last_message' => $message !== null ? $this->text($message, 300) : $row->last_message,
            'last_refusal' => $message !== null ? $refusal : $row->last_refusal,
            'report' => $clean,
            'collected_at' => $this->time($clean['collected_at']) ?? now(),
        ]);
        $row->save();

        if ($ev !== null) {
            $this->replaceObservations($device, $ev['top']);
        }

        return $row;
    }

    /**
     * @param  array<string,mixed>  $events
     * @return array<string,mixed>
     */
    private function events(array $events): array
    {
        $top = [];
        foreach (array_slice(is_array($events['top'] ?? null) ? array_values($events['top']) : [], 0, self::MAX_TOP) as $row) {
            if (! is_array($row) || ! is_string($row['file'] ?? null) || $row['file'] === '') {
                continue;
            }
            $sha = is_string($row['sha256_authenticode'] ?? null) && preg_match('/^[0-9a-fA-F]{64}$/', $row['sha256_authenticode']) === 1
                ? strtoupper($row['sha256_authenticode'])
                : null;
            $top[] = [
                'file' => $this->text($row['file'], 260),
                'sha256_authenticode' => $sha,
                'process' => $this->text($row['process'] ?? null, 260),
                'would_block' => $this->int($row['would_block'] ?? 0) ?? 0,
                'blocked' => $this->int($row['blocked'] ?? 0) ?? 0,
                'last_seen_utc' => $this->text($row['last_seen_utc'] ?? null, 40),
                'dms_component' => (bool) ($row['dms_component'] ?? false),
            ];
        }

        $byPolicy = [];
        foreach (array_slice(is_array($events['by_policy'] ?? null) ? $events['by_policy'] : [], 0, 16, true) as $policy => $count) {
            $byPolicy[$this->text((string) $policy, 64) ?? ''] = $this->int($count) ?? 0;
        }

        return [
            'window_hours' => $this->int($events['window_hours'] ?? null) ?? 24,
            'events_scanned' => $this->int($events['events_scanned'] ?? null) ?? 0,
            'truncated' => (bool) ($events['truncated'] ?? false),
            'would_block_total' => $this->int($events['would_block_total'] ?? null) ?? 0,
            'blocked_total' => $this->int($events['blocked_total'] ?? null) ?? 0,
            'distinct_files' => $this->int($events['distinct_files'] ?? null) ?? 0,
            'dms_component_would_block' => $this->int($events['dms_component_would_block'] ?? null) ?? 0,
            'dms_component_blocked' => $this->int($events['dms_component_blocked'] ?? null) ?? 0,
            'by_policy' => $byPolicy,
            'top' => $top,
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function activePolicies(mixed $list): array
    {
        $out = [];
        foreach (array_slice(is_array($list) ? array_values($list) : [], 0, self::MAX_ACTIVE_POLICIES) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[] = [
                'policy_id' => $this->text($row['policy_id'] ?? null, 64),
                'base_policy_id' => $this->text($row['base_policy_id'] ?? null, 64),
                'name' => $this->text($row['name'] ?? null, 120),
                'version' => $this->text($row['version'] ?? null, 40),
                'system_policy' => (bool) ($row['system_policy'] ?? false),
                'signed' => (bool) ($row['signed'] ?? false),
                'enforced' => is_bool($row['enforced'] ?? null) ? $row['enforced'] : null,
                'source' => $this->text($row['source'] ?? null, 12),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $top
     */
    private function replaceObservations(Device $device, array $top): void
    {
        DB::transaction(function () use ($device, $top): void {
            AppControlObservation::query()->where('device_id', $device->id)->delete();
            $seen = [];
            foreach ($top as $row) {
                $key = $row['sha256_authenticode'] !== null ? strtolower($row['sha256_authenticode']) : hash('sha256', strtolower((string) $row['file']));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                AppControlObservation::query()->create([
                    'tenant_id' => $device->tenant_id ?? null,
                    'device_id' => $device->id,
                    'file_key' => $key,
                    'file' => $row['file'],
                    'sha256' => $row['sha256_authenticode'],
                    'process' => $row['process'],
                    'would_block' => $row['would_block'],
                    'blocked' => $row['blocked'],
                    'dms_component' => $row['dms_component'],
                    'last_seen_at' => $this->time($row['last_seen_utc']),
                ]);
            }
        });
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $text = trim(preg_replace('/[\x00-\x1f]/', ' ', (string) $value) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? max(0, min(2147483647, (int) $value)) : null;
    }

    private function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
