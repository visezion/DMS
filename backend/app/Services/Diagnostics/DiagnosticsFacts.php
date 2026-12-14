<?php

declare(strict_types=1);

namespace App\Services\Diagnostics;

use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Lockdown\AppControlReport;
use App\Models\Patch\PatchDeviceScan;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use Throwable;

/** Gathers what the server itself knows about one PC (read only), in the shape DiagnosticsRules expects. */
final class DiagnosticsFacts
{
    /**
     * @param  string|null  $pcNote  why the PC's own part is missing, when it is
     * @return array<string,mixed>
     */
    public function forDevice(Device $device, ?string $pcNote = null): array
    {
        $facts = [
            'now' => now(),
            'last_seen_at' => $device->last_seen_at,
            'agent_version' => $device->agent_version,
            'active_agent_version' => $this->activeAgentVersion(),
            'pc_note' => $pcNote,
            'failed_jobs' => $this->failedJobs($device),
            'disks' => $this->inventoryDisks($device),
            'pending_reboot' => [],
            'protection' => null,
            'app_control' => null,
            'printing_used' => false,
            'printing' => null,
        ];

        $this->guard(function () use (&$facts, $device): void {
            $scan = PatchDeviceScan::query()->where('device_id', $device->id)->first();
            if ($scan?->reboot_required) {
                $facts['pending_reboot'][] = 'patch';
            }
        });
        $this->guard(function () use (&$facts, $device): void {
            $report = AppControlReport::query()->where('device_id', $device->id)->first();
            if ($report !== null) {
                if ($report->reboot_required) {
                    $facts['pending_reboot'][] = 'app_control';
                }
                $facts['app_control'] = ['mode' => (string) $report->mode, 'dms_blocked' => (int) $report->dms_blocked, 'dms_would_block' => (int) $report->dms_would_block];
            }
        });
        $this->guard(function () use (&$facts, $device): void {
            $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
            if ($state !== null) {
                if ($state->restart_required) {
                    $facts['pending_reboot'][] = 'protection';
                }
                $facts['protection'] = ['has_critical_error' => (bool) $state->has_critical_error, 'errors' => array_slice((array) ($state->errors ?? []), 0, 5)];
            }
        });
        $this->guard(function () use (&$facts, $device): void {
            $states = PrintDeviceState::query()->where('device_id', $device->id)->get(['status']);
            $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
            $facts['printing_used'] = $states->isNotEmpty() || $sync !== null;
            $failed = $states->whereIn('status', ['failed', 'refused_wpp'])->count() + (($sync !== null && in_array($sync->status, ['failed', 'refused'], true)) ? 1 : 0);
            if ($failed > 0) {
                $facts['printing'] = ['failed' => $states->whereIn('status', ['failed', 'refused_wpp'])->count(), 'refusal' => $sync !== null && in_array($sync->status, ['failed', 'refused'], true) ? (string) $sync->refusal : ''];
            }
        });

        return $facts;
    }

    private function activeAgentVersion(): ?string
    {
        return $this->guard(fn () => AgentRelease::query()->where('is_active', true)->orderByDesc('created_at')->value('version'));
    }

    /** @return array{total:int,reasons:list<array{reason:string,count:int}>} */
    private function failedJobs(Device $device): array
    {
        return $this->guard(function () use ($device): array {
            $runs = JobRun::query()->where('device_id', $device->id)->where('status', 'failed')
                ->where('updated_at', '>=', now()->subDays(7))->latest('updated_at')->limit(300)->get(['job_id', 'last_error']);
            $types = DmsJob::query()->whereIn('id', $runs->pluck('job_id')->unique()->all())->pluck('job_type', 'id');
            $runs = $runs->reject(fn ($r) => ($types[$r->job_id] ?? '') === DiagnosticsJobs::JOB_TYPE);
            $reasons = $runs->map(fn ($r) => trim((string) preg_replace('/\s+/', ' ', mb_substr((string) $r->last_error, 0, 160))) ?: 'No reason was reported')
                ->countBy()->sortDesc()->take(3);

            return ['total' => $runs->count(), 'reasons' => $reasons->map(fn ($count, $reason) => ['reason' => (string) $reason, 'count' => (int) $count])->values()->all()];
        }) ?? ['total' => 0, 'reasons' => []];
    }

    /** @return list<array{drive:string,total_bytes:int,free_bytes:int}> */
    private function inventoryDisks(Device $device): array
    {
        $inventory = is_array($device->tags['inventory'] ?? null) ? $device->tags['inventory'] : [];
        $out = [];
        foreach ((array) ($inventory['disks'] ?? $inventory['drives'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $out[] = ['drive' => (string) ($d['name'] ?? $d['drive'] ?? ''), 'total_bytes' => (int) ($d['total_bytes'] ?? 0), 'free_bytes' => (int) ($d['free_bytes'] ?? 0)];
        }

        return array_slice($out, 0, 32);
    }

    /** A module that is not installed or a table that is missing must not break the diagnosis. */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
