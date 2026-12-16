<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns the optional `protection` object of a check-in / heartbeat / job result into stored state,
 * server events and the `protection_ack` response key (contract sections 1.5 and 2).
 *
 * This service must never make the surrounding request fail because of the report content; callers
 * additionally wrap it in a try/catch for infrastructure errors.
 */
class ProtectionIngestionService
{
    public const CHANNEL_CHECKIN = 'checkin';
    public const CHANNEL_HEARTBEAT = 'heartbeat';
    public const CHANNEL_JOB_RESULT = 'job_result';

    public function __construct(
        private readonly ProtectionReportNormalizer $normalizer,
        private readonly ProtectionEventRecorder $events,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  bool  $signedRequest  the request was verified with the device's Ed25519 request-signing key
     * @return array{recovery_key_id:?string,event_ids:list<string>}|null null when the request carried no protection object
     */
    public function ingest(Device $device, mixed $rawReport, string $channel, bool $signedRequest = false): ?array
    {
        if ($rawReport === null) {
            return null;
        }

        $result = $this->normalizer->normalize($rawReport);

        $work = function () use ($device, $result, $channel, $signedRequest): array {
            $ack = ['recovery_key_id' => null, 'event_ids' => []];
            $state = DeviceProtectionState::query()->where('device_id', $device->id)->lockForUpdate()->first();

            // Engine events and the recovery key are validated on their own, so they are stored (and
            // acknowledged) even when the core state of the report is unusable.
            if ($result['events'] !== []) {
                $inserted = $this->events->insertEngineEvents($device, $result['events']);
                $ack['event_ids'] = array_values(array_unique($inserted['acknowledged']));
            }

            if ($result['recovery_key'] !== null) {
                [$state, $ack['recovery_key_id']] = $this->storeRecoveryKey($device, $state, $result['recovery_key'], $signedRequest);
            }

            if (! $result['usable']) {
                $this->recordInvalid($device, $result, $channel);

                return $ack;
            }

            $nonFatal = array_values(array_filter($result['problems'], fn (array $p) => ! $p['fatal']));
            if ($nonFatal !== []) {
                $this->recordInvalid($device, $result, $channel, fatal: false);
            }

            if ($result['fields'] !== []) {
                $this->applyState($device, $state, $result['fields'], $channel);
            }

            return $ack;
        };

        try {
            return DB::transaction($work);
        } catch (UniqueConstraintViolationException) {
            // Two reports for a device that had no state row raced to create it; the loser retries as an update.
            return DB::transaction($work);
        }
    }

    /**
     * @param  array<string,mixed>  $fields
     */
    private function applyState(Device $device, ?DeviceProtectionState $state, array $fields, string $channel): void
    {
        $isFirst = $state === null || $state->reported_at === null;
        if ($state === null) {
            $state = new DeviceProtectionState();
            $state->id = (string) Str::uuid();
            $state->device_id = $device->id;
            $state->tenant_id = $device->tenant_id;
        }

        if (! $isFirst && $this->isStale($state, $fields)) {
            return;
        }

        $before = [
            'effective_state' => $state->effective_state,
            'display_status' => $state->display_status,
            'restart_required' => (bool) $state->restart_required,
            'overlay_status' => $state->overlay_status,
            'maintenance_id' => $state->maintenance_id,
            'maintenance_phase' => $state->maintenance_phase,
            'engine_installed' => $state->engine_installed,
            'engine_version' => $state->engine_version,
            'failed_volumes' => NativeDriverFacts::summarize(null, null, $state->volumes)['failed_volumes'],
        ];

        $columns = $this->columns($fields);
        $state->fill($columns);

        $effective = (string) ($state->effective_state ?: 'unknown');
        $restartRequired = (bool) $state->restart_required;
        $state->has_critical_error = $this->hasCriticalError($state->errors);
        $state->protection_capable = $this->isCapable($state, $effective);
        $bootFacts = is_array($state->boot) ? $state->boot : null;
        $state->engine_problem_since = \App\Support\Protection\NativeEngineHealth::problemSince(
            $state->engine_installed, $state->engine_reachable, $state->active_provider, $bootFacts, $state->engine_problem_since, now()
        );
        $state->display_status = ProtectionStatus::deriveDisplayStatus(
            offline: false,
            everReported: true,
            effectiveState: $effective,
            restartRequired: $restartRequired,
            hasCriticalError: (bool) $state->has_critical_error,
            engineUnhealthy: \App\Support\Protection\NativeEngineHealth::unhealthy(
                $state->engine_installed, $state->engine_reachable, $state->active_provider, $bootFacts, $state->engine_problem_since
            ),
        );
        $state->reported_at = ProtectionTime::now();
        $state->last_report_channel = $channel;
        $state->save();

        $this->recordTransitions($device, $before, $state, $isFirst);
    }

    /**
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    private function columns(array $fields): array
    {
        $columns = [];

        foreach (['schema_version', 'source', 'active_provider', 'requested_mode', 'effective_state', 'restart_required',
            'pending', 'thaw_restarts_remaining', 'volumes', 'exclusions', 'persistent_spaces', 'boot', 'compatibility',
            'providers', 'errors', 'collected_at', 'state_revision'] as $key) {
            if (array_key_exists($key, $fields)) {
                $columns[$key] = $fields[$key];
            }
        }

        if (isset($columns['errors']) && is_array($columns['errors'])) {
            $columns['errors'] = self::legacyErrorCodes($columns['errors']);
        }

        // The boot object belongs to the vhdx provider only: a report from another active provider that omits it clears the stored one.
        if (! array_key_exists('boot', $fields) && array_key_exists('active_provider', $fields) && $fields['active_provider'] !== \App\Support\Protection\ProtectionProviders::VHDX) {
            $columns['boot'] = null;
        }

        if (array_key_exists('engine', $fields)) {
            $engine = $fields['engine'];
            $columns['engine_installed'] = $engine['installed'];
            $columns['engine_reachable'] = $engine['reachable'];
            $columns['engine_version'] = $engine['version'];
            $columns['engine_api_version'] = $engine['api_version'];
            $columns['engine_install_id'] = $engine['install_id'];
            $columns['engine_operating_mode'] = $engine['operating_mode'];
        }

        if (array_key_exists('overlay', $fields)) {
            $overlay = $fields['overlay'];
            $columns['overlay'] = $overlay;
            $columns['overlay_status'] = $overlay['status'] ?? null;
            $columns['overlay_used_mb'] = $overlay['used_mb'] ?? null;
            $columns['overlay_max_mb'] = $overlay['max_size_mb'] ?? null;
        }

        if (array_key_exists('maintenance', $fields)) {
            $maintenance = $fields['maintenance'];
            $columns['maintenance'] = $maintenance;
            $columns['maintenance_id'] = $maintenance['id'] ?? null;
            $columns['maintenance_phase'] = $maintenance['phase'] ?? null;
        }

        return $columns;
    }

    /**
     * A report is stale when it is older than what is already stored: a lower state revision from the
     * same engine installation that was not collected later, or (when revisions cannot be compared) an
     * earlier collection time.
     *
     * A lower revision collected later is a real report: the engine state of a PC protected by DMS Native
     * Protection is a copy taken when the baseline was captured, so after the restart into the protected
     * Windows (and again after every frozen restart) the revision starts below the last one the original
     * Windows reported (lab finding E-lab-5). Rejecting those hid the protected state for good.
     *
     * @param  array<string,mixed>  $fields
     */
    private function isStale(DeviceProtectionState $state, array $fields): bool
    {
        $incomingInstall = $fields['engine']['install_id'] ?? $state->engine_install_id;
        $sameInstall = $incomingInstall === $state->engine_install_id;
        $collectedLater = ($fields['collected_at'] ?? null) !== null
            && $state->collected_at !== null
            && $fields['collected_at']->gt($state->collected_at);

        if (
            $sameInstall
            && isset($fields['state_revision'], $state->state_revision)
            && (int) $fields['state_revision'] < (int) $state->state_revision
            && ! $collectedLater
        ) {
            return true;
        }

        if (
            ! isset($fields['state_revision'])
            && ($fields['collected_at'] ?? null) !== null
            && $state->collected_at !== null
            && $fields['collected_at']->lt($state->collected_at)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Agents before 1.15.5 sent the "recovery key withheld" warning as internal_error, which the dashboard explained as an engine failure.
     * It is the agent's own safety choice (the DMS address is not https), so it is stored under its own code.
     *
     * @param  array<int|string,mixed>  $errors
     * @return array<int|string,mixed>
     */
    public static function legacyErrorCodes(array $errors): array
    {
        foreach ($errors as $i => $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'internal_error'
                && is_string($error['message'] ?? null) && str_starts_with($error['message'], 'The recovery key was withheld because')) {
                $errors[$i]['code'] = 'recovery_key_withheld';
            }
        }

        return $errors;
    }

    private function hasCriticalError(mixed $errors): bool
    {
        if (! is_array($errors)) {
            return false;
        }

        foreach ($errors as $error) {
            if (is_array($error) && ($error['severity'] ?? null) === 'critical') {
                return true;
            }
        }

        return false;
    }

    /**
     * Capable = some provider could protect this device (or an engine is installed) and it is not
     * reported as unsupported.
     */
    private function isCapable(DeviceProtectionState $state, string $effective): bool
    {
        if ($effective === 'unsupported') {
            return false;
        }

        if ($state->engine_installed === true) {
            return true;
        }

        foreach ((array) $state->providers as $provider) {
            if (is_array($provider) && ($provider['available'] ?? null) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string,mixed>  $before
     */
    private function recordTransitions(Device $device, array $before, DeviceProtectionState $state, bool $isFirst): void
    {
        if ($isFirst) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_FIRST_REPORT,
                'info',
                'First protection report received.',
                [
                    'effective_state' => $state->effective_state,
                    'display_status' => $state->display_status,
                    'engine_installed' => $state->engine_installed,
                    'engine_version' => $state->engine_version,
                    'active_provider' => $state->active_provider,
                    'source' => $state->source,
                ]
            );

            return;
        }

        if ($before['effective_state'] !== $state->effective_state) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_EFFECTIVE_STATE_CHANGED,
                match ($state->effective_state) {
                    'error' => 'critical',
                    'protected', 'maintenance' => 'info',
                    default => 'warning',
                },
                sprintf('Effective protection state changed from %s to %s.', $before['effective_state'] ?? 'none', $state->effective_state),
                ['from' => $before['effective_state'], 'to' => $state->effective_state]
            );
        }

        if ($before['display_status'] !== $state->display_status) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_DISPLAY_STATUS_CHANGED,
                match ($state->display_status) {
                    'error' => 'critical',
                    'unprotected', 'pending_restart' => 'warning',
                    default => 'info',
                },
                sprintf('Protection status changed from %s to %s.', $before['display_status'] ?? 'none', $state->display_status),
                ['from' => $before['display_status'], 'to' => $state->display_status]
            );
        }

