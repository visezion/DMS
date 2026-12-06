<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Patch\PatchDeviceScan;
use App\Models\Patch\PatchDeviceUpdate;
use App\Models\Patch\PatchUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores what the agent reports: patch_scan results fill the update catalogue and the per-device list of missing
 * updates; patch_install results record what was installed or failed. Called from the job-result endpoint; never throws
 * into the caller's request path (the caller wraps it).
 */
class PatchResultIngestor
{
    /** @param array<string,mixed> $result */
    public function ingestJobResult(Device $device, DmsJob $job, array $result): void
    {
        match ($job->job_type) {
            PatchRules::JOB_SCAN => $this->ingestScan($device, $result),
            PatchRules::JOB_INSTALL => $this->ingestInstall($device, $result),
            default => null,
        };
    }

    /** @param array<string,mixed> $result */
    public function ingestScan(Device $device, array $result): void
    {
        $pending = is_array($result['pending'] ?? null) ? $result['pending'] : [];
        $now = now();

        DB::transaction(function () use ($device, $result, $pending, $now): void {
            $seenIds = [];
            $counts = ['critical' => 0, 'important' => 0, 'moderate' => 0, 'low' => 0, 'unrated' => 0];

            foreach ($pending as $item) {
                if (! is_array($item) || ! is_string($item['update_id'] ?? null) || $item['update_id'] === '') {
                    continue;
                }
                $update = $this->upsertUpdate($device, $item, $now);
                $seenIds[] = $update->id;
                $severity = PatchRules::effectiveSeverity($update->severity, $update->classification);
                $counts[$severity ?? 'unrated']++;

                $row = PatchDeviceUpdate::query()->where('device_id', $device->id)->where('patch_update_id', $update->id)->first();
                if ($row) {
                    $row->forceFill(['state' => $row->state === 'failed' ? 'failed' : 'missing', 'last_seen_at' => $now, 'installed_at' => null])->save();
                } else {
                    PatchDeviceUpdate::query()->create([
                        'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id,
                        'patch_update_id' => $update->id, 'state' => 'missing', 'first_seen_at' => $now, 'last_seen_at' => $now,
                    ]);
                }
            }

            // Whatever was missing or failed before and is no longer offered has been installed (or superseded).
            PatchDeviceUpdate::query()->where('device_id', $device->id)->whereIn('state', ['missing', 'failed'])
                ->when($seenIds !== [], fn ($q) => $q->whereNotIn('patch_update_id', $seenIds))
                ->update(['state' => 'installed', 'installed_at' => $now, 'updated_at' => $now]);

            $history = is_array($result['history'] ?? null) ? array_slice($result['history'], 0, 20) : [];
            $scan = $this->scanRow($device);
            $scan->forceFill([
                'scanned_at' => $now,
                'reboot_required' => (bool) ($result['reboot_required'] ?? false),
                'frozen_session' => (bool) ($result['frozen_session'] ?? false),
                'protection_state' => isset($result['protection_state']) ? mb_substr((string) $result['protection_state'], 0, 24) : null,
                'missing_total' => count($seenIds),
                'missing_critical' => $counts['critical'],
                'missing_important' => $counts['important'],
                'missing_moderate' => $counts['moderate'],
                'missing_low' => $counts['low'],
                'missing_unrated' => $counts['unrated'],
                'history' => $history,
            ])->save();
        });
    }

    /** @param array<string,mixed> $result */
    public function ingestInstall(Device $device, array $result): void
    {
        $now = now();
        $installed = is_array($result['installed'] ?? null) ? $result['installed'] : [];
        $failed = is_array($result['failed'] ?? null) ? $result['failed'] : [];

        foreach ([['installed', $installed], ['failed', $failed]] as $group) {
            [$state, $items] = $group;
            foreach ($items as $item) {
                $updateId = is_array($item) ? (string) ($item['update_id'] ?? '') : '';
                if ($updateId === '') {
                    continue;
                }
                $update = PatchUpdate::query()->where('tenant_id', $device->tenant_id)->where('update_id', $updateId)->first();
                if (! $update) {
                    continue;
                }
                PatchDeviceUpdate::query()->where('device_id', $device->id)->where('patch_update_id', $update->id)->update([
                    'state' => $state,
                    'installed_at' => $state === 'installed' ? $now : null,
                    'last_error' => $state === 'failed' ? mb_substr((string) ($item['error'] ?? 'failed'), 0, 300) : null,
                    'updated_at' => $now,
                ]);
            }
        }

        $scan = $this->scanRow($device);
        $scan->forceFill([
            'last_install' => [
                'at' => $now->toIso8601String(),
                'state' => (string) ($result['state'] ?? ''),
                'deferred' => $result['deferred'] ?? null,
                'installed' => count($installed),
                'failed' => count($failed),
                'reboot_required' => (bool) ($result['reboot_required'] ?? false),
            ],
            'reboot_required' => (bool) ($result['reboot_required'] ?? $scan->reboot_required ?? false),
        ])->save();
    }

    private function scanRow(Device $device): PatchDeviceScan
    {
        return PatchDeviceScan::query()->where('device_id', $device->id)->first()
            ?? new PatchDeviceScan(['id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id]);
    }

    /** @param array<string,mixed> $item */
    private function upsertUpdate(Device $device, array $item, Carbon $now): PatchUpdate
    {
        $kb = is_array($item['kb'] ?? null) && $item['kb'] !== [] ? (string) $item['kb'][0] : null;
        $severity = isset($item['severity']) && is_string($item['severity']) ? strtolower($item['severity']) : null;
        $attributes = [
            'kb' => $kb !== null ? mb_substr($kb, 0, 24) : null,
            'title' => mb_substr((string) ($item['title'] ?? 'Update'), 0, 500),
            'classification' => mb_substr((string) ($item['classification'] ?? 'other'), 0, 24),
            'severity' => in_array($severity, PatchRules::SEVERITIES, true) ? $severity : null,
            'size_bytes' => max(0, (int) ($item['size_bytes'] ?? 0)),
            'reboot_behavior' => isset($item['reboot_behavior']) ? mb_substr((string) $item['reboot_behavior'], 0, 16) : null,
            'release_date' => ! empty($item['release_date']) ? $this->date((string) $item['release_date']) : null,
            'last_seen_at' => $now,
        ];

        $update = PatchUpdate::query()->where('tenant_id', $device->tenant_id)->where('update_id', (string) $item['update_id'])->first();
        if ($update) {
            $update->forceFill($attributes)->save();

            return $update;
        }

        return PatchUpdate::query()->create($attributes + [
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $device->tenant_id, 'update_id' => mb_substr((string) $item['update_id'], 0, 64),
            'first_seen_at' => $now, 'status' => 'pending',
        ]);
    }

    private function date(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
