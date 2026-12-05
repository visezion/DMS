<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Services\AuditLogger;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\LocalPasswordService;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Workstation Protection settings (offline threshold, command expiry, maintenance concurrency, approvals,
 * recovery limits, artifact base URL) and the local console password.
 */
class SettingsController extends ProtectionApiController
{
    public function show(ProtectionSettings $settings): JsonResponse
    {
        return response()->json($settings->all());
    }

    public function update(Request $request, ProtectionSettings $settings, AuditLogger $audit): JsonResponse
    {
        $data = $this->validated($request->all(), [
            'offline_after_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'default_command_expiry_minutes' => ['sometimes', 'integer', 'min:5', 'max:10080'],
            'max_maintenance_concurrency' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'require_distinct_approver' => ['sometimes', 'boolean'],
            'recovery_max_codes_per_device_per_hour' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'event_retention_days' => ['sometimes', 'integer', 'min:7', 'max:3650'],
            'artifact_base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
        ]);
        $user = $this->actor($request);

        $changes = $settings->update($data, $user->id);
        if ($changes !== []) {
            $audit->log('protection.settings.update', 'protection_settings', 'protection', array_map(fn ($c) => $c['from'], $changes), array_map(fn ($c) => $c['to'], $changes), $user->id);
        }

        return response()->json($settings->all());
    }

    /**
     * Sets the local console password. The plaintext is hashed here and never stored or logged.
     */
    public function setLocalPassword(Request $request, LocalPasswordService $passwords): JsonResponse
    {
        $data = $this->validated($request->all(), [
            'password' => ['required', 'string', 'min:'.LocalPasswordService::MIN_LENGTH, 'max:'.LocalPasswordService::MAX_LENGTH],
            'password_confirmation' => ['required', 'same:password'],
        ]);

        return response()->json(['local_password' => $passwords->set($data['password'], $this->actor($request)->id)]);
    }

    public function clearLocalPassword(Request $request, LocalPasswordService $passwords, ProtectionSettings $settings): JsonResponse
    {
        $passwords->clear($this->actor($request)->id);

        return response()->json(['local_password' => $settings->localPasswordMeta()]);
    }

    /**
     * Pushes the stored password hash to the targets with `protection_set_local_password` jobs.
     */
    public function pushLocalPassword(Request $request, ProtectionCommandService $commands): JsonResponse
    {
        $data = $this->validated($request->all(), [
            'targets' => ['required', 'array'],
            'targets.device_ids' => ['nullable', 'array', 'max:'.ProtectionCommandService::MAX_TARGETS],
            'targets.device_ids.*' => ['uuid'],
            'targets.group_ids' => ['nullable', 'array', 'max:200'],
            'targets.group_ids.*' => ['uuid'],
            'targets.all' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $commands->submit(new CommandSubmission(
            action: ProtectionActionCatalog::SET_LOCAL_PASSWORD,
            deviceIds: array_values((array) ($data['targets']['device_ids'] ?? [])),
            groupIds: array_values((array) ($data['targets']['group_ids'] ?? [])),
            allDevices: (bool) ($data['targets']['all'] ?? false),
            reason: $data['reason'] ?? null,
            requestedBy: $this->actor($request)->id,
            idempotencyKey: $request->header('Idempotency-Key') ?: null,
        ));

        $hostnames = \App\Models\Device::query()->whereIn('id', array_map(fn ($c) => $c->device_id, $result->commands))->pluck('hostname', 'id');

        return response()->json([
            'batch_id' => $result->batchId,
            'summary' => $result->summary(),
            'commands' => array_map(fn ($c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null), $result->commands),
            'skipped' => $result->skipped,
        ], $result->createdCount() > 0 ? 201 : 200);
    }
}