        if ($before['restart_required'] !== (bool) $state->restart_required) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_RESTART_REQUIRED_CHANGED,
                'info',
                $state->restart_required ? 'A restart is now required to converge protection.' : 'No restart is required any more.',
                ['from' => $before['restart_required'], 'to' => (bool) $state->restart_required]
            );
        }

        if ($before['overlay_status'] !== $state->overlay_status) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_OVERLAY_STATUS_CHANGED,
                match ($state->overlay_status) {
                    'warning' => 'warning',
                    'critical', 'exhausted' => 'critical',
                    default => 'info',
                },
                sprintf('Overlay status changed from %s to %s.', $before['overlay_status'] ?? 'none', $state->overlay_status ?? 'none'),
                [
                    'from' => $before['overlay_status'],
                    'to' => $state->overlay_status,
                    'used_mb' => $state->overlay_used_mb,
                    'max_mb' => $state->overlay_max_mb,
                ]
            );
        }

        $failedNow = NativeDriverFacts::summarize($state->active_provider, null, $state->volumes)['failed_volumes'];
        $newlyFailed = array_values(array_diff($failedNow, (array) ($before['failed_volumes'] ?? [])));
        if ($newlyFailed !== []) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_DRIVER_VOLUME_FAILED,
                'critical',
                'The native driver could not protect volume '.implode(', ', $newlyFailed).'; writes to it reach the disk.',
                ['volumes' => $newlyFailed, 'active_provider' => $state->active_provider]
            );
        }

        if ($before['maintenance_id'] !== $state->maintenance_id || $before['maintenance_phase'] !== $state->maintenance_phase) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_MAINTENANCE_PHASE_CHANGED,
                match ($state->maintenance_phase) {
                    'failed' => 'warning',
                    'timed_out' => 'critical',
                    default => 'info',
                },
                sprintf(
                    'Maintenance phase changed from %s to %s.',
                    $before['maintenance_phase'] ?? 'none',
                    $state->maintenance_phase ?? 'none'
                ),
                [
                    'maintenance_id' => $state->maintenance_id ?? $before['maintenance_id'],
                    'from' => $before['maintenance_phase'],
                    'to' => $state->maintenance_phase,
                ]
            );
        }

        if ($before['engine_installed'] !== $state->engine_installed) {
            if ($state->engine_installed === true) {
                $this->events->record($device, ProtectionEventRecorder::TYPE_ENGINE_INSTALLED, 'info', 'Protection engine installed.', ['version' => $state->engine_version]);
            } elseif ($before['engine_installed'] === true && $state->engine_installed === false) {
                $this->events->record($device, ProtectionEventRecorder::TYPE_ENGINE_REMOVED, 'warning', 'Protection engine removed.', ['previous_version' => $before['engine_version']]);
            }
        }

        if ($before['engine_version'] !== $state->engine_version && $state->engine_version !== null && $before['engine_version'] !== null) {
            $this->events->record(
                $device,
                ProtectionEventRecorder::TYPE_ENGINE_VERSION_CHANGED,
                'info',
                sprintf('Protection engine version changed from %s to %s.', $before['engine_version'], $state->engine_version),
                ['from' => $before['engine_version'], 'to' => $state->engine_version]
            );
        }
    }

    /**
     * The first key a device delivers is kept (SECURITY_MODEL SR-03). The engine sends a different key only when it could not
     * unprotect its stored secret (engine event recovery_secret_regenerated), so a replacement is accepted only from a request
     * signed with the device's key. A replacement in an unsigned request is neither stored nor acknowledged (the engine keeps
     * offering it) and is recorded once per key id.
     *
     * @param  array{key_id:string,secret_b64:string}  $key
     * @return array{0:DeviceProtectionState,1:?string} the state row and the key id to acknowledge
     */
    private function storeRecoveryKey(Device $device, ?DeviceProtectionState $state, array $key, bool $signedRequest): array
    {
        if ($state === null) {
            $state = new DeviceProtectionState();
            $state->id = (string) Str::uuid();
            $state->device_id = $device->id;
            $state->tenant_id = $device->tenant_id;
            $state->effective_state = 'unknown';
            $state->display_status = 'unknown';
        }

        $alreadyStored = $state->hasRecoveryKey() && hash_equals((string) $state->recovery_key_id, $key['key_id']);
        if ($alreadyStored) {
            return [$state, $key['key_id']];
        }

        $replacing = $state->hasRecoveryKey();
        $previousKeyId = $state->recovery_key_id;

        if ($replacing && ! $signedRequest) {
            $recorded = $this->events->recordOnce(
                $device,
                $key['key_id'],
                ProtectionEventRecorder::TYPE_RECOVERY_KEY_REFUSED,
                'critical',
                'A different recovery key arrived in an unsigned request and was refused; the stored key is kept. Recovery codes for this device may not work until the device delivers its key in a signed request.',
                ['key_id' => $key['key_id'], 'stored_key_id' => $previousKeyId]
            );
            if ($recorded) {
                $this->audit->log(
                    'protection.recovery_key.refused',
                    'device',
                    $device->id,
                    ['recovery_key_id' => $previousKeyId],
                    ['refused_key_id' => $key['key_id'], 'reason' => 'unsigned_request'],
                    null,
                    $device->id
                );
            }

            return [$state, null];
        }

        $state->recovery_key_id = $key['key_id'];
        $state->recovery_secret_encrypted = Crypt::encryptString($key['secret_b64']);
        $state->recovery_key_received_at = ProtectionTime::now();
        $state->save();

        // Only the key id is ever written to events and audit entries, never the secret.
        $this->events->record(
            $device,
            $replacing ? ProtectionEventRecorder::TYPE_RECOVERY_KEY_ROTATED : ProtectionEventRecorder::TYPE_RECOVERY_KEY_RECEIVED,
            $replacing ? 'warning' : 'info',
            $replacing ? 'Recovery key replaced by a new key the engine delivered in a signed request.' : 'Recovery key received and stored encrypted.',
            ['key_id' => $key['key_id'], 'previous_key_id' => $replacing ? $previousKeyId : null]
        );
        $this->audit->log(
            $replacing ? 'protection.recovery_key.rotated' : 'protection.recovery_key.stored',
            'device',
            $device->id,
            $replacing ? ['recovery_key_id' => $previousKeyId] : null,
            ['recovery_key_id' => $key['key_id']],
            null,
            $device->id
        );

        return [$state, $key['key_id']];
    }

    /**
     * @param  array{problems:list<array{path:string,code:string,fatal:bool}>,signature:string}  $result
     */
    private function recordInvalid(Device $device, array $result, string $channel, bool $fatal = true): void
    {
        $this->events->recordThrottled(
            $device,
            ProtectionEventRecorder::TYPE_REPORT_INVALID,
            $result['signature'],
            $fatal ? 'warning' : 'info',
            $fatal
                ? 'Protection report rejected; the last good state was kept.'
                : 'Protection report accepted with sanitized fields.',
            [
                'fatal' => $fatal,
                'channel' => $channel,
                'problems' => array_slice($result['problems'], 0, 25),
            ]
        );
    }
}
